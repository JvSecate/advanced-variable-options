# Advanced Variable Options

A WordPress plugin for WooCommerce variable products that adds attribute image galleries, image-based swatches, and size availability controls.

---

## Features

- **Attribute image galleries** - assign multiple Media Library images to any product attribute option, such as `Color > Red`
- **Image swatches** - use the first assigned image as the storefront swatch instead of a flat color chip
- **Variation fallback images** - fall back to variation images when no attribute gallery is assigned
- **Grouped gallery thumbnails** - gallery thumbnails include saved attribute images and expose attribute metadata for filtering
- **Stock control** - a "Stock control" section on the product edit screen lists every variation with checkboxes; select variations (or a whole option such as one colour) and set them in or out of stock, or toggle all variations at once; sold-out swatches get the `is-out-of-stock` class
- **Stock control page** - **Products > Stock control** lists every product (variable products expand to their variations) with inline SKU and EAN fields, filters for products with no SKU or no EAN, search by name or SKU, category and stock status filters, pagination, and single or bulk move to trash. SKU uniqueness uses WooCommerce's own check. The EAN is stored in WooCommerce's GTIN, UPC, EAN or ISBN field (`_global_unique_id`)
- **One page for stock** - the Stock control page also sets stock: each product row shows In stock / Out of stock (or "2 of 5 out of stock" for variable products) with a toggle, expanding a variable product lists its variations with their own SKU, EAN and stock toggle, checkboxes, and select-all per attribute value (for example every red variation). Bulk actions on checked products and variations set them in or out of stock; visibility and trash act on the checked products. The product screen box shares the same stock functions. Stock-only saves never publish or unpublish a product through the SKU and price rule; only saving the product's own data (SKU, price, status) does
- **Variation structure per product** - the expanded area of a variable product can add a new attribute value and generate the missing variations (copying price and shipping data from an existing variation, no SKU), rename a value for that product only, and permanently delete every variation that uses a value. Global attributes are never changed store-wide: the product is moved to another term and the original term stays for other products. Local attributes are edited in the product's own option list. Stored option images follow a renamed value. The SKU and price rule runs once at the end, and a notice explains when it makes the product private. Variable products without variations can be managed too, and values that no variation uses are listed (with a Remove value action). A rename or deletion also updates the product's default variation selection and its stored option images. When a global value is renamed for one product, the new term takes over the old term's store-wide settings: a newly created term gets a copy of the old term's term meta, and the `avo_product_attribute_term_changed` action lets the theme add it to the same colour filter group (the old term keeps its groups)
- **Attribute repair** - a **Repair attributes** button on the Stock control page checks every variable product in batches and adds back the values that variations use but the product does not list (assigning global terms and marking the attribute as used for variations). It never removes values, never changes variations with no value stored (they are listed to be fixed by hand) and can be run again
- **Inline SKU and EAN on the product screen** - the product's Stock control section also edits each variation's SKU and EAN
- **Public / private from the stock page** - each product row shows its status (Published, Private, Draft...) and can be made public or private, one at a time or in bulk. Making a product public is refused, with the product name and reason, when it has no SKU or a zero price, using the same checks as the unpriced-products rule. Saving a SKU inline re-runs that rule, so a product made private only for a missing SKU is published again and its row status updates
- **Prices** - the Stock control page and the product's Stock control section edit the regular and promotional price of each product and variation, or set the same price on all variations of a product. A promotional price must be lower than the regular one; the SKU and price rule runs once after saving
- **Product page follows the selection** - the selected color name is shown above the swatches, and theme elements marked with `data-avo-selected-price` (price) and `data-avo-ean` (EAN, with an optional `data-avo-ean-value` child) follow the chosen variation
- **Settings** - the **Settings** link in the plugin list opens a page that turns each behaviour on or off, adds extra color and size attribute names, and sets the Stock control page size
- **Languages** - English and Brazilian Portuguese
- **Sold-out colors last** - on the product page and on listings, colors with no variation in stock move to the end of the swatch list; product cards on the home page can hide sold-out colors entirely (a product with every color sold out keeps them all). Both behaviours are toggles on the settings page (stored in the `avo_swatch_settings` option, both on by default). Theme templates opt a card into hiding with `avo_render_product_option_swatches($product, 'card', ['hide_sold_out' => true])`
- **Size availability buttons** - render available/unavailable size buttons based on the selected visual option
- **Attribute auto-detection** - detects visual attributes from saved galleries first, then common names like color, texture, material, or model
- **Theme helpers** - exposes PHP render functions so custom themes can place swatches exactly where needed
- **Debranded markup** - frontend classes and data attributes use the neutral `avo-*` prefix

---

## Requirements

| Requirement | Minimum |
|---|---|
| WordPress | 6.0 |
| PHP | 8.0 |
| WooCommerce | 7.0 |

---

## Installation

1. Upload the `advanced-variable-options` plugin folder to `/wp-content/plugins/`
2. Activate the plugin through **Plugins -> Installed Plugins**
3. Edit a variable WooCommerce product
4. Open the **Attribute Galleries** product section
5. Add images to the attribute options you want to display as swatches
6. Save the product

---

## Adding Attribute Galleries

1. Edit a variable product
2. Make sure the product has attributes and variations
3. Open the standalone **Attribute Galleries** section
4. Find the attribute option, for example `Color -> Red`
5. Click **Add images**
6. Choose one or more images from the Media Library
7. Save or update the product

The first image assigned to an option is used as its swatch and variation image. The product featured image is synchronized to the first image of the default option of the visual attribute (or its first option with images).

---

## Theme Integration

Use these functions in a theme template where you want the controls to appear:

```php
<?php
if (function_exists('avo_render_product_option_swatches')) {
    avo_render_product_option_swatches($product, 'card');
}
?>
```

For single product pages:

```php
<?php
if (function_exists('avo_render_product_gallery_thumbnails')) {
    avo_render_product_gallery_thumbnails($product);
}

if (function_exists('avo_render_product_option_swatches')) {
    avo_render_product_option_swatches($product, 'detail');
}

if (function_exists('avo_render_product_size_availability')) {
    avo_render_product_size_availability($product);
}
?>
```

The plugin outputs neutral frontend selectors such as `.avo-product-swatches`, `.avo-product-swatch`, `.avo-gallery-thumbs`, `.avo-gallery-thumb`, `.avo-size-options`, and `.avo-size-option`.

---

## Useful Helper Functions

```php
avo_get_attribute_galleries($product_id);
avo_get_default_attribute_options($product_id);
avo_get_default_attribute_value($product_id, $attribute_key);
avo_get_gallery_for_attribute_value($product_id, $attribute_key, $value);
avo_detect_visual_attribute_key($product);
avo_detect_size_attribute_key($product);
avo_get_visual_variation_swatches($product, $context = 'card');
avo_get_product_gallery_items($product);
avo_render_product_option_swatches($product, $context = 'card');
avo_render_product_gallery_thumbnails($product);
avo_render_product_size_availability($product);
```

---

## Filters

Customize the attribute names used for auto-detection:

```php
add_filter('avo_visual_attribute_needles', function ($needles) {
    $needles[] = 'pattern';
    return $needles;
});

add_filter('avo_size_attribute_needles', function ($needles) {
    $needles[] = 'fit';
    return $needles;
});
```

The frontend script finds theme markup through CSS selectors. Defaults cover common WooCommerce markup; change them if your theme uses other classes:

```php
add_filter('avo_frontend_selectors', function ($selectors) {
    $selectors['card'] = '.my-product-card';
    $selectors['cardImage'] = '.my-product-card__image img';
    return $selectors;
});
```

Keys: `card`, `cardImage`, `detail`, `gallery`, `mainImage`.

---

## Data Storage

Attribute galleries are stored on the product in post meta:

```text
_avo_attribute_galleries
```

Default attribute options are stored separately:

```text
_avo_default_attribute_options
```

The structure is:

```php
[
    'pa_color' => [
        'red' => [123, 456, 789],
    ],
]
```

Default option structure:

```php
[
    'pa_color' => 'red',
]
```
