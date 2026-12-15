<?php
/**
 * Swatch display settings: where sold-out options appear in the swatch lists.
 */

if (!defined('ABSPATH')) {
    exit;
}

const AVO_SWATCH_SETTINGS_OPTION = 'avo_swatch_settings';
const AVO_SWATCH_SETTINGS_PAGE = 'avo-swatch-settings';

/** Defaults: both behaviours are on. */
function avo_swatch_setting_defaults() {
    return [
        'sold_out_last'      => 1,
        'hide_sold_out_home' => 1,
    ];
}

/** Value of one swatch setting, read once per request from the autoloaded option. */
function avo_swatch_setting($key) {
    static $settings = null;
    if ($settings === null) {
        $saved = get_option(AVO_SWATCH_SETTINGS_OPTION, []);
        $settings = wp_parse_args(is_array($saved) ? $saved : [], avo_swatch_setting_defaults());
    }
    return !empty($settings[$key]);
}

add_action('admin_init', function () {
    register_setting(AVO_SWATCH_SETTINGS_PAGE, AVO_SWATCH_SETTINGS_OPTION, [
        'type'              => 'array',
        'sanitize_callback' => function ($input) {
            $input = is_array($input) ? $input : [];
            $clean = [];
            foreach (array_keys(avo_swatch_setting_defaults()) as $key) {
                $clean[$key] = empty($input[$key]) ? 0 : 1;
            }
            return $clean;
        },
        'default'           => avo_swatch_setting_defaults(),
    ]);
});

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=product',
        __('Swatch settings', 'advanced-variable-options'),
        __('Swatch settings', 'advanced-variable-options'),
        'manage_woocommerce',
        AVO_SWATCH_SETTINGS_PAGE,
        'avo_render_swatch_settings_page'
    );
});

function avo_render_swatch_settings_page() {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $fields = [
        'sold_out_last'      => [
            __('Sold-out colors last', 'advanced-variable-options'),
            __('Show colors that are out of stock after the available ones, on the product page and on product listings.', 'advanced-variable-options'),
        ],
        'hide_sold_out_home' => [
            __('Hide sold-out colors on the home page', 'advanced-variable-options'),
            __('Product cards on the home page only show colors that are in stock. A product with every color sold out keeps all of them.', 'advanced-variable-options'),
        ],
    ];
    echo '<div class="wrap"><h1>' . esc_html__('Swatch settings', 'advanced-variable-options') . '</h1>';
    echo '<form method="post" action="options.php">';
    settings_fields(AVO_SWATCH_SETTINGS_PAGE);
    echo '<table class="form-table" role="presentation"><tbody>';
    foreach ($fields as $key => $field) {
        printf(
            '<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="%2$s[%3$s]" value="1" %4$s> %5$s</label></td></tr>',
            esc_html($field[0]),
            esc_attr(AVO_SWATCH_SETTINGS_OPTION),
            esc_attr($key),
            checked(avo_swatch_setting($key), true, false),
            esc_html($field[1])
        );
    }
    echo '</tbody></table>';
    submit_button();
    echo '</form></div>';
}
