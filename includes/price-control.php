<?php
/**
 * Regular and promotional price editing on the Stock control page and the product screen.
 *
 * Saving a price is a change to the product's own data, so the SKU and price rule runs once after
 * all the prices of a product are stored.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads a typed price, with either a comma or a dot as the decimal separator.
 *
 * @return string|null '' for an empty field, a decimal string, or null when it is not a price.
 */
function avo_parse_price($raw) {
    $raw = preg_replace('/\s+/u', '', (string) $raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/^\d{1,3}(\.\d{3})+,\d+$/', $raw) || preg_match('/^\d+,\d+$/', $raw)) {
        $raw = str_replace(['.', ','], ['', '.'], $raw);
    } elseif (preg_match('/^\d{1,3}(,\d{3})+\.\d+$/', $raw)) {
        $raw = str_replace(',', '', $raw);
    } elseif (wc_get_price_thousand_separator() === '.' && preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
        $raw = str_replace('.', '', $raw);
    }

    return preg_match('/^\d+(\.\d+)?$/', $raw) ? wc_format_decimal($raw) : null;
}

/** A stored price as shown in an input, with the store's decimal separator. */
function avo_price_input_value($price) {
    return (string) $price === '' ? '' : wc_format_localized_price(wc_format_decimal($price, wc_get_price_decimals()));
}

/** Regular and promotional price inputs of one simple product or variation. */
function avo_render_price_inputs($product_id, $regular, $sale) {
    $labels = [
        'regular' => __('Regular price', 'advanced-variable-options'),
        'sale'    => __('Promotional price', 'advanced-variable-options'),
    ];
    $values = ['regular' => $regular, 'sale' => $sale];
    echo '<span class="avo-prices">';
    foreach ($labels as $field => $label) {
        printf(
            '<span class="avo-price"><input type="text" inputmode="decimal" class="avo-price__input" data-product-id="%1$d" data-field="%2$s" data-original="%3$s" value="%3$s" placeholder="%4$s" aria-label="%4$s" title="%4$s" /></span>',
            (int) $product_id,
            esc_attr($field),
            esc_attr(avo_price_input_value($values[$field])),
            esc_attr($label)
        );
    }
    echo '<span class="avo-price__status" role="status"></span></span>';
}

/** Fields that set the same price on every variation of a product. */
function avo_render_price_all_controls($product_id) {
    ?>
    <div class="avo-price-all" data-product-id="<?php echo esc_attr($product_id); ?>">
        <strong><?php esc_html_e('Same price for all variations', 'advanced-variable-options'); ?></strong>
        <input type="text" inputmode="decimal" class="avo-price-all__regular" placeholder="<?php esc_attr_e('Regular price', 'advanced-variable-options'); ?>" aria-label="<?php esc_attr_e('Regular price', 'advanced-variable-options'); ?>" />
        <input type="text" inputmode="decimal" class="avo-price-all__sale" placeholder="<?php esc_attr_e('Promotional price', 'advanced-variable-options'); ?>" aria-label="<?php esc_attr_e('Promotional price', 'advanced-variable-options'); ?>" />
        <label><input type="checkbox" class="avo-price-all__remove" /> <?php esc_html_e('Remove promotional price', 'advanced-variable-options'); ?></label>
        <button type="button" class="button avo-price-all__apply"><?php esc_html_e('Apply to all', 'advanced-variable-options'); ?></button>
        <span class="description"><?php esc_html_e('An empty field keeps the current price of each variation.', 'advanced-variable-options'); ?></span>
        <span class="avo-price-all__status" role="status"></span>
    </div>
    <?php
}

/** Lowest to highest current price of a variable product, as plain text. */
function avo_price_range_text($prices) {
    $prices = array_map('floatval', array_filter((array) $prices, static fn($price) => $price !== '' && $price !== null));
    if (!$prices) {
        return __('No price', 'advanced-variable-options');
    }
    $format = static fn($price) => html_entity_decode(wp_strip_all_tags(wc_price($price)), ENT_QUOTES, 'UTF-8');
    $min = min($prices);
    $max = max($prices);

    return $min === $max ? $format($min) : $format($min) . ' – ' . $format($max);
}

/**
 * Stores new prices on simple products or variations of one product. Nothing is saved when any of them
 * would end up with a promotional price that is not lower than its regular price.
 *
 * @param WC_Product[] $targets Products to change.
 * @param string|null  $regular New regular price, or null to keep each one.
 * @param string|null  $sale    New promotional price, '' to remove it, or null to keep each one.
 * @return true|WP_Error
 */
function avo_save_prices($parent_id, $targets, $regular, $sale) {
    foreach ($targets as $target) {
        $new_regular = $regular ?? (string) $target->get_regular_price('edit');
        $new_sale = $sale ?? (string) $target->get_sale_price('edit');
        if ($new_sale !== '' && ($new_regular === '' || (float) $new_sale >= (float) $new_regular)) {
            return new WP_Error('avo_sale_price', __('The promotional price must be lower than the regular price.', 'advanced-variable-options'));
        }
    }

    avo_without_priced_enforcement(static function () use ($parent_id, $targets, $regular, $sale) {
        foreach ($targets as $target) {
            if ($regular !== null) {
                $target->set_regular_price($regular);
            }
            if ($sale !== null) {
                $target->set_sale_price($sale);
                // A finished or removed promotion must not leave dates that would switch the new price off.
                $ends = $target->get_date_on_sale_to('edit');
                if ($sale === '' || ($ends && $ends->getTimestamp() < time())) {
                    $target->set_date_on_sale_from('');
                    $target->set_date_on_sale_to('');
                }
            }
            $target->save();
        }
        $parent = wc_get_product($parent_id);
        if ($parent && $parent->is_type('variable')) {
            avo_sync_variable_stock($parent_id);
        }
    });

    avo_enforce_priced_product($parent_id);

    return true;
}

/** Answers a price save with the stored values, so the screen shows exactly what was saved. */
function avo_send_price_response($parent_id, $ids, $message) {
    $items = [];
    foreach ($ids as $id) {
        $item = wc_get_product($id);
        if ($item) {
            $items[$id] = [
                'regular' => avo_price_input_value($item->get_regular_price('edit')),
                'sale'    => avo_price_input_value($item->get_sale_price('edit')),
            ];
        }
    }

    $range = '';
    $parent = wc_get_product($parent_id);
    if ($parent && $parent->is_type('variable')) {
        $prices = [];
        foreach ($parent->get_children() as $child_id) {
            $prices[] = get_post_meta($child_id, '_price', true);
        }
        $range = avo_price_range_text($prices);
    }

    $status = get_post_status($parent_id);
    $info = avo_stock_publication_status($status);
    wp_send_json_success([
        'items'       => $items,
        'parentId'    => $parent_id,
        'range'       => $range,
        'message'     => $message,
        'status'      => $status,
        'statusLabel' => $info['label'],
        'statusClass' => $info['class'],
    ]);
}

/** Reads one posted price field, answering with an error when it is not a price. */
function avo_posted_price($name) {
    $value = avo_parse_price(sanitize_text_field(wp_unslash($_POST[$name] ?? '')));
    if ($value === null) {
        wp_send_json_error(['message' => __('Enter a valid price.', 'advanced-variable-options')], 400);
    }

    return $value;
}

/** Saves one price field of a simple product or variation. */
add_action('wp_ajax_avo_save_price', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $id = absint($_POST['product_id'] ?? 0);
    if (!$id || !current_user_can('edit_post', $id)) {
        wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
    }
    $product = wc_get_product($id);
    $field = sanitize_key(wp_unslash($_POST['field'] ?? ''));
    if (!$product || !in_array($field, ['regular', 'sale'], true) || !$product->is_type(['simple', 'external', 'variation'])) {
        wp_send_json_error(['message' => __('Product not found.', 'advanced-variable-options')], 404);
    }

    $value = avo_posted_price('value');
    $parent_id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    $saved = avo_save_prices($parent_id, [$product], $field === 'regular' ? $value : null, $field === 'sale' ? $value : null);
    if (is_wp_error($saved)) {
        wp_send_json_error(['message' => $saved->get_error_message()], 400);
    }

    avo_send_price_response($parent_id, [$id], __('Saved', 'advanced-variable-options'));
});

/** Sets the same regular and/or promotional price on every variation of a product. */
add_action('wp_ajax_avo_set_all_prices', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $product_id = absint($_POST['product_id'] ?? 0);
    if (!$product_id || !current_user_can('edit_post', $product_id)) {
        wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
    }
    $product = wc_get_product($product_id);
    if (!$product || !$product->is_type('variable')) {
        wp_send_json_error(['message' => __('Product not found.', 'advanced-variable-options')], 404);
    }

    $regular = avo_posted_price('regular');
    $sale = avo_posted_price('sale');
    $remove_sale = !empty($_POST['remove_sale']);
    $regular = $regular === '' ? null : $regular;
    $sale = $remove_sale ? '' : ($sale === '' ? null : $sale);
    if ($regular === null && $sale === null) {
        wp_send_json_error(['message' => __('Enter a price first.', 'advanced-variable-options')], 400);
    }

    $variations = array_values(array_filter(array_map('wc_get_product', $product->get_children()), static fn($item) => $item instanceof WC_Product_Variation));
    if (!$variations) {
        wp_send_json_error(['message' => __('This product has no variations yet.', 'advanced-variable-options')], 404);
    }
    $saved = avo_save_prices($product_id, $variations, $regular, $sale);
    if (is_wp_error($saved)) {
        wp_send_json_error(['message' => $saved->get_error_message()], 400);
    }

    $ids = array_map(static fn($item) => $item->get_id(), $variations);
    avo_send_price_response($product_id, $ids, sprintf(_n('Price saved on %d variation.', 'Prices saved on %d variations.', count($ids), 'advanced-variable-options'), count($ids)));
});
