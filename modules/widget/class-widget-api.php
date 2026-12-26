<?php

/**
 * Widget API class
 * Handles REST API endpoints for the loyalty widget
 * These are public endpoints that the widget uses
 */
class WPGL_Widget_API
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_routes();
	}

	public static function register_routes()
	{
		add_action('rest_api_init', function () {
			// Get widget configuration (intentionally public: widget config contains no sensitive data)
			// nosemgrep: audit.php.wp.security.rest-route.permission-callback.return-true
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/config', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'get_widget_config'),
				'permission_callback' => '__return_true',
			));

			// Get customer data (requires logged in user)
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/customer', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'get_customer_data'),
				'permission_callback' => array(__CLASS__, 'is_user_logged_in'),
			));

			// Redeem points (requires logged in user)
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/customer/redeem-points', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'redeem_points'),
				'permission_callback' => array(__CLASS__, 'is_user_logged_in'),
			));

			// Send referral emails (requires logged in user)
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/customer/invite', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'send_referral_invite'),
				'permission_callback' => array(__CLASS__, 'is_user_logged_in'),
			));

			// Record referral traffic (intentionally public: tracks anonymous referral link visits)
			// nosemgrep: audit.php.wp.security.rest-route.permission-callback.return-true
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/customer/traffic', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'record_referral_traffic'),
				'permission_callback' => '__return_true',
			));

			// Record social media share (requires logged in user)
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/customer/points/social-media', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'record_social_media_share'),
				'permission_callback' => array(__CLASS__, 'is_user_logged_in'),
			));

			// Get friend coupon code (intentionally public: allows referred visitors to claim friend discount)
			// nosemgrep: audit.php.wp.security.rest-route.permission-callback.return-true
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/referral/friend-coupon', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'get_friend_coupon'),
				'permission_callback' => '__return_true',
			));

		// Get comprehensive widget data (intentionally public: returns public program info, user data only if authenticated)
		// nosemgrep: audit.php.wp.security.rest-route.permission-callback.return-true
		register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/data', array(
			'methods' => 'GET',
			'callback' => array(__CLASS__, 'get_widget_data'),
			'permission_callback' => '__return_true',
		));

		// Get widget settings (admin only)
		register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/settings', array(
			'methods' => 'GET',
			'callback' => array('WPGL_Widget_Settings', 'get_settings'),
			'permission_callback' => array(__CLASS__, 'get_permission')
		));

		// Update widget settings (admin only)
		register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/widget/settings', array(
			'methods' => 'POST',
			'callback' => array('WPGL_Widget_Settings', 'update_settings'),
			'permission_callback' => array(__CLASS__, 'get_permission')
		));

	});
}

	public static function is_user_logged_in()
	{
		return is_user_logged_in();
	}

	public static function get_permission()
	{
		return current_user_can('administrator') || current_user_can('manage_woocommerce');
	}

	/**
	 * Get widget configuration
	 * Returns all settings needed for the widget to function
	 */
	public static function get_widget_config($request)
	{
		// Merge with defaults so settings saved before a field existed don't leave keys missing.
		$widget_settings = wp_parse_args(get_option('sewpgens_loyalty_widget_settings', array()), WPGL_Widget_Settings::get_default_settings());
		$points_settings = get_option('sewpgens_loyalty_points_settings', '{}');

		// Decode points settings if JSON string
		if (is_string($points_settings)) {
			$points_settings = json_decode($points_settings, true) ?: array();
		}

		// Merge with defaults to ensure all fields are available
		$points_settings = wp_parse_args($points_settings, WPGL_Points_Settings::get_default_settings());
		$referral_settings = get_option('sewpgens_loyalty_referrals_settings', array());

		$points_active = get_option('sewpgens_loyalty_points_program_active', '0') === '1';
		$referral_active = get_option('sewpgens_loyalty_referrals_program_active', '0') === '1';

		$earning_actions = get_option('sewpgens_loyalty_points_earning_actions', array());
		$redeem_actions = WPGL_Points_Core::get_redeem_actions(); // Use filtered method

		// Translate action/reward titles for the current language (WPML/Polylang).
		// The React widget prints these verbatim, so translation must happen here.
		if (is_array($earning_actions)) {
			foreach ($earning_actions as &$earning_action) {
				if (!empty($earning_action['title'])) {
					$earning_action['title'] = WPGL_Points_Core::translate_action_title($earning_action['title']);
				}
			}
			unset($earning_action);
		}
		if (is_array($redeem_actions)) {
			foreach ($redeem_actions as &$redeem_action) {
				if (!empty($redeem_action['title'])) {
					$redeem_action['title'] = WPGL_Points_Core::translate_action_title($redeem_action['title']);
				}
			}
			unset($redeem_action);
		}

		// Get referral rewards
		$advocate_reward = get_option('sewpgens_loyalty_referrals_advocate_reward', array()); // Fixed: added 'referrals_'
		$friend_reward = get_option('sewpgens_loyalty_referrals_friend_reward', array()); // Fixed: added 'referrals_'

		// Decode if JSON strings
		if (is_string($advocate_reward)) {
			$advocate_reward = json_decode($advocate_reward, true) ?: array();
		}
		if (is_string($friend_reward)) {
			$friend_reward = json_decode($friend_reward, true) ?: array();
		}

		// Build widget configuration
		$config = array(
			// Widget settings
			'widgetVisible' => !empty($widget_settings['enabled']),
			'widgetPosition' => $widget_settings['position'] ?? 'bottom-right',
			'widgetMobileHidden' => !empty($widget_settings['hide_on_mobile']),
			'sideSpacing' => $widget_settings['side_spacing'] ?? 20,
			'bottomSpacing' => $widget_settings['bottom_spacing'] ?? 20,
			'testMode' => !empty($widget_settings['test_mode']),
			'launcherType' => $widget_settings['launcher_type'] ?? 'icon',
			'launcherText' => $widget_settings['launcher_text'] ?? 'Rewards',

			// Programs active status
			'pointsProgramActive' => $points_active,
			'referralProgramActive' => $referral_active,
			'referralRewardActive' => !empty($advocate_reward['active']) && $advocate_reward['active'] === '1',
			'friendRewardActive' => !empty($friend_reward['active']) && $friend_reward['active'] === '1',

			// Branding
			'primaryColor' => $widget_settings['primary_color'],
			'textColor' => $widget_settings['text_color'],

			// Widget Text Settings
			'headerTitle' => $widget_settings['header_title'],
			'headerSubtitle' => $widget_settings['header_subtitle'],
			'pointsTitle' => $widget_settings['points_title'],
			'pointsDescription' => $widget_settings['points_description'],
			'pointsEarnTitle' => $widget_settings['points_earn_btn'],
			'pointsRedeemTitle' => $widget_settings['points_redeem_btn'],
			'pointsRedeemButtonText' => $widget_settings['points_redeem_button_text'],
			'pointsRewardSuccessText' => $widget_settings['points_reward_success_text'],
			'referralTitle' => $widget_settings['referral_title'],
			'referralDescription' => $widget_settings['referral_description'],
			'refLinkTopTitle' => $widget_settings['referral_top_title'],
			'refLinkTopText' => $widget_settings['referral_top_text'],
			'ranksTitle' => $widget_settings['ranks_title'],
			'ranksDescription' => $widget_settings['ranks_description'],
			'couponsTitle' => $widget_settings['coupons_title'],
			'couponsDescription' => $widget_settings['coupons_description'],
			'earnTitle' => $widget_settings['earn_title'],
			'earnBackBtn' => $widget_settings['earn_back_btn'],
			'redeemTitle' => $widget_settings['redeem_title'],
			'redeemDescription' => $widget_settings['redeem_description'],
			'redeemClaimBtn' => $widget_settings['redeem_claim_btn'],

			// Guest Block settings
			'guestTitle' => $widget_settings['guest_title'],
			'guestDescription' => $widget_settings['guest_description'],
			'guestLink' => !empty($widget_settings['guest_link']) ? $widget_settings['guest_link'] : wc_get_page_permalink('myaccount'),
			'guestButtonColor' => $widget_settings['guest_button_color'],
			'guestButtonText' => $widget_settings['guest_button_text'],

			// Points settings (translated for the current language via WPML/Polylang)
			'pointsName' => apply_filters('wpml_translate_single_string', $points_settings['pointsNamePlural'], 'sewpgens-loyalty-program', 'Points Name Plural'),
			'pointsNameSingular' => apply_filters('wpml_translate_single_string', $points_settings['pointsNameSingular'], 'sewpgens-loyalty-program', 'Points Name Singular'),

			// Earning actions for display
			'earningActions' => $earning_actions,
			'redeemActions' => $redeem_actions,

			// Referral settings
			'advocateReward' => $advocate_reward,
			'friendReward' => $friend_reward,
			'referralFormat' => $widget_settings['referral_format'] ?? 'link',

			// Landing page URL - get from referral settings
			'landingPageUrl' => !empty($referral_settings['landing']['landingPageUrl'])
				? trailingslashit($referral_settings['landing']['landingPageUrl'])
				: home_url(),

			// WordPress URLs
			'accountUrl' => wc_get_account_endpoint_url('loyalty'),
			'loginUrl' => wc_get_page_permalink('myaccount'),
		);

		$config = apply_filters('sewpgens_loyalty_widget_config', $config);

		return new WP_REST_Response($config, 200);
	}

	/**
	 * Get current customer data
	 */
	public static function get_customer_data($request)
	{
		if (!is_user_logged_in()) {
			return new WP_REST_Response(array('message' => 'User not logged in'), 401);
		}

		$user_id = get_current_user_id();
		$user = get_userdata($user_id);

		// Get or create referral code
		$referral_code = get_user_meta($user_id, 'gens_referral_id', true);
		if (empty($referral_code)) {
			$referral_code = WPGL_Referral_Codes::generate_referral_code($user_id);
		}

		// Get user points
		$points_balance = WPGL_Points_Core::get_points($user_id);

		// Get user rank info if ranks program is active
		$rank_info = null;
		if (get_option('sewpgens_loyalty_ranks_program_active', '0') === '1') {
			$rank_progress = WPGL_Ranks_Core::get_rank_progress($user_id);
			$current_rank = $rank_progress['current'];

			if ($current_rank) {
				$next_rank = $rank_progress['next'];
				$rank_info = array(
					'currentRank' => array(
						'id' => $current_rank->id,
						'name' => $current_rank->name,
						'milestone' => $current_rank->milestone,
						'badgeUrl' => $current_rank->badge_url,
					),
					'nextRank' => $next_rank ? array(
						'id' => $next_rank->id,
						'name' => $next_rank->name,
						'milestone' => $next_rank->milestone,
						'badgeUrl' => $next_rank->badge_url,
					) : null,
					'progress' => $rank_progress['progress'],
					'pointsNeeded' => $rank_progress['points_needed'],
					'totalPoints' => $rank_progress['total'],
				);
			}
		}

		$customer = array(
			'email' => $user->user_email,
			'firstName' => $user->first_name,
			'lastName' => $user->last_name,
			'referralCode' => $referral_code,
			'points' => $points_balance,
			'userId' => $user_id,
			'rank' => $rank_info,
		);

		return new WP_REST_Response($customer, 200);
	}

	/**
	 * Redeem points for a reward
	 */
	public static function redeem_points($request)
	{
		if (!is_user_logged_in()) {
			return new WP_REST_Response(array('message' => 'User not logged in'), 401);
		}

		$user_id = get_current_user_id();
		$redeem_action_id = $request->get_param('redeemActionId');

		if (empty($redeem_action_id)) {
			return new WP_REST_Response(array('message' => 'Redeem action ID is required'), 400);
		}

		// Process redemption using shared service
		$result = WPGL_Points_Core::process_redemption($user_id, $redeem_action_id);

		// Handle errors
		if (is_wp_error($result)) {
			$status_code = $result->get_error_code() === 'insufficient_points' ? 400 :
				($result->get_error_code() === 'invalid_redeem_action' ? 404 : 500);
			return new WP_REST_Response(array('message' => $result->get_error_message()), $status_code);
		}

		// Return success
		return new WP_REST_Response(array('couponCode' => $result['coupon_code']), 200);
	}

	/**
	 * Send referral invite emails
	 */
	public static function send_referral_invite($request)
	{
		if (!is_user_logged_in()) {
			return new WP_REST_Response(array('message' => 'User not logged in'), 401);
		}

		$user_id = get_current_user_id();
		$emails = $request->get_param('emails');

		if (empty($emails) || !is_array($emails)) {
			return new WP_REST_Response(array('message' => 'Emails array is required'), 400);
		}

		// Get referral code
		$referral_code = get_user_meta($user_id, 'gens_referral_id', true);
		if (empty($referral_code)) {
			return new WP_REST_Response(array('message' => 'Referral code not found'), 404);
		}

		// Send emails
		$sent_count = 0;
		foreach ($emails as $email) {
			if (is_email($email)) {
				$sent = WPGL_Emails::send_referral_invite($email, $referral_code, $user_id);
				if ($sent) {
					$sent_count++;
				}
			}
		}

		return new WP_REST_Response(array(
			'message' => sprintf('%d invitation(s) sent', $sent_count),
			'sent' => $sent_count
		), 200);
	}

	/**
	 * Record referral traffic
	 */
	public static function record_referral_traffic($request)
	{
		$referral_code = $request->get_param('referralCode');

		if (empty($referral_code)) {
			return new WP_REST_Response(array('message' => 'Referral code is required'), 400);
		}

		// Find user by referral code
		$users = get_users(array(
			'meta_key' => 'gens_referral_id',
			'meta_value' => $referral_code,
			'number' => 1
		));

		if (empty($users)) {
			return new WP_REST_Response(array('message' => 'Invalid referral code'), 404);
		}

		$advocate_id = $users[0]->ID;

	// Log the visit
	global $wpdb;
	$table_name = $wpdb->prefix . 'sewpgens_loyalty_referral_visits';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert operation for logging referral visits
	$wpdb->insert(
		$table_name,
		array(
			'advocate_user_id' => $advocate_id,
			'referral_code' => $referral_code,
			'ip_address' => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '',
			'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
			'created_at' => current_time('mysql')
		),
		array('%d', '%s', '%s', '%s', '%s')
	);

		return new WP_REST_Response(array('message' => 'Traffic recorded'), 200);
	}

	/**
	 * Record social media share
	 */
	public static function record_social_media_share($request)
	{
		if (!is_user_logged_in()) {
			return new WP_REST_Response(array('message' => 'User not logged in'), 401);
		}

		$user_id = get_current_user_id();
		$social_media = $request->get_param('socialMedia');

		if (empty($social_media)) {
			return new WP_REST_Response(array('message' => 'Social media type is required'), 400);
		}

		// Map social media types to point earning actions
		$social_action_map = array(
			'facebook_like' => 'FACEBOOK_LIKE',
			'facebook_share' => 'FACEBOOK_SHARE',
			'twitter_share' => 'TWITTER_SHARE',
			'tiktok_like' => 'TIKTOK_LIKE',
			'instagram_like' => 'INSTAGRAM_LIKE',
		);

		if (!isset($social_action_map[$social_media])) {
			return new WP_REST_Response(array('message' => 'Invalid social media type'), 400);
		}

		$action_type = $social_action_map[$social_media];

		// Find the earning action
		$earning_actions = get_option('sewpgens_loyalty_points_earning_actions', array());
		$points_to_award = 0;

		foreach ($earning_actions as $action) {
			if ($action['type'] === $action_type) {
				$points_to_award = $action['points'];
				break;
			}
		}

		if ($points_to_award <= 0) {
			return new WP_REST_Response(array('message' => 'Social media action not configured'), 400);
		}

		// Check if already claimed (prevent duplicate claims)
		$meta_key = 'sewpgens_loyalty_' . strtolower($social_media) . '_claimed';
		$already_claimed = get_user_meta($user_id, $meta_key, true);

		if ($already_claimed) {
			return new WP_REST_Response(array('message' => 'Already claimed'), 400);
		}

		// Award points
		WPGL_Points_Core::add_points(
			$user_id,
			$points_to_award,
			$action_type,
			sprintf('Social media interaction: %s', $social_media)
		);

		// Mark as claimed
		update_user_meta($user_id, $meta_key, true);

		return new WP_REST_Response(array('message' => 'Points awarded', 'points' => $points_to_award), 200);
	}

	/**
	 * Get friend coupon code
	 * For referred users to claim their friend reward
	 */
	public static function get_friend_coupon($request)
	{
		$referral_code = $request->get_param('referralCode');

		if (empty($referral_code)) {
			return new WP_REST_Response(array('message' => 'Referral code is required'), 400);
		}

		// Check if friend reward is enabled
		$friend_reward = get_option('sewpgens_loyalty_referrals_friend_reward', array());

		// Decode if JSON string
		if (is_string($friend_reward)) {
			$friend_reward = json_decode($friend_reward, true) ?: array();
		}

		if (empty($friend_reward['active']) || $friend_reward['active'] !== '1') {
			return new WP_REST_Response(array('message' => 'Friend reward not active'), 400);
		}

		// Find user by referral code
		$users = get_users(array(
			'meta_key' => 'gens_referral_id',
			'meta_value' => $referral_code,
			'number' => 1
		));

		if (empty($users)) {
			return new WP_REST_Response(array('message' => 'Invalid referral code'), 404);
		}

		// Generate a unique coupon for this visitor
		$coupon_code = WPGL_Coupon_Service::generate_coupon_code('FRIEND');

		$coupon_data = array(
			'code' => $coupon_code,
			'discount_type' => $friend_reward['type'],
			'amount' => $friend_reward['value'],
			'individual_use' => !empty($friend_reward['individualUse']),
			'usage_limit' => 1,
			'description' => 'Friend referral reward',
		);

		if (!empty($friend_reward['expirationDays'])) {
			$coupon_data['expiry_days'] = $friend_reward['expirationDays'];
		}

		if (!empty($friend_reward['minSpend'])) {
			$coupon_data['minimum_amount'] = $friend_reward['minSpend'];
		}

		$coupon_id = WPGL_Coupon_Service::create_coupon($coupon_data);

		if (!$coupon_id) {
			return new WP_REST_Response(array('message' => 'Failed to create coupon'), 500);
		}

		return new WP_REST_Response(array(
			'couponCode' => $coupon_code,
			'rewardType' => $friend_reward['type'],
			'rewardValue' => $friend_reward['value'],
		), 200);
	}
	public static function get_widget_data($request)
	{
		$data = array();
		$is_logged_in = is_user_logged_in();

		// Only include user-specific data if logged in
		if ($is_logged_in) {
			$user_id = get_current_user_id();
			$user = get_userdata($user_id);

			// Get rewards (coupons) — query by email restriction
			$rewards = array();
		if ($user && $user->user_email) {
		$args = array(
			'post_type' => 'shop_coupon',
			'post_status' => 'publish',
			'posts_per_page' => -1,
			'orderby' => 'date',
			'order' => 'DESC',
			'meta_query' => array(
				'relation' => 'AND',
				array(
					'key' => '_loyalty_reward',
					'value' => '1',
					'compare' => '='
				),
				array(
					'key' => 'customer_email',
					'value' => strtolower($user->user_email),
					'compare' => 'LIKE'
				)
			)
		);

		$coupons = get_posts($args);
		foreach ($coupons as $coupon_post) {
			$coupon = new WC_Coupon($coupon_post->ID);
			// Only include unused coupons
			if ($coupon->get_usage_count() == 0) {
				$rewards[] = array(
					'id' => $coupon_post->ID,
					'couponCode' => $coupon->get_code(),
					'description' => $coupon->get_description(),
					'discountType' => $coupon->get_discount_type(),
					'amount' => $coupon->get_amount(),
					'expiryDate' => $coupon->get_date_expires() ? $coupon->get_date_expires()->format('Y-m-d H:i:s') : null,
					'createdAt' => $coupon_post->post_date,
					'used' => false,
					'source' => $coupon->get_meta('_loyalty_source') ?: 'points',
				);
			}
		}
		}
		$data['rewards'] = $rewards;

		// Get points history
		$data['pointsHistory'] = WPGL_Points_Core::get_user_points_history($user_id);
		} else {
			// For guest users, set empty arrays for user-specific data
			$data['rewards'] = array();
			$data['pointsHistory'] = array();
		}

		// Get earning and redeem actions (points program) - available to all users
		$earning_actions = get_option('sewpgens_loyalty_points_earning_actions', array());
		$redeem_actions = WPGL_Points_Core::get_redeem_actions(); // Use filtered method

		// Filter to only return enabled actions
		$enabled_earning = array_filter($earning_actions, function($action) {
			return !empty($action['enabled']);
		});

		// Reflect the current user's rank points multiplier in the "place order" earning
		// rate shown in the widget, matching what they actually earn at checkout.
		$current_user_id = get_current_user_id();
		if ($current_user_id && class_exists('WPGL_Ranks_Rewards_Processor')) {
			$multiplier = WPGL_Ranks_Rewards_Processor::get_user_points_multiplier($current_user_id);
			if ($multiplier > 1) {
				$enabled_earning = array_map(function($action) use ($multiplier) {
					if (isset($action['type']) && $action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && isset($action['points'])) {
						$boosted = floatval($action['points']) * $multiplier;
						// Keep whole numbers as ints; allow fractional rates (e.g. 6.25).
						$action['points'] = ($boosted == floor($boosted)) ? (int) $boosted : round($boosted, 2);
					}
					return $action;
				}, $enabled_earning);
			}
		}
		$enabled_redeem = array_filter($redeem_actions, function($action) {
			return !empty($action['enabled']);
		});

		$data['pointsProgram'] = array(
			'earningActions' => array_values($enabled_earning),
			'redeemActions' => array_values($enabled_redeem),
		);

		// Get ranks data (all ranks with their benefits) - available to all users
		$ranks_data = array();

		if (class_exists('WPGL_Ranks_Database')) {
			$ranks = WPGL_Ranks_Database::get_ranks(true); // Only active ranks

			foreach ($ranks as $rank) {
				$benefits = WPGL_Ranks_Database::get_rank_rewards($rank->id, true);

				$formatted_benefits = array_map(function($benefit) {
					$meta = null;
					if ($benefit->meta) {
						$meta = json_decode($benefit->meta, true);
					}

					return array(
						'id' => intval($benefit->id),
						'type' => $benefit->type,
						'title' => $benefit->title,
						'meta' => $meta,
						'active' => (bool)$benefit->active
					);
				}, $benefits);

				$ranks_data[] = array(
					'id' => intval($rank->id),
					'name' => $rank->name,
					'milestone' => intval($rank->milestone),
					'badgeUrl' => $rank->badge_url,
					'active' => (bool)$rank->active,
					'benefits' => $formatted_benefits,
				);
			}
		}

		$data['ranks'] = $ranks_data;

		return new WP_REST_Response($data, 200);
	}


}

