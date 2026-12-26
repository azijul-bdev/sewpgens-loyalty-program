<?php

/**
 * Widget Frontend class
 * Handles widget asset enqueuing and frontend integration
 */
class WPGL_Widget_Frontend
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
			add_action('wp_enqueue_scripts', array(self::$instance, 'enqueue_widget_assets'));
			add_action('wp_footer', array(self::$instance, 'render_widget_container'));
		}
	}

	/**
	 * Enqueue widget assets
	 */
	public function enqueue_widget_assets()
	{
		// Check if widget is enabled
		$widget_settings = get_option('sewpgens_loyalty_widget_settings', array());

		if (empty($widget_settings['enabled'])) {
			return;
		}

		// Check test mode
		if (!empty($widget_settings['test_mode']) && !current_user_can('administrator')) {
			return;
		}

		// Enqueue widget script
		$widget_js_file = WPGENS_LOYALTY_PLUGIN_PATH . 'widget/dist/index.js';

		if (file_exists($widget_js_file)) {
			wp_enqueue_script(
				'sewpgens-loyalty-widget',
				WPGENS_LOYALTY_PLUGIN_URL . 'widget/dist/index.js',
				array(),
				filemtime($widget_js_file),
				true
			);

			// Pass configuration to the widget (only non-user-specific data)
			$config = $this->get_widget_config();

			// Determine enrollment state for the widget
			$enrollment_required = class_exists('WPGL_Enrollment') && WPGL_Enrollment::is_enrollment_required();
			$is_enrolled = true; // Default: enrolled (no gate)
			if ($enrollment_required && is_user_logged_in()) {
				$is_enrolled = WPGL_Enrollment::is_user_enrolled(get_current_user_id());
			}

			wp_localize_script('sewpgens-loyalty-widget', 'sewpgensLoyaltyWidget', array(
				'apiUrl' => rest_url(WPGENS_LOYALTY_REST_API_ROUTE),
				'nonce' => wp_create_nonce('wp_rest'),
				'isLoggedIn' => is_user_logged_in(),
				'userId' => get_current_user_id(),
				'config' => $config,
				'enrollmentRequired' => $enrollment_required,
				'isEnrolled' => $is_enrolled,
				// Customer data removed due to caching - loaded via API instead
			));
		}
	}

	/**
	 * Render widget container in footer
	 */
	public function render_widget_container()
	{
		// Check if widget is enabled
		$widget_settings = get_option('sewpgens_loyalty_widget_settings', array());

		if (empty($widget_settings['enabled'])) {
			return;
		}

		// Check test mode
		if (!empty($widget_settings['test_mode']) && !current_user_can('administrator')) {
			return;
		}

		// Get referral code from URL if present
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Referral code is a public tracking parameter, not a form submission
		$referral_code = isset($_GET['ref']) ? sanitize_text_field(wp_unslash($_GET['ref'])) : '';

		echo '<div id="genie-beacon"></div>';

		// In test mode only administrators reach this point (checked above). The
		// widget bundle still hides itself in test mode unless this flag is set,
		// so let administrators preview it.
		if (!empty($widget_settings['test_mode'])) {
			echo '<script>window.genieUserCanViewTestMode = true;</script>';
		}

		// Add inline script to pass referral code to widget
		if (!empty($referral_code)) {
			?>
			<script>
				window.genieReferralCode = '<?php echo esc_js($referral_code); ?>';
			</script>
			<?php
		}
	}

	/**
	 * Get widget configuration
	 */
	private function get_widget_config()
	{
		$widget_settings = get_option('sewpgens_loyalty_widget_settings', array());
		// Merge with defaults to ensure all fields are available
		$widget_settings = wp_parse_args($widget_settings, WPGL_Widget_Settings::get_default_settings());

		$points_settings = get_option('sewpgens_loyalty_points_settings', '{}');

		// Decode points settings if JSON string
		if (is_string($points_settings)) {
			$points_settings = json_decode($points_settings, true) ?: array();
		}

		// Merge with defaults to ensure all fields are available
		$points_settings = wp_parse_args($points_settings, WPGL_Points_Settings::get_default_settings());

		$points_active = get_option('sewpgens_loyalty_points_program_active', '0') === '1';
		$referral_active = get_option('sewpgens_loyalty_referrals_program_active', '0') === '1';
		$ranks_active = get_option('sewpgens_loyalty_ranks_program_active', '0') === '1';

		$advocate_reward = get_option('sewpgens_loyalty_referrals_advocate_reward', array()); // Fixed: added 'referrals_'
		$friend_reward = get_option('sewpgens_loyalty_referrals_friend_reward', array()); // Fixed: added 'referrals_'

		// Decode if JSON strings
		if (is_string($advocate_reward)) {
			$advocate_reward = json_decode($advocate_reward, true) ?: array();
		}
		if (is_string($friend_reward)) {
			$friend_reward = json_decode($friend_reward, true) ?: array();
		}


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
			'ranksProgramActive' => $ranks_active,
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

			// Points settings
			'pointsName' => $points_settings['pointsNamePlural'],
			'pointsNameSingular' => $points_settings['pointsNameSingular'],

			// Currency & Ranking
			'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
			'currencySymbol' => function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$',
			'rankingSystem' => $ranks_active ? (WPGL_Ranks_Core::get_settings()['rankingSystem'] ?? 'points') : 'points',
			'locale' => get_locale(),

			// Translatable strings for the widget (i18n)
			'i18n' => array(
				// Ranks
				'needed' => __('needed', WPGENS_LOYALTY_TEXT_DOMAIN),
				'required' => __('required', WPGENS_LOYALTY_TEXT_DOMAIN),
				'spent' => __('spent', WPGENS_LOYALTY_TEXT_DOMAIN),
				'exclusiveRankStatus' => __('Exclusive Rank Status', WPGENS_LOYALTY_TEXT_DOMAIN),
				'enjoyPrestige' => __('Enjoy the prestige of this membership rank', WPGENS_LOYALTY_TEXT_DOMAIN),
				/* translators: %s: percentage number */
				'bonusOnAllPoints' => __('%s% bonus on all point earnings', WPGENS_LOYALTY_TEXT_DOMAIN),
				/* translators: %s: percentage number */
				'offAllPurchases' => __('%s% off all purchases', WPGENS_LOYALTY_TEXT_DOMAIN),
				'freeShippingAllOrders' => __('Free shipping on all orders', WPGENS_LOYALTY_TEXT_DOMAIN),
				'earlyAccessSales' => __('Early access to sales and new products', WPGENS_LOYALTY_TEXT_DOMAIN),
				// Redeem
				'loginRequired' => __('Login Required', WPGENS_LOYALTY_TEXT_DOMAIN),
				// Email / Referral
				'enterEmailAddress' => __('Please enter at least one email address', WPGENS_LOYALTY_TEXT_DOMAIN),
				'referralCodeNotFound' => __('Referral code not found', WPGENS_LOYALTY_TEXT_DOMAIN),
				'emailPlaceholder' => __('Enter email addresses separated by commas', WPGENS_LOYALTY_TEXT_DOMAIN),
				'invitesSentSuccess' => __('Invites sent successfully!', WPGENS_LOYALTY_TEXT_DOMAIN),
				'invalidEmailAddress' => __('Invalid email address: %s', WPGENS_LOYALTY_TEXT_DOMAIN),
				// Coupon / Reward formatting
				'freeShipping' => __('Free shipping', WPGENS_LOYALTY_TEXT_DOMAIN),
				/* translators: %s: percentage amount */
				'percentCoupon' => __('%s% coupon', WPGENS_LOYALTY_TEXT_DOMAIN),
				/* translators: %s: formatted price */
				'priceCoupon' => __('%s coupon', WPGENS_LOYALTY_TEXT_DOMAIN),
				// Error messages
				'cannotUseEmail' => __('You cannot use this email.', WPGENS_LOYALTY_TEXT_DOMAIN),
				'enterValidEmail' => __('Please enter valid email.', WPGENS_LOYALTY_TEXT_DOMAIN),
			),
		);

		return apply_filters('sewpgens_loyalty_widget_config', $config);
	}
}

