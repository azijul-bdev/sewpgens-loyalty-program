<?php

/**
 * Multi-currency integration for points calculation.
 *
 * Hooks into sewpgens_loyalty_base_currency_price to normalise a product price
 * (which WooCommerce has already converted to the shopper's currency) back to
 * the store's base currency before points are calculated.
 *
 * Supported plugins:
 *  - Aelia Currency Switcher
 *  - YayCurrency (free + Pro)
 *  - FOX / WOOCS – Currency Switcher
 *  - CURCY – WooCommerce Multi Currency (VillaTheme)
 *  - WCML – WooCommerce Multilingual & Multicurrency (WPML)
 *  - YITH WooCommerce Multi Currency Switcher
 */
class WPGL_Multicurrency
{
	public static function init()
	{
		add_filter('sewpgens_loyalty_base_currency_price', [__CLASS__, 'convert_to_base'], 10, 2);
	}

	/**
	 * Convert a display price back to the store's base currency.
	 *
	 * @param float       $price   Price in the shopper's active currency.
	 * @param WC_Product  $product Product object (unused here, available for custom hooks).
	 * @return float Price in the store's base currency.
	 */
	public static function convert_to_base($price, $product)
	{
		$base_currency   = get_option('woocommerce_currency');
		$active_currency = get_woocommerce_currency();

		// No conversion needed when the active currency is already the base.
		if ($active_currency === $base_currency) {
			return $price;
		}

		// ── Aelia Currency Switcher ──────────────────────────────────────────
		// Uses a universal filter: safe to call even when the plugin is absent
		// because WP returns the first arg unchanged when no hook is registered.
		if (class_exists('Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher')) {
			return (float) apply_filters('wc_aelia_cs_convert', $price, $active_currency, $base_currency);
		}

		// ── YayCurrency ──────────────────────────────────────────────────────
		if (class_exists('Yay_Currency\Helpers\YayCurrencyHelper')) {
			$currency = \Yay_Currency\Helpers\YayCurrencyHelper::detect_current_currency();

			if ($currency) {
				// Pro version exposes a dedicated revert filter.
				if (has_filter('yay_currency_revert_price')) {
					return (float) apply_filters('yay_currency_revert_price', $price, $currency);
				}

				// Free version fallback: divide by the exchange rate.
				$rate = floatval(is_array($currency) ? ($currency['rate'] ?? 1) : ($currency->rate ?? 1));
				if ($rate > 0 && $rate !== 1.0) {
					return $price / $rate;
				}
			}

			return $price;
		}

		// ── FOX / WOOCS – WooCommerce Currency Switcher ──────────────────────
		if (!empty($GLOBALS['WOOCS']) && is_object($GLOBALS['WOOCS'])) {
			/** @var WOOCS $WOOCS */
			$WOOCS     = $GLOBALS['WOOCS'];
			$currencies = $WOOCS->get_currencies();
			$current    = $WOOCS->current_currency;

			if (isset($currencies[$current]['rate'])) {
				$rate = floatval($currencies[$current]['rate']);
				if ($rate > 0 && $rate !== 1.0) {
					return $price / $rate;
				}
			}

			return $price;
		}

		// ── CURCY – WooCommerce Multi Currency (VillaTheme) ──────────────────
		if (class_exists('WOOMULTI_CURRENCY_Data')) {
			$wmc        = WOOMULTI_CURRENCY_Data::_get_ins_();
			$current    = $wmc->get_current_currency();
			$currencies = $wmc->get_list_currencies();

			if (isset($currencies[$current]['rate'])) {
				$rate = floatval($currencies[$current]['rate']);
				if ($rate > 0 && $rate !== 1.0) {
					return $price / $rate;
				}
			}

			return $price;
		}

		// ── WCML – WooCommerce Multilingual & Multicurrency (WPML) ───────────
		if (function_exists('wcml_is_multi_currency_on') && wcml_is_multi_currency_on()) {
			global $woocommerce_wpml;

			if (isset($woocommerce_wpml->multi_currency->prices)) {
				$mc       = $woocommerce_wpml->multi_currency;
				$currency = $mc->get_client_currency();

				// Reverse-convert the active-currency price back to base.
				if ($currency && $currency !== $base_currency) {
					return (float) $mc->prices->unconvert_price_amount($price, $currency);
				}
			}

			return $price;
		}

		// ── YITH WooCommerce Multi Currency Switcher ─────────────────────────
		// yith_wcmcs_convert_price() converts base→active by default; passing
		// explicit from/to reverses the active-currency price back to base,
		// applying the same rate + commission logic YITH uses on the frontend.
		if (function_exists('yith_wcmcs_convert_price') && function_exists('yith_wcmcs_get_current_currency_id')) {
			$active_id = yith_wcmcs_get_current_currency_id();

			if ($active_id && $active_id !== $base_currency) {
				return (float) yith_wcmcs_convert_price($price, array(
					'from' => $active_id,
					'to'   => $base_currency,
				));
			}

			return $price;
		}

		return $price;
	}
}
