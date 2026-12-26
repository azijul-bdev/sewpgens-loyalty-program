<?php

/**
 * Handles user role restrictions for the points program
 *
 * Simple role-based access control - similar to test mode.
 */
class WPGL_Points_Roles
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_backend_validation();
	}

	/**
	 * Register backend validation hooks (security layer)
	 * These prevent actual transactions even if UI is bypassed
	 */
	private static function register_backend_validation()
	{
		// Backend security validation
		add_filter('sewpgens_loyalty_can_redeem_points', [__CLASS__, 'validate_redeem_security'], 5, 2);
		add_filter('sewpgens_loyalty_can_apply_points_at_checkout', [__CLASS__, 'validate_checkout_security'], 5, 2);
		add_filter('sewpgens_loyalty_should_allow_points_for_user', [__CLASS__, 'validate_earning_security'], 5, 2);

		// JS enqueuing filters (for block checkout)
		add_filter('sewpgens_loyalty_show_points_earning_notice', [__CLASS__, 'check_js_earning_notice'], 5);
		add_filter('sewpgens_loyalty_show_points_redemption_block', [__CLASS__, 'check_js_redemption_block'], 5);
	}

	/**
	 * Block JS: Prevent enqueuing earning notice script for restricted users
	 */
	public static function check_js_earning_notice($should_show)
	{
		if (!$should_show || !is_user_logged_in()) {
			return $should_show;
		}

		// Always check so custom filters can run
		if (!self::user_is_allowed(get_current_user_id())) {
			return false;
		}

		return $should_show;
	}

	/**
	 * Block JS: Prevent enqueuing redemption block script for restricted users
	 */
	public static function check_js_redemption_block($should_show)
	{
		if (!$should_show || !is_user_logged_in()) {
			return $should_show;
		}

		// Always check so custom filters can run
		if (!self::user_is_allowed(get_current_user_id())) {
			return false;
		}

		return $should_show;
	}

	/**
	 * Security: Prevent redemption if user not allowed
	 */
	public static function validate_redeem_security($can_redeem, $user_id)
	{
		if (is_wp_error($can_redeem)) {
			return $can_redeem;
		}

		// Always check so custom filters can run
		if (!self::user_is_allowed($user_id)) {
			return new WP_Error('role_not_allowed', __('You are not eligible to redeem points.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		return $can_redeem;
	}

	/**
	 * Security: Prevent checkout points application if user not allowed
	 */
	public static function validate_checkout_security($can_apply, $user_id)
	{
		if (is_wp_error($can_apply)) {
			return $can_apply;
		}

		// Always check so custom filters can run
		if (!self::user_is_allowed($user_id)) {
			return new WP_Error('role_not_allowed', __('You are not eligible to use points at checkout.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		return $can_apply;
	}

	/**
	 * Security: Prevent earning points if user not allowed
	 */
	public static function validate_earning_security($should_allow, $user_id)
	{
		if (!$should_allow) {
			return $should_allow;
		}

		// Always check so custom filters can run
		if (!self::user_is_allowed($user_id)) {
			return false;
		}

		return $should_allow;
	}

	/**
	 * Check if user is allowed to access loyalty program
	 * Simple check - like test mode but for roles
	 *
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function user_is_allowed($user_id)
	{
		if (!$user_id) {
			return false;
		}

		$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
		if (is_string($settings)) {
			$settings = json_decode($settings, true) ?: array();
		}

		$allowed_roles = isset($settings['allowedRoles']) ? $settings['allowedRoles'] : array();

		// Default: if no roles specified, allow all users
		$is_allowed = true;

		// If roles are configured, check user's role
		if (!empty($allowed_roles)) {
			$user = get_userdata($user_id);
			if (!$user) {
				return false;
			}

			// Check if user has any of the allowed roles
			$is_allowed = false;
			foreach ($allowed_roles as $allowed_role) {
				if (in_array($allowed_role, $user->roles)) {
					$is_allowed = true;
					break;
				}
			}
		}

		/**
		 * Filter to override role restriction check.
		 *
		 * This is the single filter to control all loyalty program access.
		 * Return true to allow, false to block.
		 *
		 * @param bool $is_allowed Whether user is allowed (based on role settings)
		 * @param int  $user_id User ID being checked
		 *
		 * @example Allow users with 3+ orders regardless of role:
		 * add_filter('sewpgens_loyalty_user_can_participate', function($is_allowed, $user_id) {
		 *     return wc_get_customer_order_count($user_id) >= 3;
		 * }, 20, 2);
		 */
		return apply_filters('sewpgens_loyalty_user_can_participate', $is_allowed, $user_id);
	}

	/**
	 * Check if role restriction is active (like is_test_mode_active)
	 */
	public static function is_role_restriction_active()
	{
		$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
		if (is_string($settings)) {
			$settings = json_decode($settings, true) ?: array();
		}

		$allowed_roles = isset($settings['allowedRoles']) ? $settings['allowedRoles'] : array();
		return !empty($allowed_roles); // Active if roles are set
	}
}
