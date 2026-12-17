<?php
/**
 * Keeps each product's variation data (attributes, image, stock and price) between visits, so
 * listings do not load every variation on every view. Entries are separated by user role, so a price
 * that depends on the account is never shown to another kind of customer. Every entry carries the
 * product's version, which changes as soon as its stock, price or visibility does. With a persistent
 * object cache the transients live there.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Upper limit for a stored entry; product changes remove it sooner. */
const AVO_VARIATION_CACHE_TTL = 12 * HOUR_IN_SECONDS;

function avo_variation_cache_enabled() {
    return !is_admin();
}

function avo_variation_cache_key($product_id) {
    return 'avo_variations_' . absint($product_id);
}

/**
 * What a stored entry depends on: the product's version and everything shared by all entries.
 * Read it before building the data, so a change made meanwhile leaves the new entry outdated.
 */
function avo_variation_cache_signature($product) {
    $roles = is_user_logged_in() ? (array) wp_get_current_user()->roles : ['guest'];
    sort($roles);
    $parts = [
        class_exists('WC_Cache_Helper') ? WC_Cache_Helper::get_transient_version('avo_variations_' . $product->get_id()) : '',
        $roles,
        class_exists('WC_Cache_Helper') ? WC_Cache_Helper::get_transient_version('avo_variations') : '',
        determine_locale(),
        get_woocommerce_currency(),
    ];
    if (wc_tax_enabled()) {
        $parts[] = WC_Tax::get_rates($product->get_tax_class());
        $parts[] = WC()->customer ? WC()->customer->get_is_vat_exempt() : false;
    }

    return md5(wp_json_encode($parts));
}

/** Stored variation data of a product, or null when it has to be built. */
function avo_get_stored_variation_data($product, $signature) {
    if (!avo_variation_cache_enabled()) {
        return null;
    }
    $stored = get_transient(avo_variation_cache_key($product->get_id()));
    if (!is_array($stored) || ($stored['signature'] ?? '') !== $signature) {
        return null;
    }

    return $stored['data'];
}

function avo_store_variation_data($product, $signature, $data) {
    if (!avo_variation_cache_enabled()) {
        return;
    }
    set_transient(avo_variation_cache_key($product->get_id()), [
        'signature' => $signature,
        'data'      => $data,
    ], avo_variation_cache_lifetime($data));
}

/** An entry never outlives the next start or end of a scheduled sale among its variations. */
function avo_variation_cache_lifetime($data) {
    $now = time();
    $lifetime = AVO_VARIATION_CACHE_TTL;
    foreach ($data as $item) {
        $variation = wc_get_product($item['variation_id']);
        if (!$variation) {
            continue;
        }
        foreach ([$variation->get_date_on_sale_from('edit'), $variation->get_date_on_sale_to('edit')] as $date) {
            if ($date && $date->getTimestamp() >= $now) {
                $lifetime = min($lifetime, max(1, $date->getTimestamp() - $now + 1));
            }
        }
    }

    return $lifetime;
}

/** Outdates the entry of a product; a variation id outdates its parent's. */
function avo_forget_variation_data($post_id) {
    $post_id = absint($post_id);
    if (!$post_id || !class_exists('WC_Cache_Helper')) {
        return;
    }
    $product_id = wp_get_post_parent_id($post_id) ?: $post_id;
    WC_Cache_Helper::get_transient_version('avo_variations_' . $product_id, true);
    delete_transient(avo_variation_cache_key($product_id));
}

/* Saves, stock changes (orders included), price updates and scheduled sales. */
foreach ([
    'woocommerce_delete_product_transients',
    'woocommerce_updated_product_stock',
    'woocommerce_updated_product_price',
    'woocommerce_product_set_stock_status',
    'woocommerce_variation_set_stock_status',
] as $avo_hook) {
    add_action($avo_hook, 'avo_forget_variation_data');
}
unset($avo_hook);

/**
 * WooCommerce skips its own cache clearing at a sale's start or end when the price it reads already
 * follows the sale dates, leaving the product's price range outdated. Clearing it also outdates the entry.
 */
function avo_clear_product_after_sale_change($product_id) {
    wc_delete_product_transients(absint($product_id));
}
add_action('wc_product_start_scheduled_sale', 'avo_clear_product_after_sale_change', 20);
add_action('wc_product_end_scheduled_sale', 'avo_clear_product_after_sale_change', 20);

/* Price, stock or image written straight to the post data, without the WooCommerce objects. */
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $avo_hook) {
    add_action($avo_hook, function ($meta_id, $post_id, $meta_key) {
        static $keys = ['_price', '_regular_price', '_sale_price', '_stock', '_stock_status', '_thumbnail_id'];
        if (in_array($meta_key, $keys, true) && in_array(get_post_type($post_id), ['product', 'product_variation'], true)) {
            avo_forget_variation_data($post_id);
        }
    }, 10, 3);
}
unset($avo_hook);

/* Hiding, trashing, deleting and status changes. */
add_action('clean_post_cache', function ($post_id, $post) {
    if ($post && in_array($post->post_type, ['product', 'product_variation'], true)) {
        avo_forget_variation_data($post->post_type === 'product_variation' ? $post->post_parent : $post_id);
    }
}, 10, 2);

/** Drops every entry at once. */
function avo_forget_all_variation_data() {
    if (class_exists('WC_Cache_Helper')) {
        WC_Cache_Helper::get_transient_version('avo_variations', true);
    }
}

add_action('woocommerce_settings_saved', 'avo_forget_all_variation_data');

/* Renaming an attribute value rewrites the variations' data directly. */
add_action('edited_term', function ($term_id, $tt_id, $taxonomy) {
    if (strpos((string) $taxonomy, 'pa_') === 0) {
        avo_forget_all_variation_data();
    }
}, 10, 3);
