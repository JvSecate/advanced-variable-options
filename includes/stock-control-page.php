<?php
/**
 * Store-wide "Stock control" admin page: inline SKU, EAN and price editing, missing SKU / EAN filters and product deletion.
 *
 * The EAN is stored in WooCommerce's own GTIN, UPC, EAN or ISBN field (`_global_unique_id`), the same
 * field the product page reads.
 */

if (!defined('ABSPATH')) {
    exit;
}

const AVO_STOCK_PAGE_SLUG = 'avo-stock-control';
const AVO_EAN_META_KEY = '_global_unique_id';

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=product',
        __('Stock control', 'advanced-variable-options'),
        __('Stock control', 'advanced-variable-options'),
        'edit_products',
        AVO_STOCK_PAGE_SLUG,
        'avo_render_stock_control_page'
    );
});

add_action('admin_enqueue_scripts', function ($hook) {
    $is_page = isset($_GET['page']) && $_GET['page'] === AVO_STOCK_PAGE_SLUG && strpos((string) $hook, AVO_STOCK_PAGE_SLUG) !== false;
    $is_product = in_array($hook, ['post.php', 'post-new.php'], true) && get_post_type() === 'product';
    if (strpos((string) $hook, AVO_SWATCH_SETTINGS_PAGE) !== false) {
        wp_enqueue_style('avo-admin', plugin_dir_url(__DIR__) . 'assets/admin.css', [], AVO_Advanced_Variable_Options::VERSION);
    }
    if (!$is_page && !$is_product) {
        return;
    }

    if ($is_page) {
        wp_enqueue_style('avo-admin', plugin_dir_url(__DIR__) . 'assets/admin.css', [], AVO_Advanced_Variable_Options::VERSION);
    }
    wp_enqueue_script('avo-identifiers', plugin_dir_url(__DIR__) . 'assets/identifiers.js', ['jquery'], AVO_Advanced_Variable_Options::VERSION, true);
    wp_localize_script('avo-identifiers', 'avoIdentifiers', [
        'ajaxUrl'       => admin_url('admin-ajax.php'),
        'nonce'         => wp_create_nonce('avo_stock_identifiers'),
        'saving'        => __('Saving...', 'advanced-variable-options'),
        'saved'         => __('Saved', 'advanced-variable-options'),
        'error'         => __('The change could not be saved. Reload the page and try again.', 'advanced-variable-options'),
        'confirmDelete' => __('Move the selected products to the trash?', 'advanced-variable-options'),
        'confirmOne'    => __('Move this product to the trash?', 'advanced-variable-options'),
        'noSelection'   => __('Select at least one product.', 'advanced-variable-options'),
        'selected'      => __('%d selected', 'advanced-variable-options'),
        'makePublic'    => __('Make public', 'advanced-variable-options'),
        'makePrivate'   => __('Make private', 'advanced-variable-options'),
        'confirmPrivate' => __('Make the selected products private? They will no longer be visible in the store.', 'advanced-variable-options'),
        'confirmPrivateOne' => __('Make this product private? It will no longer be visible in the store.', 'advanced-variable-options'),
        'setIn'         => __('Set in stock', 'advanced-variable-options'),
        'setOut'        => __('Set out of stock', 'advanced-variable-options'),
        'allIn'         => __('Set all variations in stock', 'advanced-variable-options'),
        'allOut'        => __('Set all variations out of stock', 'advanced-variable-options'),
        'confirmAllOut' => __('Set every variation of this product out of stock?', 'advanced-variable-options'),
        'confirmSelectedOut' => __('Set the selected items out of stock?', 'advanced-variable-options'),
        'renamePrompt'  => __('New name for "%s" on this product only:', 'advanced-variable-options'),
        'confirmDeleteValue' => __('Permanently delete the %2$d variations that use "%1$s"? The value is also removed from this product. This cannot be undone.', 'advanced-variable-options'),
        'confirmRemoveValue' => __('Remove "%s" from this product? No variations use it.', 'advanced-variable-options'),
        'enterValue'    => __('Enter the new value.', 'advanced-variable-options'),
        'notUpdated'    => __('These products were not changed:', 'advanced-variable-options'),
        'confirmAllPrices' => __('Change the price of every variation of this product?', 'advanced-variable-options'),
    ]);
});

/**
 * Display label of an attribute for this product. Custom attributes are stored by slug in variations,
 * so the proper title has to come from the product's own attribute list.
 */
function avo_attribute_display_label($product, $attribute_key) {
    static $cache = [];

    $attribute_key = avo_clean_attribute_key($attribute_key);
    $cache_key = ($product instanceof WC_Product ? $product->get_id() : 0) . '|' . $attribute_key;
    if (isset($cache[$cache_key])) {
        return $cache[$cache_key];
    }

    $label = null;
    if ($product instanceof WC_Product) {
        foreach ($product->get_attributes() as $attribute) {
            if ($attribute instanceof WC_Product_Attribute && avo_clean_attribute_key($attribute->get_name()) === $attribute_key) {
                $label = $attribute->is_taxonomy() ? avo_taxonomy_attribute_label($attribute->get_name()) : $attribute->get_name();
                break;
            }
        }
    }

    return $cache[$cache_key] = $label ?? avo_taxonomy_attribute_label($attribute_key);
}

/** Label of a global attribute, read from one cached list of all attribute labels. */
function avo_taxonomy_attribute_label($name) {
    static $labels = null;

    if ($labels === null) {
        $labels = [];
        foreach (wc_get_attribute_taxonomies() as $taxonomy) {
            $labels['pa_' . $taxonomy->attribute_name] = $taxonomy->attribute_label;
        }
    }

    return $labels[$name] ?? wc_attribute_label($name);
}

/**
 * IDs of products that miss the given identifier. A variable product counts when any of its
 * variations misses it; a product without variations counts when it misses it itself.
 */
function avo_stock_missing_identifier_ids($meta_key) {
    global $wpdb;

    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT IF(p.post_type = 'product_variation', p.post_parent, p.ID)
        FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
        LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
        WHERE (
            (p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status NOT IN ('trash', 'auto-draft')))
            OR (p.post_type = 'product_variation' AND p.post_status NOT IN ('trash', 'auto-draft') AND parent.post_status NOT IN ('trash', 'auto-draft'))
        )
        AND (m.meta_value IS NULL OR m.meta_value = '')",
        $meta_key
    ));

    return array_map('absint', $ids);
}

/** Product IDs matching a search on name or SKU, variations resolved to their parent. */
function avo_stock_search_ids($term) {
    $store = WC_Data_Store::load('product');
    $found = $store->search_products(wc_clean($term), '', true, true);
    $ids = [];
    foreach ($found as $id) {
        $parent = wp_get_post_parent_id($id);
        $ids[] = $parent ? (int) $parent : (int) $id;
    }

    return array_values(array_unique($ids));
}

function avo_stock_page_filters() {
    $missing = isset($_GET['missing']) ? sanitize_key(wp_unslash($_GET['missing'])) : '';
    $stock = isset($_GET['stock_status']) ? sanitize_key(wp_unslash($_GET['stock_status'])) : '';

    return [
        's'            => isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '',
        'category'     => isset($_GET['product_cat']) ? sanitize_title(wp_unslash($_GET['product_cat'])) : '',
        'stock_status' => in_array($stock, ['instock', 'outofstock', 'onbackorder'], true) ? $stock : '',
        'missing'      => in_array($missing, ['sku', 'ean', 'any'], true) ? $missing : '',
        'paged'        => max(1, absint($_GET['paged'] ?? 1)),
    ];
}

function avo_stock_page_query($filters) {
    $args = [
        'post_type'      => 'product',
        'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
        'posts_per_page' => avo_stock_per_page(),
        'paged'          => $filters['paged'],
        'orderby'        => 'title',
        'order'          => 'ASC',
    ];

    $include = null;
    $intersect = static function ($ids) use (&$include) {
        $include = $include === null ? $ids : array_values(array_intersect($include, $ids));
    };

    if ($filters['s'] !== '') {
        $intersect(avo_stock_search_ids($filters['s']));
    }
    if ($filters['missing'] === 'sku' || $filters['missing'] === 'any') {
        $sku_ids = avo_stock_missing_identifier_ids('_sku');
    }
    if ($filters['missing'] === 'ean' || $filters['missing'] === 'any') {
        $ean_ids = avo_stock_missing_identifier_ids(AVO_EAN_META_KEY);
    }
    if ($filters['missing'] === 'sku') {
        $intersect($sku_ids);
    } elseif ($filters['missing'] === 'ean') {
        $intersect($ean_ids);
    } elseif ($filters['missing'] === 'any') {
        $intersect(array_values(array_unique(array_merge($sku_ids, $ean_ids))));
    }
    if ($include !== null) {
        $args['post__in'] = $include ?: [0];
    }

    if ($filters['category'] !== '') {
        $args['tax_query'] = [['taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => $filters['category']]];
    }
    if ($filters['stock_status'] !== '') {
        $args['meta_query'] = [['key' => '_stock_status', 'value' => $filters['stock_status']]];
    }

    return new WP_Query($args);
}

/** Label and class for the publication status shown in a row. */
function avo_stock_publication_status($status) {
    $object = get_post_status_object($status);

    return [
        'label' => $object ? $object->label : $status,
        'class' => $status === 'publish' ? 'is-published' : ($status === 'private' ? 'is-private' : 'is-draft'),
    ];
}

function avo_render_publication_badge($status) {
    $info = avo_stock_publication_status($status);
    echo '<span class="avo-stock-publication ' . esc_attr($info['class']) . '">' . esc_html($info['label']) . '</span>';
}

/** One SKU or EAN input for a product or variation, saved inline. */
function avo_render_identifier_input($product_id, $field, $value) {
    $label = $field === 'sku' ? __('SKU', 'advanced-variable-options') : __('EAN', 'advanced-variable-options');
    printf(
        '<span class="avo-identifier"><input type="text" class="avo-identifier__input%1$s" data-product-id="%2$d" data-field="%3$s" data-original="%4$s" value="%4$s" placeholder="%5$s" aria-label="%5$s" /><span class="avo-identifier__status" role="status"></span></span>',
        $value === '' ? ' is-missing' : '',
        (int) $product_id,
        esc_attr($field),
        esc_attr($value),
        esc_attr($label)
    );
}

/** SKU and EAN inputs side by side, used by the product screen. */
function avo_render_identifier_inputs($product_id, $sku, $ean) {
    avo_render_identifier_input($product_id, 'sku', $sku);
    avo_render_identifier_input($product_id, 'ean', $ean);
}

/** Label and CSS class of a leaf stock status (simple product or variation). */
function avo_stock_status_info($status) {
    $labels = [
        'instock'     => __('In stock', 'advanced-variable-options'),
        'outofstock'  => __('Out of stock', 'advanced-variable-options'),
        'onbackorder' => __('On backorder', 'advanced-variable-options'),
    ];

    return ['label' => $labels[$status] ?? $status, 'class' => $status === 'outofstock' ? 'is-out-of-stock' : 'is-in-stock'];
}

/**
 * Stock summary of a product row. Variable products report how many variations are out of stock.
 *
 * @param string[]|null $variation_statuses Stock status of every variation, for variable products.
 */
function avo_stock_summary($product, $variation_statuses = null) {
    if (!$product->is_type('variable')) {
        $info = avo_stock_status_info($product->get_stock_status());

        return $info + ['all_out' => $product->get_stock_status() === 'outofstock', 'variable' => false];
    }

    $total = count((array) $variation_statuses);
    $out = count(array_filter((array) $variation_statuses, static fn($status) => $status === 'outofstock'));
    if ($total === 0) {
        return ['label' => avo_stock_status_info($product->get_stock_status())['label'], 'class' => 'is-in-stock', 'all_out' => false, 'variable' => true];
    }
    if ($out === $total) {
        return ['label' => __('Out of stock', 'advanced-variable-options'), 'class' => 'is-out-of-stock', 'all_out' => true, 'variable' => true];
    }
    if ($out === 0) {
        return ['label' => __('In stock', 'advanced-variable-options'), 'class' => 'is-in-stock', 'all_out' => false, 'variable' => true];
    }

    return [
        'label'    => sprintf(_n('%1$d of %2$d out of stock', '%1$d of %2$d out of stock', $out, 'advanced-variable-options'), $out, $total),
        'class'    => 'is-partial',
        'all_out'  => false,
        'variable' => true,
    ];
}

/** Variations of the given variable products, loaded in one query so the page does not query per product. */
function avo_stock_children_map($product_ids) {
    global $wpdb;

    $map = array_fill_keys($product_ids, []);
    if (!$product_ids) {
        return $map;
    }

    $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_parent FROM {$wpdb->posts}
         WHERE post_type = 'product_variation' AND post_status IN ('publish', 'private') AND post_parent IN ($placeholders)
         ORDER BY menu_order ASC, ID ASC",
        $product_ids
    ));
    $all = [];
    foreach ($rows as $row) {
        $map[(int) $row->post_parent][] = (int) $row->ID;
        $all[] = (int) $row->ID;
    }
    if ($all) {
        _prime_post_caches($all, false, false);
        update_meta_cache('post', $all);
    }

    return $map;
}

/**
 * Renders the rows of one product: its row, the options row and one row per variation.
 *
 * @param int[]|null $variation_ids Variation IDs, when already loaded for the whole page.
 */
function avo_render_stock_product_rows($product, $variation_ids = null) {
    $can_delete = current_user_can('delete_products');
    if ($variation_ids === null && $product->is_type('variable')) {
        $variation_ids = avo_stock_children_map([$product->get_id()])[$product->get_id()];
    }
    $variations = $product->is_type('variable') ? avo_get_stock_control_variations($product, $variation_ids) : [];
    $missing_sku = count(array_filter($variations, static fn($v) => $v['sku'] === ''));
    $missing_ean = count(array_filter($variations, static fn($v) => $v['ean'] === ''));
    $summary = avo_stock_summary($product, array_column($variations, 'status'));
    $can_publish = current_user_can('publish_post', $product->get_id());
    $can_edit = current_user_can('edit_post', $product->get_id());
    $is_variable = $product->is_type('variable');
    // Values come from the product's own attribute options, so values no variation uses are listed too.
    $groups = [];
    $variation_counts = [];
    foreach ($variations as $variation) {
        foreach ($variation['attributes'] as $attribute_key => $attribute) {
            $variation_counts[$attribute_key . '=' . $attribute['value']] = ($variation_counts[$attribute_key . '=' . $attribute['value']] ?? 0) + 1;
            $groups[$attribute_key]['label'] = $attribute['label'];
            $groups[$attribute_key]['options'][$attribute['value']] = $attribute['text'];
        }
    }
    if ($is_variable) {
        foreach ($product->get_attributes() as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute || !$attribute->get_variation()) {
                continue;
            }
            $attribute_key = avo_clean_attribute_key($attribute->get_name());
            $groups[$attribute_key]['label'] = avo_attribute_display_label($product, $attribute->get_name());
            foreach (avo_structure_attribute_values($attribute) as $slug => $value) {
                $groups[$attribute_key]['options'][$slug] = $groups[$attribute_key]['options'][$slug] ?? $value['label'];
            }
        }
    }
    ?>
    <tr class="avo-stock-row" data-product-id="<?php echo esc_attr($product->get_id()); ?>">
        <th class="check-column"><?php if ($can_edit) : ?><input type="checkbox" class="avo-stock-check" value="<?php echo esc_attr($product->get_id()); ?>" aria-label="<?php echo esc_attr($product->get_name()); ?>" /><?php endif; ?></th>
        <td>
            <strong><a href="<?php echo esc_url(get_edit_post_link($product->get_id())); ?>"><?php echo esc_html($product->get_name() ?: '#' . $product->get_id()); ?></a></strong>
            <span class="avo-stock-row__meta">#<?php echo esc_html($product->get_id()); ?><?php echo $product->get_status() !== 'publish' ? ' &middot; ' . esc_html(get_post_status_object($product->get_status())->label ?? $product->get_status()) : ''; ?></span>
            <?php if ($is_variable && $can_edit) : ?>
                <?php $show_label = $variations ? sprintf(_n('Show %d variation', 'Show %d variations', count($variations), 'advanced-variable-options'), count($variations)) : __('Manage values and variations', 'advanced-variable-options'); ?>
                <button type="button" class="button-link avo-stock-expand" aria-expanded="false" data-show="<?php echo esc_attr($show_label); ?>" data-hide="<?php esc_attr_e('Hide variations', 'advanced-variable-options'); ?>"><?php echo esc_html($show_label); ?></button>
            <?php endif; ?>
            <?php if ($variations && ($missing_sku || $missing_ean)) : ?>
                <span class="avo-stock-row__warning" style="display:block"><?php
                    $notes = [];
                    if ($missing_sku) {
                        $notes[] = sprintf(_n('%d variation without SKU', '%d variations without SKU', $missing_sku, 'advanced-variable-options'), $missing_sku);
                    }
                    if ($missing_ean) {
                        $notes[] = sprintf(_n('%d variation without EAN', '%d variations without EAN', $missing_ean, 'advanced-variable-options'), $missing_ean);
                    }
                    echo esc_html(implode(', ', $notes));
                ?></span>
            <?php endif; ?>
        </td>
        <td><?php avo_render_identifier_input($product->get_id(), 'sku', (string) $product->get_sku('edit')); ?></td>
        <td><?php avo_render_identifier_input($product->get_id(), 'ean', (string) $product->get_global_unique_id('edit')); ?></td>
        <td class="avo-stock-row__price">
            <?php if ($is_variable) : ?>
                <span class="avo-stock-price-range"><?php echo esc_html(avo_price_range_text(array_column($variations, 'price'))); ?></span>
            <?php elseif ($can_edit && $product->is_type(['simple', 'external'])) : ?>
                <?php avo_render_price_inputs($product->get_id(), $product->get_regular_price('edit'), $product->get_sale_price('edit')); ?>
            <?php endif; ?>
        </td>
        <td class="avo-stock-row__stock">
            <span class="avo-stock-control__badge avo-stock-summary <?php echo esc_attr($summary['class']); ?>"><?php echo esc_html($summary['label']); ?></span>
            <?php if ($can_edit && ($summary['variable'] ? !empty($variations) : in_array($product->get_type(), ['simple', 'external'], true))) : ?>
                <button type="button" class="button-link avo-stock-toggle-product" data-product-id="<?php echo esc_attr($product->get_id()); ?>" data-variable="<?php echo $summary['variable'] ? '1' : '0'; ?>" data-all-out="<?php echo $summary['all_out'] ? '1' : '0'; ?>"><?php
                    if ($summary['variable']) {
                        echo $summary['all_out'] ? esc_html__('Set all variations in stock', 'advanced-variable-options') : esc_html__('Set all variations out of stock', 'advanced-variable-options');
                    } else {
                        echo $summary['all_out'] ? esc_html__('Set in stock', 'advanced-variable-options') : esc_html__('Set out of stock', 'advanced-variable-options');
                    }
                ?></button>
            <?php endif; ?>
        </td>
        <td class="avo-stock-row__status"><?php avo_render_publication_badge($product->get_status()); ?></td>
        <td class="avo-stock-row__actions">
            <a href="<?php echo esc_url(get_edit_post_link($product->get_id())); ?>"><?php esc_html_e('Edit', 'advanced-variable-options'); ?></a>
            <?php if ($can_publish) : ?>
                | <button type="button" class="button-link avo-stock-visibility-one" data-product-id="<?php echo esc_attr($product->get_id()); ?>" data-target="<?php echo $product->get_status() === 'publish' ? 'private' : 'publish'; ?>"><?php echo $product->get_status() === 'publish' ? esc_html__('Make private', 'advanced-variable-options') : esc_html__('Make public', 'advanced-variable-options'); ?></button>
            <?php endif; ?>
            <?php if ($can_delete && current_user_can('delete_post', $product->get_id())) : ?>
                | <button type="button" class="button-link button-link-delete avo-stock-delete-one" data-product-id="<?php echo esc_attr($product->get_id()); ?>"><?php esc_html_e('Move to trash', 'advanced-variable-options'); ?></button>
            <?php endif; ?>
        </td>
    </tr>
    <?php if ($is_variable && $can_edit) : ?>
        <tr class="avo-stock-variation avo-stock-options" data-parent-id="<?php echo esc_attr($product->get_id()); ?>" hidden>
            <td></td>
            <td colspan="7">
                <label class="avo-stock-control__option"><input type="checkbox" class="avo-stock-parent-all" /> <?php esc_html_e('Select all variations', 'advanced-variable-options'); ?></label>
                <?php foreach ($groups as $attribute_key => $group) : ?>
                    <fieldset class="avo-stock-control__group">
                        <legend><?php echo esc_html($group['label']); ?></legend>
                        <?php foreach ($group['options'] as $value => $text) : ?>
                            <span class="avo-stock-control__option avo-stock-option-item">
                                <?php $uses = $variation_counts[$attribute_key . '=' . $value] ?? 0; ?>
                                <label><input type="checkbox" class="avo-stock-option" data-token="<?php echo esc_attr($attribute_key . '=' . $value); ?>" <?php disabled($uses === 0); ?> /> <?php echo esc_html($text); ?></label>
                                <?php if ($uses === 0) : ?><span class="avo-stock-row__meta"><?php esc_html_e('No variations', 'advanced-variable-options'); ?></span><?php endif; ?>
                                <?php if ($can_edit) : ?>
                                    <button type="button" class="button-link avo-structure-rename" data-attribute="<?php echo esc_attr($attribute_key); ?>" data-value="<?php echo esc_attr($value); ?>" data-label="<?php echo esc_attr($text); ?>"><?php esc_html_e('Rename', 'advanced-variable-options'); ?></button>
                                    <?php if (current_user_can('delete_post', $product->get_id())) : ?>
                                        <button type="button" class="button-link button-link-delete avo-structure-delete" data-attribute="<?php echo esc_attr($attribute_key); ?>" data-value="<?php echo esc_attr($value); ?>" data-label="<?php echo esc_attr($text); ?>"><?php echo $uses === 0 ? esc_html__('Remove value', 'advanced-variable-options') : esc_html__('Delete variations', 'advanced-variable-options'); ?></button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endforeach; ?>
                <?php if ($variations) { avo_render_price_all_controls($product->get_id()); } ?>
                <?php $attribute_choices = avo_structure_variation_attributes($product); ?>
                <?php if (!$attribute_choices) : ?>
                    <p class="description"><?php
                        printf(
                            /* translators: %s: link to the product edit screen. */
                            esc_html__('This product has no attribute marked "Used for variations". Open the product, add the attributes in the Attributes tab, tick "Used for variations" and save. Then come back here to add values and generate variations: %s', 'advanced-variable-options'),
                            '<a href="' . esc_url(get_edit_post_link($product->get_id())) . '">' . esc_html__('Edit product', 'advanced-variable-options') . '</a>'
                        );
                    ?></p>
                <?php endif; ?>
                <?php if ($attribute_choices) : ?>
                    <div class="avo-stock-structure" data-product-id="<?php echo esc_attr($product->get_id()); ?>">
                        <select class="avo-structure-attribute" aria-label="<?php esc_attr_e('Attribute', 'advanced-variable-options'); ?>">
                            <?php foreach ($attribute_choices as $choice_key => $choice_label) : ?>
                                <option value="<?php echo esc_attr($choice_key); ?>"><?php echo esc_html($choice_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" class="avo-structure-new" placeholder="<?php esc_attr_e('New value', 'advanced-variable-options'); ?>" aria-label="<?php esc_attr_e('New value', 'advanced-variable-options'); ?>" />
                        <button type="button" class="button avo-structure-add"><?php esc_html_e('Add value and generate variations', 'advanced-variable-options'); ?></button>
                    </div>
                <?php endif; ?>
            </td>
        </tr>
    <?php endif; ?>
    <?php foreach ($variations as $variation) :
        $tokens = [];
        foreach ($variation['attributes'] as $attribute_key => $attribute) {
            $tokens[] = $attribute_key . '=' . $attribute['value'];
        }
        $info = avo_stock_status_info($variation['status']);
        ?>
        <tr class="avo-stock-variation" data-parent-id="<?php echo esc_attr($product->get_id()); ?>" data-variation-id="<?php echo esc_attr($variation['id']); ?>" data-tokens="<?php echo esc_attr(wp_json_encode($tokens)); ?>" hidden>
            <th class="check-column"><?php if ($can_edit) : ?><input type="checkbox" class="avo-stock-check-variation" value="<?php echo esc_attr($variation['id']); ?>" aria-label="<?php echo esc_attr($variation['label']); ?>" /><?php endif; ?></th>
            <td class="avo-stock-variation__name"><?php echo esc_html($variation['label']); ?> <span class="avo-stock-row__meta">#<?php echo esc_html($variation['id']); ?></span></td>
            <td><?php avo_render_identifier_input($variation['id'], 'sku', $variation['sku']); ?></td>
            <td><?php avo_render_identifier_input($variation['id'], 'ean', $variation['ean']); ?></td>
            <td><?php if ($can_edit) { avo_render_price_inputs($variation['id'], $variation['regular'], $variation['sale']); } ?></td>
            <td>
                <span class="avo-stock-control__badge avo-stock-leaf-badge <?php echo esc_attr($info['class']); ?>"><?php echo esc_html($info['label']); ?></span>
                <?php if ($can_edit) : ?>
                    <button type="button" class="button-link avo-stock-toggle-leaf" data-id="<?php echo esc_attr($variation['id']); ?>" data-status="<?php echo esc_attr($variation['status']); ?>"><?php echo $variation['status'] === 'outofstock' ? esc_html__('Set in stock', 'advanced-variable-options') : esc_html__('Set out of stock', 'advanced-variable-options'); ?></button>
                <?php endif; ?>
            </td>
            <td></td>
            <td></td>
        </tr>
    <?php endforeach; ?>
    <?php
}

function avo_render_stock_control_page() {
    if (!current_user_can('edit_products')) {
        wp_die(esc_html__('You are not allowed to access this page.', 'advanced-variable-options'));
    }

    $filters = avo_stock_page_filters();
    $query = avo_stock_page_query($filters);
    $can_delete = current_user_can('delete_products');
    $base_url = admin_url('edit.php?post_type=product&page=' . AVO_STOCK_PAGE_SLUG);
    $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
    $missing_options = [
        ''    => __('All products', 'advanced-variable-options'),
        'sku' => __('No SKU', 'advanced-variable-options'),
        'ean' => __('No EAN', 'advanced-variable-options'),
        'any' => __('No SKU or no EAN', 'advanced-variable-options'),
    ];
    ?>
    <div class="wrap avo-stock-page">
        <h1 class="wp-heading-inline"><?php esc_html_e('Stock control', 'advanced-variable-options'); ?></h1>
        <hr class="wp-header-end" />

        <?php do_action('avo_stock_page_toolbar'); ?>

        <ul class="subsubsub">
            <?php
            $links = [];
            foreach ($missing_options as $key => $label) {
                $url = $key === '' ? $base_url : add_query_arg('missing', $key, $base_url);
                $links[] = '<li><a href="' . esc_url($url) . '"' . ($filters['missing'] === $key ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . '</a></li>';
            }
            echo implode(' | ', $links); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            ?>
        </ul>

        <form method="get" class="avo-stock-page__filters">
            <input type="hidden" name="post_type" value="product" />
            <input type="hidden" name="page" value="<?php echo esc_attr(AVO_STOCK_PAGE_SLUG); ?>" />
            <input type="hidden" name="missing" value="<?php echo esc_attr($filters['missing']); ?>" />
            <input type="search" name="s" value="<?php echo esc_attr($filters['s']); ?>" placeholder="<?php esc_attr_e('Search by name or SKU', 'advanced-variable-options'); ?>" />
            <select name="product_cat">
                <option value=""><?php esc_html_e('All categories', 'advanced-variable-options'); ?></option>
                <?php if (!is_wp_error($categories)) : foreach ($categories as $category) : ?>
                    <option value="<?php echo esc_attr($category->slug); ?>" <?php selected($filters['category'], $category->slug); ?>><?php echo esc_html($category->name); ?></option>
                <?php endforeach; endif; ?>
            </select>
            <select name="stock_status">
                <option value=""><?php esc_html_e('All stock statuses', 'advanced-variable-options'); ?></option>
                <option value="instock" <?php selected($filters['stock_status'], 'instock'); ?>><?php esc_html_e('In stock', 'advanced-variable-options'); ?></option>
                <option value="outofstock" <?php selected($filters['stock_status'], 'outofstock'); ?>><?php esc_html_e('Out of stock', 'advanced-variable-options'); ?></option>
                <option value="onbackorder" <?php selected($filters['stock_status'], 'onbackorder'); ?>><?php esc_html_e('On backorder', 'advanced-variable-options'); ?></option>
            </select>
            <button type="submit" class="button"><?php esc_html_e('Filter', 'advanced-variable-options'); ?></button>
        </form>

        <p class="avo-stock-page__bar">
            <button type="button" class="button avo-stock-bulk-stock" data-status="instock" disabled><?php esc_html_e('Set selected in stock', 'advanced-variable-options'); ?></button>
            <button type="button" class="button avo-stock-bulk-stock" data-status="outofstock" disabled><?php esc_html_e('Set selected out of stock', 'advanced-variable-options'); ?></button>
            <?php if (current_user_can('publish_products')) : ?>
                <button type="button" class="button avo-stock-visibility-selected" data-target="publish" disabled><?php esc_html_e('Make selected public', 'advanced-variable-options'); ?></button>
                <button type="button" class="button avo-stock-visibility-selected" data-target="private" disabled><?php esc_html_e('Make selected private', 'advanced-variable-options'); ?></button>
            <?php endif; ?>
            <?php if ($can_delete) : ?>
                <button type="button" class="button avo-stock-delete-selected" disabled><?php esc_html_e('Move selected to trash', 'advanced-variable-options'); ?></button>
            <?php endif; ?>
            <span class="avo-stock-delete-count" role="status"></span>
            <span class="avo-stock-page__total"><?php
                printf(esc_html(_n('%d product', '%d products', (int) $query->found_posts, 'advanced-variable-options')), (int) $query->found_posts);
            ?></span>
        </p>

        <div class="notice notice-error inline avo-stock-page__notice" hidden></div>

        <table class="widefat striped avo-stock-table">
            <thead>
                <tr>
                    <td class="check-column"><input type="checkbox" class="avo-stock-check-all" aria-label="<?php esc_attr_e('Select all', 'advanced-variable-options'); ?>" /></td>
                    <th><?php esc_html_e('Product', 'advanced-variable-options'); ?></th>
                    <th><?php esc_html_e('SKU', 'advanced-variable-options'); ?></th>
                    <th><?php esc_html_e('EAN', 'advanced-variable-options'); ?></th>
                    <th><?php esc_html_e('Price', 'advanced-variable-options'); ?></th>
                    <th><?php esc_html_e('Stock', 'advanced-variable-options'); ?></th>
                    <th><?php esc_html_e('Visibility', 'advanced-variable-options'); ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$query->have_posts()) : ?>
                    <tr><td colspan="8"><?php esc_html_e('No products found.', 'advanced-variable-options'); ?></td></tr>
                <?php endif; ?>
                <?php
                $products = [];
                $variable_ids = [];
                foreach ($query->posts as $post) {
                    $product = wc_get_product($post->ID);
                    if ($product) {
                        $products[] = $product;
                        if ($product->is_type('variable')) {
                            $variable_ids[] = $product->get_id();
                        }
                    }
                }
                $children = avo_stock_children_map($variable_ids);
                foreach ($products as $product) {
                    avo_render_stock_product_rows($product, $children[$product->get_id()] ?? []);
                }
                ?>
            </tbody>
        </table>

        <?php
        $pagination = paginate_links([
            'base'      => add_query_arg('paged', '%#%', $base_url),
            'format'    => '',
            'current'   => $filters['paged'],
            'total'     => max(1, (int) $query->max_num_pages),
            'add_args'  => array_filter(['missing' => $filters['missing'], 's' => $filters['s'], 'product_cat' => $filters['category'], 'stock_status' => $filters['stock_status']]),
        ]);
        if ($pagination) {
            echo '<div class="tablenav bottom"><div class="tablenav-pages">' . $pagination . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        ?>
    </div>
    <?php
}

/** Saves a SKU or EAN for a product or variation, with WooCommerce's own uniqueness checks. */
add_action('wp_ajax_avo_save_identifier', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $id = absint($_POST['product_id'] ?? 0);
    if (!$id || !current_user_can('edit_post', $id)) {
        wp_send_json_error(['message' => __('You are not allowed to edit this product.', 'advanced-variable-options')], 403);
    }

    $product = wc_get_product($id);
    $field = sanitize_key(wp_unslash($_POST['field'] ?? ''));
    $value = trim(sanitize_text_field(wp_unslash($_POST['value'] ?? '')));
    if (!$product || !in_array($field, ['sku', 'ean'], true)) {
        wp_send_json_error(['message' => __('Product not found.', 'advanced-variable-options')], 404);
    }

    try {
        if ($field === 'sku') {
            $product->set_sku($value);
        } else {
            if ($value !== '' && !preg_match('/^[0-9\-]+$/', $value)) {
                wp_send_json_error(['message' => __('The EAN can only contain digits.', 'advanced-variable-options')], 400);
            }
            if (!method_exists($product, 'set_global_unique_id')) {
                wp_send_json_error(['message' => __('This WooCommerce version has no EAN field.', 'advanced-variable-options')], 400);
            }
            $product->set_global_unique_id($value);
        }
        $product->save();
    } catch (WC_Data_Exception $e) {
        $message = $e->getMessage();
        $data = $e->getErrorData();
        $owner = !empty($data['resource_id']) ? absint($data['resource_id']) : 0;
        if ($owner) {
            $message .= ' ' . sprintf(__('Already used by product #%d.', 'advanced-variable-options'), $owner);
        }
        wp_send_json_error(['message' => $message], 400);
    }

    $parent_id = $product instanceof WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
    $status = get_post_status($parent_id);
    $info = avo_stock_publication_status($status);
    wp_send_json_success([
        'value'       => $value,
        'parentId'    => $parent_id,
        'status'      => $status,
        'statusLabel' => $info['label'],
        'statusClass' => $info['class'],
    ]);
});

/** Moves products to the trash. Variations cannot be deleted from here. */
add_action('wp_ajax_avo_trash_products', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $ids = isset($_POST['product_ids']) ? array_map('absint', (array) wp_unslash($_POST['product_ids'])) : [];
    $trashed = [];
    foreach (array_filter(array_unique($ids)) as $id) {
        if (get_post_type($id) !== 'product' || !current_user_can('delete_post', $id)) {
            continue;
        }
        if (wp_trash_post($id)) {
            $trashed[] = $id;
        }
    }

    if (!$trashed) {
        wp_send_json_error(['message' => __('No products were moved to the trash.', 'advanced-variable-options')], 400);
    }

    wp_send_json_success([
        'trashed' => $trashed,
        'message' => sprintf(_n('%d product moved to the trash.', '%d products moved to the trash.', count($trashed), 'advanced-variable-options'), count($trashed)),
    ]);
});

/**
 * Makes products public or private. Going public reuses the SKU and price checks of the unpriced-products
 * safeguard, so a product that would be made private again on save is refused with the reason.
 */
add_action('wp_ajax_avo_set_products_visibility', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $target = sanitize_key(wp_unslash($_POST['target'] ?? ''));
    $ids = isset($_POST['product_ids']) ? array_map('absint', (array) wp_unslash($_POST['product_ids'])) : [];
    if (!in_array($target, ['publish', 'private'], true) || !$ids) {
        wp_send_json_error(['message' => __('Select at least one product.', 'advanced-variable-options')], 400);
    }

    $results = [];
    foreach (array_filter(array_unique($ids)) as $id) {
        $name = get_the_title($id) ?: '#' . $id;
        $result = ['id' => $id, 'name' => $name, 'ok' => false, 'message' => ''];

        if (get_post_type($id) !== 'product' || !current_user_can('publish_post', $id)) {
            $result['message'] = sprintf(__('%s: you are not allowed to change this product.', 'advanced-variable-options'), $name);
            $results[] = $result;
            continue;
        }

        $product = wc_get_product($id);
        if ($target === 'publish' && $product) {
            if (function_exists('avo_product_is_missing_sku') && avo_product_is_missing_sku($product)) {
                $result['message'] = sprintf(__('%s: no SKU. Add a SKU before making the product public.', 'advanced-variable-options'), $name);
            } elseif (function_exists('avo_product_is_unpriced') && avo_product_is_unpriced($product)) {
                $result['message'] = sprintf(__('%s: zero or missing price. Set a price before making the product public.', 'advanced-variable-options'), $name);
            }
        }

        if ($result['message'] === '') {
            wp_update_post(['ID' => $id, 'post_status' => $target]);
            // An editor's choice, so the automatic re-publish no longer applies.
            delete_post_meta($id, '_avo_auto_private');
            $result['ok'] = get_post_status($id) === $target;
            if (!$result['ok']) {
                $result['message'] = sprintf(__('%s: the status could not be changed.', 'advanced-variable-options'), $name);
            }
        }

        $status = get_post_status($id);
        $info = avo_stock_publication_status($status);
        $result += ['status' => $status, 'statusLabel' => $info['label'], 'statusClass' => $info['class']];
        $results[] = $result;
    }

    $done = count(array_filter(wp_list_pluck($results, 'ok')));
    wp_send_json_success([
        'results' => $results,
        'message' => $target === 'publish'
            ? sprintf(_n('%d product made public.', '%d products made public.', $done, 'advanced-variable-options'), $done)
            : sprintf(_n('%d product made private.', '%d products made private.', $done, 'advanced-variable-options'), $done),
    ]);
});

/** Sets simple products, variations or whole variable products in or out of stock from the stock page. */
add_action('wp_ajax_avo_set_stock', function () {
    check_ajax_referer('avo_stock_identifiers', 'nonce');

    $status = sanitize_key(wp_unslash($_POST['status'] ?? ''));
    $ids = isset($_POST['ids']) ? array_map('absint', (array) wp_unslash($_POST['ids'])) : [];
    if (!in_array($status, ['instock', 'outofstock'], true) || !$ids) {
        wp_send_json_error(['message' => __('No variations were selected.', 'advanced-variable-options')], 400);
    }

    $result = avo_set_stock_status_bulk($ids, $status);
    if (!$result['items']) {
        wp_send_json_error(['message' => __('No matching variations found.', 'advanced-variable-options')], 404);
    }

    $info = avo_stock_status_info($status);
    $items = [];
    foreach ($result['items'] as $id) {
        $items[$id] = ['status' => $status, 'label' => $info['label'], 'class' => $info['class']];
    }

    $products = [];
    foreach ($result['products'] as $product_id) {
        $product = wc_get_product($product_id);
        if (!$product) {
            continue;
        }
        $statuses = [];
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $child_id) {
                $statuses[] = get_post_meta($child_id, '_stock_status', true);
            }
        }
        $summary = avo_stock_summary($product, $statuses);
        $products[$product_id] = ['label' => $summary['label'], 'class' => $summary['class'], 'allOut' => $summary['all_out'], 'variable' => $summary['variable']];
    }

    $count = count($result['items']);
    wp_send_json_success([
        'items'    => $items,
        'products' => $products,
        'message'  => $status === 'instock'
            ? sprintf(_n('%d item set in stock.', '%d items set in stock.', $count, 'advanced-variable-options'), $count)
            : sprintf(_n('%d item set out of stock.', '%d items set out of stock.', $count, 'advanced-variable-options'), $count),
    ]);
});
