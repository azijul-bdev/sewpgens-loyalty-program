<?php

/**
 * Points Expiry functionality
 *
 * @package Seative\Loyalty
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * WPGL_Points_Expiry class
 */
class WPGL_Points_Expiry
{
	/**
	 * User meta key for last activity date
	 */
	const LAST_ACTIVITY_META_KEY = '_sewpgens_loyalty_last_activity_date';

	/**
	 * User meta key for warning email sent flag
	 */
	const WARNING_EMAIL_SENT_META_KEY = '_sewpgens_loyalty_expiry_warning_sent';

	/**
	 * Initialize the class
	 */
	public static function init()
	{
		// Register hooks
		self::register_hooks();
	}

	/**
	 * Register hooks for points expiration
	 */
	public static function register_hooks()
	{
		// Track user activity when points are updated (always track regardless of expiration settings)
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'track_user_activity'], 10, 5);

		// Send warning emails before points expire (only runs if expiration is enabled)
		add_action('sewpgens_loyalty_daily_cron', [__CLASS__, 'send_expiry_warning_emails']);

		// Process points expiration via cron (only runs if expiration is enabled)
		add_action('sewpgens_loyalty_daily_cron', [__CLASS__, 'process_points_expiration']);
	}

	/**
	 * Track user activity when points are updated
	 *
	 * @param int    $user_id      User ID
	 * @param int    $new_balance  New points balance
	 * @param int    $points_delta Points added or deducted
	 * @param string $type         Activity type (EARN, DEDUCT, EXPIRE)
	 * @param string $source       Source of points
	 */
	public static function track_user_activity($user_id, $new_balance, $points_delta, $type, $source)
	{
		// Skip tracking for expiration events to avoid circular logic
		if ($type === WPGL_Points_Activity_Type::EXPIRE) {
			return;
		}

		// Only update last activity date - expiry is calculated dynamically
		$current_time = current_time('mysql');
		update_user_meta($user_id, self::LAST_ACTIVITY_META_KEY, $current_time);

		// Reset warning email flag if expiration is enabled
		if (self::is_expiration_enabled()) {
			delete_user_meta($user_id, self::WARNING_EMAIL_SENT_META_KEY);
		}

		WPGL_Logger::points(sprintf(
			'Updated last activity for user #%d: %s',
			$user_id,
			$current_time
		));
	}



	/**
	 * Check if points expiration is enabled
	 *
	 * @return bool True if enabled, false otherwise
	 */
	public static function is_expiration_enabled()
	{
		return WPGL_Points_Core::is_expiration_enabled();
	}

	/**
	 * Get expiration period in days
	 *
	 * @return int Expiration period in days
	 */
	public static function get_expiration_period()
	{
		return WPGL_Points_Core::get_expiration_period();
	}

	/**
	 * Process points expiration
	 *
	 * This method is called via daily cron job
	 */
	public static function process_points_expiration()
	{
		// Check if points expiration is enabled
		if (!self::is_expiration_enabled()) {
			WPGL_Logger::points('Points expiration is disabled. Skipping expiration process.');
			return;
		}

		// Get expiration period in days
		$expiration_period = self::get_expiration_period();
		if (empty($expiration_period) || $expiration_period <= 0) {
			WPGL_Logger::points('Invalid expiration period. Skipping expiration process.');
			return;
		}

		// Get users with expired points based on last activity
		$users_with_expired_points = self::get_users_with_expired_points($expiration_period);

		if (empty($users_with_expired_points)) {
			WPGL_Logger::points('No users with expired points found.');
			return;
		}

		WPGL_Logger::points('Found ' . count($users_with_expired_points) . ' users with expired points.');

		// Process each user with expired points
		foreach ($users_with_expired_points as $user) {
			// Get current points balance
			$current_balance = WPGL_Database::get_user_points($user->user_id);

			// Skip if balance is already zero
			if ($current_balance <= 0) {
				continue;
			}

			// Expire all points
			$result = WPGL_Database::update_user_points(
				$user->user_id,
				-1 * abs($current_balance), // Negative value to deduct all points
				WPGL_Points_Activity_Type::EXPIRE,
				WPGL_Points_Source_Type::POINTS_EXPIRED,
				null,
				sprintf(
					/* translators: %d: Number of days of inactivity */
					__('Points expired due to %d days of inactivity', WPGENS_LOYALTY_TEXT_DOMAIN),
					$expiration_period
				)
			);

			if (is_wp_error($result)) {
				WPGL_Logger::points('Error expiring points: ' . $result->get_error_message());
			} else {
				WPGL_Logger::points(sprintf(
					'Expired all %d points for user #%d due to inactivity',
					$current_balance,
					$user->user_id
				));

				// Fire action for custom notifications
				do_action('sewpgens_loyalty_points_expired', $user->user_id, $current_balance, $expiration_period);

				// Reset warning email sent flag
				delete_user_meta($user->user_id, self::WARNING_EMAIL_SENT_META_KEY);
			}
		}
	}

	/**
	 * Get users with expired points based on last activity
	 *
	 * @param int $expiration_period Expiration period in days
	 * @return array Array of user objects with expired points
	 */
	private static function get_users_with_expired_points($expiration_period)
	{
		global $wpdb;

		// Direct query is used for performance with large user bases
		// Caching is not beneficial as this runs infrequently via cron and data changes regularly
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value as last_activity
				FROM {$wpdb->usermeta}
				WHERE meta_key = %s
				AND meta_value < DATE_SUB(NOW(), INTERVAL %d DAY)",
				self::LAST_ACTIVITY_META_KEY,
				$expiration_period
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Send expiry warning emails
	 *
	 * This method is called via daily cron job.
	 * Warning emails are sent 30 days before expiration.
	 */
	public static function send_expiry_warning_emails()
	{
		// Check if points expiration is enabled
		if (!self::is_expiration_enabled()) {
			return;
		}

		// Check if the expiry warning email is enabled in email settings
		$email_settings = WPGL_Emails::get_settings();
		if (
			!isset($email_settings['pointsExpiryWarning']) ||
			(isset($email_settings['pointsExpiryWarning']['enabled']) && !$email_settings['pointsExpiryWarning']['enabled'])
		) {
			WPGL_Logger::points('Expiry warning email is disabled in email settings. Skipping.');
			return;
		}

		// Get warning period in days (default: 30 days before expiry)
		$warning_period = apply_filters('sewpgens_loyalty_expiry_warning_days', 30);

		// Get expiration period from settings
		$expiration_period = self::get_expiration_period();
		if (empty($expiration_period) || $expiration_period <= 0) {
			$expiration_period = 365; // Default to 1 year if no valid period is set
		}

		// Get users approaching expiry based on last activity
		$users_approaching_expiry = self::get_users_approaching_expiry($expiration_period, $warning_period);

		if (empty($users_approaching_expiry)) {
			WPGL_Logger::points(sprintf(
				'No users approaching expiry. Warning period: %d days for %d day expiration period',
				$warning_period,
				$expiration_period
			));
			return;
		}

		WPGL_Logger::points(sprintf(
			'Found %d users approaching points expiry. Warning period: %d days for %d day expiration period',
			count($users_approaching_expiry),
			$warning_period,
			$expiration_period
		));

		// Process each user approaching expiry
		foreach ($users_approaching_expiry as $user) {
			// Check if warning email already sent
			$warning_sent = get_user_meta($user->user_id, self::WARNING_EMAIL_SENT_META_KEY, true);

			if ($warning_sent) {
				continue;
			}

			// Get current points balance
			$current_balance = WPGL_Database::get_user_points($user->user_id);

			// Skip if balance is zero
			if ($current_balance <= 0) {
				continue;
			}

			// Calculate expiry date dynamically from last activity
			$expiry_date = gmdate('Y-m-d H:i:s', strtotime($user->last_activity . " +{$expiration_period} days"));

			// Send warning email
			$email_sent = self::send_expiry_warning_email($user->user_id, $current_balance, $expiry_date);

			if ($email_sent) {
				// Mark warning email as sent
				update_user_meta($user->user_id, self::WARNING_EMAIL_SENT_META_KEY, '1');

				WPGL_Logger::points(sprintf(
					'Sent expiry warning email to user #%d with %d points expiring on %s',
					$user->user_id,
					$current_balance,
					$expiry_date
				));
			}
		}
	}

	/**
	 * Get users approaching points expiry based on last activity
	 *
	 * @param int $expiration_period Expiration period in days
	 * @param int $warning_period Warning period in days before expiry
	 * @return array Array of user objects approaching expiry
	 */
	private static function get_users_approaching_expiry($expiration_period, $warning_period)
	{
		global $wpdb;

		// Calculate warning cutoff: if expiry is 365 days and warning is 30 days,
		// warn users whose last activity was 335+ days ago (but less than 365)
		$warning_cutoff = $expiration_period - $warning_period;

		// Direct query is used for performance with large user bases
		// Caching is not beneficial as this runs infrequently via cron and data changes regularly
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value as last_activity
				FROM {$wpdb->usermeta}
				WHERE meta_key = %s
				AND meta_value < DATE_SUB(NOW(), INTERVAL %d DAY)
				AND meta_value >= DATE_SUB(NOW(), INTERVAL %d DAY)",
				self::LAST_ACTIVITY_META_KEY,
				$warning_cutoff,
				$expiration_period
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Send expiry warning email
	 *
	 * @param int    $user_id        User ID
	 * @param int    $points_balance Points balance
	 * @param string $expiry_date    Expiry date in MySQL format
	 * @return bool True if email sent, false otherwise
	 */
	private static function send_expiry_warning_email($user_id, $points_balance, $expiry_date)
	{
		$user = get_userdata($user_id);
		if (!$user) {
			return false;
		}

		do_action('sewpgens_loyalty_before_send_email', 'pointsExpiryWarning', (int) $user_id);
		try {
			$email_settings = WPGL_Emails::get_settings();
			if (!isset($email_settings['pointsExpiryWarning']) || empty($email_settings['pointsExpiryWarning']['template'])) {
				return false;
			}

			// Check if email is enabled
			if (isset($email_settings['pointsExpiryWarning']['enabled']) && !$email_settings['pointsExpiryWarning']['enabled']) {
				return false;
			}

			$data = array(
				'user_name' => $user->display_name,
				'points_balance' => $points_balance,
				'store_name' => get_bloginfo('name'),
				'expiry_date' => date_i18n(get_option('date_format'), strtotime($expiry_date)),
				'expiration_period' => self::get_expiration_period(),
				'store_url' => get_home_url(),
			);

			return WPGL_HTML_Email::send_email($user->user_email, $email_settings['pointsExpiryWarning'], $data);
		} finally {
			do_action('sewpgens_loyalty_after_send_email', 'pointsExpiryWarning', (int) $user_id);
		}
	}


}