<?php
/**
 * Keeps each product's variation data (attributes, image, stock and price) between visits, so
 * listings do not load every variation on every view. Only visitors who are not logged in use it,
 * because prices may depend on the account. With a persistent object cache the transients live there.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Upper limit for a stored entry; product changes remove it sooner. */
const AVO_VARIATION_CACHE_TTL = 12 * HOUR_IN_SECONDS;

function avo_variation_cache_enabled() {
    return !is_admin() && !is_user_logged_in();
}

function avo_variation_cache_key($product_id) {
    return 'avo_variations_' . absint($product_id);
}

/** Changes when something shared by all entries changes: language, currency, taxes, store settings. */
function avo_variation_cache_signature($product) {
    $parts = [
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
function avo_get_stored_variation_data($product) {
    if (!avo_variation_cache_enabled()) {
        return null;
    }
    $stored = get_transient(avo_variation_cache_key($product->get_id()));
    if (!is_array($stored) || ($stored['signature'] ?? '') !== avo_variation_cache_signature($product)) {
        return null;
    }

    return $stored['data'];
}

function avo_store_variation_data($product, $data) {
    if (!avo_variation_cache_enabled()) {
        return;
    }
    set_transient(avo_variation_cache_key($product->get_id()), [
        'signature' => avo_variation_cache_signature($product),
        'data'      => $data,
    ], AVO_VARIATION_CACHE_TTL);
}

/** Removes the entry of a product; a variation id removes its parent's. */
function avo_forget_variation_data($post_id) {
    $post_id = absint($post_id);
    if (!$post_id) {
        return;
    }
    delete_transient(avo_variation_cache_key(wp_get_post_parent_id($post_id) ?: $post_id));
}

/** WooCommerce fires this after saves, stock changes (orders included) and scheduled sales. */
add_action('woocommerce_delete_product_transients', 'avo_forget_variation_data');

/* Trashing, deleting and status changes made outside the WooCommerce objects. */
add_action('clean_post_cache', function ($post_id, $post) {
    if ($post && $post->post_type === 'product_variation') {
        delete_transient(avo_variation_cache_key($post->post_parent));
    } elseif ($post && $post->post_type === 'product') {
        delete_transient(avo_variation_cache_key($post_id));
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
