<?php
/**
 * Per-product structure edits from the Stock control page: add an attribute value and generate its
 * variations, rename a value for one product only, and delete every variation that uses a value.
 *
 * Global (taxonomy) attributes are never changed store-wide: the product is moved to another term and the
 * original term stays for other products. Local attributes are edited in the product's own option list.
 */

if (!defined('ABSPATH')) {
    exit;
}

const AVO_STRUCTURE_MAX_NEW_VARIATIONS = 200;

/** Variation attributes of a product, as clean key => label. */
function avo_structure_variation_attributes($product) {
    $choices = [];
    foreach ($product->get_attributes() as $attribute) {
        if ($attribute instanceof WC_Product_Attribute && $attribute->get_variation()) {
            $choices[avo_clean_attribute_key($attribute->get_name())] = avo_attribute_display_label($product, $attribute->get_name());
        }
    }

    return $choices;
}

/** The product's attribute with this clean key, with the key it is stored under. */
function avo_structure_find_attribute($product, $clean_key) {
    foreach ($product->get_attributes() as $stored_key => $attribute) {
        if ($attribute instanceof WC_Product_Attribute && avo_clean_attribute_key($attribute->get_name()) === $clean_key) {
            return [$stored_key, $attribute];
        }
    }

    return null;
}

/**
 * Values of an attribute on this product: slug (as used for matching), raw value (as stored on variations)
 * and, for global attributes, the term ID.
 *
 * @return array<string, array{slug: string, raw: string, label: string, term_id: int}>
 */
function avo_structure_attribute_values($attribute) {
    $values = [];
    if ($attribute->is_taxonomy()) {
        $index = avo_term_index($attribute->get_name());
        foreach ($attribute->get_options() as $term_id) {
            $term = $index['id'][(int) $term_id] ?? null;
            if ($term) {
                $values[$term['slug']] = ['slug' => $term['slug'], 'raw' => $term['slug'], 'label' => $term['name'], 'term_id' => (int) $term_id];
            }
        }
    } else {
        foreach ($attribute->get_options() as $option) {
            $slug = sanitize_title($option);
            if ($slug !== '') {
                $values[$slug] = ['slug' => $slug, 'raw' => (string) $option, 'label' => (string) $option, 'term_id' => 0];
            }
        }
    }

    return $values;
}

/** An existing term for this name, or a new one. */
function avo_structure_resolve_term($taxonomy, $name, &$is_new = false) {
    $is_new = false;
    if (!taxonomy_exists($taxonomy)) {
        return new WP_Error('avo_taxonomy', __('The attribute could not be found.', 'advanced-variable-options'));
    }

    $term = get_term_by('name', $name, $taxonomy) ?: get_term_by('slug', sanitize_title($name), $taxonomy);
    if ($term) {
        return $term;
    }

    $inserted = wp_insert_term($name, $taxonomy);
    if (is_wp_error($inserted)) {
        $existing = $inserted->get_error_data('term_exists');
        $term = $existing ? get_term((int) $existing, $taxonomy) : null;

        return $term && !is_wp_error($term) ? $term : $inserted;
    }
    $is_new = true;

    return get_term((int) $inserted['term_id'], $taxonomy);
}

/**
 * A product moved from one global term to another: the new term takes over the old term's
 * store-wide settings, without touching the old term that other products still use.
 *
 * Settings the new term already has are kept. A term created for this rename also receives
 * a copy of the old term's meta (swatch colour or image, ordering).
 */
function avo_structure_inherit_term_settings($taxonomy, $old_term, $new_term, $is_new, $product_id) {
    if (!$old_term instanceof WP_Term || !$new_term instanceof WP_Term) {
        return;
    }

    if ($is_new) {
        foreach ((array) get_term_meta($old_term->term_id) as $meta_key => $meta_values) {
            if (metadata_exists('term', $new_term->term_id, $meta_key)) {
                continue;
            }
            foreach ($meta_values as $meta_value) {
                add_term_meta($new_term->term_id, $meta_key, maybe_unserialize($meta_value));
            }
        }
    }

    /**
     * Fires after a product was moved from one global attribute term to another.
     *
     * @param string  $taxonomy   Attribute taxonomy.
     * @param WP_Term $old_term   Term the product used.
     * @param WP_Term $new_term   Term the product uses now.
     * @param bool    $is_new     Whether the new term was created by this rename.
     * @param int     $product_id Product ID.
     */
    do_action('avo_product_attribute_term_changed', $taxonomy, $old_term, $new_term, $is_new, $product_id);
}

/** Variations of a product keyed by ID, with their attributes normalised to clean key => slug. */
function avo_structure_variations($product_id) {
    $map = avo_stock_children_map([$product_id]);
    $rows = [];
    foreach ($map[$product_id] ?? [] as $id) {
        $variation = wc_get_product($id);
        if (!$variation instanceof WC_Product_Variation) {
            continue;
        }
        $attributes = [];
        foreach ($variation->get_attributes() as $key => $value) {
            $attributes[avo_clean_attribute_key($key)] = sanitize_title($value);
        }
        $rows[$id] = ['product' => $variation, 'attributes' => $attributes];
    }

    return $rows;
}

/** Moves or drops the stored images and default option of one attribute value. $new null removes them. */
function avo_structure_migrate_option_meta($product_id, $clean_key, $old, $new, $new_raw = null) {
    // The product's default selection (a core field) names the value too.
    $default_attributes = get_post_meta($product_id, '_default_attributes', true);
    if (is_array($default_attributes) && isset($default_attributes[$clean_key]) && sanitize_title($default_attributes[$clean_key]) === $old) {
        if ($new !== null) {
            $default_attributes[$clean_key] = $new_raw ?? $new;
        } else {
            unset($default_attributes[$clean_key]);
        }
        update_post_meta($product_id, '_default_attributes', $default_attributes);
    }

    $galleries = get_post_meta($product_id, AVO_Advanced_Variable_Options::META_KEY, true);
    if (is_array($galleries) && isset($galleries[$clean_key][$old])) {
        if ($new !== null) {
            $galleries[$clean_key][$new] = $galleries[$clean_key][$old];
        }
        unset($galleries[$clean_key][$old]);
        if (empty($galleries[$clean_key])) {
            unset($galleries[$clean_key]);
        }
        $galleries ? update_post_meta($product_id, AVO_Advanced_Variable_Options::META_KEY, $galleries) : delete_post_meta($product_id, AVO_Advanced_Variable_Options::META_KEY);
    }

    $defaults = get_post_meta($product_id, AVO_Advanced_Variable_Options::DEFAULTS_META_KEY, true);
    if (is_array($defaults) && isset($defaults[$clean_key]) && $defaults[$clean_key] === $old) {
        if ($new !== null) {
            $defaults[$clean_key] = $new;
        } else {
            unset($defaults[$clean_key]);
        }
        $defaults ? update_post_meta($product_id, AVO_Advanced_Variable_Options::DEFAULTS_META_KEY, $defaults) : delete_post_meta($product_id, AVO_Advanced_Variable_Options::DEFAULTS_META_KEY);
    }
}

/** Common checks for the three structure actions. Sends a JSON error and stops when something is wrong. */
function avo_structure_request($needs_delete = false) {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $product_id = absint($_POST['product_id'] ?? 0);
    if (!$product_id || !current_user_can('edit_post', $product_id) || ($needs_delete && !current_user_can('delete_post', $product_id))) {
        wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
    }

    $product = wc_get_product($product_id);
    $clean_key = avo_clean_attribute_key(sanitize_text_field(wp_unslash($_POST['attribute'] ?? '')));
    $found = $product && $product->is_type('variable') ? avo_structure_find_attribute($product, $clean_key) : null;
    if (!$found || !$found[1]->get_variation()) {
        wp_send_json_error(['message' => __('The attribute could not be found.', 'advanced-variable-options')], 404);
    }

    // A copy, so WooCommerce sees the edited options as a change and saves them.
    return [$product, $clean_key, $found[0], clone $found[1]];
}

/**
 * Closes a structure edit: syncs the parent, clears caches, runs the SKU and price rule once and answers
 * with the product's refreshed rows.
 */
function avo_structure_respond($product_id, $message, $notices = []) {
    avo_term_index('', true);
    avo_without_priced_enforcement(static function () use ($product_id) {
        avo_sync_variable_stock($product_id);
    });
    wc_delete_product_transients($product_id);
    if (class_exists('WC_Cache_Helper')) {
        WC_Cache_Helper::get_transient_version('product', true);
    }

    $was_public = get_post_status($product_id) === 'publish';
    avo_enforce_priced_product($product_id);

    $product = wc_get_product($product_id);
    if ($product && $was_public && get_post_status($product_id) === 'private') {
        $reasons = [];
        if (avo_product_is_missing_sku($product)) {
            $reasons[] = __('a SKU is missing', 'advanced-variable-options');
        }
        if (avo_product_is_unpriced($product)) {
            $reasons[] = __('a price is zero or missing', 'advanced-variable-options');
        }
        $notices[] = sprintf(__('The product was made private because %s. Fix it and make the product public again.', 'advanced-variable-options'), implode(' / ', $reasons));
    }

    ob_start();
    avo_render_stock_product_rows($product);
    wp_send_json_success([
        'message'   => $message,
        'notices'   => array_values(array_unique($notices)),
        'productId' => $product_id,
        'html'      => ob_get_clean(),
    ]);
}

/** Adds a value to a variation attribute of one product and generates the variations that use it. */
add_action('wp_ajax_avo_add_option_value', function () {
    [$product, $clean_key, $stored_key, $attribute] = avo_structure_request();
    $product_id = $product->get_id();

    $name = trim(sanitize_text_field(wp_unslash($_POST['value'] ?? '')));
    if ($name === '' || sanitize_title($name) === '') {
        wp_send_json_error(['message' => __('Enter the new value.', 'advanced-variable-options')], 400);
    }

    $values = avo_structure_attribute_values($attribute);
    $slug = sanitize_title($name);
    $new_raw = $name;
    $new_term_id = 0;

    if ($attribute->is_taxonomy()) {
        $term = avo_structure_resolve_term($attribute->get_name(), $name);
        if (is_wp_error($term)) {
            wp_send_json_error(['message' => $term->get_error_message()], 400);
        }
        $slug = $term->slug;
        $new_raw = $term->slug;
        $new_term_id = (int) $term->term_id;
    }

    if (isset($values[$slug])) {
        wp_send_json_error(['message' => sprintf(__('"%s" already exists on this product.', 'advanced-variable-options'), $values[$slug]['label'])], 409);
    }

    // Combinations of the other variation attributes. An attribute without values stands for "any".
    $others = [];
    foreach ($product->get_attributes() as $other) {
        $other_key = avo_clean_attribute_key($other->get_name());
        if ($other_key === $clean_key || !$other->get_variation()) {
            continue;
        }
        $raws = array_column(avo_structure_attribute_values($other), 'raw');
        $others[$other_key] = $raws ?: [''];
    }
    $combos = [[$clean_key => $new_raw]];
    foreach ($others as $other_key => $raws) {
        $next = [];
        foreach ($combos as $combo) {
            foreach ($raws as $raw) {
                $next[] = $combo + [$other_key => $raw];
            }
        }
        $combos = $next;
    }
    if (count($combos) > AVO_STRUCTURE_MAX_NEW_VARIATIONS) {
        wp_send_json_error(['message' => sprintf(__('This would create %1$d variations, more than the limit of %2$d. Use the WooCommerce variations tab for this.', 'advanced-variable-options'), count($combos), AVO_STRUCTURE_MAX_NEW_VARIATIONS)], 400);
    }

    $existing = avo_structure_variations($product_id);
    $existing_signatures = [];
    foreach ($existing as $row) {
        ksort($row['attributes']);
        $existing_signatures[wp_json_encode($row['attributes'])] = true;
    }

    // Prices and shipping data come from an existing variation that has a price.
    $template = null;
    foreach ($existing as $row) {
        if (avo_price_value_is_positive($row['product']->get_regular_price('edit'))) {
            $template = $row['product'];
            break;
        }
    }
    $template = $template ?: ($existing ? reset($existing)['product'] : null);

    $created = 0;
    avo_without_priced_enforcement(static function () use ($product, $stored_key, $attribute, $new_term_id, $new_raw, $combos, $existing_signatures, $template, $product_id, &$created) {
        $options = $attribute->get_options();
        $options[] = $attribute->is_taxonomy() ? $new_term_id : $new_raw;
        $attribute->set_options($options);
        $attributes = $product->get_attributes();
        $attributes[$stored_key] = $attribute;
        $product->set_attributes($attributes);
        $product->save();

        foreach ($combos as $combo) {
            $signature = array_map('sanitize_title', $combo);
            ksort($signature);
            if (isset($existing_signatures[wp_json_encode($signature)])) {
                continue;
            }
            $variation = new WC_Product_Variation();
            $variation->set_parent_id($product_id);
            $variation->set_attributes($combo);
            $variation->set_status('publish');
            $variation->set_manage_stock(false);
            $variation->set_stock_status('instock');
            if ($template) {
                $variation->set_regular_price($template->get_regular_price('edit'));
                $variation->set_sale_price($template->get_sale_price('edit'));
                $variation->set_tax_class($template->get_tax_class('edit'));
                $variation->set_weight($template->get_weight('edit'));
                $variation->set_length($template->get_length('edit'));
                $variation->set_width($template->get_width('edit'));
                $variation->set_height($template->get_height('edit'));
                $variation->set_shipping_class_id($template->get_shipping_class_id('edit'));
            }
            $variation->save();
            $created++;
        }
    });

    $notices = [];
    if ($created) {
        $notices[] = __('The new variations have no SKU. Add one to each so the product can stay public.', 'advanced-variable-options');
        if (!$template) {
            $notices[] = __('There was no variation to copy the price from, so the new variations have no price.', 'advanced-variable-options');
        }
    }

    avo_structure_respond($product_id, sprintf(_n('%d variation created.', '%d variations created.', $created, 'advanced-variable-options'), $created), $notices);
});

/** Renames an attribute value for this product only and updates its variations. */
add_action('wp_ajax_avo_rename_option_value', function () {
    [$product, $clean_key, $stored_key, $attribute] = avo_structure_request();
    $product_id = $product->get_id();

    $old_slug = sanitize_title(wp_unslash($_POST['value'] ?? ''));
    $name = trim(sanitize_text_field(wp_unslash($_POST['new_value'] ?? '')));
    $values = avo_structure_attribute_values($attribute);
    if (!isset($values[$old_slug])) {
        wp_send_json_error(['message' => __('That value was not found on this product.', 'advanced-variable-options')], 404);
    }
    if ($name === '' || sanitize_title($name) === '') {
        wp_send_json_error(['message' => __('Enter the new name.', 'advanced-variable-options')], 400);
    }

    $old = $values[$old_slug];
    $options = $attribute->get_options();
    $term = null;
    $term_is_new = false;
    if ($attribute->is_taxonomy()) {
        $term = avo_structure_resolve_term($attribute->get_name(), $name, $term_is_new);
        if (is_wp_error($term)) {
            wp_send_json_error(['message' => $term->get_error_message()], 400);
        }
        $new_slug = $term->slug;
        $new_raw = $term->slug;
        if ($new_slug === $old_slug) {
            wp_send_json_error(['message' => __('The name is the same as before.', 'advanced-variable-options')], 400);
        }
        if (isset($values[$new_slug])) {
            wp_send_json_error(['message' => sprintf(__('"%s" already exists on this product. Delete or keep one of them instead of renaming.', 'advanced-variable-options'), $values[$new_slug]['label'])], 409);
        }
        $options = array_map(static fn($id) => (int) $id === $old['term_id'] ? (int) $term->term_id : $id, $options);
    } else {
        $new_slug = sanitize_title($name);
        $new_raw = $name;
        if ($new_slug !== $old_slug && isset($values[$new_slug])) {
            wp_send_json_error(['message' => sprintf(__('"%s" already exists on this product. Delete or keep one of them instead of renaming.', 'advanced-variable-options'), $values[$new_slug]['label'])], 409);
        }
        if ($new_raw === $old['raw']) {
            wp_send_json_error(['message' => __('The name is the same as before.', 'advanced-variable-options')], 400);
        }
        $options = array_map(static fn($option) => sanitize_title($option) === $old_slug ? $new_raw : $option, $options);
    }

    $count = 0;
    avo_without_priced_enforcement(static function () use ($product, $stored_key, $attribute, $options, $clean_key, $old_slug, $new_slug, $new_raw, $product_id, $term, $term_is_new, $old, &$count) {
        $attribute->set_options($options);
        $attributes = $product->get_attributes();
        $attributes[$stored_key] = $attribute;
        $product->set_attributes($attributes);
        $product->save();

        foreach (avo_structure_variations($product_id) as $row) {
            if (($row['attributes'][$clean_key] ?? null) !== $old_slug) {
                continue;
            }
            $variation = $row['product'];
            $variation->set_attributes(array_merge($variation->get_attributes('edit'), [$clean_key => $new_raw]));
            $variation->save();
            $count++;
        }
        avo_structure_migrate_option_meta($product_id, $clean_key, $old_slug, $new_slug, $new_raw);
        if ($term) {
            avo_structure_inherit_term_settings($attribute->get_name(), get_term($old['term_id'], $attribute->get_name()), $term, $term_is_new, $product_id);
        }
    });

    avo_structure_respond($product_id, sprintf(_n('Renamed on %d variation.', 'Renamed on %d variations.', $count, 'advanced-variable-options'), $count));
});

/** Permanently deletes every variation of this product that uses an attribute value, and removes the value. */
add_action('wp_ajax_avo_delete_option_value', function () {
    [$product, $clean_key, $stored_key, $attribute] = avo_structure_request(true);
    $product_id = $product->get_id();

    $slug = sanitize_title(wp_unslash($_POST['value'] ?? ''));
    $values = avo_structure_attribute_values($attribute);
    if (!isset($values[$slug])) {
        wp_send_json_error(['message' => __('That value was not found on this product.', 'advanced-variable-options')], 404);
    }
    if (count($values) < 2) {
        wp_send_json_error(['message' => __('This is the only value of the attribute, so it cannot be removed.', 'advanced-variable-options')], 400);
    }

    $value = $values[$slug];
    $count = 0;
    avo_without_priced_enforcement(static function () use ($product, $stored_key, $attribute, $clean_key, $slug, $value, $product_id, &$count) {
        foreach (avo_structure_variations($product_id) as $row) {
            if (($row['attributes'][$clean_key] ?? null) === $slug) {
                $row['product']->delete(true);
                $count++;
            }
        }

        $options = array_values(array_filter($attribute->get_options(), static function ($option) use ($attribute, $value, $slug) {
            return $attribute->is_taxonomy() ? (int) $option !== $value['term_id'] : sanitize_title($option) !== $slug;
        }));
        $attribute->set_options($options);
        $attributes = $product->get_attributes();
        $attributes[$stored_key] = $attribute;
        $product->set_attributes($attributes);
        $product->save();

        avo_structure_migrate_option_meta($product_id, $clean_key, $slug, null);
    });

    avo_structure_respond($product_id, sprintf(_n('%d variation deleted.', '%d variations deleted.', $count, 'advanced-variable-options'), $count));
});
