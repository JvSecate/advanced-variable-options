<?php
/**
 * Plugin Name: Advanced Variable Options
 * Description: Attribute image and video galleries, image swatches, and size availability controls for WooCommerce variable products.
 * Version: 1.0.2
 * Author: Jv Secate
 * Requires Plugins: woocommerce
 * Text Domain: advanced-variable-options
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('plugins_loaded', function () {
    load_plugin_textdomain(
        'advanced-variable-options',
        false,
        dirname(plugin_basename(__FILE__)) . '/languages'
    );
}, 5);

require_once __DIR__ . '/includes/unpriced-products.php';
require_once __DIR__ . '/includes/stock-control-page.php';
require_once __DIR__ . '/includes/variation-structure.php';
require_once __DIR__ . '/includes/attribute-repair.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/price-control.php';
require_once __DIR__ . '/includes/variation-cache.php';

class AVO_Advanced_Variable_Options {
    const META_KEY = '_avo_attribute_galleries';
    const DEFAULTS_META_KEY = '_avo_default_attribute_options';
    const VERSION = '1.0.2';

    public function __construct() {
        add_action('add_meta_boxes_product', [$this, 'add_product_metabox']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save_product_fields']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets'], 30);
        add_action('wp_ajax_avo_set_variations_stock', [$this, 'ajax_set_variations_stock']);
    }

    public function add_product_metabox() {
        add_meta_box(
            'avo_attribute_galleries',
            __('Attribute Options', 'advanced-variable-options'),
            [$this, 'render_product_panel'],
            'product',
            'normal',
            'default'
        );
        add_meta_box(
            'avo_stock_control',
            __('Stock control', 'advanced-variable-options'),
            [$this, 'render_stock_panel'],
            'product',
            'normal',
            'default'
        );
    }

    public function render_stock_panel() {
        global $post;
        if (!$post || $post->post_type !== 'product') {
            return;
        }

        $product = wc_get_product($post->ID);
        if (!$product || !$product->is_type('variable')) {
            echo '<p>' . esc_html__('Stock control is available for variable products. Choose "Variable product", add variations and save the product.', 'advanced-variable-options') . '</p>';
            return;
        }

        $variations = avo_get_stock_control_variations($product);
        if (empty($variations)) {
            echo '<p>' . esc_html__('This product has no variations yet.', 'advanced-variable-options') . '</p>';
            return;
        }

        $groups = [];
        foreach ($variations as $variation) {
            foreach ($variation['attributes'] as $attribute_key => $attribute) {
                $groups[$attribute_key]['label'] = $attribute['label'];
                $groups[$attribute_key]['options'][$attribute['value']] = $attribute['text'];
            }
        }
        $all_out = !in_array(true, array_column($variations, 'in_stock'), true);
        ?>
        <div id="avo_stock_control_panel" class="avo-stock-control" data-product-id="<?php echo esc_attr($post->ID); ?>">
            <p class="avo-stock-control__intro"><?php esc_html_e('Select the variations to change, or pick a whole option such as one colour, then mark them as in stock or out of stock. Changes apply immediately.', 'advanced-variable-options'); ?></p>

            <p class="avo-stock-control__toggle">
                <button type="button" class="button button-primary avo-stock-toggle-all" data-all-out="<?php echo $all_out ? '1' : '0'; ?>"><?php echo $all_out ? esc_html__('Set all variations in stock', 'advanced-variable-options') : esc_html__('Set all variations out of stock', 'advanced-variable-options'); ?></button>
            </p>

            <div class="avo-stock-control__options">
                <?php foreach ($groups as $attribute_key => $group) : ?>
                    <fieldset class="avo-stock-control__group">
                        <legend><?php echo esc_html($group['label']); ?></legend>
                        <?php foreach ($group['options'] as $value => $text) : ?>
                            <label class="avo-stock-control__option">
                                <input type="checkbox" class="avo-stock-select-option" data-attribute="<?php echo esc_attr($attribute_key); ?>" data-value="<?php echo esc_attr($value); ?>" />
                                <?php echo esc_html($text); ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endforeach; ?>
            </div>

            <p class="avo-stock-control__bar">
                <label><input type="checkbox" class="avo-stock-select-all" /> <?php esc_html_e('Select all', 'advanced-variable-options'); ?></label>
                <button type="button" class="button avo-stock-apply" data-status="instock" disabled><?php esc_html_e('Set selected in stock', 'advanced-variable-options'); ?></button>
                <button type="button" class="button avo-stock-apply" data-status="outofstock" disabled><?php esc_html_e('Set selected out of stock', 'advanced-variable-options'); ?></button>
                <span class="avo-stock-status" role="status"></span>
            </p>

            <?php avo_render_price_all_controls($post->ID); ?>

            <ul class="avo-stock-control__list">
                <?php foreach ($variations as $variation) :
                    $tokens = [];
                    foreach ($variation['attributes'] as $attribute_key => $attribute) {
                        $tokens[] = $attribute_key . '=' . $attribute['value'];
                    }
                    ?>
                    <li class="avo-stock-control__row" data-tokens="<?php echo esc_attr(wp_json_encode($tokens)); ?>">
                        <label>
                            <input type="checkbox" class="avo-stock-select" value="<?php echo esc_attr($variation['id']); ?>" />
                            <span class="avo-stock-control__name"><?php echo esc_html($variation['label']); ?></span>
                        </label>
                        <?php avo_render_identifier_inputs($variation['id'], $variation['sku'], $variation['ean']); ?>
                        <?php avo_render_price_inputs($variation['id'], $variation['regular'], $variation['sale']); ?>
                        <span class="avo-stock-control__badge <?php echo $variation['in_stock'] ? 'is-in-stock' : 'is-out-of-stock'; ?>" data-in-stock="<?php echo $variation['in_stock'] ? '1' : '0'; ?>"><?php echo $variation['in_stock'] ? esc_html__('In stock', 'advanced-variable-options') : esc_html__('Out of stock', 'advanced-variable-options'); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    public function render_product_panel() {
        global $post;
        if (!$post || $post->post_type !== 'product') {
            return;
        }

        $product = wc_get_product($post->ID);
        if (!$product) {
            return;
        }

        $saved = get_post_meta($post->ID, self::META_KEY, true);
        $saved = is_array($saved) ? $saved : [];
        $defaults = avo_get_default_attribute_options($post->ID);
        $attributes = avo_get_product_attribute_options($product);
        $variation_summary = avo_get_attribute_option_variation_summary($product);
        ?>
        <div id="avo_attribute_galleries_panel" class="avo-gallery-editor">
            <div class="options_group">
                <p>
                    <?php esc_html_e('Add image galleries to any available product attribute option. Example: Color > Black can have multiple images, but this also works for material, texture, model, or any custom attribute.', 'advanced-variable-options'); ?>
                </p>

                <?php if (empty($attributes)) : ?>
                    <p>
                        <?php esc_html_e('No variable attributes found. Add attributes to the product, enable "Used for variations", save the product, then return here.', 'advanced-variable-options'); ?>
                    </p>
                <?php endif; ?>

                <?php wp_nonce_field('avo_save_attribute_galleries', 'avo_attribute_galleries_nonce'); ?>

                <?php foreach ($attributes as $attribute_key => $attribute) : ?>
                    <div class="avo-attribute-group">
                        <h3><?php echo esc_html($attribute['label']); ?> <code><?php echo esc_html($attribute_key); ?></code></h3>
                        <p class="description">
                            <?php echo $attribute['is_variation'] ? esc_html__('Used for variations. Choose one option as the storefront default if this is your visual attribute.', 'advanced-variable-options') : esc_html__('Not marked as used for variations. Images can be saved here, but storefront swatches are generated from variation attributes.', 'advanced-variable-options'); ?>
                        </p>
                        <p class="avo-default-option">
                            <label>
                                <input type="radio" name="avo_default_attribute_options[<?php echo esc_attr($attribute_key); ?>]" value="" <?php checked(empty($defaults[$attribute_key])); ?> />
                                <?php esc_html_e('No default option', 'advanced-variable-options'); ?>
                            </label>
                        </p>
                        <div class="avo-gallery-options-grid">
                        <?php foreach ($attribute['options'] as $option) :
                            $option_slug = $option['slug'];
                            $image_ids = isset($saved[$attribute_key][$option_slug]) && is_array($saved[$attribute_key][$option_slug]) ? $saved[$attribute_key][$option_slug] : [];
                            $image_ids_string = implode(',', array_map('absint', $image_ids));
                            $variation_rows = isset($variation_summary[$attribute_key][$option_slug]) ? $variation_summary[$attribute_key][$option_slug] : [];
                            ?>
                            <div class="form-field avo-gallery-field">
                                <label>
                                    <strong><?php echo esc_html($option['label']); ?></strong>
                                    <code><?php echo esc_html($option_slug); ?></code>
                                </label>
                                <p class="avo-default-option">
                                    <label>
                                        <input type="radio" name="avo_default_attribute_options[<?php echo esc_attr($attribute_key); ?>]" value="<?php echo esc_attr($option_slug); ?>" <?php checked(isset($defaults[$attribute_key]) && $defaults[$attribute_key] === $option_slug); ?> />
                                        <?php esc_html_e('Use this option as the default storefront image option', 'advanced-variable-options'); ?>
                                    </label>
                                </p>
                                <p class="avo-option-meta">
                                    <span data-avo-image-count><?php
                                    printf(
                                        esc_html(_n('%d image selected.', '%d images selected.', count($image_ids), 'advanced-variable-options')),
                                        absint(count($image_ids))
                                    );
                                    ?></span>
                                    <?php if (!empty($variation_rows)) : ?>
                                        <?php
                                        printf(
                                            esc_html(_n(' Applies to %d variation:', ' Applies to %d variations:', count($variation_rows), 'advanced-variable-options')),
                                            absint(count($variation_rows))
                                        );
                                        ?>
                                    <?php else : ?>
                                        <?php esc_html_e(' No matching variations found for this option.', 'advanced-variable-options'); ?>
                                    <?php endif; ?>
                                </p>
                                <?php if (!empty($variation_rows)) : ?>
                                    <ul class="avo-variation-list">
                                        <?php foreach (array_slice($variation_rows, 0, 8) as $variation_label) : ?>
                                            <li><?php echo esc_html($variation_label); ?></li>
                                        <?php endforeach; ?>
                                        <?php if (count($variation_rows) > 8) : ?>
                                            <li>
                                                <?php
                                                printf(
                                                    esc_html__('...and %d more.', 'advanced-variable-options'),
                                                    absint(count($variation_rows) - 8)
                                                );
                                                ?>
                                            </li>
                                        <?php endif; ?>
                                    </ul>
                                <?php endif; ?>
                                <input type="hidden" class="avo-gallery-ids" name="avo_attribute_galleries[<?php echo esc_attr($attribute_key); ?>][<?php echo esc_attr($option_slug); ?>]" value="<?php echo esc_attr($image_ids_string); ?>" />
                                <div class="avo-gallery-actions">
                                    <button type="button" class="button button-primary avo-select-gallery"><?php esc_html_e('Add images or videos', 'advanced-variable-options'); ?></button>
                                    <button type="button" class="button avo-clear-gallery"><?php esc_html_e('Clear', 'advanced-variable-options'); ?></button>
                                </div>
                                <p class="description"><?php esc_html_e('Item 1 is the primary item. MP4 and WebM videos are supported. Drag items to change their order.', 'advanced-variable-options'); ?></p>
                                <div class="avo-gallery-preview">
                                    <?php foreach ($image_ids as $image_index => $image_id) : ?>
                                        <span class="avo-gallery-preview__item" data-attachment-id="<?php echo esc_attr($image_id); ?>">
                                            <?php if ($image_index === 0) : ?><span class="avo-gallery-preview__primary"><?php esc_html_e('Primary', 'advanced-variable-options'); ?></span><?php endif; ?>
                                            <?php if (avo_get_media_type($image_id) === 'video') : ?>
                                                <video src="<?php echo esc_url(wp_get_attachment_url((int) $image_id)); ?>#t=0.1" muted playsinline preload="metadata"></video>
                                                <span class="avo-gallery-preview__video-badge" aria-hidden="true">&#9654;</span>
                                            <?php else : ?>
                                                <?php echo wp_get_attachment_image((int) $image_id, 'thumbnail'); ?>
                                            <?php endif; ?>
                                            <button type="button" class="avo-gallery-preview__remove" aria-label="<?php esc_attr_e('Remove image', 'advanced-variable-options'); ?>">&times;</button>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    public function save_product_fields($product) {
        if (!isset($_POST['avo_attribute_galleries_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['avo_attribute_galleries_nonce'])), 'avo_save_attribute_galleries')) {
            return;
        }
        if (!$product instanceof WC_Product || !current_user_can('edit_post', $product->get_id())) {
            return;
        }

        $clean = [];
        if (isset($_POST['avo_attribute_galleries']) && is_array($_POST['avo_attribute_galleries'])) {
            foreach ($_POST['avo_attribute_galleries'] as $attribute_key => $options) {
                if (!is_array($options)) {
                    continue;
                }
                $attribute_key = avo_clean_attribute_key($attribute_key);
                foreach ($options as $option_slug => $image_ids_string) {
                    $option_slug = sanitize_title($option_slug);
                    $image_ids_string = sanitize_text_field(wp_unslash($image_ids_string));
                    $image_ids = avo_validate_gallery_image_ids(explode(',', $image_ids_string));
                    if (!empty($image_ids)) {
                        $clean[$attribute_key][$option_slug] = $image_ids;
                    }
                }
            }
        }

        if (empty($clean)) {
            delete_post_meta($product->get_id(), self::META_KEY);
        } else {
            update_post_meta($product->get_id(), self::META_KEY, $clean);
        }

        $defaults = [];
        if (isset($_POST['avo_default_attribute_options']) && is_array($_POST['avo_default_attribute_options'])) {
            foreach ($_POST['avo_default_attribute_options'] as $attribute_key => $option_slug) {
                $attribute_key = avo_clean_attribute_key($attribute_key);
                $option_slug = sanitize_title(wp_unslash($option_slug));
                if ($attribute_key && $option_slug) {
                    $defaults[$attribute_key] = $option_slug;
                }
            }
        }

        if (empty($defaults)) {
            delete_post_meta($product->get_id(), self::DEFAULTS_META_KEY);
        } else {
            update_post_meta($product->get_id(), self::DEFAULTS_META_KEY, $defaults);
        }

        avo_sync_product_primary_image($product, $clean);
        avo_sync_primary_gallery_images($product, $clean);
    }

    public function ajax_set_variations_stock() {
        check_ajax_referer('avo_set_variations_stock', 'nonce');

        $product_id = absint($_POST['product_id'] ?? 0);
        if (!$product_id || !current_user_can('edit_post', $product_id)) {
            wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
        }

        $status = sanitize_key(wp_unslash($_POST['status'] ?? ''));
        $ids = isset($_POST['variation_ids']) ? array_map('absint', (array) wp_unslash($_POST['variation_ids'])) : [];
        $product = wc_get_product($product_id);
        if (!in_array($status, ['instock', 'outofstock'], true) || !$product || !$ids) {
            wp_send_json_error(['message' => __('No variations were selected.', 'advanced-variable-options')], 400);
        }

        $updated = avo_set_variations_stock_status($product, $ids, $status);
        if (!$updated) {
            wp_send_json_error(['message' => __('No matching variations found.', 'advanced-variable-options')], 404);
        }

        $count = count($updated);
        $message = $status === 'instock'
            ? sprintf(_n('%d variation set in stock.', '%d variations set in stock.', $count, 'advanced-variable-options'), $count)
            : sprintf(_n('%d variation set out of stock.', '%d variations set out of stock.', $count, 'advanced-variable-options'), $count);

        wp_send_json_success([
            'message' => $message,
            'status'  => $status,
            'updated' => array_values($updated),
            'allOut'  => avo_all_variations_out_of_stock($product),
        ]);
    }

    public function enqueue_admin_assets($hook) {
        global $post;
        if (($hook !== 'post.php' && $hook !== 'post-new.php') || !$post || $post->post_type !== 'product') {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style('avo-admin', plugin_dir_url(__FILE__) . 'assets/admin.css', [], self::VERSION);
        wp_enqueue_script('avo-admin', plugin_dir_url(__FILE__) . 'assets/admin.js', ['jquery', 'jquery-ui-sortable'], self::VERSION, true);
        wp_localize_script(
            'avo-admin',
            'avoAdmin',
            [
                'frameTitle' => __('Select attribute gallery images or videos', 'advanced-variable-options'),
                'frameButton' => __('Use selected images', 'advanced-variable-options'),
                'primaryLabel' => __('Primary', 'advanced-variable-options'),
                'removeImageLabel' => __('Remove image', 'advanced-variable-options'),
                'imageSelectedSingular' => __('%d image selected.', 'advanced-variable-options'),
                'imageSelectedPlural' => __('%d images selected.', 'advanced-variable-options'),
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'stockNonce' => wp_create_nonce('avo_set_variations_stock'),
                'stockError' => __('The stock could not be updated. Reload the page and try again.', 'advanced-variable-options'),
                'allIn' => __('Set all variations in stock', 'advanced-variable-options'),
                'allOut' => __('Set all variations out of stock', 'advanced-variable-options'),
                'inStock' => __('In stock', 'advanced-variable-options'),
                'outOfStock' => __('Out of stock', 'advanced-variable-options'),
                'confirmAllOut' => __('Set every variation of this product out of stock?', 'advanced-variable-options'),
            ]
        );
    }

    public function enqueue_frontend_assets() {
        if (!class_exists('WooCommerce') || !avo_frontend_assets_required()) {
            return;
        }
        wp_enqueue_style('avo-frontend', plugin_dir_url(__FILE__) . 'assets/frontend.css', [], self::VERSION);
        wp_enqueue_script('avo-frontend', plugin_dir_url(__FILE__) . 'assets/frontend.js', ['jquery'], self::VERSION, true);
        wp_localize_script(
            'avo-frontend',
            'avoFrontend',
            [
                'closeLabel' => __('Close', 'advanced-variable-options'),
                'updatePrice' => avo_swatch_setting('update_price'),
                'updateEan'  => avo_swatch_setting('update_ean'),
                'selectors'  => avo_get_frontend_selectors(),
            ]
        );
    }
}

/**
 * CSS selectors the frontend script uses to find theme markup.
 * Themes with different markup can change them with the avo_frontend_selectors filter.
 */
function avo_get_frontend_selectors() {
    $defaults = [
        'card'       => '.product-card, li.product',
        'cardImage'  => '.product-media img, img.attachment-woocommerce_thumbnail, img.wp-post-image',
        'detail'     => '.product-detail-wrap, div.product',
        'gallery'    => '.product-gallery, .woocommerce-product-gallery',
        'mainImage'  => '.woocommerce-product-gallery__image img, .wp-post-image, .product-media img',
    ];
    $selectors = apply_filters('avo_frontend_selectors', $defaults);
    $selectors = is_array($selectors) ? array_merge($defaults, $selectors) : $defaults;
    return array_map('strval', $selectors);
}

function avo_validate_gallery_image_ids($image_ids) {
    $valid = [];
    foreach ((array) $image_ids as $image_id) {
        $image_id = absint($image_id);
        if ($image_id && get_post_type($image_id) === 'attachment' && avo_get_media_type($image_id) !== '') {
            $valid[] = $image_id;
        }
    }
    return array_values(array_unique($valid));
}

/**
 * Gallery media kind of an attachment: 'image', 'video' (MP4/WebM) or '' when unsupported.
 */
function avo_get_media_type($attachment_id) {
    $mime = get_post_mime_type(absint($attachment_id));
    if (!is_string($mime)) {
        return '';
    }
    if (strpos($mime, 'image/') === 0) {
        return 'image';
    }
    return in_array($mime, ['video/mp4', 'video/webm'], true) ? 'video' : '';
}

/**
 * First image of a gallery, skipping videos: swatches and product images need a still picture.
 */
function avo_first_image_id($ids) {
    foreach ((array) $ids as $id) {
        $id = absint($id);
        if ($id && avo_get_media_type($id) === 'image') {
            return $id;
        }
    }
    return 0;
}

function avo_sync_product_primary_image($product, $galleries) {
    if (!$product instanceof WC_Product || empty($galleries)) {
        return;
    }

    // Prefer the storefront default option of the visual attribute, then its first option.
    $visual_key = avo_clean_attribute_key(avo_detect_visual_attribute_key($product));
    if ($visual_key && !empty($galleries[$visual_key]) && is_array($galleries[$visual_key])) {
        $default_value = avo_get_default_attribute_value($product->get_id(), $visual_key);
        $candidates = $galleries[$visual_key];
        if ($default_value && !empty($candidates[$default_value])) {
            $candidates = [$default_value => $candidates[$default_value]] + $candidates;
        }
        foreach ($candidates as $image_ids) {
            $image_id = avo_first_image_id($image_ids);
            if ($image_id) {
                $product->set_image_id($image_id);
                return;
            }
        }
    }

    foreach ($galleries as $attribute_galleries) {
        foreach ((array) $attribute_galleries as $image_ids) {
            $image_id = avo_first_image_id($image_ids);
            if ($image_id) {
                $product->set_image_id($image_id);
                return;
            }
        }
    }
}

function avo_sync_primary_gallery_images($product, $galleries) {
    if (!$product instanceof WC_Product || !$product->is_type('variable') || empty($galleries)) {
        return;
    }

    $visual_key = avo_detect_visual_attribute_key($product);
    $attribute_key = avo_clean_attribute_key($visual_key);
    if (!$attribute_key || empty($galleries[$attribute_key])) {
        return;
    }

    foreach ($product->get_children() as $variation_id) {
        $variation = wc_get_product($variation_id);
        if (!$variation instanceof WC_Product_Variation) {
            continue;
        }
        $attributes = $variation->get_attributes();
        $value = isset($attributes[$attribute_key]) ? sanitize_title($attributes[$attribute_key]) : '';
        $image_id = $value ? avo_first_image_id($galleries[$attribute_key][$value] ?? []) : 0;
        if (!$image_id) {
            continue;
        }
        if ($variation->get_image_id() === $image_id) {
            continue;
        }
        if (!metadata_exists('post', $variation_id, '_avo_previous_image_id')) {
            update_post_meta($variation_id, '_avo_previous_image_id', $variation->get_image_id());
        }
        $variation->set_image_id($image_id);
        $variation->save();
    }
    wc_delete_product_transients($product->get_id());
}

function avo_frontend_assets_required() {
    if (is_front_page() || is_shop() || is_product() || is_product_taxonomy() || is_post_type_archive('product')) {
        return true;
    }
    $post = get_queried_object();
    return $post instanceof WP_Post && (
        has_shortcode($post->post_content, 'products')
        || has_shortcode($post->post_content, 'product_page')
        || has_block('woocommerce/product-collection', $post)
    );
}

function avo_clean_attribute_key($key) {
    $key = preg_replace('/^attribute_/', '', (string) $key);
    return sanitize_title($key);
}

function avo_normalize_variation_attribute_key($key) {
    return 'attribute_' . avo_clean_attribute_key($key);
}

function avo_attribute_search_text($attribute_key) {
    $raw = avo_clean_attribute_key($attribute_key);
    $label = function_exists('wc_attribute_label') ? wc_attribute_label($raw) : $raw;
    return strtolower(remove_accents($raw . ' ' . $label));
}

/**
 * Every term of a taxonomy, loaded once per request and indexed by slug and by ID.
 *
 * @return array{slug: array<string, array{id: int, name: string}>, id: array<int, array{slug: string, name: string}>}
 */
function avo_term_index($taxonomy, $reset = false) {
    static $index = [];

    if ($reset) {
        $index = [];
        return ['slug' => [], 'id' => []];
    }
    if (!isset($index[$taxonomy])) {
        $index[$taxonomy] = ['slug' => [], 'id' => []];
        $all = taxonomy_exists($taxonomy) ? get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]) : [];
        foreach (is_wp_error($all) ? [] : $all as $term) {
            $index[$taxonomy]['slug'][$term->slug] = ['id' => (int) $term->term_id, 'name' => $term->name];
            $index[$taxonomy]['id'][(int) $term->term_id] = ['slug' => $term->slug, 'name' => $term->name];
        }
    }

    return $index[$taxonomy];
}

function avo_variation_label($attribute_key, $value, $fallback = '') {
    $value = (string) $value;
    if ($value === '') {
        return $fallback ?: __('Product option', 'advanced-variable-options');
    }
    $taxonomy = avo_clean_attribute_key($attribute_key);
    if (taxonomy_exists($taxonomy)) {
        // One query per taxonomy for the whole request, instead of one per value.
        $index = avo_term_index($taxonomy);
        if (isset($index['slug'][$value])) {
            return $index['slug'][$value]['name'];
        }
    }
    return ucwords(str_replace(['-', '_'], ' ', $value));
}

function avo_get_product_attribute_options($product) {
    if (!$product instanceof WC_Product) {
        return [];
    }

    $result = [];

    // Admin galleries are intentionally based on every product attribute, not
    // only Color/Cor and not only attributes already detected as variation
    // attributes. This makes the plugin useful for imports where the visual
    // selector is named Material, Modelo, Textura, or a custom attribute.
    foreach ($product->get_attributes() as $attribute_key => $attribute) {
        if (!$attribute instanceof WC_Product_Attribute) {
            continue;
        }

        $clean_key = avo_clean_attribute_key($attribute->get_name());
        $options = [];

        if ($attribute->is_taxonomy()) {
            $terms = wc_get_product_terms($product->get_id(), $attribute->get_name(), ['fields' => 'all']);
            foreach ($terms as $term) {
                if (!$term || is_wp_error($term)) {
                    continue;
                }
                $options[$term->slug] = [
                    'slug'  => $term->slug,
                    'label' => $term->name,
                ];
            }
        } else {
            foreach ((array) $attribute->get_options() as $value) {
                if ($value === '') {
                    continue;
                }
                $slug = sanitize_title($value);
                $options[$slug] = [
                    'slug'  => $slug,
                    'label' => ucwords(str_replace(['-', '_'], ' ', $value)),
                ];
            }
        }

        if (!empty($options)) {
            $result[$clean_key] = [
                'label'        => wc_attribute_label($attribute->get_name(), $product),
                'is_variation' => $attribute->get_variation(),
                'options'      => array_values($options),
            ];
        }
    }

    return $result;
}

/**
 * Variations of a product with their attribute values and stock status, for the stock control section.
 */
function avo_get_stock_control_variations($product, $variation_ids = null) {
    $rows = [];
    foreach (($variation_ids === null ? $product->get_children() : $variation_ids) as $variation_id) {
        $variation = wc_get_product($variation_id);
        if (!$variation instanceof WC_Product_Variation) {
            continue;
        }

        $attributes = [];
        $parts = [];
        foreach ($variation->get_attributes() as $key => $attribute_value) {
            if ($attribute_value === '') {
                continue;
            }
            $clean_key = avo_clean_attribute_key($key);
            $value = sanitize_title($attribute_value);
            $text = avo_variation_label($clean_key, $value);
            $attributes[$clean_key] = ['label' => avo_attribute_display_label($product, $clean_key), 'value' => $value, 'text' => $text];
            $parts[] = $text;
        }

        $rows[] = [
            'id'         => $variation->get_id(),
            'label'      => $parts ? implode(' / ', $parts) : '#' . $variation->get_id(),
            'attributes' => $attributes,
            'in_stock'   => $variation->get_stock_status() !== 'outofstock',
            'status'     => $variation->get_stock_status(),
            'sku'        => (string) $variation->get_sku('edit'),
            'regular'    => (string) $variation->get_regular_price('edit'),
            'sale'       => (string) $variation->get_sale_price('edit'),
            'price'      => (string) $variation->get_price('edit'),
            'ean'        => method_exists($variation, 'get_global_unique_id') ? (string) $variation->get_global_unique_id('edit') : '',
        ];
    }

    return $rows;
}

function avo_all_variations_out_of_stock($product) {
    foreach (wc_get_product($product->get_id())->get_children() as $variation_id) {
        $variation = wc_get_product($variation_id);
        if ($variation instanceof WC_Product_Variation && $variation->get_stock_status() !== 'outofstock') {
            return false;
        }
    }

    return true;
}

/**
 * Sets one simple product or variation in or out of stock. Does not sync the parent.
 */
function avo_apply_stock_status_to_product($product, $status) {
    if (!$product instanceof WC_Product || !in_array($status, ['instock', 'outofstock'], true)) {
        return false;
    }

    if ($status === 'outofstock') {
        // Stock shared with the parent has to become the variation's own, or the other variations would be emptied too.
        if ($product->get_manage_stock()) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity(0);
            $product->set_backorders('no');
        }
        $product->set_stock_status('outofstock');
    } else {
        // A managed quantity of zero would turn the status back to out of stock on save.
        if ($product->get_manage_stock() && (float) $product->get_stock_quantity() <= 0) {
            $product->set_manage_stock(false);
            $product->set_stock_quantity(null);
        }
        $product->set_stock_status('instock');
    }
    avo_without_priced_enforcement(static function () use ($product) {
        $product->save();
    });

    return true;
}

/** Re-syncs the stock status of a variable product after its variations changed. */
function avo_sync_variable_stock($product_id) {
    avo_without_priced_enforcement(static function () use ($product_id) {
        WC_Product_Variable::sync($product_id);
        wc_delete_product_transients($product_id);
    });
}

/**
 * Sets the given variations of a product in or out of stock and syncs the parent's stock status.
 *
 * @return int[] IDs of the variations updated.
 */
function avo_set_variations_stock_status($product, $variation_ids, $status) {
    if (!$product instanceof WC_Product || !$product->is_type('variable') || !in_array($status, ['instock', 'outofstock'], true)) {
        return [];
    }

    $updated = [];
    foreach (array_intersect($product->get_children(), array_map('absint', $variation_ids)) as $variation_id) {
        if (avo_apply_stock_status_to_product(wc_get_product($variation_id), $status)) {
            $updated[] = $variation_id;
        }
    }

    if ($updated) {
        avo_sync_variable_stock($product->get_id());
    }

    return $updated;
}

/**
 * Sets a mix of simple products, variations and variable products in or out of stock. A variable product
 * stands for all of its variations. Items the current user cannot edit are skipped.
 *
 * @return array{items: int[], products: int[]} Leaf IDs updated, and the product rows they belong to.
 */
function avo_set_stock_status_bulk($ids, $status) {
    $queue = [];
    foreach (array_unique(array_filter(array_map('absint', $ids))) as $id) {
        $type = get_post_type($id);
        $owner = $type === 'product_variation' ? (int) wp_get_post_parent_id($id) : $id;
        if (!in_array($type, ['product', 'product_variation'], true) || !$owner || !current_user_can('edit_post', $owner)) {
            continue;
        }
        $product = wc_get_product($id);
        if ($product && $product->is_type('variable')) {
            foreach ($product->get_children() as $child_id) {
                $queue[$child_id] = $owner;
            }
        } elseif ($product) {
            $queue[$id] = $owner;
        }
    }

    $items = [];
    $products = [];
    foreach ($queue as $leaf_id => $owner) {
        if (avo_apply_stock_status_to_product(wc_get_product($leaf_id), $status)) {
            $items[] = $leaf_id;
            $products[$owner] = $owner;
        }
    }

    foreach ($products as $product_id) {
        $product = wc_get_product($product_id);
        if ($product && $product->is_type('variable')) {
            avo_sync_variable_stock($product_id);
        }
    }

    return ['items' => $items, 'products' => array_values($products)];
}

function avo_get_attribute_galleries($product_id) {
    $saved = get_post_meta($product_id, AVO_Advanced_Variable_Options::META_KEY, true);
    return is_array($saved) ? $saved : [];
}

function avo_get_default_attribute_options($product_id) {
    $saved = get_post_meta($product_id, AVO_Advanced_Variable_Options::DEFAULTS_META_KEY, true);
    if (!is_array($saved)) {
        return [];
    }

    $defaults = [];
    foreach ($saved as $attribute_key => $option_slug) {
        $attribute_key = avo_clean_attribute_key($attribute_key);
        $option_slug = sanitize_title($option_slug);
        if ($attribute_key && $option_slug) {
            $defaults[$attribute_key] = $option_slug;
        }
    }

    return $defaults;
}

function avo_get_default_attribute_value($product_id, $attribute_key) {
    $defaults = avo_get_default_attribute_options($product_id);
    $attribute_key = avo_clean_attribute_key($attribute_key);
    return isset($defaults[$attribute_key]) ? sanitize_title($defaults[$attribute_key]) : '';
}

function avo_get_attribute_option_variation_summary($product) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return [];
    }

    $summary = [];
    foreach ($product->get_children() as $variation_id) {
        $variation_product = wc_get_product($variation_id);
        if (!$variation_product instanceof WC_Product_Variation) {
            continue;
        }

        $attributes = [];
        foreach ($variation_product->get_attributes() as $attribute_key => $attribute_value) {
            if ($attribute_value === '') {
                continue;
            }

            $clean_key = avo_clean_attribute_key($attribute_key);
            $value = sanitize_title($attribute_value);
            $attributes[$clean_key] = [
                'label' => avo_attribute_display_label($product, $clean_key),
                'value' => $value,
                'text'  => avo_variation_label($clean_key, $value),
            ];
        }

        if (empty($attributes)) {
            continue;
        }

        $parts = [];
        foreach ($attributes as $attribute) {
            $parts[] = $attribute['label'] . ': ' . $attribute['text'];
        }
        $variation_label = '#' . $variation_product->get_id() . ' - ' . implode(' / ', $parts);

        foreach ($attributes as $attribute_key => $attribute) {
            if (!isset($summary[$attribute_key][$attribute['value']])) {
                $summary[$attribute_key][$attribute['value']] = [];
            }
            $summary[$attribute_key][$attribute['value']][] = $variation_label;
        }
    }

    return $summary;
}

function avo_get_gallery_for_attribute_value($product_id, $attribute_key, $value) {
    $galleries = avo_get_attribute_galleries($product_id);
    $attribute_key = avo_clean_attribute_key($attribute_key);
    $value = sanitize_title($value);
    return isset($galleries[$attribute_key][$value]) && is_array($galleries[$attribute_key][$value]) ? array_values(array_map('absint', $galleries[$attribute_key][$value])) : [];
}

function avo_get_visual_attribute_needles() {
    $needles = (array) apply_filters(
        'avo_visual_attribute_needles',
        ['color', 'colour', 'cor', 'texture', 'textura', 'estampa', 'modelo', 'model', 'material']
    );

    return array_values(array_unique(array_merge($needles, avo_setting_names('visual_attribute_names'))));
}

function avo_get_size_attribute_needles() {
    $needles = (array) apply_filters(
        'avo_size_attribute_needles',
        ['size', 'tamanho', 'numero', 'numeracao', 'number', 'calce']
    );

    return array_values(array_unique(array_merge($needles, avo_setting_names('size_attribute_names'))));
}

function avo_detect_visual_attribute_key($product) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return '';
    }

    $attributes = $product->get_variation_attributes();
    $galleries = avo_get_attribute_galleries($product->get_id());

    // Prefer the first attribute that actually has a saved gallery. This fixes imports
    // where the color attribute is not named Color/Cor.
    foreach (array_keys((array) $attributes) as $key) {
        $clean = avo_clean_attribute_key($key);
        if (!empty($galleries[$clean])) {
            return $clean;
        }
    }

    $needles = avo_get_visual_attribute_needles();
    foreach (array_keys((array) $attributes) as $key) {
        $haystack = avo_attribute_search_text($key);
        foreach ($needles as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return avo_clean_attribute_key($key);
            }
        }
    }

    foreach ((array) $attributes as $key => $values) {
        $sample_values = array_filter((array) $values);
        if (empty($sample_values)) {
            continue;
        }
        $numeric_count = 0;
        foreach ($sample_values as $value) {
            if (preg_match('/^\d{1,2}([.,]\d)?$/', (string) $value)) {
                $numeric_count++;
            }
        }
        if ($numeric_count < count($sample_values)) {
            return avo_clean_attribute_key($key);
        }
    }
    return '';
}

function avo_detect_size_attribute_key($product) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return '';
    }
    $needles = avo_get_size_attribute_needles();
    $attributes = $product->get_variation_attributes();
    $visual_key = avo_detect_visual_attribute_key($product);
    foreach (array_keys((array) $attributes) as $key) {
        $haystack = avo_attribute_search_text($key);
        foreach ($needles as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return avo_clean_attribute_key($key);
            }
        }
    }
    foreach (array_keys((array) $attributes) as $key) {
        $clean = avo_clean_attribute_key($key);
        if (!$visual_key || sanitize_title($clean) !== sanitize_title($visual_key)) {
            return $clean;
        }
    }
    return '';
}

function avo_get_all_variation_data($product) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return [];
    }
    // Swatches and size buttons both read this on the same request; avoid loading every variation twice.
    static $cache = [];
    $cache_key = $product->get_id();
    if (!is_admin() && isset($cache[$cache_key])) {
        return $cache[$cache_key];
    }
    $signature = avo_variation_cache_enabled() ? avo_variation_cache_signature($product) : '';
    $stored = avo_get_stored_variation_data($product, $signature);
    if ($stored !== null) {
        $cache[$cache_key] = $stored;
        return $stored;
    }
    $data = [];
    foreach ($product->get_children() as $variation_id) {
        $variation_product = wc_get_product($variation_id);
        // A disabled variation is still a child of the product; shoppers must not see it.
        if (!$variation_product instanceof WC_Product_Variation || $variation_product->get_status() !== 'publish') {
            continue;
        }
        $attributes = [];
        foreach ($variation_product->get_attributes() as $attribute_key => $attribute_value) {
            if ($attribute_value === '') {
                continue;
            }
            $attributes[avo_normalize_variation_attribute_key($attribute_key)] = sanitize_title($attribute_value);
        }
        $image_id = $variation_product->get_image_id() ?: $product->get_image_id();
        $data[] = [
            'variation_id' => $variation_product->get_id(),
            'attributes'   => $attributes,
            'image_id'     => $image_id ? absint($image_id) : 0,
            'is_in_stock'  => $variation_product->is_in_stock(),
            'price'        => (float) wc_get_price_to_display($variation_product),
            'price_html'   => $variation_product->get_price_html(),
        ];
    }
    if (!is_admin()) {
        $cache[$cache_key] = $data;
        avo_store_variation_data($product, $signature, $data);
    }
    return $data;
}

function avo_variation_query_args($variation) {
    $query_args = [];
    foreach ((array) ($variation['attributes'] ?? []) as $key => $value) {
        if ($value !== '') {
            $query_args[avo_normalize_variation_attribute_key($key)] = sanitize_title($value);
        }
    }
    if (!empty($variation['variation_id'])) {
        $query_args['variation_id'] = absint($variation['variation_id']);
    }
    return $query_args;
}

function avo_get_product_gallery_items($product) {
    if (!$product instanceof WC_Product) {
        return [];
    }

    $items = [];
    $add_item = function ($image_id, $visual_attr = '', $visual_value = '', $source = 'product') use (&$items) {
        $image_id = absint($image_id);
        if (!$image_id) {
            return;
        }

        $visual_attr = $visual_attr ? avo_normalize_variation_attribute_key($visual_attr) : '';
        $visual_value = $visual_value ? sanitize_title($visual_value) : '';
        $key = implode('|', [$image_id, $visual_attr, $visual_value]);

        if (!isset($items[$key])) {
            $items[$key] = [
                'image_id'     => $image_id,
                'type'         => avo_get_media_type($image_id) ?: 'image',
                'visual_attr'  => $visual_attr,
                'visual_value' => $visual_value,
                'source'       => sanitize_key($source),
            ];
        }
    };

    $add_item($product->get_image_id(), '', '', 'product');

    foreach ($product->get_gallery_image_ids() as $image_id) {
        $add_item($image_id, '', '', 'product_gallery');
    }

    if ($product->is_type('variable')) {
        $visual_key = avo_detect_visual_attribute_key($product);
        $visual_attr = $visual_key ? avo_normalize_variation_attribute_key($visual_key) : '';
        $has_visual_galleries = false;

        if ($visual_key) {
            foreach (avo_get_attribute_galleries($product->get_id()) as $attribute_key => $attribute_galleries) {
                if (avo_clean_attribute_key($attribute_key) !== avo_clean_attribute_key($visual_key)) {
                    continue;
                }

                foreach ((array) $attribute_galleries as $visual_value => $ids) {
                    foreach ((array) $ids as $image_id) {
                        if (!$has_visual_galleries) {
                            $items = [];
                            $has_visual_galleries = true;
                        }
                        $add_item($image_id, $visual_attr, $visual_value, 'attribute_gallery');
                    }
                }
            }
        }

        foreach ($has_visual_galleries ? [] : $product->get_children() as $variation_id) {
            $variation_product = wc_get_product($variation_id);
            if (!$variation_product instanceof WC_Product_Variation || !$variation_product->get_image_id()) {
                continue;
            }

            $visual_value = '';
            if ($visual_attr) {
                foreach ($variation_product->get_attributes() as $attribute_key => $attribute_value) {
                    if (avo_normalize_variation_attribute_key($attribute_key) === $visual_attr) {
                        $visual_value = sanitize_title($attribute_value);
                        break;
                    }
                }
            }

            $add_item($variation_product->get_image_id(), $visual_attr, $visual_value, 'variation');
        }
    }

    return array_values($items);
}

function avo_is_size_attribute_key($key) {
    $haystack = avo_attribute_search_text($key);
    foreach (avo_get_size_attribute_needles() as $needle) {
        if ($needle !== '' && strpos($haystack, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/** Natural, case-insensitive alphabetical sort. Keeps keys when the array is associative. */
function avo_sort_size_values($values) {
    $values = (array) $values;
    $is_list = array_keys($values) === range(0, count($values) - 1);
    $is_list ? usort($values, 'strnatcasecmp') : uasort($values, 'strnatcasecmp');
    return $values;
}

function avo_get_variation_attribute_options($product, $attribute_key) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return [];
    }

    $attribute_key = avo_clean_attribute_key($attribute_key);
    $normalized_key = avo_normalize_variation_attribute_key($attribute_key);
    $options = [];

    foreach ((array) $product->get_variation_attributes() as $key => $values) {
        if (avo_normalize_variation_attribute_key($key) !== $normalized_key) {
            continue;
        }

        foreach ((array) $values as $value) {
            if ($value === '') {
                continue;
            }
            $slug = sanitize_title($value);
            if ($slug) {
                $options[$slug] = $slug;
            }
        }
    }

    if (avo_is_size_attribute_key($attribute_key)) {
        $labels = [];
        foreach ($options as $slug) {
            $labels[$slug] = avo_variation_label($attribute_key, $slug);
        }
        // Array keys turn numeric slugs ("36") into integers, so cast them back to strings.
        return array_map('strval', array_keys(avo_sort_size_values($labels)));
    }

    return array_values($options);
}

function avo_find_variation_for_attribute_value($variations, $attribute_key, $value) {
    $attribute_key = avo_normalize_variation_attribute_key($attribute_key);
    $value = sanitize_title($value);
    $fallback = null;

    foreach ((array) $variations as $variation) {
        $attributes = isset($variation['attributes']) && is_array($variation['attributes']) ? $variation['attributes'] : [];
        $matches = isset($attributes[$attribute_key]) && sanitize_title($attributes[$attribute_key]) === $value;
        $accepts_any = !isset($attributes[$attribute_key]) || $attributes[$attribute_key] === '';

        if (!$matches && !$accepts_any) {
            continue;
        }

        if ($matches && !empty($variation['is_in_stock'])) {
            return $variation;
        }

        if ($matches && $fallback === null) {
            $fallback = $variation;
        }

        if ($fallback === null) {
            $fallback = $variation;
        }
    }

    return $fallback;
}

/** Whether any variation that can be bought with this attribute value is in stock. */
function avo_attribute_value_in_stock($variations, $attribute_key, $value) {
    $attribute_key = avo_normalize_variation_attribute_key($attribute_key);
    foreach ((array) $variations as $variation) {
        $current = $variation['attributes'][$attribute_key] ?? '';
        if (($current === '' || sanitize_title($current) === $value) && !empty($variation['is_in_stock'])) {
            return true;
        }
    }
    return false;
}

/** Swatch selected on load: cards skip sold-out options, the product page keeps the first one. */
function avo_get_selected_swatch_index($swatches, $context) {
    if ($context === 'card') {
        foreach ($swatches as $index => $swatch) {
            if (!empty($swatch['is_in_stock'])) {
                return $index;
            }
        }
    }
    return 0;
}

/** The card swatch that replaces a sold-out first option, or null when the first one is shown. */
function avo_get_card_replacement_swatch($product, $args = []) {
    $swatches = avo_get_visual_variation_swatches($product, 'card', $args);
    $index = avo_get_selected_swatch_index($swatches, 'card');
    return $index > 0 ? $swatches[$index] : null;
}

/** Price (or the price range, when sizes differ) of the variations that share one attribute value. */
function avo_get_attribute_value_price_html($variations, $attribute_key, $value) {
    $attribute_key = avo_normalize_variation_attribute_key($attribute_key);
    $matches = [];
    foreach ((array) $variations as $variation) {
        $current = $variation['attributes'][$attribute_key] ?? '';
        if ($current === '' || sanitize_title($current) === $value) {
            $matches[] = $variation;
        }
    }
    if (empty($matches)) {
        return '';
    }
    $prices = array_map('floatval', array_column($matches, 'price'));
    $min = min($prices);
    $max = max($prices);
    if ($min === $max) {
        return '<span class="price">' . ($matches[array_search($min, $prices, true)]['price_html'] ?? '') . '</span>';
    }
    return '<span class="price">' . wc_format_price_range($min, $max) . '</span>';
}

/** Price markup of the swatch that is selected when the product page opens. */
function avo_get_selected_swatch_price_html($product) {
    $swatches = avo_get_visual_variation_swatches($product, 'detail');
    return !empty($swatches[0]['price_html']) ? $swatches[0]['price_html'] : '';
}

function avo_get_visual_variation_swatches($product, $context = 'card', $args = []) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return [];
    }
    $visual_key = avo_detect_visual_attribute_key($product);
    $visual_attr = $visual_key ? avo_normalize_variation_attribute_key($visual_key) : '';
    $default_value = $visual_key ? avo_get_default_attribute_value($product->get_id(), $visual_key) : '';
    $variations = avo_get_all_variation_data($product);
    $items = [];
    $visual_values = $visual_key ? avo_get_variation_attribute_options($product, $visual_key) : [];

    if (empty($visual_values)) {
        foreach ($variations as $variation) {
            $attributes = isset($variation['attributes']) && is_array($variation['attributes']) ? $variation['attributes'] : [];
            $visual_value = ($visual_attr && isset($attributes[$visual_attr]) && $attributes[$visual_attr] !== '') ? sanitize_title($attributes[$visual_attr]) : '';
            if ($visual_value) {
                $visual_values[$visual_value] = $visual_value;
            }
        }
        $visual_values = array_values($visual_values);
    }

    foreach ($visual_values as $visual_value) {
        $visual_value = sanitize_title($visual_value);
        if (!$visual_value) {
            continue;
        }

        $variation = avo_find_variation_for_attribute_value($variations, $visual_attr, $visual_value);
        // Every variation with this value is disabled: the value is not offered at all.
        if (!$variation) {
            continue;
        }
        $in_stock = avo_attribute_value_in_stock($variations, $visual_attr, $visual_value);
        $gallery_ids = avo_get_gallery_for_attribute_value($product->get_id(), $visual_key, $visual_value);
        $display_image_id = avo_first_image_id($gallery_ids) ?: absint($variation['image_id'] ?? 0);
        $display_image_id = $display_image_id ?: absint($product->get_image_id());
        $image = $display_image_id ? wp_get_attachment_image_url($display_image_id, 'woocommerce_single') : '';
        $thumb = $display_image_id ? wp_get_attachment_image_url($display_image_id, 'thumbnail') : '';

        $candidate = [
            'variation_id' => absint($variation['variation_id'] ?? 0),
            'attributes'   => [$visual_attr => $visual_value],
            'image'        => $image,
            'thumb'        => $thumb,
            'label'        => avo_variation_label($visual_key, $visual_value),
            'value'        => $visual_value,
            'attribute'    => $visual_attr,
            'is_default'   => $default_value && $visual_value === $default_value,
            'is_in_stock'  => $in_stock,
            'image_id'     => $display_image_id,
            'price_html'   => avo_get_attribute_value_price_html($variations, $visual_attr, $visual_value),
            'query_args'   => avo_variation_query_args(['variation_id' => $variation['variation_id'] ?? 0, 'attributes' => [$visual_attr => $visual_value]]),
        ];

        if (!isset($items[$visual_value]) || (!$items[$visual_value]['is_in_stock'] && $candidate['is_in_stock'])) {
            $items[$visual_value] = $candidate;
        }
    }

    $items = array_values($items);
    if ($default_value) {
        usort($items, function ($a, $b) use ($default_value) {
            $a_default = isset($a['value']) && $a['value'] === $default_value;
            $b_default = isset($b['value']) && $b['value'] === $default_value;
            if ($a_default === $b_default) {
                return 0;
            }
            return $a_default ? -1 : 1;
        });
    }

    if (avo_swatch_setting('sold_out_last')) {
        // Sold-out options go after the available ones; usort is stable, so the existing order is kept inside each group.
        usort($items, function ($a, $b) {
            return (empty($a['is_in_stock']) ? 1 : 0) <=> (empty($b['is_in_stock']) ? 1 : 0);
        });
    }

    if (!empty($args['hide_sold_out']) && avo_swatch_setting('hide_sold_out_home')) {
        $available = array_values(array_filter($items, function ($item) {
            return !empty($item['is_in_stock']);
        }));
        // A product with every option sold out keeps all of them, so the card never loses its swatches.
        if (!empty($available)) {
            $items = $available;
        }
    }

    return $items;
}

function avo_render_product_option_swatches($product, $context = 'card', $args = []) {
    $swatches = avo_get_visual_variation_swatches($product, $context, $args);
    if (empty($swatches)) {
        return;
    }
    $classes = 'avo-product-swatches avo-product-swatches--' . sanitize_html_class($context);
    $label = !empty($swatches[0]['attribute']) ? avo_attribute_display_label($product, $swatches[0]['attribute']) : __('Product options', 'advanced-variable-options');
    $selected_index = avo_get_selected_swatch_index($swatches, $context);
    if ($context === 'detail' && !empty($swatches[0]['attribute']) && avo_swatch_setting('show_selected_option')) {
        $selected_name = (string) ($swatches[$selected_index]['label'] ?? '');
        printf(
            '<p class="avo-selected-option" data-avo-selected-option aria-live="polite"%1$s><span class="avo-selected-option__label">%2$s:</span> <span class="avo-selected-option__value">%3$s</span></p>',
            $selected_name === '' ? ' hidden' : '',
            esc_html($label),
            esc_html($selected_name)
        );
    }
    echo '<div class="' . esc_attr($classes) . '" data-avo-label="' . esc_attr($label) . '" aria-label="' . esc_attr__('Product options', 'advanced-variable-options') . '">';
    foreach ($swatches as $index => $swatch) {
        $url = add_query_arg($swatch['query_args'], get_permalink($product->get_id()));
        $tag = $context === 'card' ? 'a' : 'button';
        $attributes = [
            'class'                         => 'avo-product-swatch' . ($index === $selected_index ? ' is-selected' : '') . (empty($swatch['is_in_stock']) ? ' is-out-of-stock' : '') . (empty($swatch['thumb']) ? ' avo-product-swatch--text' : ' avo-product-swatch--image'),
            'data-avo-swatch-image'        => esc_url($swatch['image']),
            'data-avo-variation-attributes'=> esc_attr(wp_json_encode($swatch['attributes'])),
            'data-avo-variation-id'        => absint($swatch['variation_id']),
            'data-avo-visual-value'        => esc_attr($swatch['value']),
            'data-avo-visual-attribute'    => esc_attr($swatch['attribute']),
            'data-avo-default-option'      => !empty($swatch['is_default']) ? 'true' : 'false',
            'aria-label'                   => esc_attr($swatch['label']),
            'aria-pressed'                 => $index === $selected_index ? 'true' : 'false',
        ];

        if ($context === 'card') {
            $attributes['href'] = esc_url($url);
        } else {
            $attributes['type'] = 'button';
            $attributes['data-avo-price-html'] = esc_attr($swatch['price_html'] ?? '');
        }

        $attribute_html = '';
        foreach ($attributes as $name => $value) {
            $attribute_html .= ' ' . esc_attr($name) . '="' . $value . '"';
        }

        printf(
            '<%1$s%2$s>%3$s</%1$s>',
            tag_escape($tag),
            $attribute_html,
            !empty($swatch['thumb'])
                ? '<img src="' . esc_url($swatch['thumb']) . '" alt="' . esc_attr($swatch['label']) . '" loading="lazy">'
                : '<span class="avo-product-swatch__label">' . esc_html($swatch['label']) . '</span>'
        );
    }
    echo '</div>';
}

function avo_render_product_gallery_thumbnails($product) {
    if (!$product instanceof WC_Product) {
        return;
    }
    $items = avo_get_product_gallery_items($product);
    if (count($items) < 2) {
        return;
    }
    echo '<div class="avo-gallery-thumbs" aria-label="' . esc_attr__('Product gallery thumbnails', 'advanced-variable-options') . '">';
    foreach ($items as $index => $item) {
        $image_id = absint($item['image_id'] ?? 0);
        $is_video = ($item['type'] ?? 'image') === 'video';
        if ($is_video) {
            $single = wp_get_attachment_url($image_id);
            $full = $single;
        } else {
            $single = wp_get_attachment_image_url($image_id, 'woocommerce_single');
            $full = wp_get_attachment_image_url($image_id, 'full');
        }
        if (!$single || !$full) {
            continue;
        }
        echo '<button type="button" class="avo-gallery-thumb' . ($is_video ? ' avo-gallery-thumb--video' : '') . ($index === 0 ? ' is-selected' : '') . '" data-avo-gallery-type="' . ($is_video ? 'video' : 'image') . '" data-avo-gallery-image="' . esc_url($single) . '" data-avo-gallery-full="' . esc_url($full) . '" data-avo-gallery-visual-attribute="' . esc_attr($item['visual_attr'] ?? '') . '" data-avo-gallery-visual-value="' . esc_attr($item['visual_value'] ?? '') . '" data-avo-gallery-source="' . esc_attr($item['source'] ?? '') . '">';
        if ($is_video) {
            echo '<video src="' . esc_url($single) . '#t=0.1" muted playsinline preload="metadata" tabindex="-1" aria-hidden="true"></video>';
            echo '<span class="avo-gallery-thumb__play" aria-hidden="true"></span>';
        } else {
            echo wp_get_attachment_image($image_id, 'thumbnail', false, ['loading' => 'lazy']);
        }
        echo '</button>';
    }
    echo '</div>';
}

function avo_render_product_size_availability($product) {
    if (!$product instanceof WC_Product || !$product->is_type('variable')) {
        return;
    }
    $size_key = avo_detect_size_attribute_key($product);
    if (!$size_key) {
        return;
    }
    $visual_key = avo_detect_visual_attribute_key($product);
    $visual_attr = $visual_key ? avo_normalize_variation_attribute_key($visual_key) : '';
    $size_attr = avo_normalize_variation_attribute_key($size_key);
    $all_sizes = [];
    $size_map = ['all' => []];

    foreach (avo_get_all_variation_data($product) as $variation) {
        $attributes = (array) ($variation['attributes'] ?? []);
        if (empty($attributes[$size_attr])) {
            continue;
        }
        $size_value = sanitize_title($attributes[$size_attr]);
        $visual_value = ($visual_attr && !empty($attributes[$visual_attr])) ? sanitize_title($attributes[$visual_attr]) : 'all';
        $all_sizes[$size_value] = avo_variation_label($size_key, $size_value);
        if (!isset($size_map[$visual_value])) {
            $size_map[$visual_value] = [];
        }
        if (!empty($variation['is_in_stock'])) {
            $size_map[$visual_value][$size_value] = true;
            $size_map['all'][$size_value] = true;
        }
    }

    if (empty($all_sizes)) {
        return;
    }
    // Sizes are always shown in alphabetical (natural) order.
    $all_sizes = avo_sort_size_values($all_sizes);
    $size_label = wc_attribute_label($size_key, $product);
    if ($size_label === '' || $size_label === $size_key) {
        $size_label = __('Size', 'advanced-variable-options');
    }
    echo '<div class="avo-size-options" data-avo-size-options data-avo-size-attribute="' . esc_attr($size_attr) . '" data-avo-size-map="' . esc_attr(wp_json_encode($size_map)) . '">';
    echo '<h3 class="avo-option-label">' . esc_html($size_label) . '</h3>';
    echo '<div class="avo-size-list">';
    foreach ($all_sizes as $value => $label) {
        $available = !empty($size_map['all'][$value]);
        echo '<button type="button" class="avo-size-option' . (!$available ? ' is-unavailable' : '') . '" data-avo-size-value="' . esc_attr($value) . '" aria-disabled="' . ($available ? 'false' : 'true') . '">' . esc_html($label) . '</button>';
    }
    echo '</div></div>';
}

/** The EAN of each variation travels with WooCommerce's variation data, so the product page can show it. */
add_filter('woocommerce_available_variation', function ($data, $product, $variation) {
    if (avo_swatch_setting('update_ean') && method_exists($variation, 'get_global_unique_id')) {
        $data['avo_ean'] = (string) $variation->get_global_unique_id();
    }

    return $data;
}, 10, 3);

add_action('plugins_loaded', function () {
    if (class_exists('WooCommerce')) {
        new AVO_Advanced_Variable_Options();
    }
});

/**
 * Size values are always listed alphabetically: variation dropdowns, product terms and term lists
 * (shop filters, attribute pages).
 */
add_filter('woocommerce_dropdown_variation_attribute_options_args', function ($args) {
    $attribute = isset($args['attribute']) ? (string) $args['attribute'] : '';
    if ($attribute === '' || empty($args['options']) || !avo_is_size_attribute_key($attribute)) {
        return $args;
    }
    // A size is never preselected: an empty string stops WooCommerce from applying the product default.
    $args['selected'] = '';
    $labels = [];
    foreach ((array) $args['options'] as $option) {
        $labels[$option] = taxonomy_exists($attribute) ? avo_variation_label($attribute, $option) : (string) $option;
    }
    $args['options'] = array_map('strval', array_keys(avo_sort_size_values($labels)));
    return $args;
});

add_filter('woocommerce_get_product_terms', function ($terms, $product_id, $taxonomy) {
    if (empty($terms) || !is_array($terms) || !avo_is_size_attribute_key($taxonomy)) {
        return $terms;
    }
    $first = reset($terms);
    if (is_object($first) && isset($first->name)) {
        usort($terms, function ($a, $b) {
            return strnatcasecmp($a->name, $b->name);
        });
    } elseif (is_string($first)) {
        usort($terms, 'strnatcasecmp');
    }
    return $terms;
}, 20, 3);

add_filter('get_terms', function ($terms, $taxonomies) {
    if (empty($terms) || !is_array($terms) || array_keys($terms) !== range(0, count($terms) - 1) || count((array) $taxonomies) !== 1) {
        return $terms;
    }
    $taxonomy = (string) reset($taxonomies);
    if (strpos($taxonomy, 'pa_') !== 0 || !avo_is_size_attribute_key($taxonomy)) {
        return $terms;
    }
    $first = reset($terms);
    if (is_object($first) && isset($first->name)) {
        usort($terms, function ($a, $b) {
            return strnatcasecmp($a->name, $b->name);
        });
    } elseif (is_string($first) && !ctype_digit($first)) {
        usort($terms, 'strnatcasecmp');
    }
    return $terms;
}, 20, 2);
