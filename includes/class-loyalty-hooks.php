<?php

/**
 * Central hooks for loyalty program features that span multiple modules
 */
class WPGL_Loyalty_Hooks
{
	private static $instance = null;

	/**
	 * Initialize the class
	 */
	public static function init()
	{
		// Ensure WooCommerce is active
		if (!function_exists('WC')) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_hooks();
	}

	/**
	 * Register all WordPress hooks
	 */
	public static function register_hooks()
	{
		// My Account tab integration
		add_filter('woocommerce_account_menu_items', [__CLASS__, 'add_loyalty_points_endpoint']);
		add_action('init', [__CLASS__, 'add_loyalty_points_endpoint_hook']);
		// Register the endpoint with WooCommerce too, so WPML/WCML can translate its slug
		// and the My Account link uses the translated slug.
		add_filter('woocommerce_get_query_vars', [__CLASS__, 'add_loyalty_query_var'], 5);
		add_action('woocommerce_account_loyalty-program_endpoint', [__CLASS__, 'loyalty_points_content']);
	}

	/**
	 * Check if any loyalty module is active
	 */
	public static function is_any_module_active()
	{
		$points_active = class_exists('WPGL_Points_Core') && WPGL_Points_Core::is_active();
		$referrals_active = class_exists('WPGL_Referrals_Core') && WPGL_Referrals_Core::is_active();
		$ranks_active = class_exists('WPGL_Ranks_Core') && WPGL_Ranks_Core::is_active();

		return $points_active || $referrals_active || $ranks_active;
	}

	/**
	 * Check if global test mode is active
	 */
	public static function is_test_mode_active()
	{
		// Use the global test mode setting from Points
		return get_option(WPGL_Points_Settings::OPTION_TEST_MODE, '0') === '1';
	}

	/**
	 * Add loyalty points endpoint to My Account menu
	 */
	public static function add_loyalty_points_endpoint($items)
	{
		// Only show if at least one module is active
		if (!self::is_any_module_active()) {
			return $items;
		}

		// Check if any active module is in test mode
		if (self::is_test_mode_active() && !current_user_can('manage_options')) {
			return $items;
		}

		// When enrollment is required, always show the tab (so users can discover & join).
		// The enrollment screen will be rendered inside the page content instead.
		$enrollment_required = class_exists('WPGL_Enrollment') && WPGL_Enrollment::is_enrollment_required();

		if (!$enrollment_required) {
			// Check role restriction - always check so custom filters can run
			if (!WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
				return $items;
			}
		}

		// Allow filtering whether to show loyalty points tab
		$show_loyalty_tab = apply_filters('sewpgens_loyalty_show_loyalty_points_tab', true, get_current_user_id());
		if (!$show_loyalty_tab) {
			return $items;
		}

		$logout = false;
		if (isset($items['customer-logout'])) {
			$logout = $items['customer-logout'];
			unset($items['customer-logout']);
		}

		// Allow filtering the menu item title
		$menu_title = apply_filters('sewpgens_loyalty_menu_title', __('Loyalty Program', WPGENS_LOYALTY_TEXT_DOMAIN));
		$items['loyalty-program'] = $menu_title;

		if ($logout) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Register loyalty points endpoint for My Account
	 */
	public static function add_loyalty_points_endpoint_hook()
	{
		add_rewrite_endpoint('loyalty-program', EP_PAGES);
	}

	/**
	 * Add the Loyalty Program endpoint to WooCommerce's My Account query vars.
	 *
	 * WooCommerce then builds the menu link from this query var and maps the slug back to
	 * the endpoint, which is what WPML/WCML translates. Without it, a translated slug
	 * (e.g. /mon-compte/programme-de-fidelite/) and the English link didn't match and
	 * the page returned a 404.
	 *
	 * @param array $query_vars Query vars keyed by endpoint
	 * @return array
	 */
	public static function add_loyalty_query_var($query_vars)
	{
		if (is_array($query_vars) && empty($query_vars['loyalty-program'])) {
			$query_vars['loyalty-program'] = 'loyalty-program';
		}

		return $query_vars;
	}

	/**
	 * Display loyalty points content in My Account
	 */
	public static function loyalty_points_content()
	{
		// Check if any active module is in test mode
		if (self::is_test_mode_active() && !current_user_can('manage_options')) {
			echo '<div class="woocommerce-info">';
			echo esc_html__('This feature is only available to administrators in test mode.', WPGENS_LOYALTY_TEXT_DOMAIN);
			echo '</div>';
			return;
		}

		// Check enrollment requirement BEFORE role/participation checks.
		// When enrollment is required and user hasn't enrolled, show the enrollment
		// screen instead of the "not available" message. This lets users discover
		// and join the program. No personal data is processed until they enroll.
		if (class_exists('WPGL_Enrollment') && WPGL_Enrollment::should_show_enrollment_screen(get_current_user_id())) {
			WPGL_Enrollment::render_enrollment_screen();
			return;
		}

		// Check role restriction - always check so custom filters can run
		// Allow access if referrals module is active (user may have referral rewards)
		$referrals_active = class_exists('WPGL_Referrals_Core') && WPGL_Referrals_Core::is_active();
		if (!WPGL_Points_Roles::user_is_allowed(get_current_user_id()) && !$referrals_active) {
			echo '<div class="woocommerce-info">';
			echo esc_html__('Sorry, the loyalty program is not available for your account. Please contact support if you believe this is an error.', WPGENS_LOYALTY_TEXT_DOMAIN);
			echo '</div>';
			return;
		}

		// Allow filtering whether to show loyalty points content
		$show_loyalty_content = apply_filters('sewpgens_loyalty_show_loyalty_points_content', true, get_current_user_id());
		if (!$show_loyalty_content) {
			echo '<div class="woocommerce-info">';
			echo esc_html__('Sorry, the loyalty program is not available for your account. Please contact support if you believe this is an error.', WPGENS_LOYALTY_TEXT_DOMAIN);
			echo '</div>';
			return;
		}

		WPGL_Template_Loader::get_template('myaccount-loyalty-points.php');
	}
}

