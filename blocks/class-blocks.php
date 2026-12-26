<?php

/**
 * Blocks Manager Class
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Class to manage blocks registration and functionality
 */
class WPGL_Blocks
{
	/**
	 * Initialize blocks
	 */
	public static function init()
	{
		// Skip block registration if Gutenberg is not available
		if (!function_exists('register_block_type')) {
			return;
		}

		// Register block category
		add_filter('block_categories_all', array(__CLASS__, 'register_block_category'), 10, 2);

		// Enqueue Checkout Blocks scripts and styles
		add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_checkout_scripts']);

		// Include block render functions
		self::include_render_functions();

		// Register blocks
		self::register_blocks();
	}

	/**
	 * Register custom block category
	 */
	public static function register_block_category($categories, $post)
	{
		return array_merge(
			$categories,
			array(
				array(
					'slug'  => 'sewpgens-loyalty',
					'title' => __('Points & Rewards', WPGENS_LOYALTY_TEXT_DOMAIN),
				),
			)
		);
	}

	/**
	 * Register all blocks
	 */
	private static function register_blocks()
	{
		// Register Loyalty Landing Page block
		register_block_type(
			WPGENS_LOYALTY_PLUGIN_PATH . 'blocks/build/loyalty-landing-page',
			array(
				'render_callback' => 'render_block_sewpgens_loyalty_landing_page',
			)
		);

		// Register Points Conversion Notice block
		// TODO: Not needed for now as we have a new points redemption form directly in the checkout page, keep it for future reference
		// register_block_type(
		// 	WPGENS_LOYALTY_PLUGIN_PATH . 'blocks/build/points-conversion-notice',
		// 	array(
		// 		'render_callback' => 'render_block_sewpgens_loyalty_points_conversion_notice',
		// 	)
		// );
	}

	/**
	 * Include render functions for blocks
	 */
	private static function include_render_functions()
	{
		// Include Loyalty Landing Page block render function
		require_once WPGENS_LOYALTY_PLUGIN_PATH . 'blocks/src/loyalty-landing-page/render.php';

		// Include Points Conversion Notice block render function
		// require_once WPGENS_LOYALTY_PLUGIN_PATH . 'blocks/src/points-conversion-notice/render.php';
	}

	/**
	 * Check if current page is using WooCommerce cart or checkout blocks
	 *
	 * @return bool Whether the current page uses cart or checkout blocks
	 */
	public static function is_using_cart_checkout_block()
	{
		global $post;

		// Allow developers to hijack the returning value
		$value_from_filter = apply_filters('sewpgens_loyalty_is_using_cart_checkout_block', null, $post);
		if (null !== $value_from_filter && is_bool($value_from_filter)) {
			return $value_from_filter;
		}

		// Bail early if post is not set.
		if (! $post instanceof \WP_Post) {
			return false;
		}

		// Check if the content is using regular cart and checkout block shortcode.
		if (has_shortcode($post->post_content, 'woocommerce_cart') || has_shortcode($post->post_content, 'woocommerce_checkout')) {
			return false;
		}

		// check if page using cart or checkout block.
		if (has_block('woocommerce/checkout') || has_block('woocommerce/cart')) {
			return true;
		}

		return false;
	}

	/**
	 * Enqueue Frontend Scripts and Styles
	 */
	public static function enqueue_checkout_scripts()
	{
		// Ensure WooCommerce is active
		if (!function_exists('WC')) {
			return;
		}

		// Test mode check - only admins can see in test mode
		if (class_exists('WPGL_Loyalty_Hooks') && WPGL_Loyalty_Hooks::is_test_mode_active() && !current_user_can('manage_options')) {
			return;
		}

		// Enqueue checkout blocks on checkout page
		if (is_checkout() &&  self::is_using_cart_checkout_block()) {
			// Get the WooCommerce Blocks assets handle
			$wc_blocks_registry = null;
			if (class_exists('Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry')) {
				$wc_blocks_registry = 'wc-blocks-registry';
			} else if (class_exists('Automattic\WooCommerce\Blocks\Registry\Container')) {
				$wc_blocks_registry = 'wc-blocks-data-registry';
			} else {
				$wc_blocks_registry = 'wc-blocks-vendors-scripts';
			}

			// Register block styles
			wp_enqueue_style(
				'sewpgens-loyalty-points-checkout-block-style',
				WPGENS_LOYALTY_PLUGIN_URL . 'assets/css/checkout-blocks.css',
				[],
				WPGENS_LOYALTY_VERSION
			);

			/**
			 * Allow developers to control if the points redemption block should be shown at checkout.
			 *
			 *
			 * @param bool $show Whether to show the points redemption block. Default true.
			 * @example add_filter('sewpgens_loyalty_show_points_redemption_block', '__return_false');
			 */
			$show_points_redemption_block = apply_filters('sewpgens_loyalty_show_points_redemption_block', true);

			// Only enqueue redemption block if the filter allows it
			if ($show_points_redemption_block) {
				// Register the built checkout block script
				wp_enqueue_script(
					'sewpgens-loyalty-points-checkout-block',
					WPGENS_LOYALTY_PLUGIN_URL . 'blocks/build/points-checkout-block/index.js',
					['wp-element', 'wp-i18n', 'wp-plugins', $wc_blocks_registry],
					WPGENS_LOYALTY_VERSION,
					true
				);
			}

			/**
			 * Allow developers to control if the points earning notice should be shown at checkout.
			 *
			 * The default follows showPointsEarningInCart, the same setting as the classic
			 * cart and checkout notice.
			 *
			 * @param bool $show Whether to show the points earning notice.
			 * @example add_filter('sewpgens_loyalty_show_points_earning_notice', '__return_false');
			 */
			$show_in_cart = class_exists('WPGL_Points_Core') && WPGL_Points_Core::get_branding()['showPointsEarningInCart'] === true;
			$show_points_earning_notice = apply_filters('sewpgens_loyalty_show_points_earning_notice', $show_in_cart);

			// Only enqueue earning notice if the filter allows it
			if ($show_points_earning_notice) {
				// Register the points earning notice block script
				wp_enqueue_script(
					'sewpgens-loyalty-points-earning-notice',
					WPGENS_LOYALTY_PLUGIN_URL . 'blocks/build/points-earning-notice/index.js',
					['wp-element', 'wp-i18n', 'wp-plugins', $wc_blocks_registry],
					WPGENS_LOYALTY_VERSION,
					true
				);
			}
		}
	}
}
