<?php
/**
 * Plugin Name: TCC Label Printer
 * Description: Lean, dependency-free replacement for the UkrSolution "Product Labels Printing" plugin. Prints 40x20mm CODE-128 SKU labels for products and order labels — no external calls, no bloat. Adds "Product Label" / "Order label" buttons in the same places as the old plugin.
 * Version: 1.0.2
 * Author: Benjamin Redjepi
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

namespace TCC\LabelPrinter;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/class-code128.php';

const VERSION      = '1.0.2';
const NONCE_ACTION = 'tcc_print_labels';
const PRINT_ACTION = 'tcc_print_labels';
const CAPABILITY   = 'manage_woocommerce';

// Label stock dimensions. SKU labels are 40 x 20mm; order labels share the
// same stock unless overridden.
const LABEL_WIDTH  = '40mm';
const LABEL_HEIGHT = '20mm';

// The UkrSolution plugin this one replaces. Deactivated on our activation so we
// never render duplicate buttons.
const UKR_PLUGIN = 'product-labels-printing-business/barcode_generator.php';

/* -------------------------------------------------------------------------- */
/* Activation: stand down the old UkrSolution plugin                          */
/* -------------------------------------------------------------------------- */

register_activation_hook(__FILE__, function () {
    if (!function_exists('deactivate_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (is_plugin_active(UKR_PLUGIN)) {
        deactivate_plugins(UKR_PLUGIN);
    }
});

/* -------------------------------------------------------------------------- */
/* Admin assets                                                               */
/* -------------------------------------------------------------------------- */

add_action('admin_enqueue_scripts', function ($hook) {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen) {
        return;
    }
    // Products list, single product edit, HPOS orders list, and legacy orders list.
    $screens = array('edit-product', 'product', 'woocommerce_page_wc-orders', 'edit-shop_order');
    if (!in_array($screen->id, $screens, true)) {
        return;
    }

    $base = plugin_dir_url(__FILE__);
    wp_enqueue_style('tcc-label-printer', $base . 'assets/buttons.css', array(), VERSION);
    wp_enqueue_script('tcc-label-printer', $base . 'assets/labels.js', array(), VERSION, true);
    wp_localize_script('tcc-label-printer', 'TCC_LP', array(
        'url'      => admin_url('admin-post.php'),
        'action'   => PRINT_ACTION,
        'nonce'    => wp_create_nonce(NONCE_ACTION),
        'noneMsg'  => __('Please tick at least one row first.', 'tcc-label-printer'),
    ));
});

/* -------------------------------------------------------------------------- */
/* Buttons — same hooks/placement as the old plugin                           */
/* -------------------------------------------------------------------------- */

/**
 * "Product Label" button on the Products list toolbar (edit.php?post_type=product).
 * Hooked on restrict_manage_posts, exactly like the old plugin.
 */
add_action('restrict_manage_posts', function ($post_type = '') {
    global $typenow;
    $pt = $post_type !== '' ? $post_type : $typenow;
    if ($pt !== 'product') {
        return;
    }
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    ?>
    <span class="tcc-lp-actions">
        <button type="button" class="button tcc-lp-btn" id="tcc-lp-product" data-tcc-type="product">
            <span class="dashicons dashicons-tag"></span> <?php esc_html_e('Product Label', 'tcc-label-printer'); ?>
        </button>
    </span>
    <?php
});

/**
 * "Order label" + "Product Label" buttons on the Orders list toolbar.
 * HPOS fires woocommerce_order_list_table_restrict_manage_orders; the legacy
 * posts screen fires restrict_manage_posts with 'shop_order'.
 */
$tcc_lp_order_buttons = function ($post_type = '') {
    global $typenow;
    $pt = $post_type !== '' ? $post_type : $typenow;
    if ($pt !== 'shop_order') {
        return;
    }
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    ?>
    <span class="tcc-lp-actions">
        <button type="button" class="button tcc-lp-btn" id="tcc-lp-order" data-tcc-type="order">
            <span class="dashicons dashicons-tag"></span> <?php esc_html_e('Order label', 'tcc-label-printer'); ?>
        </button>
        <button type="button" class="button tcc-lp-btn" id="tcc-lp-order-products" data-tcc-type="order-products">
            <span class="dashicons dashicons-tag"></span> <?php esc_html_e('Product Label', 'tcc-label-printer'); ?>
        </button>
    </span>
    <?php
};
add_action('woocommerce_order_list_table_restrict_manage_orders', $tcc_lp_order_buttons);
add_action('restrict_manage_posts', $tcc_lp_order_buttons);

/**
 * "Product Label" button in the single-product editor's media-button row
 * (right of "Add Media"), replicating the old UkrSolution placement. Prints the
 * label for the product currently being edited.
 */
add_action('media_buttons', function ($editor_id = '') {
    // Render once, on the main product-description editor only (the short
    // description editor is 'excerpt'). media_buttons fires during the editor
    // render, where get_current_screen() is not dependable.
    if ($editor_id !== 'content') {
        return;
    }

    $post = get_post();
    if (!$post || get_post_type($post) !== 'product') {
        return;
    }

    $product_id = (int) $post->ID;
    if (!$product_id) {
        return;
    }
    ?>
    <button type="button" class="button tcc-lp-btn" data-tcc-type="product" data-tcc-id="<?php echo esc_attr((string) $product_id); ?>">
        <span class="dashicons dashicons-tag"></span> <?php esc_html_e('Product Label', 'tcc-label-printer'); ?>
    </button>
    <?php
});

/* -------------------------------------------------------------------------- */
/* Print handler                                                              */
/* -------------------------------------------------------------------------- */

add_action('admin_post_' . PRINT_ACTION, __NAMESPACE__ . '\\handle_print');

function handle_print()
{
    if (!current_user_can(CAPABILITY)) {
        wp_die(esc_html__('You are not allowed to print labels.', 'tcc-label-printer'), '', array('response' => 403));
    }
    check_admin_referer(NONCE_ACTION);

    $type = isset($_REQUEST['type']) ? sanitize_key(wp_unslash($_REQUEST['type'])) : '';
    $ids  = array();
    if (isset($_REQUEST['ids']) && is_array($_REQUEST['ids'])) {
        $ids = array_values(array_filter(array_map('absint', (array) wp_unslash($_REQUEST['ids'])), static function ($v) {
            return $v > 0;
        }));
    }

    if (!$ids) {
        wp_die(esc_html__('No items were selected to print.', 'tcc-label-printer'), '', array('back_link' => true));
    }

    $labels = '';
    switch ($type) {
        case 'product':
            foreach ($ids as $id) {
                $product = wc_get_product($id);
                if ($product) {
                    $labels .= product_label_html($product);
                }
            }
            $title = __('Product labels', 'tcc-label-printer');
            break;

        case 'order':
            foreach ($ids as $id) {
                $order = wc_get_order($id);
                if ($order) {
                    $labels .= order_label_html($order);
                }
            }
            $title = __('Order labels', 'tcc-label-printer');
            break;

        case 'order-products':
            foreach ($ids as $id) {
                $order = wc_get_order($id);
                if (!$order) {
                    continue;
                }
                foreach ($order->get_items() as $item) {
                    if (!($item instanceof \WC_Order_Item_Product)) {
                        continue;
                    }
                    $product = $item->get_product();
                    if (!$product) {
                        continue;
                    }
                    $qty = max(1, (int) $item->get_quantity());
                    for ($i = 0; $i < $qty; $i++) {
                        $labels .= product_label_html($product);
                    }
                }
            }
            $title = __('Product labels', 'tcc-label-printer');
            break;

        default:
            wp_die(esc_html__('Unknown label type.', 'tcc-label-printer'), '', array('back_link' => true));
    }

    if ($labels === '') {
        wp_die(esc_html__('Nothing to print for the selected items.', 'tcc-label-printer'), '', array('back_link' => true));
    }

    render_page($labels, $title);
}

/* -------------------------------------------------------------------------- */
/* Label templates                                                            */
/* -------------------------------------------------------------------------- */

/**
 * The TCC monogram, rendered as an inline outlined SVG so it prints crisply at
 * any size with no external image request. Three layered strokes give the
 * double-outline (outer edge / gap / inner line) look of the brand logo.
 */
function logo_svg()
{
    return '<svg xmlns="http://www.w3.org/2000/svg" id="a" viewBox="0 0 367.59 162.29"><defs><style>.b{fill:black;}</style></defs><path class="b" d="M341.43,109.51c-14.59,9.49-21.76,12.27-31.72,12.27-6.95,0-13.43-1.85-19.68-5.56-12.27-7.41-20.6-20.84-20.6-34.73,0-7.41,1.85-14.35,5.56-20.6,7.18-12.5,20.84-19.91,34.73-19.91,8.8,0,16.67,2.55,23.38,7.41,1.16,.69,2.55,1.62,4.17,3.24l3.47,2.55,15.51-18.29-2.55-2.55c-1.62-1.62-3.7-3.01-6.25-4.63-10.88-8.33-23.61-12.5-37.74-12.5-17.36,0-33.34,6.71-46.07,18.98-12.27,12.96-19.22,28.94-19.22,46.3s6.95,33.8,19.22,46.07c12.27,12.27,28.71,19.22,46.07,19.22,12.5,0,24.08-3.47,34.96-10.42l-4.63-6.95c-9.49,6.25-19.45,9.26-30.33,9.26-15.05,0-29.4-6.02-40.28-16.9-10.88-10.88-16.67-25.24-16.67-40.28s5.79-29.17,16.67-40.05c10.88-11.11,25.24-16.9,40.28-16.9,11.34,0,22.23,3.47,33.11,10.65l1.85,1.62-5.09,5.79c-.69-.23-1.16-.46-1.62-.93-8.57-5.79-18.06-8.8-28.25-8.8-9.03,0-17.13,2.08-24.31,6.25-14.59,8.57-24.31,25.47-24.31,42.37,0,8.1,2.32,16.21,6.71,23.85,9.03,15.51,25.47,25,41.9,25,10.88,0,19.68-3.24,32.88-11.58l12.96,19.22c-16.9,11.11-30.1,15.74-45.84,15.74-12.96,0-25-3.24-36.12-9.72-22.46-12.96-36.35-36.58-36.35-62.51,0-12.96,3.24-25,9.72-36.35,12.96-22.23,36.81-36.12,62.74-36.12,18.29,0,35.65,6.71,48.85,18.98l1.39,1.16,1.85,1.85,5.79-6.02-3.24-3.24c-14.82-13.2-34.26-20.84-54.64-20.84-14.59,0-28.01,3.47-40.28,10.65-24.54,14.12-40.52,41.21-40.52,69.92,0,14.12,3.7,27.55,11.11,40.05,14.59,25,40.75,40.75,69.69,40.75,18.29,0,33.57-5.79,54.18-19.91l3.24-2.08-21.99-33.11-3.7,2.32Zm-124.41,0c-14.59,9.49-21.76,12.27-31.72,12.27-6.95,0-13.43-1.85-19.68-5.56-12.27-7.41-20.61-20.84-20.61-34.73,0-7.41,1.85-14.35,5.56-20.6,7.18-12.5,20.84-19.91,34.73-19.91,8.8,0,16.67,2.55,23.38,7.41,1.16,.69,2.55,1.62,4.17,3.24l3.47,2.55,15.51-18.29-2.55-2.55c-1.62-1.62-3.7-3.01-6.25-4.63-10.88-8.33-23.61-12.5-37.74-12.5-17.36,0-33.34,6.71-46.07,18.98-12.27,12.96-19.22,28.94-19.22,46.3s6.95,33.8,19.22,46.07c12.27,12.27,28.71,19.22,46.07,19.22,12.5,0,24.08-3.47,34.96-10.42l-4.63-6.95c-9.49,6.25-19.45,9.26-30.33,9.26-15.05,0-29.4-6.02-40.28-16.9-10.88-10.88-16.67-25.24-16.67-40.28s5.79-29.17,16.67-40.05c10.88-11.11,25.24-16.9,40.28-16.9,11.34,0,22.23,3.47,33.11,10.65l1.85,1.62-5.09,5.79c-.69-.23-1.16-.46-1.62-.93-8.57-5.79-18.06-8.8-28.25-8.8-9.03,0-17.13,2.08-24.31,6.25-14.59,8.57-24.31,25.47-24.31,42.37,0,8.1,2.32,16.21,6.71,23.85,9.03,15.51,25.47,25,41.9,25,10.88,0,19.68-3.24,32.88-11.58l12.96,19.22c-16.9,11.11-30.1,15.74-45.84,15.74-12.96,0-25-3.24-36.12-9.72-22.46-12.96-36.35-36.58-36.35-62.51,0-12.96,3.24-25,9.72-36.35,12.96-22.23,36.81-36.12,62.74-36.12,18.29,0,35.65,6.71,48.85,18.98l1.39,1.16,1.85,1.85,5.79-6.02-3.24-3.24C225.12,8.57,205.67,.93,185.3,.93c-14.59,0-28.01,3.47-40.28,10.65-24.54,14.12-40.52,41.21-40.52,69.92,0,14.12,3.7,27.55,11.11,40.05,14.59,25,40.75,40.75,69.69,40.75,18.29,0,33.57-5.79,54.18-19.91l3.24-2.08-21.99-33.11-3.7,2.32ZM35.89,38.66H0v-8.33H44.22v123.4h23.15V45.84h8.33v116.45H35.89V38.66Zm15.51-8.33h55.33V8.33H8.33v7.18H98.86v8.33H0V0H115.06V38.66H59.73v108.35h-8.33V30.33h0Z"/></svg>';
}

/**
 * First product category name (falls back to the parent for variations).
 */
function first_category($product)
{
    $id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    $terms = get_the_terms($id, 'product_cat');
    if (is_array($terms) && !empty($terms)) {
        return $terms[0]->name;
    }
    return '';
}

/**
 * 40x20mm SKU label: product name + TCC logo on top, CODE-128 of the SKU in the
 * middle, category (left) and SKU (right) along the bottom.
 */
function product_label_html($product)
{
    $sku = $product->get_sku();
    if ($sku === '' && $product->is_type('variation')) {
        $parent = wc_get_product($product->get_parent_id());
        if ($parent) {
            $sku = $parent->get_sku();
        }
    }
    $name = $product->get_name();
    $category = first_category($product);
    $barcode = $sku !== '' ? $sku : (string) $product->get_id();
    $svg = Code128::svg($barcode);

    ob_start();
    ?>
    <div class="tcc-label tcc-label--product">
        <div class="tcc-label__top">
            <div class="tcc-label__name"><?php echo esc_html($name); ?></div>
            <div class="tcc-label__logo"><?php echo logo_svg(); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
        </div>
        <div class="tcc-label__barcode"><?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
        <div class="tcc-label__bottom">
            <span class="tcc-label__cat"><?php echo esc_html($category); ?></span>
            <span class="tcc-label__sku"><?php echo esc_html($sku); ?></span>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * 40x20mm order label: order number (top-left) + TCC logo (top-right),
 * CODE-128 of the order number in the middle, customer name (bottom-left) and
 * 2-char country code (bottom-right).
 */
function order_label_html($order)
{
    $number = $order->get_order_number();

    $name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
    if ($name === '') {
        $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    }

    $country = $order->get_shipping_country();
    if ($country === '') {
        $country = $order->get_billing_country();
    }

    $svg = Code128::svg($number);

    ob_start();
    ?>
    <div class="tcc-label tcc-label--order">
        <div class="tcc-label__top">
            <div class="tcc-label__ordernum">#<?php echo esc_html($number); ?></div>
            <div class="tcc-label__logo"><?php echo logo_svg(); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
        </div>
        <div class="tcc-label__barcode"><?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
        <div class="tcc-label__bottom">
            <span class="tcc-label__name"><?php echo esc_html($name); ?></span>
            <span class="tcc-label__country"><?php echo esc_html($country); ?></span>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Full print document: label CSS sized to the stock, an on-screen Print button,
 * and an auto window.print() on load.
 */
function render_page($labelsHtml, $title)
{
    nocache_headers();
    header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
    ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?php echo esc_html($title); ?></title>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #f1f1f1; }
        @page { size: <?php echo LABEL_WIDTH; ?> <?php echo LABEL_HEIGHT; ?>; margin: 0; }

        .tcc-lp-toolbar {
            text-align: center;
            padding: 14px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        }
        .tcc-lp-toolbar button {
            font-size: 14px;
            font-weight: 600;
            padding: 9px 20px;
            border: 0;
            border-radius: 6px;
            background: #2271b1;
            color: #fff;
            cursor: pointer;
        }

        .tcc-label {
            width: <?php echo LABEL_WIDTH; ?>;
            height: <?php echo LABEL_HEIGHT; ?>;
            padding: 1mm 1.5mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            background: #fff;
            color: #000;
            font-family: Arial, Helvetica, sans-serif;
            page-break-after: always;
            break-after: page;
        }

        .tcc-label__top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 1mm;
            line-height: 1.05;
        }
        .tcc-label__name {
            font-size: 5pt;
            font-weight: 600;
            max-height: 6mm;
            overflow: hidden;
        }
        .tcc-label__ordernum {
            font-size: 7pt;
            font-weight: 700;
        }
        .tcc-label__logo {
            flex: 0 0 auto;
            margin-left: 1mm;
        }
        .tcc-label__logo svg {
            display: block;
            height: 4.5mm;
            width: auto;
        }
        .tcc-label--order .tcc-label__logo svg { height: 5mm; }

        .tcc-label__barcode {
            flex: 1 1 auto;
            min-height: 0;
            margin: 0.5mm 0;
            display: flex;
            align-items: center;
        }
        .tcc-label__barcode svg {
            display: block;
            width: 100%;
            height: 100%;
        }

        .tcc-label__bottom {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 1mm;
            font-size: 6pt;
            font-weight: 700;
        }
        .tcc-label__bottom span { overflow: hidden; white-space: nowrap; }
        .tcc-label__country { text-transform: uppercase; flex: 0 0 auto; }

        @media screen {
            .tcc-label {
                margin: 4mm auto;
                box-shadow: 0 0 4px rgba(0, 0, 0, 0.3);
            }
        }
        @media print {
            html, body { background: #fff; }
            .no-print { display: none !important; }
            .tcc-label { margin: 0; }
        }
    </style>
</head>
<body>
    <div class="tcc-lp-toolbar no-print">
        <button type="button" onclick="window.print()"><?php esc_html_e('Print labels', 'tcc-label-printer'); ?></button>
    </div>
    <?php echo $labelsHtml; // phpcs:ignore WordPress.Security.EscapeOutput ?>
    <script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
    <?php
    exit;
}
