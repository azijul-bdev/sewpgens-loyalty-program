<?php

/**
 * Central settings definitions for the points system
 */
class WPGL_Points_Settings
{
	/**
	 * WordPress option keys used in the plugin
	 */
	const OPTION_BRANDING = 'sewpgens_loyalty_branding';
	const OPTION_REDEEM_ACTIONS = 'sewpgens_loyalty_points_redeem_actions';
	const OPTION_POINTS_SETTINGS = 'sewpgens_loyalty_points_settings';
	const OPTION_PROGRAM_ACTIVE = 'sewpgens_loyalty_points_program_active';
	const OPTION_TEST_MODE = 'sewpgens_loyalty_test_mode';
	const OPTION_EARNING_ACTIONS = 'sewpgens_loyalty_points_earning_actions';
	const OPTION_DB_VERSION = 'sewpgens_loyalty_db_version';
	const OPTION_EMAILS = 'sewpgens_loyalty_emails';
	const OPTION_TELEGRAM_ACTION_ADDED = 'sewpgens_loyalty_telegram_action_added';

	/**
	 * Get default earning actions
	 */
	public static function get_default_earning_actions()
	{
		return [
			[
				'id' => 1,
				'type' => WPGL_Points_Source_Type::REGISTRATION,
				'enabled' => false,
				'title' => 'Registration',
				'points' => 100
			],
			[
				'id' => 2,
				'type' => WPGL_Points_Source_Type::PLACE_ORDER,
				'enabled' => false,
				'title' => 'Place Order',
				'points' => 1
			],
			[
				'id' => 3,
				'type' => WPGL_Points_Source_Type::PRODUCT_REVIEW,
				'enabled' => false,
				'title' => 'Product Review',
				'points' => 50
			],
			[
				'id' => 4,
				'type' => WPGL_Points_Source_Type::BIRTHDAY,
				'enabled' => false,
				'title' => 'Add Birthday',
				'points' => 200
			]
		];
	}

	/**
	 * Core points settings
	 */
	public static function get_default_settings()
	{
		return [

			// Points naming
			'pointsNameSingular' => 'Point',
			'pointsNamePlural' => 'Points',
			'pointsIcon' => '', // URL to custom points icon (SVG preferred)

			// Points conversion
			'conversionRateEnabled' => false,
			'autoOpenPointsRedemption' => false,
			'conversionRate' => [
				'points' => 1,    // Points needed
				'value' => 1,       // Currency value
				'minPoints' => 1, // Minimum points required
				'maxPoints' => 1000, // Maximum points allowed
				'includeShipping' => false, // Whether to include shipping in discount calculation
				'excludeTaxes' => false // Whether to exclude taxes from points calculation
			],

			// Expiration settings
			'expirePointsProgram' => false,
			'expirationPeriod' => '',

			// Subscription settings
			'autoApplySubscriptionRenewal' => false,

			// Product settings
			'excludeSaleProducts' => false,

			// Coupon settings
			'couponPrefix' => 'loyalty',
			'pointsRounding' => 'ceil', // ceil, floor

			// User settings
			'assignToGuests' => false,
			'allowedRoles' => [], // Empty array means all users allowed

			// Enrollment settings (GDPR opt-in)
			'requireEnrollment' => false,
			'enrollmentHeading' => 'Join our Loyalty Program',
			'enrollmentDescription' => 'Earn points on every purchase, unlock exclusive ranks with special rewards, and refer friends for bonus discounts. Join now and start saving!',
			'enrollmentButtonText' => 'Join Now',
			'enrollmentPrivacyUrl' => '',

			// Integration settings
			'integrations' => [
				'klaviyo' => [
					'enabled' => false,
					'api_key' => '',
				],
				'mailchimp' => [
					'enabled' => false,
					'api_key' => '',
				],
				'zapier' => [
					'enabled' => false,
					'webhook_url' => ''
				],
				'omnisend' => [
					'enabled' => false,
					'api_key' => '',
				],
				'brevo' => [
					'enabled' => false,
					'api_key' => '',
				]
			],

			// Email settings - use WPGL_Emails class for default settings
			'email_settings' => WPGL_Emails::get_default_settings(),

			// Social media URLs
			'facebookPageUrl' => '',
			'twitterPageUrl' => '',
			'instagramPageUrl' => '',
			'tiktokPageUrl' => '',
			'telegramPageUrl' => '',
			'placeOrderPageUrl' => function_exists('wc_get_page_id') && function_exists('get_permalink') && did_action('wp_loaded') ? get_permalink(wc_get_page_id('shop')) : '',
			'productReviewPageUrl' => function_exists('wc_get_page_id') && function_exists('get_permalink') && did_action('wp_loaded') ? get_permalink(wc_get_page_id('shop')) : '',

			// Authentication URLs
			// @todo: Depricated, remove in future
			'registerPageUrl' => '',
			'signInPageUrl' => '',
			// @todo: Depricated DONE

			// Display settings
			'branding' => [
				'title' => 'You have {{points}} {{points_label}}',
				'subtitle' => 'Earn points for purchases and actions you take on our website. Redeem them at checkout for discounts.',
				'primary_color' => '#be8b3b',
				'showPointsEarningAboveProductPrice' => false,
				'showPointsEarningInCart' => false,
				'hidePointsBoxZeroBalance' => false
			],

			// Default earning actions
			'earning_actions' => self::get_default_earning_actions()
		];
	}

	/**
	 * Get default email settings
	 *
	 * @return array Default email settings
	 * @deprecated Use WPGL_Emails::get_default_settings() instead
	 */
	public static function get_default_emails()
	{
		return WPGL_Emails::get_default_settings();
	}

	/**
	 * Get default branding settings
	 */
	public static function get_default_branding()
	{
		return [
			'title' => 'You have {{points}} {{points_label}}',
			'subtitle' => 'Earn points for purchases and other actions, then redeem them for discounts.',
			'primary_color' => '#be8b3b',
			'showPointsEarningAboveProductPrice' => false,
			'pointsEarningTemplate' => 'Earn {{points}} {{points_label}} when you buy this product!',
			'showPointsEarningAboveReviewForm' => false,
			'pointsReviewsEarningTemplate' => 'Earn {{points}} {{points_label}} when you review this product!',
			'showPointsEarningOnArchivePage' => false,
			'pointsArchiveEarningTemplate' => 'Earn {{points}} {{points_label}}',
			'showPointsEarningInCart' => false,
			'hidePointsBoxZeroBalance' => false,
			'showPointsRedemptionOnCart' => false,
		];
	}

	/**
	 * Add the "Telegram join" earning action to the store's saved actions, once.
	 *
	 * Runs on load rather than on activation, because replacing the plugin's files (upload or
	 * deploy) doesn't trigger activation. The flag makes it run a single time, so an action the
	 * store later edits, disables or deletes is left alone. Customers don't see the action until
	 * the Telegram Channel URL is set.
	 *
	 * @internal
	 * @return void
	 */
	public static function maybe_add_telegram_action()
	{
		if (get_option(self::OPTION_TELEGRAM_ACTION_ADDED)) {
			return;
		}

		$actions = get_option(self::OPTION_EARNING_ACTIONS, false);
		if (!is_array($actions)) {
			return; // Not set up yet: activation saves the defaults first.
		}

		// add_option() fails if another request got here first, so the action is never added twice.
		if (!add_option(self::OPTION_TELEGRAM_ACTION_ADDED, '1')) {
			return;
		}

		if (in_array(WPGL_Points_Source_Type::TELEGRAM_JOIN, array_column($actions, 'type'), true)) {
			return;
		}

		$ids = array_map('intval', array_column($actions, 'id'));
		$actions[] = [
			'id' => ($ids ? max($ids) : 0) + 1,
			'type' => WPGL_Points_Source_Type::TELEGRAM_JOIN,
			'enabled' => true,
			'title' => 'Join our Telegram channel',
			'points' => 50
		];
		update_option(self::OPTION_EARNING_ACTIONS, $actions);
	}

	/**
	 * Initialize default settings if not set
	 * Should only be called during plugin activation
	 */
	public static function init_default_settings()
	{
		// Check if the option exists in the database, not if the returned value is empty
		$earning_actions_option_exists = get_option(self::OPTION_EARNING_ACTIONS, false) !== false;

		if (!$earning_actions_option_exists) {
			update_option(self::OPTION_EARNING_ACTIONS, self::get_default_earning_actions());
			update_option(self::OPTION_TEST_MODE, '1');
		}

		// Initialize default branding settings if not set
		$branding = get_option(self::OPTION_BRANDING, false);
		if ($branding === false) {
			update_option(self::OPTION_BRANDING, wp_json_encode(self::get_default_branding()));
		}

		// Initialize default email settings if not set
		$emails = get_option(self::OPTION_EMAILS, false);
		if ($emails === false) {
			update_option(self::OPTION_EMAILS, wp_json_encode(WPGL_Emails::get_default_settings()));
		}
	}
}
