<?php
/**
 * Catalog rules for imported products: items priced at zero are not sold, and the colour attribute
 * label always has the same casing, whatever the ERP sent.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The zero-price rules only apply to the storefront. The admin screens and the REST API (ERP sync)
 * keep seeing every product and variation.
 */
function avo_catalog_rules_active() {
    if (defined('REST_REQUEST') && REST_REQUEST) {
        return false;
    }
    if (!is_admin()) {
        return true;
    }
    if (!wp_doing_ajax()) {
        return false;
    }
    $referer = wp_get_referer();
    return !$referer || strpos($referer, admin_url()) !== 0;
}

function avo_price_value_is_positive($value) {
    return $value !== '' && $value !== null && (float) $value > 0;
}

/** True when a simple product or a single variation has a price above zero. */
function avo_product_has_price($product) {
    if (!$product instanceof WC_Product) {
        return false;
    }
    return avo_price_value_is_positive($product->get_price('edit')) || avo_price_value_is_positive($product->get_regular_price('edit'));
}

/** True when a product can be bought at a price above zero (a variable product needs one such variation). */
function avo_catalog_product_has_price($product) {
    if (!$product instanceof WC_Product) {
        return false;
    }
    if (!$product->is_type('variable')) {
        return avo_product_has_price($product);
    }
    static $cache = [];
    $id = $product->get_id();
    if (!isset($cache[$id])) {
        $cache[$id] = false;
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if ($variation instanceof WC_Product_Variation && 'publish' === $variation->get_status() && avo_product_has_price($variation)) {
                $cache[$id] = true;
                break;
            }
        }
    }
    return $cache[$id];
}

add_filter('woocommerce_variation_is_visible', function ($visible, $variation_id, $parent_id, $variation) {
    if (!$visible || !avo_catalog_rules_active()) {
        return $visible;
    }
    return avo_product_has_price($variation instanceof WC_Product ? $variation : wc_get_product($variation_id));
}, 20, 4);

add_filter('woocommerce_is_purchasable', function ($purchasable, $product) {
    if (!$purchasable || !avo_catalog_rules_active()) {
        return $purchasable;
    }
    return avo_catalog_product_has_price($product);
}, 20, 2);

/** Zero-priced variations do not take part in price ranges. */
add_filter('woocommerce_variation_prices', function ($prices) {
    if (!avo_catalog_rules_active() || empty($prices['price']) || !is_array($prices['price'])) {
        return $prices;
    }
    foreach ($prices['price'] as $variation_id => $price) {
        $regular = $prices['regular_price'][$variation_id] ?? '';
        if (!avo_price_value_is_positive($price) && !avo_price_value_is_positive($regular)) {
            foreach (['price', 'regular_price', 'sale_price'] as $key) {
                unset($prices[$key][$variation_id]);
            }
        }
    }
    return $prices;
}, 20);

add_filter('woocommerce_product_is_visible', function ($visible, $product_id) {
    if (!$visible || !avo_catalog_rules_active()) {
        return $visible;
    }
    return avo_catalog_product_has_price(wc_get_product($product_id));
}, 20, 2);

/** Shop and archive queries leave out products whose every price is zero. */
add_action('woocommerce_product_query', function ($query) {
    if (!avo_catalog_rules_active()) {
        return;
    }
    $meta_query = (array) $query->get('meta_query');
    $meta_query[] = [
        'key'     => '_price',
        'value'   => 0,
        'compare' => '>',
        'type'    => 'DECIMAL(10,2)',
    ];
    $query->set('meta_query', $meta_query);
}, 30);

/** A product page for an item that is not sold answers as not found. */
add_action('template_redirect', function () {
    if (!avo_catalog_rules_active() || !function_exists('is_product') || !is_product()) {
        return;
    }
    $product = wc_get_product(get_queried_object_id());
    if ($product && !avo_catalog_product_has_price($product)) {
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
        $template = get_404_template();
        if ($template) {
            include $template;
            exit;
        }
    }
}, 5);

/** The colour attribute label is always shown with a capital first letter and lowercase rest ("Cor"). */
add_filter('woocommerce_attribute_label', function ($label) {
    $text = trim((string) $label);
    if ($text === '' || !in_array(sanitize_title($text), ['cor', 'color', 'colour'], true)) {
        return $label;
    }
    if (function_exists('mb_strtoupper') && function_exists('mb_strtolower') && function_exists('mb_substr')) {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_strtolower(mb_substr($text, 1));
    }
    return ucfirst(strtolower($text));
}, 20);
