<?php
/**
 * Plugin settings page, opened from the Settings link in the plugin list. It has no menu entry.
 */

if (!defined('ABSPATH')) {
    exit;
}

/* The option and page keep their first names, so stored settings and bookmarks stay valid. */
const AVO_SWATCH_SETTINGS_OPTION = 'avo_swatch_settings';
const AVO_SWATCH_SETTINGS_PAGE = 'avo-swatch-settings';

/** Defaults: every behaviour is on and no extra attribute names are set. */
function avo_swatch_setting_defaults() {
    return [
        'sold_out_last'          => 1,
        'hide_sold_out_home'     => 1,
        'show_selected_option'   => 1,
        'update_price'           => 1,
        'update_ean'             => 1,
        'visual_attribute_names' => '',
        'size_attribute_names'   => '',
        'stock_per_page'         => 20,
    ];
}

/** All settings, read once per request from the autoloaded option. */
function avo_settings($reload = false) {
    static $settings = null;
    if ($settings === null || $reload) {
        $saved = get_option(AVO_SWATCH_SETTINGS_OPTION, []);
        $settings = wp_parse_args(is_array($saved) ? $saved : [], avo_swatch_setting_defaults());
    }

    return $settings;
}

/** Value of one on/off setting. */
function avo_swatch_setting($key) {
    return !empty(avo_settings()[$key]);
}

/** Extra attribute names typed in the settings, as a list of slugs. */
function avo_setting_names($key) {
    return array_values(array_filter(array_map('sanitize_title', explode(',', (string) (avo_settings()[$key] ?? '')))));
}

function avo_stock_per_page() {
    return min(100, max(5, absint(avo_settings()['stock_per_page'])));
}

add_action('admin_init', function () {
    register_setting(AVO_SWATCH_SETTINGS_PAGE, AVO_SWATCH_SETTINGS_OPTION, [
        'type'              => 'array',
        'sanitize_callback' => function ($input) {
            $input = is_array($input) ? $input : [];
            $clean = [];
            foreach (avo_swatch_setting_defaults() as $key => $default) {
                if ($key === 'stock_per_page') {
                    $clean[$key] = min(100, max(5, absint($input[$key] ?? $default)));
                } elseif (is_string($default)) {
                    $clean[$key] = sanitize_text_field($input[$key] ?? '');
                } else {
                    $clean[$key] = empty($input[$key]) ? 0 : 1;
                }
            }
            return $clean;
        },
        'default'           => avo_swatch_setting_defaults(),
    ]);
});

/* Shop managers can open the page, so they must be able to save it too. */
add_filter('option_page_capability_' . AVO_SWATCH_SETTINGS_PAGE, function () {
    return 'manage_woocommerce';
});

/* A page under options.php is registered without appearing in any menu. */
add_action('admin_menu', function () {
    add_submenu_page(
        'options.php',
        __('AVO settings', 'advanced-variable-options'),
        __('AVO settings', 'advanced-variable-options'),
        'manage_woocommerce',
        AVO_SWATCH_SETTINGS_PAGE,
        'avo_render_swatch_settings_page'
    );
});

add_filter('plugin_action_links_' . plugin_basename(dirname(__DIR__) . '/advanced-variable-options.php'), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('options.php?page=' . AVO_SWATCH_SETTINGS_PAGE)) . '">' . esc_html__('Settings', 'advanced-variable-options') . '</a>');
    return $links;
});

function avo_render_swatch_settings_page() {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    $sections = [
        __('Swatches', 'advanced-variable-options') => [
            'sold_out_last'      => [
                __('Sold-out colors last', 'advanced-variable-options'),
                __('Show colors that are out of stock after the available ones, on the product page and on product listings.', 'advanced-variable-options'),
            ],
            'hide_sold_out_home' => [
                __('Hide sold-out colors on the home page', 'advanced-variable-options'),
                __('Product cards on the home page only show colors that are in stock. A product with every color sold out keeps all of them.', 'advanced-variable-options'),
            ],
        ],
        __('Product page', 'advanced-variable-options') => [
            'show_selected_option' => [
                __('Selected option name', 'advanced-variable-options'),
                __('Show the name of the selected color above the swatches.', 'advanced-variable-options'),
            ],
            'update_price'         => [
                __('Price follows the selection', 'advanced-variable-options'),
                __('Change the price shown when a color or size is chosen.', 'advanced-variable-options'),
            ],
            'update_ean'           => [
                __('EAN follows the selection', 'advanced-variable-options'),
                __('Show the EAN of the chosen variation.', 'advanced-variable-options'),
            ],
        ],
        __('Attributes', 'advanced-variable-options') => [
            'visual_attribute_names' => [
                __('Color attribute names', 'advanced-variable-options'),
                __('Extra attribute slugs shown as swatches, separated by commas. Common names are already recognized.', 'advanced-variable-options'),
            ],
            'size_attribute_names'   => [
                __('Size attribute names', 'advanced-variable-options'),
                __('Extra attribute slugs shown as sizes, separated by commas. Common names are already recognized.', 'advanced-variable-options'),
            ],
        ],
        __('Stock control', 'advanced-variable-options') => [
            'stock_per_page' => [
                __('Products per page', 'advanced-variable-options'),
                __('How many products the Stock control page lists at a time (5 to 100).', 'advanced-variable-options'),
            ],
        ],
    ];
    $settings = avo_settings(true);
    $defaults = avo_swatch_setting_defaults();

    echo '<div class="wrap avo-settings">';
    echo '<h1><img src="' . esc_url(plugin_dir_url(__DIR__) . 'assets/logo.svg') . '" width="120" height="40" alt="AVO"> ' . esc_html__('AVO settings', 'advanced-variable-options') . '</h1>';
    settings_errors();
    echo '<form method="post" action="options.php">';
    settings_fields(AVO_SWATCH_SETTINGS_PAGE);
    foreach ($sections as $title => $fields) {
        echo '<h2>' . esc_html($title) . '</h2><table class="form-table" role="presentation"><tbody>';
        foreach ($fields as $key => $field) {
            $name = AVO_SWATCH_SETTINGS_OPTION . '[' . $key . ']';
            $id = 'avo-setting-' . $key;
            echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($field[0]) . '</label></th><td>';
            if ($key === 'stock_per_page') {
                printf('<input type="number" min="5" max="100" class="small-text" id="%s" name="%s" value="%d"><p class="description">%s</p>', esc_attr($id), esc_attr($name), absint($settings[$key]), esc_html($field[1]));
            } elseif (is_string($defaults[$key])) {
                printf('<input type="text" class="regular-text" id="%s" name="%s" value="%s"><p class="description">%s</p>', esc_attr($id), esc_attr($name), esc_attr($settings[$key]), esc_html($field[1]));
            } else {
                printf('<label><input type="checkbox" id="%s" name="%s" value="1" %s> %s</label>', esc_attr($id), esc_attr($name), checked(!empty($settings[$key]), true, false), esc_html($field[1]));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    submit_button();
    echo '</form></div>';
}
