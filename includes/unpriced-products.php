<?php
/**
 * Products with a zero or missing price, or without a SKU, are kept private, so they never reach the storefront.
 * A missing EAN is fine. A variable product needs a SKU on the product or on every enabled variation.
 *
 * The check runs when a product or one of its variations is saved (admin, REST/ERP sync, imports),
 * never while a visitor browses. A product made private here is published again once every
 * price is above zero, unless an editor changed its status in the meantime.
 */

if (!defined('ABSPATH')) {
    exit;
}

const AVO_AUTO_PRIVATE_META = '_avo_auto_private';
const AVO_UNPRICED_SCAN_VERSION = '1';
const AVO_UNPRICED_SCAN_HOOK = 'avo_unpriced_products_scan';
const AVO_UNPRICED_SCAN_BATCH = 200;

/**
 * Runs a callback with the SKU and price rule switched off. Stock-only saves use it, so changing stock
 * never makes a product private or publishes it again; only a save of the product's own data does.
 */
function avo_without_priced_enforcement($callback) {
    static $depth = 0;
    global $avo_priced_enforcement_paused;

    $depth++;
    $avo_priced_enforcement_paused = true;
    try {
        return $callback();
    } finally {
        $depth--;
        $avo_priced_enforcement_paused = $depth > 0;
    }
}

function avo_price_value_is_positive($value) {
    return $value !== '' && $value !== null && (float) $value > 0;
}

/** True when the product, or any enabled variation of it, has a zero or missing price. */
function avo_product_is_unpriced($product) {
    global $wpdb;

    if (!$product instanceof WC_Product) {
        return false;
    }

    if ($product->is_type('variable')) {
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT v.ID FROM {$wpdb->posts} v
             LEFT JOIN {$wpdb->postmeta} p ON p.post_id = v.ID AND p.meta_key = '_price'
             LEFT JOIN {$wpdb->postmeta} r ON r.post_id = v.ID AND r.meta_key = '_regular_price'
             WHERE v.post_parent = %d AND v.post_type = 'product_variation' AND v.post_status = 'publish'
               AND (p.meta_value IS NULL OR p.meta_value = '' OR CAST(p.meta_value AS DECIMAL(19,4)) <= 0
                 OR r.meta_value IS NULL OR r.meta_value = '' OR CAST(r.meta_value AS DECIMAL(19,4)) <= 0)
             LIMIT 1",
            $product->get_id()
        ));

        return null !== $found;
    }

    if ($product->is_type(['simple', 'external'])) {
        return !avo_price_value_is_positive($product->get_price('edit'))
            || !avo_price_value_is_positive($product->get_regular_price('edit'));
    }

    return false;
}

/** True when the product, or an enabled variation that does not inherit one, has no SKU. */
function avo_product_is_missing_sku($product) {
    global $wpdb;

    if (!$product instanceof WC_Product || !$product->is_type(['simple', 'external', 'variable'])) {
        return false;
    }

    if ('' !== trim((string) $product->get_sku('edit'))) {
        return false;
    }

    if (!$product->is_type('variable')) {
        return true;
    }

    $found = $wpdb->get_var($wpdb->prepare(
        "SELECT v.ID FROM {$wpdb->posts} v
         LEFT JOIN {$wpdb->postmeta} s ON s.post_id = v.ID AND s.meta_key = '_sku'
         WHERE v.post_parent = %d AND v.post_type = 'product_variation' AND v.post_status = 'publish'
           AND (s.meta_value IS NULL OR TRIM(s.meta_value) = '')
         LIMIT 1",
        $product->get_id()
    ));

    return null !== $found;
}

/** Tell the editor, on the next admin screen, which product was made private for lacking a SKU. */
function avo_queue_missing_sku_notice($product_id) {
    $user_id = get_current_user_id();
    if (!$user_id) {
        return;
    }

    $key   = 'avo_missing_sku_notice_' . $user_id;
    $items = get_transient($key);
    $items = is_array($items) ? $items : [];
    $items[(int) $product_id] = get_the_title($product_id);
    set_transient($key, $items, HOUR_IN_SECONDS);
}

add_action('admin_notices', function () {
    $user_id = get_current_user_id();
    $key     = 'avo_missing_sku_notice_' . $user_id;
    $items   = $user_id ? get_transient($key) : false;
    if (!$items) {
        return;
    }
    delete_transient($key);

    echo '<div class="notice notice-error"><p><strong>' . esc_html__('Product not published: SKU missing.', 'advanced-variable-options') . '</strong> '
        . esc_html__('These products have no SKU, so they were set to private. Add a SKU and publish them again.', 'advanced-variable-options') . '</p><ul>';
    foreach ($items as $id => $title) {
        $link = get_edit_post_link($id);
        echo '<li>' . ($link ? '<a href="' . esc_url($link) . '">' . esc_html($title) . '</a>' : esc_html($title)) . '</li>';
    }
    echo '</ul></div>';
});

/**
 * Make the product private while it has a zero price or no SKU, and publish it again once both are fixed.
 * $check_sku is false for the background scan of products that were published before the SKU rule existed.
 */
function avo_enforce_priced_product($product_id, $check_sku = true) {
    static $busy = [];
    global $avo_priced_enforcement_paused;

    if (!empty($avo_priced_enforcement_paused)) {
        return;
    }

    $product_id = (int) $product_id;
    if (!$product_id || isset($busy[$product_id])) {
        return;
    }

    $status = get_post_status($product_id);
    if ('publish' !== $status && 'private' !== $status) {
        return;
    }

    $product = wc_get_product($product_id);
    if (!$product) {
        return;
    }

    $busy[$product_id] = true;
    $no_sku = $check_sku && avo_product_is_missing_sku($product);
    if ('publish' === $status && ($no_sku || avo_product_is_unpriced($product))) {
        wp_update_post(['ID' => $product_id, 'post_status' => 'private']);
        update_post_meta($product_id, AVO_AUTO_PRIVATE_META, 1);
        if ($no_sku) {
            avo_queue_missing_sku_notice($product_id);
        }
    } elseif ('private' === $status && get_post_meta($product_id, AVO_AUTO_PRIVATE_META, true) && !$no_sku && !avo_product_is_unpriced($product)) {
        wp_update_post(['ID' => $product_id, 'post_status' => 'publish']);
        delete_post_meta($product_id, AVO_AUTO_PRIVATE_META);
    }
    unset($busy[$product_id]);
}

add_action('woocommerce_new_product', function ($id) {
    avo_enforce_priced_product($id);
}, 20);
add_action('woocommerce_update_product', function ($id) {
    avo_enforce_priced_product($id);
}, 20);

/** A variation was saved: re-check its parent. */
function avo_enforce_priced_variation($variation_id, $variation = null) {
    $parent_id = $variation instanceof WC_Product ? $variation->get_parent_id() : (int) wp_get_post_parent_id($variation_id);
    if ($parent_id) {
        avo_enforce_priced_product($parent_id);
    }
}
add_action('woocommerce_new_product_variation', 'avo_enforce_priced_variation', 20, 2);
add_action('woocommerce_update_product_variation', 'avo_enforce_priced_variation', 20, 2);

/**
 * Products that were already published before this rule existed: checked once, in the background,
 * a batch at a time.
 */
add_action('init', function () {
    if (AVO_UNPRICED_SCAN_VERSION === get_option('avo_unpriced_scan_version') || wp_next_scheduled(AVO_UNPRICED_SCAN_HOOK)) {
        return;
    }
    wp_schedule_single_event(time() + 30, AVO_UNPRICED_SCAN_HOOK);
});

add_action(AVO_UNPRICED_SCAN_HOOK, function () {
    global $wpdb;

    $cursor = (int) get_option('avo_unpriced_scan_cursor', 0);
    $ids    = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d",
        $cursor,
        AVO_UNPRICED_SCAN_BATCH
    ));

    foreach ($ids as $id) {
        avo_enforce_priced_product($id, false);
    }

    if (count($ids) < AVO_UNPRICED_SCAN_BATCH) {
        update_option('avo_unpriced_scan_version', AVO_UNPRICED_SCAN_VERSION, false);
        delete_option('avo_unpriced_scan_cursor');
        return;
    }

    update_option('avo_unpriced_scan_cursor', (int) end($ids), false);
    wp_schedule_single_event(time() + 10, AVO_UNPRICED_SCAN_HOOK);
});
