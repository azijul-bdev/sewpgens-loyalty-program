<?php

/**
 * Integration with WooCommerce Product Add-ons
 *
 * Points are calculated from the price charged on each cart/order line. Product Add-ons
 * adds the price of the selected add-ons to that line, so add-ons would earn points too.
 * Lines on stores using Product Add-ons earn points on the product's own price instead,
 * the same in the cart and on the order.
 */
class WPGL_Product_Addons
{
    /**
     * Initialize the integration
     *
     * The filter is always registered and Product Add-ons is checked when it runs, because
     * depending on the version Product Add-ons defines its version constant and classes
     * after this plugin initializes.
     */
    public static function init()
    {
        add_filter('sewpgens_loyalty_item_unit_price', [__CLASS__, 'get_line_unit_price'], 10, 3);
    }

    /**
     * Check if WooCommerce Product Add-ons is active
     */
    public static function is_product_addons_active()
    {
        return defined('WC_PRODUCT_ADDONS_VERSION')
            || class_exists('WC_Product_Addons')
            || class_exists('WC_Product_Addons_Cart');
    }

    /**
     * Use the product's price without add-ons.
     *
     * Cart lines are only changed when they have add-ons. Order lines don't say reliably
     * which add-ons were chosen, so on stores with Product Add-ons every order line earns
     * on the product's own price, as it always has.
     *
     * @param float|null $unit_price Current unit price (null = price charged on the line)
     * @param array|WC_Order_Item_Product $item Cart item array or order line item
     * @param string $context 'cart' or 'order'
     * @return float|null
     */
    public static function get_line_unit_price($unit_price, $item, $context)
    {
        if ($unit_price !== null || !self::is_product_addons_active()) {
            return $unit_price;
        }

        if ($context === 'cart') {
            if (!is_array($item) || empty($item['addons'])) {
                return $unit_price;
            }
            $product_id = !empty($item['variation_id']) ? $item['variation_id'] : ($item['product_id'] ?? 0);
            // The product object on the cart line carries the price with add-ons, so read the
            // price from a fresh copy of the product.
            $product = $product_id ? wc_get_product($product_id) : null;
        } elseif ($context === 'order' && $item instanceof WC_Order_Item_Product) {
            $product = $item->get_product();
        } else {
            return $unit_price;
        }

        return $product ? (float) wc_get_price_to_display($product) : $unit_price;
    }
}
