<?php

/**
 * Shortcodes handler class
 */
class WPGL_Shortcodes
{
	/**
	 * Initialize shortcodes
	 */
	public static function init()
	{
		// Register shortcodes
		add_shortcode('WPGENS_LOYALTY_PAGE', array(__CLASS__, 'render_points_page'));
		add_shortcode('WPGENS_POINTS_PAGE', array(__CLASS__, 'render_points_page'));
		add_shortcode('WPGENS_POINTS_CONVERSION', array(__CLASS__, 'render_points_conversion_notice'));
		add_shortcode('WPGENS_POINTS_EARNING', array(__CLASS__, 'render_points_earning_notice'));
		add_shortcode('WPGENS_PRODUCT_EARNING', array(__CLASS__, 'render_product_earning_notice'));
	}

	/**
	 * Render points page shortcode
	 * 
	 * @param array $atts Shortcode attributes
	 * @return string Rendered HTML
	 */
	public static function render_points_page($atts = array())
	{
		// Start output buffering
		ob_start();

		// Include appropriate template based on login status
		if (!is_user_logged_in()) {
			WPGL_Template_Loader::get_template('points-page-guest.php');
		} elseif (class_exists('WPGL_Enrollment') && WPGL_Enrollment::should_show_enrollment_screen(get_current_user_id())) {
			WPGL_Enrollment::render_enrollment_screen();
		} else {
			WPGL_Template_Loader::get_template('points-page.php');
		}

		// Return buffered content
		return ob_get_clean();
	}

	/**
	 * Render points conversion/redemption notice shortcode
	 * 
	 * Usage: [WPGENS_POINTS_CONVERSION]
	 * 
	 * For custom checkout pages (Elementor, Divi, etc.) where the default
	 * woocommerce_checkout_order_review hook doesn't fire.
	 * Requires an active WooCommerce cart to display.
	 * 
	 * @param array $atts Shortcode attributes
	 * @return string Rendered HTML
	 */
	public static function render_points_conversion_notice($atts = array())
	{
		// WooCommerce and cart must be available
		if (!function_exists('WC') || !WC()->cart) {
			return '';
		}

		// WPGL_Points_Checkout must be available (points program active)
		if (!class_exists('WPGL_Points_Checkout')) {
			return '';
		}

		ob_start();
		WPGL_Points_Checkout::display_points_conversion_notice();
		return ob_get_clean();
	}

	/**
	 * Render points earning notice shortcode
	 * 
	 * Usage: [WPGENS_POINTS_EARNING]
	 * 
	 * For custom checkout/cart pages (Elementor, Divi, etc.) where the default
	 * WooCommerce hooks don't fire.
	 * Requires an active WooCommerce cart to display.
	 * 
	 * @param array $atts Shortcode attributes
	 * @return string Rendered HTML
	 */
	public static function render_points_earning_notice($atts = array())
	{
		// WooCommerce and cart must be available
		if (!function_exists('WC') || !WC()->cart) {
			return '';
		}

		// WPGL_Points_Checkout must be available (points program active)
		if (!class_exists('WPGL_Points_Checkout')) {
			return '';
		}

		ob_start();
		WPGL_Points_Checkout::display_points_to_be_earned();
		return ob_get_clean();
	}

	/**
	 * Render points earning notice for a product page.
	 *
	 * Usage: [WPGENS_PRODUCT_EARNING] — uses the current product in the loop.
	 *        [WPGENS_PRODUCT_EARNING id="123"] — use a specific product ID.
	 *        [WPGENS_PRODUCT_EARNING layout="archive"] — the short shop/category message,
	 *        for page builders that render their own product loop.
	 *
	 * Respects the same {{points}}, {{points_label}}, {{product_price}} tokens
	 * and variable product logic as the built-in hook placement.
	 *
	 * @param array $atts Shortcode attributes
	 * @return string Rendered HTML
	 */
	public static function render_product_earning_notice($atts = array())
	{
		if (!function_exists('WC') || !class_exists('WPGL_Points_Products')) {
			return '';
		}

		// Role restriction check
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return '';
		}

		$atts = shortcode_atts(['id' => 0, 'layout' => 'single'], $atts, 'WPGENS_PRODUCT_EARNING');

		if (!empty($atts['id'])) {
			$product = wc_get_product(intval($atts['id']));
		} else {
			global $product;
		}

		if (!$product || !($product instanceof WC_Product)) {
			return '';
		}

		if ($atts['layout'] === 'archive') {
			return WPGL_Points_Products::get_archive_earning_html($product);
		}

		return WPGL_Points_Products::get_product_earning_html($product);
	}
}
