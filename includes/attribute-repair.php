<?php
/**
 * Repair for variable products whose variations use attribute values that the product itself does not list.
 *
 * Run from a button on the Stock control page, a batch of products at a time. It only adds values:
 * nothing is removed, and variations with no value stored are reported, never changed. Running it
 * again finds nothing left to add.
 */

if (!defined('ABSPATH')) {
    exit;
}

const AVO_REPAIR_BATCH = 20;

add_action('avo_stock_page_toolbar', function () {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    ?>
    <p class="avo-repair">
        <button type="button" class="button avo-repair__run"><?php esc_html_e('Repair attributes', 'advanced-variable-options'); ?></button>
        <span class="avo-repair__progress" role="status"></span>
    </p>
    <div class="avo-repair__results" hidden></div>
    <?php
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos((string) $hook, AVO_STOCK_PAGE_SLUG) === false || !current_user_can('manage_woocommerce')) {
        return;
    }
    wp_enqueue_script('avo-attribute-repair', plugin_dir_url(__DIR__) . 'assets/attribute-repair.js', ['jquery'], AVO_Advanced_Variable_Options::VERSION, true);
    wp_localize_script('avo-attribute-repair', 'avoRepair', [
        'ajaxUrl'  => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('avo_repair_attributes'),
        'confirm'  => __('Check every variable product and add back the attribute values its variations use?', 'advanced-variable-options'),
        'progress' => __('%d products checked...', 'advanced-variable-options'),
        'done'     => __('Finished: %1$d products checked, %2$d repaired.', 'advanced-variable-options'),
        'error'    => __('The repair stopped. Reload the page and run it again.', 'advanced-variable-options'),
        'repaired' => __('Values added back:', 'advanced-variable-options'),
        'empty'    => __('Variations with no value stored. Open each product and choose the value, or delete the variation:', 'advanced-variable-options'),
        'failed'   => __('Values that could not be restored because the term no longer exists:', 'advanced-variable-options'),
    ]);
});

/** IDs of the next products that have variations, after a given product ID. */
function avo_repair_next_products($after) {
    global $wpdb;

    return array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT v.post_parent FROM {$wpdb->posts} v
         INNER JOIN {$wpdb->posts} p ON p.ID = v.post_parent AND p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
         WHERE v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private') AND v.post_parent > %d
         ORDER BY v.post_parent LIMIT %d",
        $after,
        AVO_REPAIR_BATCH
    )));
}

/** Stored attribute values of every variation of these products, read in one query. */
function avo_repair_variation_values($product_ids) {
    global $wpdb;

    $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT v.post_parent, v.ID, m.meta_key, m.meta_value FROM {$wpdb->posts} v
         LEFT JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key LIKE %s
         WHERE v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private') AND v.post_parent IN ($placeholders)",
        array_merge([$wpdb->esc_like('attribute_') . '%'], $product_ids)
    ));

    $values = [];
    foreach ($rows as $row) {
        $values[(int) $row->post_parent][(int) $row->ID] = $values[(int) $row->post_parent][(int) $row->ID] ?? [];
        if ($row->meta_key !== null) {
            $values[(int) $row->post_parent][(int) $row->ID][$row->meta_key] = (string) $row->meta_value;
        }
    }

    return $values;
}

/**
 * Adds to one product the values its variations use and it does not list.
 *
 * @param array<int, array<string, string>> $variations Variation ID => attribute meta.
 * @return array{added: string[], empty: int[], failed: string[]}
 */
function avo_repair_product($product, $variations) {
    $report = ['added' => [], 'empty' => [], 'failed' => []];
    $attributes = $product->get_attributes();
    $changed = false;

    foreach ($attributes as $stored_key => $attribute) {
        if (!$attribute instanceof WC_Product_Attribute) {
            continue;
        }
        $meta_key = 'attribute_' . sanitize_title($attribute->get_name());
        $used = [];
        $empty = [];
        foreach ($variations as $variation_id => $meta) {
            $raw = $meta[$meta_key] ?? '';
            if ($raw === '') {
                $empty[] = $variation_id;
            } else {
                $used[sanitize_title($raw)] = $raw;
            }
        }
        if ($attribute->get_variation()) {
            $report['empty'] = array_merge($report['empty'], $empty);
        }
        if (!$used) {
            continue;
        }

        $options = $attribute->get_options();
        $added = [];
        if ($attribute->is_taxonomy()) {
            $index = avo_term_index($attribute->get_name());
            $listed = array_map('intval', $options);
            foreach ($used as $raw) {
                $term = $index['slug'][$raw] ?? null;
                if (!$term) {
                    $report['failed'][] = $raw;
                } elseif (!in_array($term['id'], $listed, true)) {
                    $options[] = $term['id'];
                    $added[] = $term['name'];
                }
            }
        } else {
            $listed = array_map('sanitize_title', $options);
            foreach ($used as $slug => $raw) {
                if (!in_array((string) $slug, $listed, true)) {
                    $options[] = $raw;
                    $added[] = $raw;
                }
            }
        }

        if (!$added && $attribute->get_variation()) {
            continue;
        }

        // A copy, so WooCommerce sees a change and saves it.
        $copy = clone $attribute;
        $copy->set_options($options);
        $copy->set_variation(true);
        $attributes[$stored_key] = $copy;
        $changed = true;
        $label = wc_attribute_label($attribute->get_name(), $product);
        $report['added'][] = $added ? $label . ': ' . implode(', ', $added) : $label;
    }

    $report['empty'] = array_values(array_unique($report['empty']));

    if ($changed) {
        avo_without_priced_enforcement(static function () use ($product, $attributes) {
            $product->set_attributes($attributes);
            $product->save();
            avo_sync_variable_stock($product->get_id());
        });
    }

    return $report;
}

add_action('wp_ajax_avo_repair_attributes', function () {
    check_ajax_referer('avo_repair_attributes', 'nonce');
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
    }

    $ids = avo_repair_next_products(absint($_POST['after'] ?? 0));
    $results = [];
    if ($ids) {
        _prime_post_caches($ids, true, true);
        $values = avo_repair_variation_values($ids);
        foreach ($ids as $id) {
            $product = current_user_can('edit_post', $id) ? wc_get_product($id) : null;
            if (!$product || !$product->is_type('variable')) {
                continue;
            }
            $report = avo_repair_product($product, $values[$id] ?? []);
            if ($report['added'] || $report['empty'] || $report['failed']) {
                $results[] = [
                    'name' => $product->get_name() ?: '#' . $id,
                    'url'  => get_edit_post_link($id, 'raw'),
                ] + $report;
            }
        }
    }

    wp_send_json_success([
        'checked' => count($ids),
        'last'    => $ids ? max($ids) : 0,
        'done'    => count($ids) < AVO_REPAIR_BATCH,
        'results' => $results,
    ]);
});
