<?php

/**
 * Handles enrollment/opt-in requirement for the loyalty program.
 *
 * When enabled, users must explicitly join the loyalty program before
 * they can earn points, redeem rewards, or access any loyalty features.
 * This is useful for GDPR compliance (EU stores) or as a general UX choice.
 *
 * The enrollment gate is upstream of all modules — when a user hasn't enrolled,
 * no personal data is processed (no rank calculations, no points tracking, etc.).
 */
class WPGL_Enrollment
{
	const USER_META_KEY = '_wpgl_enrolled';

	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}

		// Only register hooks if enrollment is required
		if (!self::is_enrollment_required()) {
			return;
		}

		// Gate loyalty program access for non-enrolled users
		add_filter('sewpgens_loyalty_user_can_participate', [__CLASS__, 'check_enrollment'], 5, 2);

		// Register AJAX handler for enrollment
		add_action('wp_ajax_sewpgens_loyalty_enroll', [__CLASS__, 'handle_enrollment_ajax']);
	}

	/**
	 * Check if enrollment requirement is enabled in settings
	 *
	 * Reads the option directly to avoid triggering translation loading too early
	 * (get_enrollment_settings() calls get_default_settings() which uses __()).
	 *
	 * @return bool
	 */
	public static function is_enrollment_required()
	{
		$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
		if (is_string($settings)) {
			$settings = json_decode($settings, true) ?: [];
		}

		return !empty($settings['requireEnrollment']);
	}

	/**
	 * Check if a user is enrolled in the loyalty program
	 *
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function is_user_enrolled($user_id)
	{
		if (!$user_id) {
			return false;
		}

		return get_user_meta($user_id, self::USER_META_KEY, true) === '1';
	}

	/**
	 * Enroll a user in the loyalty program
	 *
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function enroll_user($user_id)
	{
		if (!$user_id) {
			return false;
		}

		$result = update_user_meta($user_id, self::USER_META_KEY, '1');

		if ($result) {
			/**
			 * Fires when a user enrolls in the loyalty program.
			 *
			 * @param int $user_id The ID of the user who enrolled.
			 */
			do_action('sewpgens_loyalty_user_enrolled', $user_id);
		}

		return (bool) $result;
	}

	/**
	 * Remove a user's enrollment from the loyalty program
	 *
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function unenroll_user($user_id)
	{
		if (!$user_id) {
			return false;
		}

		return delete_user_meta($user_id, self::USER_META_KEY);
	}

	/**
	 * Filter callback: block non-enrolled users from participating
	 * Hooks into sewpgens_loyalty_user_can_participate at priority 5 (before role checks)
	 *
	 * @param bool $is_allowed Whether user is currently allowed
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function check_enrollment($is_allowed, $user_id)
	{
		if (!$is_allowed) {
			return false;
		}

		if (!$user_id) {
			return false;
		}

		return self::is_user_enrolled($user_id);
	}

	/**
	 * Check if the enrollment screen should be shown for the current user
	 * This is true when enrollment is required AND user is NOT enrolled
	 * (but is logged in and passes other checks like role restrictions)
	 *
	 * @param int $user_id User ID
	 * @return bool
	 */
	public static function should_show_enrollment_screen($user_id)
	{
		if (!self::is_enrollment_required()) {
			return false;
		}

		if (!$user_id) {
			return false;
		}

		if (self::is_user_enrolled($user_id)) {
			return false;
		}

		return true;
	}

	/**
	 * Get enrollment settings from the points settings
	 *
	 * @return array
	 */
	public static function get_enrollment_settings()
	{
		$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
		if (is_string($settings)) {
			$settings = json_decode($settings, true) ?: [];
		}

		$defaults = self::get_default_settings();

		return [
			'requireEnrollment' => !empty($settings['requireEnrollment']),
			'enrollmentHeading' => $settings['enrollmentHeading'] ?? $defaults['enrollmentHeading'],
			'enrollmentDescription' => $settings['enrollmentDescription'] ?? $defaults['enrollmentDescription'],
			'enrollmentButtonText' => $settings['enrollmentButtonText'] ?? $defaults['enrollmentButtonText'],
			'enrollmentPrivacyUrl' => $settings['enrollmentPrivacyUrl'] ?? $defaults['enrollmentPrivacyUrl'],
		];
	}

	/**
	 * Get default enrollment settings
	 *
	 * @return array
	 */
	public static function get_default_settings()
	{
		return [
			'requireEnrollment' => false,
			'enrollmentHeading' => __('Join our Loyalty Program', WPGENS_LOYALTY_TEXT_DOMAIN),
			'enrollmentDescription' => __('Earn points on every purchase, unlock exclusive ranks with special rewards, and refer friends for bonus discounts. Join now and start saving!', WPGENS_LOYALTY_TEXT_DOMAIN),
			'enrollmentButtonText' => __('Join Now', WPGENS_LOYALTY_TEXT_DOMAIN),
			'enrollmentPrivacyUrl' => '',
		];
	}

	/**
	 * Render the enrollment screen template
	 * Called from WPGL_Loyalty_Hooks when the enrollment screen should be shown
	 */
	public static function render_enrollment_screen()
	{
		WPGL_Template_Loader::get_template('points-page-enrollment.php');
	}

	/**
	 * Handle AJAX enrollment request
	 */
	public static function handle_enrollment_ajax()
	{
		$user_id = get_current_user_id();
		if (!$user_id) {
			wp_send_json_error([
				'message' => __('Please log in to join the loyalty program.', WPGENS_LOYALTY_TEXT_DOMAIN),
			]);
		}

		// Verify nonce
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'sewpgens_loyalty_enroll')) {
			wp_send_json_error([
				'message' => __('Security check failed. Please refresh the page and try again.', WPGENS_LOYALTY_TEXT_DOMAIN),
			]);
		}

		// Check if privacy consent is required and was given
		$enrollment_settings = self::get_enrollment_settings();
		if (!empty($enrollment_settings['enrollmentPrivacyUrl'])) {
			$privacy_consent = isset($_POST['privacy_consent']) ? sanitize_text_field(wp_unslash($_POST['privacy_consent'])) : '';
			if ($privacy_consent !== '1') {
				wp_send_json_error([
					'message' => __('Please accept the privacy policy to join the loyalty program.', WPGENS_LOYALTY_TEXT_DOMAIN),
				]);
			}
		}

		// Check if already enrolled
		if (self::is_user_enrolled($user_id)) {
			wp_send_json_success([
				'message' => __('You are already enrolled in the loyalty program.', WPGENS_LOYALTY_TEXT_DOMAIN),
			]);
		}

		// Enroll the user
		$result = self::enroll_user($user_id);

		if ($result) {
			wp_send_json_success();
		} else {
			wp_send_json_error([
				'message' => __('Something went wrong. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN),
			]);
		}
	}
}
