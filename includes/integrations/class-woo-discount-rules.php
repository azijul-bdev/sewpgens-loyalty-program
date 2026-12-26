<?php

defined('ABSPATH') || exit;

/**
 * Integration with Discount Rules for WooCommerce (Flycart, "Woo Discount Rules").
 *
 * Woo Discount Rules doesn't change the product's price. It shows the discounted price on
 * the product page and lowers the price on the cart line. Cart and order points already use
 * the line price, but product pages and archives read the product's price, so they showed
 * points for the full price during a sale. This asks Woo Discount Rules for the discounted
 * price of one unit instead.
 */
class WPGL_Woo_Discount_Rules
{
    const PRICE_FILTER = 'advanced_woo_discount_rules_get_product_discount_price_from_custom_price';

    public static function init()
    {
        add_filter('sewpgens_loyalty_product_price', [__CLASS__, 'get_discounted_price'], 10, 2);
    }

    /**
     * @param float      $price   Price shown for the product (wc_get_price_to_display())
     * @param WC_Product $product
     * @return float
     */
    public static function get_discounted_price($price, $product)
    {
        if (!has_filter(self::PRICE_FILTER) || !$product instanceof WC_Product) {
            return $price;
        }

        // Same call Woo Discount Rules uses for its own Facebook feed compatibility: one unit,
        // product price, outside the cart. Returns false when no rule applies.
        $discounted = apply_filters(self::PRICE_FILTER, false, $product, 1, 0, 'discounted_price', true, false);
        if ($discounted === false || !is_numeric($discounted)) {
            return $price;
        }

        // The discounted price is on the same basis as the product's own price, so add or
        // remove tax the same way as the price shown in the shop.
        return (float) wc_get_price_to_display($product, ['price' => (float) $discounted]);
    }
}
