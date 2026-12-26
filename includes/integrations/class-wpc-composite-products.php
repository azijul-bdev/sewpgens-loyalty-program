<?php

/**
 * Integration with WPC Composite Products and WPC Product Bundles for WooCommerce
 *
 * Both plugins add the container product and each component as separate cart/order
 * lines and redistribute the price between them (container at its own price or 0,
 * components at their share after the composite/bundle discount). That pricing only
 * lives on the cart line, so calculating points from each product's catalog price
 * counts the container and the components at full price: roughly double the amount
 * paid. Points for these lines are therefore calculated from the price actually
 * charged on each line.
 */
class WPGL_Wpc_Composite_Products
{
    /**
     * Initialize the integration
     */
    public static function init()
    {
        if (!self::is_wpc_active()) {
            return;
        }

        add_filter('sewpgens_loyalty_item_unit_price', [__CLASS__, 'get_line_unit_price'], 10, 3);
    }

    /**
     * Check if WPC Composite Products or WPC Product Bundles is active
     */
    public static function is_wpc_active()
    {
        return defined('WOOCO_VERSION') || defined('WOOSB_VERSION');
    }

    /**
     * Use the price charged on the line for composite/bundle containers and their components.
     *
     * @param float|null $unit_price Current unit price (null = catalog price)
     * @param array|WC_Order_Item_Product $item Cart item array or order line item
     * @param string $context 'cart' or 'order'
     * @return float|null
     */
    public static function get_line_unit_price($unit_price, $item, $context)
    {
        if ($unit_price !== null || !self::is_wpc_line($item, $context)) {
            return $unit_price;
        }

        // The charged amount is stored on the cart line. The product object is loaded
        // from the catalog, and WooCommerce skips calculate_totals() when the session
        // already has totals, so the product price is still the catalog price here.
        if ($context === 'cart') {
            $quantity = isset($item['quantity']) ? (float) $item['quantity'] : 0;
            if (!is_array($item) || !isset($item['line_subtotal']) || $quantity <= 0) {
                return $unit_price;
            }

            $line_amount = (float) $item['line_subtotal'];
            if (get_option('woocommerce_tax_display_shop') === 'incl') {
                $line_amount += (float) ($item['line_subtotal_tax'] ?? 0);
            }

            return $line_amount / $quantity;
        }

        if (!($item instanceof WC_Order_Item_Product) || $item->get_quantity() <= 0) {
            return $unit_price;
        }

        // Line subtotal is the amount charged before coupons; coupons are handled by the
        // order-level discount ratio. Include tax when prices are displayed with tax, to
        // match wc_get_price_to_display() used for regular products.
        $line_amount = (float) $item->get_subtotal();
        if (get_option('woocommerce_tax_display_shop') === 'incl') {
            $line_amount += (float) $item->get_subtotal_tax();
        }

        return $line_amount / $item->get_quantity();
    }

    /**
     * Whether a cart/order line is a WPC composite/bundle container or one of its components.
     *
     * @param array|WC_Order_Item_Product $item
     * @param string $context 'cart' or 'order'
     * @return bool
     */
    private static function is_wpc_line($item, $context)
    {
        if ($context === 'cart') {
            return is_array($item) && (
                !empty($item['wooco_parent_id']) || !empty($item['wooco_ids']) ||
                !empty($item['woosb_parent_id']) || !empty($item['woosb_ids'])
            );
        }

        if (!($item instanceof WC_Order_Item_Product)) {
            return false;
        }

        // WPC Composite saves its keys without a leading underscore, WPC Bundles with one.
        foreach (['wooco_parent_id', 'wooco_ids', '_woosb_parent_id', '_woosb_ids'] as $key) {
            if ($item->get_meta($key, true) !== '') {
                return true;
            }
        }

        return false;
    }
}
