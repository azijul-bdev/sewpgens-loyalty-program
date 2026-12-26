<?php

class WPGL_Referrals_Core implements WPGL_Module
{
	private static $instance = null;

	public static function init()
	{
		// Initialize admin order meta box regardless of module active state
		// So admins can always see referral status and eligibility info
		if (is_admin()) {
			WPGL_Referral_Admin_Order::init();
			add_action('admin_notices', [WPGL_Referral_Admin_Order::class, 'display_admin_notices']);
		}

		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}

		WPGL_Container::register('referrals', function () {
			return self::$instance;
		});

		// Hook into WooCommerce order processing for referral tracking
		add_action('woocommerce_order_status_changed', [__CLASS__, 'process_referral_order'], 10, 4);

		// Add referral tracking to frontend
		add_action('wp_footer', [__CLASS__, 'add_referral_tracking_script']);

		// Order meta hooks for saving referral data
		add_action('woocommerce_checkout_update_order_meta', [__CLASS__, 'save_referral_order_meta']);
		add_action('woocommerce_store_api_checkout_update_order_meta', [__CLASS__, 'save_referral_order_meta_block']);

		// Thank you page hook for cookie cleanup
		add_action('woocommerce_thankyou', [__CLASS__, 'cleanup_referral_cookie']);

		// Auto-apply referral coupons - multiple hooks to ensure it works in all scenarios
		add_action('woocommerce_before_cart', [__CLASS__, 'auto_apply_referral_coupons']);
		add_action('woocommerce_before_checkout_form', [__CLASS__, 'auto_apply_referral_coupons']);
		add_action('woocommerce_add_to_cart', [__CLASS__, 'auto_apply_referral_coupons']);
		add_action('woocommerce_cart_loaded_from_session', [__CLASS__, 'auto_apply_referral_coupons']);

		// Validate referral eligibility during checkout
		add_action('woocommerce_checkout_update_order_review', [__CLASS__, 'validate_referral_eligibility']);

		// Block checkout validation
		add_action('woocommerce_store_api_cart_errors', [__CLASS__, 'validate_block_checkout_coupons'], 10, 1);

		// Handle virtual coupon validation
		add_filter('woocommerce_get_shop_coupon_data', [__CLASS__, 'get_virtual_coupon_data'], 10, 2);


		// Customize coupon display to hide actual coupon codes
		add_filter('woocommerce_cart_totals_coupon_label', [__CLASS__, 'customize_coupon_display'], 10, 2);
		add_filter('woocommerce_cart_coupon_code', [__CLASS__, 'customize_coupon_display'], 10, 2);

		// Add referral tab to product pages
		add_filter('woocommerce_product_tabs', [__CLASS__, 'add_referral_product_tab']);
		add_action('woocommerce_product_tab_content_sewpgens_referral', [__CLASS__, 'referral_product_tab_content']);

		// Generate referral codes on user registration
		add_action('user_register', [__CLASS__, 'generate_referral_code_on_registration']);

		// Allow virtual referral coupons to work with individual_use coupons
		add_filter('woocommerce_apply_with_individual_use_coupon', [__CLASS__, 'allow_referral_with_individual_use'], 10, 4);
		add_filter('woocommerce_apply_individual_use_coupon', [__CLASS__, 'keep_referral_when_individual_use_applied'], 10, 3);

		// Fix virtual referral coupons during order recalculation.
		// WooCommerce's recalculate_coupons() bypasses woocommerce_get_shop_coupon_data
		// because it uses wc_get_coupon_id_by_code() which returns 0 for virtual coupons,
		// then reconstructs a temporary coupon from (wrong) metadata, defaulting to fixed_cart.
		add_filter('woocommerce_order_recalculate_coupons_coupon_object', [__CLASS__, 'fix_virtual_coupon_on_order_recalculate'], 10, 4);

		// Store virtual coupon data on the order after coupon is applied, so it persists
		// beyond transient expiry for future order recalculations.
		add_action('woocommerce_order_applied_coupon', [__CLASS__, 'store_virtual_coupon_data_on_order'], 10, 2);
	}



	public static function is_active()
	{
		return get_option(WPGL_Referrals_Settings::OPTION_PROGRAM_ACTIVE, '0') === '1';
	}

	public static function get_settings()
	{
		$settings = get_option(WPGL_Referrals_Settings::OPTION_REFERRALS_SETTINGS, '{}');
		if (is_array($settings)) {
			return wp_parse_args($settings, WPGL_Referrals_Settings::get_default_settings());
		}
		return wp_parse_args(json_decode($settings, true), WPGL_Referrals_Settings::get_default_settings());
	}

	public static function get_advocate_reward()
	{
		$reward = get_option(WPGL_Referrals_Settings::OPTION_ADVOCATE_REWARD, '{}');
		if (is_array($reward)) {
			return wp_parse_args($reward, WPGL_Referrals_Settings::get_default_advocate_reward());
		}
		return wp_parse_args(json_decode($reward, true), WPGL_Referrals_Settings::get_default_advocate_reward());
	}

	public static function get_friend_reward()
	{
		$reward = get_option(WPGL_Referrals_Settings::OPTION_FRIEND_REWARD, '{}');
		if (is_array($reward)) {
			return wp_parse_args($reward, WPGL_Referrals_Settings::get_default_friend_reward());
		}
		return wp_parse_args(json_decode($reward, true), WPGL_Referrals_Settings::get_default_friend_reward());
	}





	/**
	 * Generate referral code when user registers
	 */
	public static function generate_referral_code_on_registration($user_id)
	{
		// Generate referral code for new user
		WPGL_Referral_Codes::generate_referral_code($user_id);

		// Process registration-based advocate reward if a referral cookie is present
		self::process_registration_based_advocate_reward($user_id);
	}

	/**
	 * Award advocate coupon when referred friend registers (registration_based reward type)
	 */
	private static function process_registration_based_advocate_reward($user_id)
	{
		// Check if referral cookie exists
		if (!isset($_COOKIE['sewpgens_referral'])) {
			return;
		}

		$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);

		if (!$referrer_id || $referrer_id === $user_id) {
			return;
		}

		// Only process if advocate reward type is registration_based
		$advocate_reward = self::get_advocate_reward();
		if ($advocate_reward['active'] !== '1' || $advocate_reward['type'] !== 'registration_based') {
			return;
		}

		// Check if this user was already referred by someone else
		$existing_referrer = get_user_meta($user_id, '_sewpgens_referred_by_user_id', true);
		if ($existing_referrer) {
			return;
		}

		// Prevent duplicate reward — check if advocate already rewarded for this registration
		$already_rewarded = get_user_meta($user_id, '_sewpgens_registration_advocate_rewarded', true);
		if ($already_rewarded) {
			return;
		}

		// Save referral info on the friend
		self::save_user_referral_info($user_id, $referrer_id, $referral_code);

		// Create coupon for advocate
		$coupon_code = self::create_referral_coupon($advocate_reward['settings'], 'advocate', $referrer_id);

		// Award points if referral earning action is enabled
		self::award_referral_points($referrer_id, null);

		// Mark as rewarded
		update_user_meta($user_id, '_sewpgens_registration_advocate_rewarded', '1');

		WPGL_Logger::debug('Registration-based advocate reward processed', [
			'friend_user_id' => $user_id,
			'referrer_id' => $referrer_id,
			'referral_code' => $referral_code,
			'coupon_code' => $coupon_code ?: 'none',
		]);
	}

	/**
	 * Process order for referral rewards
	 */
	public static function process_referral_order($order_id, $old_status, $new_status, $order)
	{
		// Only process completed orders
		if ($new_status !== 'completed') {
			return;
		}

		$customer_id = $order->get_user_id();

		// First check if this order has direct referral data (first-time referral)
		$referral_code = $order->get_meta('_sewpgens_referral_code');
		$referrer_id = $order->get_meta('_sewpgens_referrer_id');

		if ($referral_code && $referrer_id) {
			// Process first-time referral
			self::process_first_time_referral($order, $referrer_id, $referral_code);
		}

		// Then check for ongoing advocate rewards from user meta
		if ($customer_id) {
			self::process_ongoing_advocate_rewards($order, $customer_id);
		}
	}

	/**
	 * Process first-time referral rewards
	 */
	private static function process_first_time_referral($order, $referrer_id, $referral_code)
	{
		$customer_id = $order->get_user_id();

		// HPOS/timing fix: order may have customer_id=0 even when user exists
		// (e.g. account created during checkout but order not linked in HPOS)
		if (!$customer_id) {
			$billing_email = $order->get_billing_email();
			if (!empty($billing_email)) {
				$user = get_user_by('email', $billing_email);
				if ($user) {
					$customer_id = $user->ID;
					WPGL_Logger::debug('Referral: resolved order customer from billing email', [
						'order_id' => $order->get_id(),
						'billing_email' => $billing_email,
						'resolved_user_id' => $customer_id
					]);
				}
			}
		}

		if (!$referrer_id || intval($referrer_id) === intval($customer_id)) {
			return; // Invalid referrer or self-referral
		}

		// Check if already processed
		$processed = $order->get_meta('_sewpgens_referral_processed');
		if ($processed) {
			return;
		}

		// System Rule: Reward friends only once (even if they are using different referral links)
		// If the friend (customer) was already referred by someone, skip all rewards
		if ($customer_id) {
			$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
			if ($existing_referrer && intval($existing_referrer) !== intval($referrer_id)) {
				WPGL_Logger::debug('Referral skipped: friend was already referred by a different advocate', [
					'order_id' => $order->get_id(),
					'customer_id' => $customer_id,
					'current_referrer' => $referrer_id,
					'existing_referrer' => $existing_referrer
				]);
				$order->update_meta_data('_sewpgens_referral_processed', 'skipped_already_referred');
				$order->save();
				return;
			}
		}

		// System Rule: Reward advocates only for new customers without previous orders
		// Check if the friend (customer) has any previous completed orders
		if ($customer_id && self::customer_has_previous_orders($customer_id, $order->get_id())) {
			WPGL_Logger::debug('Referral skipped: friend has previous orders (not a new customer)', [
				'order_id' => $order->get_id(),
				'customer_id' => $customer_id,
				'referrer_id' => $referrer_id
			]);
			// Still process friend reward (they earned it), but skip advocate reward
			self::process_friend_reward($order, $referrer_id);
			$order->update_meta_data('_sewpgens_referral_processed', '1');
			$order->save();
			return;
		}

		// Process friend reward
		self::process_friend_reward($order, $referrer_id);

		// Process advocate reward
		self::process_advocate_reward($order, $referrer_id);

		// Save referral info to user meta (may not have been saved during checkout
		// if the order had customer_id=0 at that time)
		if ($customer_id) {
			self::save_user_referral_info($customer_id, $referrer_id, $referral_code);
		}

		// Mark as processed only after both rewards have been processed
		$order->update_meta_data('_sewpgens_referral_processed', '1');
		$order->save();
	}

	/**
	 * Check if a customer has previous completed orders (excluding the current one)
	 * Used for "Reward advocates only for new customers without previous orders" system rule
	 *
	 * @param int $customer_id The customer user ID
	 * @param int $exclude_order_id The current order ID to exclude
	 * @return bool True if customer has previous orders
	 */
	private static function customer_has_previous_orders($customer_id, $exclude_order_id)
	{
		$previous_orders = wc_get_orders([
			'customer_id' => $customer_id,
			'status' => ['wc-completed'],
			'exclude' => [$exclude_order_id],
			'limit' => 1,
			'return' => 'ids',
		]);

		return !empty($previous_orders);
	}

	/**
	 * Process ongoing advocate rewards for users who were previously referred
	 */
	private static function process_ongoing_advocate_rewards($order, $customer_id)
	{
		// Skip if this order has first-time referral data (prevent double rewards)
		$referral_code = $order->get_meta('_sewpgens_referral_code');
		if ($referral_code) {
			return; // This is a first-time referral, skip ongoing processing
		}

		// Get who referred this user
		$referrer_id = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
		if (!$referrer_id) {
			return; // User was not referred
		}

		// Check filter early for optimization (defaults to skip)
		if (self::should_skip_ongoing_reward($customer_id, $referrer_id, $order)) {
			return;
		}

		// Check if this order was already processed for ongoing rewards
		$ongoing_processed = $order->get_meta('_sewpgens_ongoing_referral_processed');
		if ($ongoing_processed) {
			return;
		}

		// Process ongoing advocate reward
		self::process_ongoing_advocate_reward($order, $referrer_id, $customer_id);

		// Mark as processed
		$order->update_meta_data('_sewpgens_ongoing_referral_processed', '1');
		$order->save();
	}

	/**
	 * Check if ongoing reward should be skipped
	 *
	 * @param int $customer_id The customer who made the order (referred user)
	 * @param int $referrer_id The advocate who will receive the reward
	 * @param WC_Order $order The order being processed
	 * @return bool True to skip the reward, false to allow it
	 */
	private static function should_skip_ongoing_reward($customer_id, $referrer_id, $order)
	{
		/**
		 * Filter to determine if ongoing advocate reward should be skipped
		 *
		 * @param bool $skip_reward Whether to skip the reward (default: true)
		 * @param int $customer_id The customer who made the order (referred user)
		 * @param int $referrer_id The advocate who will receive the reward
		 * @param WC_Order $order The order being processed
		 *
		 * @return bool True to skip the reward, false to allow it
		 */
		return apply_filters('sewpgens_loyalty_skip_ongoing_advocate_reward', true, $customer_id, $referrer_id, $order);
	}

	/**
	 * Get referral statistics for a user
	 *
	 * @param int $user_id User ID
	 * @return array Array with 'total_referrals' and 'total_points' keys
	 */
	public static function get_user_referral_stats($user_id)
	{
		global $wpdb;

		// Count successful referrals (completed orders where this user is the referrer)
		$total_referrals = $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key = '_sewpgens_referrer_id'
			AND pm.meta_value = %d
			AND p.post_type = 'shop_order'
			AND p.post_status = 'wc-completed'",
			$user_id
		));

		// Get total points earned from referrals
		$total_points = 0;
		if (class_exists('WPGL_Database')) {
			$points_table = $wpdb->prefix . WPGL_Database::$table_prefix . 'loyalty_points_log';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from $wpdb->prefix and a constant
			$table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$points_table}'") === $points_table;

			if ($table_exists) {
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from $wpdb->prefix and a constant
				$total_points = $wpdb->get_var($wpdb->prepare(
					"SELECT SUM(points)
					FROM {$points_table}
					WHERE user_id = %d
					AND source = %s
					AND type = %s
					AND points > 0",
					$user_id,
					WPGL_Points_Source_Type::REFER_FRIEND,
					WPGL_Points_Activity_Type::EARN
				));
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				$total_points = $total_points ? intval($total_points) : 0;
			}
		}

		return array(
			'total_referrals' => intval($total_referrals),
			'total_points' => $total_points
		);
	}

	/**
	 * Get detailed referral history for a user
	 *
	 * @param int $user_id User ID
	 * @param int $limit Number of referrals to return (default: 10)
	 * @return array Array of referral data
	 */
	public static function get_user_referral_history($user_id, $limit = 10)
	{
		global $wpdb;

		$referrals = $wpdb->get_results($wpdb->prepare(
			"SELECT p.ID as order_id,
				p.post_date as referral_date,
				pm1.meta_value as referral_code,
				pm2.meta_value as customer_id
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			LEFT JOIN {$wpdb->postmeta} pm1 ON pm.post_id = pm1.post_id AND pm1.meta_key = '_sewpgens_referral_code'
			LEFT JOIN {$wpdb->postmeta} pm2 ON pm.post_id = pm2.post_id AND pm2.meta_key = '_customer_user'
			WHERE pm.meta_key = '_sewpgens_referrer_id'
			AND pm.meta_value = %d
			AND p.post_type = 'shop_order'
			AND p.post_status = 'wc-completed'
			ORDER BY p.post_date DESC
			LIMIT %d",
			$user_id,
			$limit
		));

		// Enrich with user data and points earned
		foreach ($referrals as &$referral) {
			if ($referral->customer_id) {
				$user = get_user_by('id', $referral->customer_id);
				$referral->customer_name = $user ? $user->display_name : 'Unknown';
			} else {
				$referral->customer_name = 'Guest';
			}

			// Get points earned from this specific referral
			if (class_exists('WPGL_Database')) {
				global $wpdb;
				$points_table = $wpdb->prefix . WPGL_Database::$table_prefix . 'loyalty_points_log';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from $wpdb->prefix and a constant
				$table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$points_table}'") === $points_table;

				if ($table_exists) {
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from $wpdb->prefix and a constant
					$points = $wpdb->get_var($wpdb->prepare(
						"SELECT points
						FROM {$points_table}
						WHERE user_id = %d
						AND source = %s
						AND reference_id = %d
						AND type = %s
						LIMIT 1",
						$user_id,
						WPGL_Points_Source_Type::REFER_FRIEND,
						$referral->order_id,
						WPGL_Points_Activity_Type::EARN
					));
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

					$referral->points_earned = $points ? intval($points) : 0;
				} else {
					$referral->points_earned = 0;
				}
			} else {
				$referral->points_earned = 0;
			}
		}

		return $referrals;
	}

	/**
	 * Check if referral earning action is enabled and award points
	 *
	 * @param int $user_id User ID to award points to
	 * @param WC_Order $order The order for calculating percentage-based points
	 * @return bool True if points were awarded, false if not
	 */
	private static function award_referral_points($user_id, $order)
	{
		// Check if points system is active
		if (!class_exists('WPGL_Points_Core')) {
			return false;
		}

		// Get earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();

		// Find referral action
		$referral_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::REFER_FRIEND && $action['enabled'];
		});

		if (empty($referral_action)) {
			return false; // No enabled referral action
		}

		$action = reset($referral_action);

		// Support percent-based points
		if (!empty($action['referFriendIsPercent']) && $action['referFriendIsPercent'] && $order) {
			$order_total = method_exists($order, 'get_total') ? $order->get_total() : 0;
			$points = intval(round(($action['points'] / 100) * $order_total));
		} else {
			$points = $action['points'];
		}

		// Add points
		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			$points,
			WPGL_Points_Activity_Type::EARN,
			WPGL_Points_Source_Type::REFER_FRIEND,
			$order ? $order->get_id() : null,
			'Referral reward'
		);

		WPGL_Logger::debug('Referral points awarded', [
			'user_id' => $user_id,
			'points' => $points,
			'order_id' => $order ? $order->get_id() : null,
			'is_percentage' => !empty($action['referFriendIsPercent'])
		]);

		return true;
	}

	/**
	 * Process ongoing advocate reward (points only)
	 */
	private static function process_ongoing_advocate_reward($order, $referrer_id, $customer_id)
	{
		// Award points (if referral earning action is enabled)
		if (self::award_referral_points($referrer_id, $order)) {
			// Increment reward counter
			$reward_count = get_user_meta($customer_id, '_sewpgens_advocate_rewards_received', true) ?: 0;
			update_user_meta($customer_id, '_sewpgens_advocate_rewards_received', $reward_count + 1);

			WPGL_Logger::debug('Ongoing advocate reward processed as points', [
				'order_id' => $order->get_id(),
				'customer_id' => $customer_id,
				'referrer_id' => $referrer_id
			]);
		}
	}



	/**
	 * Process friend reward (for the person who used the referral link)
	 */
	private static function process_friend_reward($order, $referrer_id)
	{
		$friend_reward = self::get_friend_reward();
		if ($friend_reward['active'] !== '1') {
			return;
		}

		// Only process if friend reward type is 'post_purchase' (after purchase)
		// 'first_purchase' type rewards are handled during checkout auto-apply
		if ($friend_reward['type'] !== 'post_purchase') {
			return;
		}

		$customer_id = $order->get_user_id();
		$billing_email = $order->get_billing_email();

		if (!$customer_id && empty($billing_email)) {
			WPGL_Logger::debug('Friend post-purchase reward skipped: no user account or billing email', [
				'order_id' => $order->get_id()
			]);
			return;
		}

		// Create coupon — coupon service resolves email from user_id or uses billing_email for guests
		$coupon_code = self::create_referral_coupon(
			$friend_reward['settings'],
			'friend',
			$customer_id,
			!$customer_id ? $billing_email : ''
		);

		if ($coupon_code) {
			WPGL_Logger::debug('Friend post-purchase coupon created', [
				'coupon_code' => $coupon_code,
				'customer_id' => $customer_id,
				'order_id' => $order->get_id()
			]);

			WPGL_Emails::send_reward_redeemed_email(
				$customer_id,
				__('Referral Reward', WPGENS_LOYALTY_TEXT_DOMAIN),
				0,
				$coupon_code,
				class_exists('WPGL_Database') && $customer_id ? WPGL_Database::get_user_points($customer_id) : 0,
				!$customer_id ? $billing_email : '',
				!$customer_id ? $order->get_formatted_billing_full_name() : ''
			);
		}
	}

	/**
	 * Process advocate reward (for the person who shared the referral link)
	 */
	private static function process_advocate_reward($order, $referrer_id)
	{
		// Award points if referral earning action is enabled (independent of coupon settings)
		$points_awarded = self::award_referral_points($referrer_id, $order);
		if ($points_awarded) {
			WPGL_Logger::debug('Advocate reward points awarded', [
				'referrer_id' => $referrer_id,
				'order_id' => $order->get_id()
			]);
		}

		// Check advocate reward settings for coupon creation
		$advocate_reward = self::get_advocate_reward();
		if ($advocate_reward['active'] !== '1') {
			return; // Skip coupon creation but points were already processed
		}

		// Only process coupon if advocate reward type is 'order_based' (after purchase)
		if ($advocate_reward['type'] !== 'order_based') {
			return;
		}

		// Create coupon for advocate (the referrer)
		$coupon_code = self::create_referral_coupon($advocate_reward['settings'], 'advocate', $referrer_id);
		if ($coupon_code) {
			// Notify advocate about their reward
			// Implementation for notification
		}
	}

	/**
	 * Create a referral coupon using the coupon service
	 *
	 * @param array $settings Reward settings
	 * @param string $type Reward type ('friend' or 'advocate')
	 * @param int $user_id User ID (0 for guests)
	 * @param string $email Optional email for guest coupon restriction
	 */
	/**
	 * Referral reward type labels for translation extraction.
	 * These are used dynamically via __($type, WPGENS_LOYALTY_TEXT_DOMAIN).
	 */
	private static function get_reward_type_labels()
	{
		return [
			'friend'   => __('friend', WPGENS_LOYALTY_TEXT_DOMAIN),
			'advocate' => __('advocate', WPGENS_LOYALTY_TEXT_DOMAIN),
		];
	}

	private static function create_referral_coupon($settings, $type, $user_id = 0, $email = '')
	{
		$discount_type = $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT;

		WPGL_Logger::debug('Creating permanent referral coupon', [
			'settings' => $settings,
			'discount_type' => $discount_type,
			'type' => $type,
			'user_id' => $user_id,
			'email' => $email
		]);

		// Handle usage limit - check usageLimit first (new), then numUses (legacy), default to 1
		// 0 means unlimited
		$usage_limit = isset($settings['usageLimit']) ? intval($settings['usageLimit']) :
			(!empty($settings['numUses']) ? intval($settings['numUses']) : 1);
		if ($usage_limit === 0) {
			$usage_limit = null; // null = unlimited in WooCommerce
		}

		$labels = self::get_reward_type_labels();
		$type_label = isset($labels[$type]) ? $labels[$type] : $type;

		$coupon_args = [
			/* translators: %s: type of referral reward (e.g. "Friend", "Advocate") */
			'description' => sprintf(__('Referral reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), ucfirst($type_label)),
			'discount_type' => $discount_type,
			'amount' => floatval($settings['amount'] ?? 0),
			'user_id' => $user_id,
			'email' => $email,
			'date_expires' => !empty($settings['duration']) ? strtotime('+' . intval($settings['duration']) . ' days') : null,
			'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
			'free_shipping' => !empty($settings['freeShipping']),
			'usage_limit' => $usage_limit,
			'usage_limit_per_user' => $usage_limit,
			'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
			'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
			'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
			'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
			'prefix' => $settings['prefix'] ?? '',
			'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
			'loyalty_meta' => [
				'_loyalty_source' => 'referral',
				'_referral_type' => $type,
			],
		];

		$coupon = WPGL_Coupon_Service::create_coupon($coupon_args);

		if (is_wp_error($coupon)) {
			WPGL_Logger::debug('Failed to create referral coupon', [
				'error' => $coupon->get_error_message(),
				'type' => $type,
				'user_id' => $user_id,
			]);
			return false;
		}

		if (!$coupon || !method_exists($coupon, 'get_code')) {
			WPGL_Logger::debug('Invalid coupon object returned', [
				'type' => $type,
				'user_id' => $user_id,
			]);
			return false;
		}

		return $coupon->get_code();
	}

	/**
	 * Add referral tracking script to frontend
	 */
	public static function add_referral_tracking_script()
	{
		if (is_admin()) {
			return;
		}

		$settings = self::get_settings();
		$cookie_duration = $settings['general']['cookieTime'] ?: 30; // Default 30 days

		?>
		<script type="text/javascript">
		(function() {
			// Get referral code from URL
			const urlParams = new URLSearchParams(window.location.search);
			const refCode = urlParams.get('raf');

			if (refCode) {
				// Set cookie via JavaScript - works with all caching
				const cookieDuration = <?php echo intval($cookie_duration); ?>;
				const expiryDate = new Date();
				expiryDate.setTime(expiryDate.getTime() + (cookieDuration * 24 * 60 * 60 * 1000));

				document.cookie = 'sewpgens_referral=' + encodeURIComponent(refCode) +
					'; expires=' + expiryDate.toUTCString() +
					'; path=/';

				console.log('Referral code stored:', refCode);
			}
		})();
		</script>
		<?php
	}





	/**
	 * Save referral data to order meta (classic checkout)
	 */
	public static function save_referral_order_meta($order_id)
	{
		$referral_code = null;
		$referrer_id = null;

		// First try cookie
		if (isset($_COOKIE['sewpgens_referral'])) {
			$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
			$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);
		}

		// Fallback: Check applied coupons
		if (!$referrer_id && function_exists('WC') && WC()->cart) {
			$applied_coupons = WC()->cart->get_applied_coupons();
			foreach ($applied_coupons as $coupon) {
				// Check if it's a prefixed virtual referral coupon
				if (strpos($coupon, self::COUPON_PREFIX) === 0) {
					$stored_data = get_transient('loyalty_coupon_' . $coupon);
					if ($stored_data && isset($stored_data['referrer_id'])) {
						$referrer_id = $stored_data['referrer_id'];
						$referral_code = $coupon;
						break;
					}
				}
				// Check if coupon has transient data (from URL auto-apply)
				$stored_data = get_transient('loyalty_coupon_' . $coupon);
				if ($stored_data && isset($stored_data['referrer_id'])) {
					$referrer_id = $stored_data['referrer_id'];
					$referral_code = $coupon;
					break;
				}
				// Check if it's a referral code directly
				$potential_referrer = WPGL_Referral_Codes::get_user_by_referral_code($coupon);
				if ($potential_referrer) {
					$referrer_id = $potential_referrer;
					$referral_code = $coupon;
					break;
				}
			}
		}

		if ($referrer_id && $referral_code) {
			$order = wc_get_order($order_id);
			if ($order) {
				$customer_id = $order->get_user_id();

				// Check if this user was already referred by a DIFFERENT referrer (prevent hijacking)
				if ($customer_id) {
					$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
					if ($existing_referrer && (int) $existing_referrer !== (int) $referrer_id) {
						setcookie('sewpgens_referral', '', time() - 3600, '/');
						WPGL_Logger::debug('Classic checkout: Skipping referral data - user already referred by different user', [
							'order_id' => $order_id,
							'customer_id' => $customer_id,
							'existing_referrer' => $existing_referrer,
							'current_referrer' => $referrer_id
						]);
						return;
					}
				}

				$order->update_meta_data('_sewpgens_referral_code', $referral_code);
				$order->update_meta_data('_sewpgens_referrer_id', $referrer_id);
				$order->update_meta_data('_sewpgens_raf_id', $referral_code); // For compatibility with old plugin
				$order->save();

				// Save referral info to user meta for future orders
				self::save_user_referral_info($order->get_user_id(), $referrer_id, $referral_code);

				WPGL_Logger::debug('Classic checkout: Referral data saved to order', [
					'order_id' => $order_id,
					'referral_code' => $referral_code,
					'referrer_id' => $referrer_id
				]);
			}
		}
	}

	/**
	 * Save referral data to order meta (block checkout)
	 */
	public static function save_referral_order_meta_block($order)
	{
		$referral_code = null;
		$referrer_id = null;

		// First try cookie
		if (isset($_COOKIE['sewpgens_referral'])) {
			$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
			$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);
		}

		// Fallback: Check applied coupons
		if (!$referrer_id && function_exists('WC') && WC()->cart) {
			$applied_coupons = WC()->cart->get_applied_coupons();
			foreach ($applied_coupons as $coupon) {
				// Check if it's a prefixed virtual referral coupon
				if (strpos($coupon, self::COUPON_PREFIX) === 0) {
					$stored_data = get_transient('loyalty_coupon_' . $coupon);
					if ($stored_data && isset($stored_data['referrer_id'])) {
						$referrer_id = $stored_data['referrer_id'];
						$referral_code = $coupon;
						break;
					}
				}
				// Check if coupon has transient data (from URL auto-apply)
				$stored_data = get_transient('loyalty_coupon_' . $coupon);
				if ($stored_data && isset($stored_data['referrer_id'])) {
					$referrer_id = $stored_data['referrer_id'];
					$referral_code = $coupon;
					break;
				}
				// Check if it's a referral code directly
				$potential_referrer = WPGL_Referral_Codes::get_user_by_referral_code($coupon);
				if ($potential_referrer) {
					$referrer_id = $potential_referrer;
					$referral_code = $coupon;
					break;
				}
			}
		}

		if ($referrer_id && $referral_code) {
			$customer_id = $order->get_user_id();

			// Check if this user was already referred by a DIFFERENT referrer (prevent hijacking)
			if ($customer_id) {
				$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
				if ($existing_referrer && (int) $existing_referrer !== (int) $referrer_id) {
					setcookie('sewpgens_referral', '', time() - 3600, '/');
					WPGL_Logger::debug('Block checkout: Skipping referral data - user already referred by different user', [
						'order_id' => $order->get_id(),
						'customer_id' => $customer_id,
						'existing_referrer' => $existing_referrer,
						'current_referrer' => $referrer_id
					]);
					return;
				}
			}

			$order->update_meta_data('_sewpgens_referral_code', $referral_code);
			$order->update_meta_data('_sewpgens_referrer_id', $referrer_id);
			$order->update_meta_data('_sewpgens_raf_id', $referral_code); // For compatibility with old plugin

			// Save referral info to user meta for future orders
			self::save_user_referral_info($order->get_user_id(), $referrer_id, $referral_code);

			WPGL_Logger::debug('Block checkout: Referral data saved to order', [
				'order_id' => $order->get_id(),
				'referral_code' => $referral_code,
				'referrer_id' => $referrer_id
			]);
		}
	}

	/**
	 * Save referral information to user meta for future order processing
	 */
	private static function save_user_referral_info($user_id, $referrer_id, $referral_code)
	{
		if (!$user_id || !$referrer_id) {
			return;
		}

		// Only save if user doesn't already have referral info (first referral wins)
		$existing_referrer = get_user_meta($user_id, '_sewpgens_referred_by_user_id', true);
		if ($existing_referrer) {
			return;
		}

		// Save who referred this user
		update_user_meta($user_id, '_sewpgens_referred_by_user_id', $referrer_id);
		update_user_meta($user_id, '_sewpgens_referred_by_code', $referral_code);
		update_user_meta($user_id, '_sewpgens_referral_date', current_time('timestamp'));

		WPGL_Logger::debug('User referral info saved', [
			'user_id' => $user_id,
			'referrer_id' => $referrer_id,
			'referral_code' => $referral_code
		]);
	}

	/**
	 * Clean up referral cookie on thank you page
	 */
	public static function cleanup_referral_cookie($order_id)
	{
		if (!isset($_COOKIE['sewpgens_referral'])) {
			return;
		}

		$order = wc_get_order($order_id);
		$settings = self::get_settings();

		// Always delete cookie if this order has referral data (first referral completed)
		// to prevent the same referral code from being applied to future orders
		if ($order && $order->get_meta('_sewpgens_referral_code')) {
			setcookie('sewpgens_referral', '', time() - 3600, '/');
			return;
		}

		// Also respect the general deleteCookieAfterPurchase setting
		if (!empty($settings['general']['deleteCookieAfterPurchase'])) {
			setcookie('sewpgens_referral', '', time() - 3600, '/');
		}
	}

	/**
	 * Auto-apply referral coupons
	 * Based on the working implementation from sewpgens-refer-a-friend-premium
	 */
	public static function auto_apply_referral_coupons()
	{
		// Check if WooCommerce cart is available and has items
		if (!function_exists('WC') || !WC()->cart || WC()->cart->cart_contents_count < 1) {
			return;
		}

		if (!isset($_COOKIE['sewpgens_referral'])) {
			return;
		}

		$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);

		if (!$referrer_id) {
			return;
		}

		// Prevent self-referral
		if (get_current_user_id() === intval($referrer_id)) {
			return;
		}

		// Get friend reward settings
		$friend_reward = self::get_friend_reward();

		if ($friend_reward['active'] !== '1') {
			return;
		}

		// Auto-apply coupons for first_purchase type rewards only
		if ($friend_reward['type'] !== 'first_purchase') {
			return;
		}

		// Check if this referral code is already applied as a coupon
		if (WC()->cart->has_discount($referral_code)) {
			return; // Already applied, no action needed
		}

		// Check if any other referral coupons are already applied
		$applied_coupons = WC()->cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon) {
			// Check for prefixed virtual coupons or other referral codes with transients
			if (strpos($coupon, self::COUPON_PREFIX) === 0 || get_transient('loyalty_coupon_' . $coupon)) {
				return; // Another referral coupon already applied
			}
		}

		// Create the virtual coupon data (transient) for this referral code
		$coupon_code = self::get_or_create_friend_coupon_from_referral($referral_code, $referrer_id);

		if (!$coupon_code) {
			return;
		}

		// Apply the coupon using add_discount (same as old plugin)
		$result = WC()->cart->add_discount($coupon_code);

		if ($result) {
			WPGL_Logger::debug('Auto-apply: Referral coupon applied successfully', [
				'referral_code' => $referral_code,
				'referrer_id' => $referrer_id
			]);
		}
	}

	/**
	 * Validate referral eligibility during checkout
	 */
	public static function validate_referral_eligibility()
	{
		// Always clean up any duplicate virtual referral coupons first
		self::ensure_single_referral_coupon();

		if (!isset($_COOKIE['sewpgens_referral'])) {
			return;
		}

		$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);
		$customer_id = get_current_user_id();

		// Check for self-referral
		if (intval($referrer_id) === intval($customer_id)) {
			// Remove any virtual referral coupons (but keep earned reward coupons)
			self::remove_virtual_referral_coupons();

			// Clear invalid referral cookie
			setcookie('sewpgens_referral', '', time() - 3600, '/');

			WPGL_Logger::debug('Self-referral detected and removed', [
				'referral_code' => $referral_code,
				'user_id' => $customer_id
			]);
			return;
		}

		// Additional validation checks can be added here
		// (minimum order amount, fraud detection, etc.)

		// Check fraud detection
		if (WPGL_Referral_Fraud::is_referral_fraudulent($referrer_id, $referral_code)) {
			self::remove_virtual_referral_coupons();
			setcookie('sewpgens_referral', '', time() - 3600, '/');

			WPGL_Logger::debug('Fraudulent referral detected and removed', [
				'referral_code' => $referral_code,
				'user_id' => $customer_id,
				'referrer_id' => $referrer_id
			]);
		}
	}

	/**
	 * Validate referral coupons for block-based checkout
	 *
	 * @param WP_Error $errors
	 */
	public static function validate_block_checkout_coupons($errors)
	{
		if (!isset($_COOKIE['sewpgens_referral'])) {
			return;
		}

		$referral_code = sanitize_text_field(wp_unslash($_COOKIE['sewpgens_referral']));
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_code);
		$customer_id = get_current_user_id();

		if (!$referrer_id) {
			return;
		}

		// Check for self-referral
		if (intval($referrer_id) === intval($customer_id)) {
			self::remove_virtual_referral_coupons();
			setcookie('sewpgens_referral', '', time() - 3600, '/');

			$errors->add(
				'sewpgens_referral_error',
				__('You cannot use your own referral code.', WPGENS_LOYALTY_TEXT_DOMAIN)
			);

			WPGL_Logger::debug('Block checkout: Self-referral detected and removed', [
				'referral_code' => $referral_code,
				'user_id' => $customer_id
			]);
			return;
		}

		// Check fraud detection
		if (WPGL_Referral_Fraud::is_referral_fraudulent($referrer_id, $referral_code)) {
			self::remove_virtual_referral_coupons();
			setcookie('sewpgens_referral', '', time() - 3600, '/');

			$errors->add(
				'sewpgens_referral_error',
				__('This referral code is not valid.', WPGENS_LOYALTY_TEXT_DOMAIN)
			);

			WPGL_Logger::debug('Block checkout: Fraudulent referral detected and removed', [
				'referral_code' => $referral_code,
				'user_id' => $customer_id,
				'referrer_id' => $referrer_id
			]);
			return;
		}

		// Ensure only one referral coupon is applied
		self::ensure_single_referral_coupon();

		// Prevent multiple referral coupons in block checkout
		if (WC()->cart->has_discount() && count(WC()->cart->get_applied_coupons()) > 1) {
			$coupons = WC()->cart->get_applied_coupons();
			$referral_coupon_count = 0;

			foreach ($coupons as $coupon) {
				$is_referral = (strpos($coupon, self::COUPON_PREFIX) === 0) ||
							   get_transient('loyalty_coupon_' . $coupon) ||
							   WPGL_Referral_Codes::get_user_by_referral_code($coupon);

				if ($is_referral) {
					$referral_coupon_count++;
					if ($referral_coupon_count > 1) {
						WC()->cart->remove_coupon($coupon);
						$errors->add(
							'sewpgens_referral_error',
							__('Only one referral code can be used per order.', WPGENS_LOYALTY_TEXT_DOMAIN)
						);
					}
				}
			}
		}
	}

	/**
	 * Constants for virtual coupons
	 */
	const COUPON_PREFIX = 'sewpgens_referral_';
	const EXPIRATION_TIME = 3600; // 1 hour in seconds

	/**
	 * Get or create friend coupon from referral code (for URL-based referrals)
	 * Uses the actual referral code as the coupon code
	 */
	private static function get_or_create_friend_coupon_from_referral($referral_code, $referrer_id)
	{
		$friend_reward = self::get_friend_reward();
		$customer_id = get_current_user_id();

		// Prevent self-referral
		if ($customer_id && intval($referrer_id) === intval($customer_id)) {
			return false;
		}

		// Check if user has already been referred
		if ($customer_id) {
			$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
			if ($existing_referrer && intval($existing_referrer) !== intval($referrer_id)) {
				return false;
			}
		}

		// Check fraud detection
		if (WPGL_Referral_Fraud::is_referral_fraudulent($referrer_id, $referral_code)) {
			return false;
		}

		// For first_purchase type, use the referral code itself as the virtual coupon code
		// Store the coupon data so get_virtual_coupon_data can retrieve it
		$settings = $friend_reward['settings'];
		$discount_type = $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT;

		// Store coupon data using the referral code as the key
		set_transient('loyalty_coupon_' . $referral_code, [
			'amount' => floatval($settings['amount'] ?? 0),
			'discount_type' => $discount_type,
			'referrer_id' => $referrer_id,
			'type' => 'friend',
			'created' => time(),
			'free_shipping' => !empty($settings['freeShipping']),
			'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
			'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
			'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
			'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
			'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
			'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
		], self::EXPIRATION_TIME);

		WPGL_Logger::debug('Created virtual coupon from referral code (URL link)', [
			'referral_code' => $referral_code,
			'referrer_id' => $referrer_id
		]);

		return $referral_code;
	}

	/**
	 * Get or create friend coupon for referral
	 */
	private static function get_or_create_friend_coupon($referrer_id)
	{
		$friend_reward = self::get_friend_reward();
		$customer_id = get_current_user_id();

		// For guests or first-time purchases, create virtual coupon
		if (!$customer_id || $friend_reward['type'] === 'first_purchase') {
			return self::create_virtual_referral_coupon($friend_reward['settings'], 'friend', $referrer_id);
		}

		// Look for existing permanent coupon by email restriction
		$user = get_userdata($customer_id);
		if ($user && $user->user_email) {
			$existing_coupons = get_posts([
				'post_type' => 'shop_coupon',
				'meta_query' => [
					'relation' => 'AND',
					[
						'key' => '_loyalty_reward',
						'value' => '1',
						'compare' => '='
					],
					[
						'key' => '_referral_type',
						'value' => 'friend',
						'compare' => '='
					],
					[
						'key' => 'customer_email',
						'value' => strtolower($user->user_email),
						'compare' => 'LIKE'
					]
				],
				'posts_per_page' => 1
			]);

			if (!empty($existing_coupons)) {
				return $existing_coupons[0]->post_title;
			}
		}

		// Create new permanent coupon for logged-in user
		$coupon_code = self::create_referral_coupon($friend_reward['settings'], 'friend', $customer_id);

		return $coupon_code;
	}

	/**
	 * Create virtual referral coupon (like points system)
	 */
	private static function create_virtual_referral_coupon($settings, $type, $referrer_id)
	{
		$coupon_code = self::COUPON_PREFIX . $type . '_' . $referrer_id . '_' . time();

		$discount_type = $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT;

		WPGL_Logger::debug('Creating virtual referral coupon', [
			'settings' => $settings,
			'discount_type' => $discount_type,
			'type' => $type,
			'referrer_id' => $referrer_id
		]);

		// Store coupon data for virtual coupon
		set_transient('loyalty_coupon_' . $coupon_code, [
			'amount' => floatval($settings['amount'] ?? 0),
			'discount_type' => $discount_type,
			'referrer_id' => $referrer_id,
			'type' => $type,
			'created' => time(),
			'free_shipping' => !empty($settings['freeShipping']),
			'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
			'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
			'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
			'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
			'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
			'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
		], self::EXPIRATION_TIME);

		return $coupon_code;
	}

	/**
	 * Ensure only one virtual referral coupon is applied at a time
	 */
	private static function ensure_single_referral_coupon()
	{
		if (!function_exists('WC') || !WC()->cart) {
			return;
		}

		$applied_coupons = WC()->cart->get_applied_coupons();
		$virtual_referral_coupons = [];

		foreach ($applied_coupons as $coupon_code) {
			// Check for prefixed virtual referral coupons
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$virtual_referral_coupons[] = $coupon_code;
			}
			// Also check for referral codes with transient data (from URL auto-apply)
			else if (get_transient('loyalty_coupon_' . $coupon_code)) {
				$virtual_referral_coupons[] = $coupon_code;
			}
		}

		// If multiple virtual referral coupons found, remove all but the first one
		if (count($virtual_referral_coupons) > 1) {
			for ($i = 1; $i < count($virtual_referral_coupons); $i++) {
				WC()->cart->remove_coupon($virtual_referral_coupons[$i]);
			}
		}
	}

	/**
	 * Remove only virtual referral coupons from cart
	 */
	private static function remove_virtual_referral_coupons()
	{
		if (!function_exists('WC') || !WC()->cart) {
			return;
		}

		$applied_coupons = WC()->cart->get_applied_coupons();

		foreach ($applied_coupons as $coupon_code) {
			// Remove prefixed virtual referral coupons
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				WC()->cart->remove_coupon($coupon_code);
			}
			// Also remove referral codes that have transient data (from URL auto-apply)
			else if (get_transient('loyalty_coupon_' . $coupon_code)) {
				WC()->cart->remove_coupon($coupon_code);
			}
		}
	}



	/**
	 * Get virtual coupon data for WooCommerce (like points system)
	 */
	public static function get_virtual_coupon_data($coupon_data, $coupon_code)
	{
		// This is a global WooCommerce filter (woocommerce_get_shop_coupon_data) that fires
		// on every coupon-data lookup. WooCommerce normally passes a string code, but edge
		// cases and other plugins can pass a WP_Error (or other non-string), which would fatal
		// strpos() below and take down checkout. Bail out safely instead of crashing.
		if (!is_string($coupon_code)) {
			return $coupon_data;
		}

		// First, check if this is our auto-generated virtual coupon (with prefix)
		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			// Get coupon data from transient
			$stored_data = get_transient('loyalty_coupon_' . $coupon_code);
			if (!$stored_data) {
				return false;
			}

			// Only enforce minimum_amount if cart is ready (has subtotal > 0)
			$cart_subtotal = function_exists('WC') && WC()->cart ? floatval(WC()->cart->get_subtotal()) : 0;
			$minimum_amount = ($cart_subtotal > 0 && !empty($stored_data['minimum_amount']))
				? $stored_data['minimum_amount']
				: '';

			$virtual_coupon = [
				'id' => $coupon_code,
				'amount' => $stored_data['amount'],
				'individual_use' => false,
				'product_ids' => $stored_data['product_ids'] ?? [],
				'exclude_product_ids' => $stored_data['excluded_product_ids'] ?? [],
				'usage_limit' => 0,
				'usage_limit_per_user' => 0, // Set to 0 to skip Store API usage validation
				'limit_usage_to_x_items' => $stored_data['limit_usage_to_x_items'] ?? '',
				'usage_count' => 0,
				'expiry_date' => '',
				'apply_before_tax' => 'yes',
				'free_shipping' => $stored_data['free_shipping'] ?? false,
				'product_categories' => $stored_data['product_categories'] ?? [],
				'exclude_product_categories' => $stored_data['excluded_product_categories'] ?? [],
				'exclude_sale_items' => false,
				'minimum_amount' => $minimum_amount,
				'maximum_amount' => '',
				'customer_email' => '',
				'discount_type' => $stored_data['discount_type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
				/* translators: %s: type of referral reward (e.g. "friend", "advocate") */
				'description' => sprintf(__('Referral reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), ucfirst(self::get_reward_type_labels()[$stored_data['type'] ?? 'friend'] ?? ($stored_data['type'] ?? 'friend')))
			];

			return $virtual_coupon;
		}

		// Second, check if this is a referral code stored as transient (from URL auto-apply)
		$stored_data = get_transient('loyalty_coupon_' . $coupon_code);
		if ($stored_data && isset($stored_data['type']) && $stored_data['type'] === 'friend') {
			// Only enforce minimum_amount if cart is ready (has subtotal > 0)
			// This prevents false "minimum not met" errors in block checkout where
			// Store API validates before cart totals are calculated
			$cart_subtotal = function_exists('WC') && WC()->cart ? floatval(WC()->cart->get_subtotal()) : 0;
			$minimum_amount = ($cart_subtotal > 0 && !empty($stored_data['minimum_amount']))
				? $stored_data['minimum_amount']
				: '';

			// This is a referral code that was auto-applied from URL link
			$virtual_coupon = [
				'id' => $coupon_code,
				'amount' => $stored_data['amount'],
				'individual_use' => false,
				'product_ids' => $stored_data['product_ids'] ?? [],
				'exclude_product_ids' => $stored_data['excluded_product_ids'] ?? [],
				'usage_limit' => 0,
				'usage_limit_per_user' => 0, // Set to 0 to skip Store API usage validation
				'limit_usage_to_x_items' => $stored_data['limit_usage_to_x_items'] ?? '',
				'usage_count' => 0,
				'expiry_date' => '',
				'apply_before_tax' => 'yes',
				'free_shipping' => $stored_data['free_shipping'] ?? false,
				'product_categories' => $stored_data['product_categories'] ?? [],
				'exclude_product_categories' => $stored_data['excluded_product_categories'] ?? [],
				'exclude_sale_items' => false,
				'minimum_amount' => $minimum_amount,
				'maximum_amount' => '',
				'customer_email' => '',
				'discount_type' => $stored_data['discount_type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
				'description' => __('Referral discount', WPGENS_LOYALTY_TEXT_DOMAIN)
			];

			return $virtual_coupon;
		}

		// Third, check if this is a manually entered referral code
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($coupon_code);
		if ($referrer_id) {
			// Check if referral codes feature is enabled
			$settings = self::get_settings();
			if (empty($settings['general']['enableReferralCodes'])) {
				return $coupon_data;
			}

			// Check if referral format is set to 'code' (not just 'link')
			// When format is 'link', only URL-based referrals work (cookie-based)
			// When format is 'code', users can manually enter codes as coupons
			if (!empty($settings['general']['referralFormat']) && $settings['general']['referralFormat'] !== 'code') {
				// Manual code entry is not enabled, only links work
				return $coupon_data;
			}

			// This is a valid referral code - check if friend rewards are active
			$friend_reward = self::get_friend_reward();

			if ($friend_reward['active'] !== '1') {
				// Referral code is valid, but friend rewards are not active
				return $coupon_data;
			}

			// Check if friend reward type supports manual entry (first_purchase type)
			if ($friend_reward['type'] !== 'first_purchase') {
				// Only first_purchase rewards can be used as coupons
				return $coupon_data;
			}

			// Prevent self-referral
			$customer_id = get_current_user_id();
			if ($customer_id && intval($referrer_id) === intval($customer_id)) {
				WPGL_Logger::debug('Self-referral attempt blocked', [
					'referral_code' => $coupon_code,
					'user_id' => $customer_id
				]);
				return false;
			}

			// Check if user has already been referred (prevent multiple referral usage)
			if ($customer_id) {
				$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
				if ($existing_referrer && $existing_referrer != $referrer_id) {
					WPGL_Logger::debug('User already referred by another user', [
						'referral_code' => $coupon_code,
						'user_id' => $customer_id,
						'existing_referrer' => $existing_referrer,
						'new_referrer' => $referrer_id
					]);
					return false;
				}
			}

			// Check fraud detection
			if (WPGL_Referral_Fraud::is_referral_fraudulent($referrer_id, $coupon_code)) {
				WPGL_Logger::debug('Fraudulent referral attempt blocked', [
					'referral_code' => $coupon_code,
					'referrer_id' => $referrer_id
				]);
				return false;
			}

			// Set the referral cookie for order tracking
			setcookie('sewpgens_referral', $coupon_code, time() + (30 * 24 * 60 * 60), '/');

			// Create virtual coupon data for this referral code
			$settings = $friend_reward['settings'];
			$discount_type = $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT;

			// Only enforce minimum_amount if cart is ready (has subtotal > 0)
			$cart_subtotal = function_exists('WC') && WC()->cart ? floatval(WC()->cart->get_subtotal()) : 0;
			$minimum_amount = ($cart_subtotal > 0 && !empty($settings['minimumSpent']))
				? floatval($settings['minimumSpent'])
				: '';

			$virtual_coupon = [
				'id' => $coupon_code,
				'amount' => floatval($settings['amount'] ?? 0),
				'individual_use' => false,
				'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
				'exclude_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
				'usage_limit' => 0,
				'usage_limit_per_user' => 0, // Set to 0 to skip Store API usage validation
				'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : '',
				'usage_count' => 0,
				'expiry_date' => '',
				'apply_before_tax' => 'yes',
				'free_shipping' => !empty($settings['freeShipping']),
				'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
				'exclude_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
				'exclude_sale_items' => false,
				'minimum_amount' => $minimum_amount,
				'maximum_amount' => '',
				'customer_email' => '',
				'discount_type' => $discount_type,
				'description' => __('Referral discount', WPGENS_LOYALTY_TEXT_DOMAIN)
			];

			WPGL_Logger::debug('Created virtual coupon from manual referral code entry', [
				'referral_code' => $coupon_code,
				'referrer_id' => $referrer_id,
				'virtual_coupon' => $virtual_coupon
			]);

			return $virtual_coupon;
		}

		return $coupon_data;
	}

	/**
	 * Customize coupon display to hide virtual referral coupon codes
	 */
	public static function customize_coupon_display($label, $coupon)
	{
		// Only hide virtual referral coupons (the auto-applied ones)
		$coupon_code = (is_object($coupon) && method_exists($coupon, 'get_code')) ? $coupon->get_code() : $coupon;

		// Guard against non-string codes (WP_Error, etc.) so we never fatal on strpos().
		if (!is_string($coupon_code)) {
			return $label;
		}

		// Check if it's a prefixed virtual referral coupon
		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			return __('Referral discount', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		// Check if it's a referral code with transient data (from URL auto-apply)
		if (get_transient('loyalty_coupon_' . $coupon_code)) {
			return __('Referral discount', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		// Check if it's a manually entered referral code
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($coupon_code);
		if ($referrer_id) {
			return __('Referral discount', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		// Let permanent referral coupons show their normal code (like other loyalty coupons)
		return $label;
	}

	/**
	 * Add referral tab to WooCommerce product pages
	 */
	public static function add_referral_product_tab($tabs)
	{
		$settings = self::get_settings();

		// Check if single product tab is enabled
		if (empty($settings['singleProduct']['enabled'])) {
			return $tabs;
		}

		$tabs['sewpgens_referral'] = array(
			'title' => __('Refer a Friend', WPGENS_LOYALTY_TEXT_DOMAIN),
			'priority' => 50,
			'callback' => [__CLASS__, 'referral_product_tab_content']
		);

		return $tabs;
	}

	/**
	 * Display referral content in product tab
	 */
	public static function referral_product_tab_content()
	{
		// Check if user is logged in
		if (!is_user_logged_in()) {
			echo '<div class="sewpgens-loyalty-login-required">';
			echo '<p>' . esc_html__('Please log in to access the referral program.', WPGENS_LOYALTY_TEXT_DOMAIN) . '</p>';
			echo '</div>';
			return;
		}

		// Include the referral template
		WPGL_Template_Loader::get_template('refer-a-friend.php');
	}

	/**
	 * Allow referral coupons to be applied alongside individual_use coupons
	 *
	 * This filter is called when trying to apply a new coupon while an individual_use coupon exists.
	 * By returning true, we allow our referral coupons to coexist with individual_use coupons.
	 *
	 * @param bool $allow Whether to allow the coupon (default false)
	 * @param WC_Coupon $the_coupon The coupon being applied
	 * @param WC_Coupon $coupon The existing individual_use coupon
	 * @param array $applied_coupons All currently applied coupons
	 * @return bool Whether to allow the coupon
	 */
	public static function allow_referral_with_individual_use($allow, $the_coupon, $coupon, $applied_coupons)
	{
		// Check if the coupon being applied is our referral coupon
		$coupon_code = $the_coupon->get_code();
		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			// Allow our referral coupon to be applied even with individual_use coupons
			return true;
		}

		// Check if it's a referral code with transient data (from URL auto-apply)
		if (get_transient('loyalty_coupon_' . $coupon_code)) {
			return true;
		}

		// Check if it's a manually entered referral code
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($coupon_code);
		if ($referrer_id) {
			// Allow manually entered referral codes with individual_use coupons
			return true;
		}

		return $allow;
	}

	/**
	 * Keep referral coupons when an individual_use coupon is applied
	 *
	 * This filter is called when applying an individual_use coupon. It returns an array
	 * of coupon codes that should NOT be removed. We include our referral coupons
	 * so they stay in the cart.
	 *
	 * @param array $coupons_to_keep Coupons to keep (default empty)
	 * @param WC_Coupon $the_coupon The individual_use coupon being applied
	 * @param array $applied_coupons All currently applied coupons
	 * @return array Coupons to keep
	 */
	public static function keep_referral_when_individual_use_applied($coupons_to_keep, $the_coupon, $applied_coupons)
	{
		// Find all referral coupons currently applied
		foreach ($applied_coupons as $coupon_code) {
			// Check for prefixed virtual referral coupons
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$coupons_to_keep[] = $coupon_code;
			}
			// Check for referral codes with transient data (from URL auto-apply)
			else if (get_transient('loyalty_coupon_' . $coupon_code)) {
				$coupons_to_keep[] = $coupon_code;
			}
			// Check for manually entered referral codes
			else if (WPGL_Referral_Codes::get_user_by_referral_code($coupon_code)) {
				$coupons_to_keep[] = $coupon_code;
			}
		}

		return $coupons_to_keep;
	}

	/**
	 * Fix virtual referral coupon data during order recalculation.
	 *
	 * WooCommerce's recalculate_coupons() in WC_Abstract_Order bypasses the
	 * woocommerce_get_shop_coupon_data filter for virtual coupons because:
	 * 1. wc_get_coupon_id_by_code() returns 0 (no coupon post exists)
	 * 2. It falls back to get_temporary_coupon() which reads coupon_info metadata
	 * 3. The coupon_info metadata was stored incorrectly by set_coupon_discount_amounts()
	 *    (which also used wc_get_coupon_id_by_code → 0 → empty WC_Coupon → wrong metadata)
	 * 4. If the temporary coupon has no amount, WooCommerce defaults to fixed_cart
	 *
	 * This filter restores the correct coupon properties from our transient data
	 * or from the referral code settings.
	 *
	 * @param WC_Coupon            $coupon_object The (potentially wrong) coupon object
	 * @param string               $coupon_code   The coupon code
	 * @param WC_Order_Item_Coupon $coupon_item   The order coupon item
	 * @param WC_Order             $order         The order
	 * @return WC_Coupon The corrected coupon object
	 */
	public static function fix_virtual_coupon_on_order_recalculate($coupon_object, $coupon_code, $coupon_item, $order)
	{
		// Try to get virtual coupon data from our sources
		$virtual_data = self::get_referral_coupon_data_for_order($coupon_code, $order);

		if (!$virtual_data) {
			return $coupon_object;
		}

		// Rebuild the coupon object with correct properties
		$coupon_object->set_code($coupon_code);
		$coupon_object->set_amount(floatval($virtual_data['amount']));
		$coupon_object->set_discount_type($virtual_data['discount_type']);
		$coupon_object->set_virtual(true);

		if (!empty($virtual_data['free_shipping'])) {
			$coupon_object->set_free_shipping($virtual_data['free_shipping']);
		}

		if (!empty($virtual_data['product_ids'])) {
			$coupon_object->set_product_ids($virtual_data['product_ids']);
		}

		if (!empty($virtual_data['excluded_product_ids'])) {
			$coupon_object->set_excluded_product_ids($virtual_data['excluded_product_ids']);
		}

		if (!empty($virtual_data['product_categories'])) {
			$coupon_object->set_product_categories($virtual_data['product_categories']);
		}

		if (!empty($virtual_data['excluded_product_categories'])) {
			$coupon_object->set_excluded_product_categories($virtual_data['excluded_product_categories']);
		}

		if (!empty($virtual_data['minimum_amount'])) {
			$coupon_object->set_minimum_amount($virtual_data['minimum_amount']);
		}

		if (!empty($virtual_data['limit_usage_to_x_items'])) {
			$coupon_object->set_limit_usage_to_x_items($virtual_data['limit_usage_to_x_items']);
		}

		WPGL_Logger::debug('Fixed virtual coupon during order recalculation', [
			'coupon_code' => $coupon_code,
			'discount_type' => $virtual_data['discount_type'],
			'amount' => $virtual_data['amount'],
			'order_id' => $order->get_id(),
		]);

		return $coupon_object;
	}

	/**
	 * Store virtual coupon data on the order after a coupon is applied.
	 *
	 * This ensures the coupon data persists beyond transient expiry, so that
	 * future order recalculations (e.g., admin edits) can still reconstruct
	 * the correct coupon properties.
	 *
	 * @param WC_Coupon $coupon The coupon that was applied
	 * @param WC_Order  $order  The order
	 */
	public static function store_virtual_coupon_data_on_order($coupon, $order)
	{
		$coupon_code = $coupon->get_code();

		// Check if this is one of our virtual referral coupons
		$virtual_data = null;

		// Check transient first (prefixed or referral code)
		$stored_data = get_transient('loyalty_coupon_' . $coupon_code);
		if ($stored_data) {
			$virtual_data = $stored_data;
		}

		// If no transient, check if it's a referral code
		if (!$virtual_data) {
			$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($coupon_code);
			if ($referrer_id) {
				$friend_reward = self::get_friend_reward();
				if ($friend_reward['active'] === '1') {
					$settings = $friend_reward['settings'];
					$virtual_data = [
						'amount' => floatval($settings['amount'] ?? 0),
						'discount_type' => $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
						'referrer_id' => $referrer_id,
						'type' => 'friend',
						'free_shipping' => !empty($settings['freeShipping']),
						'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
						'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
						'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
						'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
						'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
						'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
					];
				}
			}
		}

		if (!$virtual_data) {
			return;
		}

		// Store the coupon data as order meta for persistence beyond transient expiry
		$order->update_meta_data('_sewpgens_virtual_coupon_' . $coupon_code, $virtual_data);
		$order->save_meta_data();

		WPGL_Logger::debug('Stored virtual coupon data on order', [
			'coupon_code' => $coupon_code,
			'order_id' => $order->get_id(),
			'discount_type' => $virtual_data['discount_type'],
		]);
	}

	/**
	 * Get referral coupon data for an order from all available sources.
	 *
	 * Checks (in order of priority):
	 * 1. Transient data (freshest, set during coupon creation)
	 * 2. Order meta (persisted when coupon was applied to order)
	 * 3. Referral code settings (derived from current plugin settings)
	 *
	 * @param string   $coupon_code The coupon code
	 * @param WC_Order $order       The order
	 * @return array|null Coupon data array or null if not our coupon
	 */
	private static function get_referral_coupon_data_for_order($coupon_code, $order)
	{
		// 1. Check transient data (most reliable, set during coupon creation)
		$stored_data = get_transient('loyalty_coupon_' . $coupon_code);
		if ($stored_data && isset($stored_data['discount_type'])) {
			return $stored_data;
		}

		// 2. Check order meta (persisted when coupon was applied via store_virtual_coupon_data_on_order)
		$order_meta = $order->get_meta('_sewpgens_virtual_coupon_' . $coupon_code, true);
		if ($order_meta && isset($order_meta['discount_type'])) {
			return $order_meta;
		}

		// 3. Check if this is a valid referral code and derive data from current settings
		$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($coupon_code);
		if ($referrer_id) {
			$friend_reward = self::get_friend_reward();
			if ($friend_reward['active'] === '1') {
				$settings = $friend_reward['settings'];
				return [
					'amount' => floatval($settings['amount'] ?? 0),
					'discount_type' => $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
					'referrer_id' => $referrer_id,
					'type' => 'friend',
					'free_shipping' => !empty($settings['freeShipping']),
					'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
					'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
					'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
					'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
					'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
					'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
				];
			}
		}

		// 4. Check if this is a prefixed virtual coupon (prefix but no transient or order meta = expired)
		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			// Check order meta for the referrer ID stored during order creation
			$referrer_id = $order->get_meta('_sewpgens_referral_referrer_id', true);
			if ($referrer_id) {
				$friend_reward = self::get_friend_reward();
				if ($friend_reward['active'] === '1') {
					$settings = $friend_reward['settings'];
					return [
						'amount' => floatval($settings['amount'] ?? 0),
						'discount_type' => $settings['rewardType'] ?? $settings['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
						'referrer_id' => $referrer_id,
						'type' => 'friend',
						'free_shipping' => !empty($settings['freeShipping']),
						'minimum_amount' => !empty($settings['minimumSpent']) ? floatval($settings['minimumSpent']) : null,
						'product_ids' => !empty($settings['includeProducts']) ? wp_list_pluck($settings['includeProducts'], 'value') : [],
						'excluded_product_ids' => !empty($settings['excludeProducts']) ? wp_list_pluck($settings['excludeProducts'], 'value') : [],
						'product_categories' => !empty($settings['includeCategories']) ? wp_list_pluck($settings['includeCategories'], 'value') : [],
						'excluded_product_categories' => !empty($settings['excludeCategories']) ? wp_list_pluck($settings['excludeCategories'], 'value') : [],
						'limit_usage_to_x_items' => !empty($settings['limitUsageToXItems']) ? intval($settings['limitUsageToXItems']) : null,
					];
				}
			}
		}

		return null;
	}
}