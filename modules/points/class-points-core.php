<?php

/**
 * Core points functionality and activation management
 */
class WPGL_Points_Core implements WPGL_Module
{
	/** @var string Order meta: customer who received the order's points, when it isn't the order's own user. */
	const ORDER_POINTS_OWNER_META = '_sewpgens_loyalty_points_owner_id';

	private static $instance = null;

	/** @var int|null $calculating_for_user User whose rank multiplier applies while order points are calculated; null = current user. */
	public static $calculating_for_user = null;

	public static function init()
	{
		// Check if points program is active
		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}

		// Register with container
		WPGL_Container::register('points', function () {
			return self::$instance;
		});

		// Register points update action
		add_action('sewpgens_loyalty_update_points', array('WPGL_Database', 'update_user_points'), 10, 6);

		// Initialize hooks and admin classes
		WPGL_Points_Roles::init();
		WPGL_Points_Hooks::init();
		WPGL_Points_Admin::init();
		WPGL_Points_Products::init();
		WPGL_Points_Redeem::init();
		WPGL_Points_Expiry::init();

		// Initialize checkout class
		WPGL_Points_Checkout::init();

		// Register translatable strings for WPML/Polylang
		self::register_translatable_strings();
	}

	/**
	 * Check if points program is active
	 */
	public static function is_active()
	{
		return get_option(WPGL_Points_Settings::OPTION_PROGRAM_ACTIVE, '0') === '1';
	}

	/**
	 * Whether an order was placed by a staff member on behalf of a customer.
	 *
	 * Sales representatives order while signed in to their own account, so the order's user is
	 * the representative and the customer is only known by the billing email. An order with the
	 * staff member's own email is their personal purchase and is treated like any other order.
	 *
	 * @param  \WC_Order  $order
	 * @return bool
	 */
	public static function is_order_placed_by_staff($order)
	{
		$user = get_userdata($order->get_user_id());
		if (!$user) {
			return false;
		}

		/**
		 * Filter the roles that place orders on behalf of customers.
		 *
		 * @param string[] $roles Role slugs.
		 */
		$staff_roles = apply_filters('sewpgens_loyalty_staff_roles', ['administrator', 'shop_manager', 'employee']);
		if (!array_intersect($staff_roles, (array) $user->roles)) {
			return false;
		}

		return strcasecmp(trim((string) $order->get_billing_email()), $user->user_email) !== 0;
	}

	/**
	 * User who earns the points of an order.
	 *
	 * For staff orders this is the customer account with the order's billing email, or 0 when the
	 * customer has no account. For every other order it is the order's own user (0 for guests).
	 * Once points were awarded to a customer it stays that customer, even if the email is edited.
	 *
	 * @param  \WC_Order  $order
	 * @return int
	 */
	public static function get_order_points_user_id($order)
	{
		$owner_id = (int) $order->get_meta(self::ORDER_POINTS_OWNER_META);
		if ($owner_id) {
			return $owner_id;
		}

		if (!self::is_order_placed_by_staff($order)) {
			return (int) $order->get_user_id();
		}

		$email = trim((string) $order->get_billing_email());
		$customer = $email !== '' ? get_user_by('email', $email) : false;

		return $customer ? (int) $customer->ID : 0;
	}

	/**
	 * Get points name based on amount
	 */
	public static function get_points_label($amount)
	{
		$settings = self::get_settings();
		$singular = $settings['pointsNameSingular'] ?? 'point';
		$plural = $settings['pointsNamePlural'] ?? 'points';

		// Use the singular label only for exactly one point. Compare loosely so a
		// float (floatval('1') === 1.0) or numeric string still counts as singular;
		// a strict `=== 1` would fail for 1.0 and wrongly show the plural label.
		$is_singular = ((float) $amount == 1.0);

		// Allow translation plugins to translate the label
		// WPML/Polylang: uses wpml_translate_single_string
		// TranslatePress: uses trp_translate filter on the final string
		$label = $is_singular ? $singular : $plural;
		$label = apply_filters('wpml_translate_single_string', $label, 'sewpgens-loyalty-program', $is_singular ? 'Points Name Singular' : 'Points Name Plural');
		$label = apply_filters('sewpgens_loyalty_points_label', $label, $amount, $singular, $plural);

		return $label;
	}

	/**
	 * Register strings with WPML/Polylang for translation
	 */
	public static function register_translatable_strings()
	{
		$settings = self::get_settings();
		$branding = self::get_branding();

		$strings = [
			'Points Name Singular' => $settings['pointsNameSingular'] ?? 'Point',
			'Points Name Plural' => $settings['pointsNamePlural'] ?? 'Points',
			'Branding Title' => $branding['title'] ?? '',
			'Branding Subtitle' => $branding['subtitle'] ?? '',
			'Points Earning Template' => $branding['pointsEarningTemplate'] ?? '',
			'Review Points Earning Template' => $branding['pointsReviewsEarningTemplate'] ?? '',
			'Archive Points Earning Template' => $branding['pointsArchiveEarningTemplate'] ?? '',
		];

		foreach ($strings as $name => $value) {
			if (!empty($value)) {
				do_action('wpml_register_single_string', 'sewpgens-loyalty-program', $name, $value);
			}
		}

		// Register dynamic earning/redeem action titles so translators can find
		// them in String Translation. The source title is used as the string
		// name, so the same title used by multiple actions shares one translation.
		$action_titles = [];
		foreach (self::get_earning_actions() as $action) {
			if (!empty($action['title'])) {
				$action_titles[$action['title']] = $action['title'];
			}
		}
		foreach (self::get_redeem_actions() as $action) {
			if (!empty($action['title'])) {
				$action_titles[$action['title']] = $action['title'];
			}
		}
		foreach ($action_titles as $title) {
			do_action('wpml_register_single_string', 'sewpgens-loyalty-program', 'Action Title: ' . $title, $title);
		}
	}

	/**
	 * Translate a dynamic earning/reward action title via WPML/Polylang.
	 *
	 * Titles are registered under the plugin's string context by
	 * register_translatable_strings(), keyed by the source title itself.
	 *
	 * @param string $title Source (admin-entered) action title.
	 * @return string Translated title for the current language, or the source.
	 */
	public static function translate_action_title($title)
	{
		if (!is_string($title) || $title === '') {
			return $title;
		}

		// WPML/Polylang: swaps the source for the current-language translation.
		$translated = apply_filters('wpml_translate_single_string', $title, 'sewpgens-loyalty-program', 'Action Title: ' . $title);

		// Generic hook for TranslatePress/custom setups (mirrors the branding and
		// points-label filters). No-op when nothing is attached.
		return apply_filters('sewpgens_loyalty_action_title', $translated, $title);
	}

	/**
	 * Format points amount with label
	 *
	 * @param int $amount Points amount
	 * @return string Formatted points string
	 */
	public static function format_points($amount)
	{
		return sprintf(
			'%d %s',
			$amount,
			self::get_points_label($amount)
		);
	}

	/**
	 * Get points icon HTML
	 *
	 * @param string $size Size for the icon (default: '1em')
	 * @param string $vertical_align Vertical alignment (default: 'middle')
	 * @return string Icon HTML (custom icon if set, otherwise default SVG)
	 */
	public static function get_points_icon($size = '24px', $vertical_align = 'middle')
	{
		$settings = self::get_settings();
		$custom_icon = $settings['pointsIcon'] ?? '';

		if (!empty($custom_icon)) {
			// Return custom icon as img tag
			return '<img src="' . esc_url($custom_icon) . '" alt="Points" style="width: ' . esc_attr($size) . '; height: ' . esc_attr($size) . '; vertical-align: ' . esc_attr($vertical_align) . '; display: inline-block;" />';
		}

		// Default points icon SVG
		return '<svg width="25" height="24" viewBox="0 0 25 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="width: ' . esc_attr($size) . '; height: ' . esc_attr($size) . '; vertical-align: ' . esc_attr($vertical_align) . ';"><path fill-rule="evenodd" clip-rule="evenodd" d="M8.40585 5.78711C8.23261 5.4368 8.13525 5.04227 8.13525 4.625C8.13525 3.17525 9.31051 2 10.7603 2C11.4948 2 12.1588 2.30168 12.6353 2.78788C13.1117 2.30168 13.7757 2 14.5103 2C15.96 2 17.1353 3.17525 17.1353 4.625C17.1353 5.04227 17.0379 5.4368 16.8647 5.78711H19.1433C20.386 5.78711 21.3933 6.79447 21.3933 8.03711V8.50001C21.3933 9.31501 20.96 10.0288 20.3112 10.4236V19C20.3112 20.2426 19.3038 21.25 18.0612 21.25H7.2096C5.96696 21.25 4.9596 20.2426 4.9596 19V10.4236C4.31077 10.0288 3.87744 9.31501 3.87744 8.50001V8.03711C3.87744 6.79447 4.8848 5.78711 6.12744 5.78711H8.40585ZM14.5103 3.5C13.8889 3.5 13.3853 4.00368 13.3853 4.625V5.75H14.5103C15.1316 5.75 15.6353 5.24632 15.6353 4.625C15.6353 4.00368 15.1316 3.5 14.5103 3.5ZM11.8853 5.75V4.625C11.8853 4.00368 11.3816 3.5 10.7603 3.5C10.1389 3.5 9.63525 4.00368 9.63525 4.625C9.63525 5.24632 10.1389 5.75 10.7603 5.75H11.8853ZM18.8112 10.75H6.4596V19C6.4596 19.4142 6.79538 19.75 7.2096 19.75H18.0612C18.4754 19.75 18.8112 19.4142 18.8112 19V10.75ZM19.1433 9.25001C19.5576 9.25001 19.8933 8.91422 19.8933 8.50001V8.03711C19.8933 7.6229 19.5576 7.28711 19.1433 7.28711H6.12744C5.71323 7.28711 5.37744 7.6229 5.37744 8.03711V8.50001C5.37744 8.91422 5.71323 9.25001 6.12744 9.25001H19.1433Z" fill="#323544"/></svg>';
	}

	/**
	 * Calculate points for amount
	 */
	public static function calculate_points_for_amount($amount)
	{
		$settings = self::get_settings();
		if (!isset($settings['conversionRate']) || !isset($settings['conversionRateEnabled']) || !$settings['conversionRateEnabled']) {
			return 0;
		}
		$conversion = $settings['conversionRate'];
		return round(($amount * $conversion['points']) / $conversion['value']);
	}

	/**
	 * Check if points expiration is enabled
	 */
	public static function is_expiration_enabled()
	{
		$settings = self::get_settings();
		return isset($settings['expirePointsProgram']) && $settings['expirePointsProgram'] === true;
	}

	/**
	 * Check if auto-apply points discount on subscription renewals is enabled
	 */
	public static function is_subscription_renewal_auto_apply_enabled()
	{
		$settings = self::get_settings();
		return isset($settings['autoApplySubscriptionRenewal']) && $settings['autoApplySubscriptionRenewal'] === true;
	}

	/**
	 * Get points expiration period in days
	 */
	public static function get_expiration_period()
	{
		$settings = self::get_settings();
		return isset($settings['expirationPeriod']) ? (int)$settings['expirationPeriod'] : 0;
	}

	/**
	 * Get all points settings
	 */
	public static function get_settings()
	{
		$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
		return wp_parse_args(json_decode($settings, true), WPGL_Points_Settings::get_default_settings());
	}

	/**
	 * Get earning actions
	 */
	public static function get_earning_actions()
	{
		return get_option(WPGL_Points_Settings::OPTION_EARNING_ACTIONS, WPGL_Points_Settings::get_default_earning_actions());
	}

	/**
	 * Get redeem actions
	 *
	 * @return array Filtered redeem actions
	 */
	public static function get_redeem_actions()
	{
		$redeem_actions = get_option(WPGL_Points_Settings::OPTION_REDEEM_ACTIONS, []);

		/**
		 * Filter the redeem actions before returning them.
		 * This allows developers to modify, filter, or hide redeem actions based on custom conditions.
		 *
		 * @since 1.0.0
		 * @param array $redeem_actions Array of redeem actions
		 * @param int   $user_id        Current user ID (0 if not logged in)
		 */
		return apply_filters('sewpgens_loyalty_get_redeem_actions', $redeem_actions, get_current_user_id());
	}

	/**
	 * Get branding settings
	 *
	 * @return array Branding settings
	 */
	public static function get_branding()
	{
		$branding = get_option(WPGL_Points_Settings::OPTION_BRANDING, '{}');
		$settings = wp_parse_args(json_decode($branding, true), WPGL_Points_Settings::get_default_branding());

		// Translate strings for WPML/Polylang/TranslatePress on frontend only
		if (!is_admin() && !wp_doing_ajax() && !defined('REST_REQUEST')) {
			$translatable = [
				'title' => 'Branding Title',
				'subtitle' => 'Branding Subtitle',
				'pointsEarningTemplate' => 'Points Earning Template',
				'pointsReviewsEarningTemplate' => 'Review Points Earning Template',
				'pointsArchiveEarningTemplate' => 'Archive Points Earning Template',
			];

			foreach ($translatable as $key => $name) {
				if (!empty($settings[$key])) {
					$settings[$key] = apply_filters('wpml_translate_single_string', $settings[$key], 'sewpgens-loyalty-program', $name);
					$settings[$key] = apply_filters('sewpgens_loyalty_branding_string', $settings[$key], $key);
				}
			}
		}

		return $settings;
	}

	/**
	 * Get user points history
	 *
	 * @param int $user_id User ID
	 * @return array
	 */
	public static function get_user_points_history($user_id)
	{
		global $wpdb;
		$table = $wpdb->prefix . WPGL_Database::$table_prefix . 'loyalty_points_log';

		// Direct query is used for performance with large transaction histories
		// Caching is not beneficial as this data is user-specific and changes frequently
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `" . esc_sql($table) . "` WHERE user_id = %d ORDER BY timestamp DESC LIMIT 50",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Helper function to get user points
	 *
	 * @param int|null $user_id User ID (optional, defaults to current user)
	 * @param bool $format Whether to return formatted points string (with label) or raw number
	 * @return string|int Formatted points string or raw points number
	 */
	public static function get_points($user_id = null, $format = false)
	{
		// If no user_id provided, get current user
		if (null === $user_id) {
			$user_id = get_current_user_id();
		}

		// Get points from database
		$points = WPGL_Database::get_user_points($user_id);

		// Return formatted string or raw number
		return $format ? self::format_points($points) : $points;
	}

	/**
	 * Get formatted source description
	 *
	 * @param string $source Source type from log
	 * @param string|int|null $reference_id Optional reference ID (like order number)
	 * @return string Formatted description
	 */
	public static function get_source_description($source, $reference_id = null)
	{
		switch ($source) {
			case WPGL_Points_Source_Type::REGISTRATION:
				return __('Registration bonus', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::PLACE_ORDER:
				/* translators: %s: Order ID */
				return $reference_id ? sprintf(__('Order #%s', WPGENS_LOYALTY_TEXT_DOMAIN), $reference_id) : __('Order', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::ORDER_CANCELLED:
				/* translators: %s: Order ID */
				return $reference_id ? sprintf(__('Order #%s cancelled', WPGENS_LOYALTY_TEXT_DOMAIN), $reference_id) : __('Order cancelled', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::ORDER_REFUNDED:
				/* translators: %s: Order ID */
				return $reference_id ? sprintf(__('Order #%s refunded', WPGENS_LOYALTY_TEXT_DOMAIN), $reference_id) : __('Order refunded', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::FACEBOOK_LIKE:
				return __('Facebook like', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::TWITTER_FOLLOW:
				return __('Twitter follow', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::INSTAGRAM_LIKE:
				return __('Instagram like', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::TIKTOK_LIKE:
				return __('TikTok like', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::TELEGRAM_JOIN:
				return __('Joined Telegram channel', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::PRODUCT_REVIEW:
				return __('Product review', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::BIRTHDAY:
				return __('Birthday bonus', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::REFER_FRIEND:
				return __('Referral bonus', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::MEMBERSHIP:
				return __('Membership bonus', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::IMPORT:
				return __('Imported points', WPGENS_LOYALTY_TEXT_DOMAIN);
			case WPGL_Points_Source_Type::MANUAL:
				return __('Manual adjustment', WPGENS_LOYALTY_TEXT_DOMAIN);
			default:
				return ucfirst(str_replace('_', ' ', strtolower($source)));
		}
	}

	/**
	 * Get icon HTML for action type
	 *
	 * @param string $action_type Action type from WPGL_Points_Source_Type
	 * @return string Icon HTML
	 */
	public static function get_action_icon($action_type)
	{
		switch ($action_type) {
			case WPGL_Points_Source_Type::REGISTRATION:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><polyline points="17 11 19 13 23 9"></polyline></svg>';

			case WPGL_Points_Source_Type::PLACE_ORDER:
				return '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007zM8.625 10.5a.375.375 0 11-.75 0 .375.375 0 01.75 0zm7.5 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"></path></svg>';

			case WPGL_Points_Source_Type::FACEBOOK_LIKE:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path></svg>';

			case WPGL_Points_Source_Type::TWITTER_FOLLOW:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M14.095479,10.316482L22.286354,1h-1.940718l-7.115352,8.087682L7.551414,1H1l8.589488,12.231093L1,23h1.940717  l7.509372-8.542861L16.448587,23H23L14.095479,10.316482z M11.436522,13.338465l-0.871624-1.218704l-6.924311-9.68815h2.981339  l5.58978,7.82155l0.867949,1.218704l7.26506,10.166271h-2.981339L11.436522,13.338465z" fill="#323544"/></svg>';

			case WPGL_Points_Source_Type::INSTAGRAM_LIKE:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line></svg>';

			case WPGL_Points_Source_Type::TIKTOK_LIKE:
				return '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12.4381 2.01667C13.5298 2 14.6131 2.00833 15.6964 2C15.7631 3.27498 16.2214 4.57497 17.1548 5.47496C18.0881 6.39995 19.4047 6.82494 20.688 6.9666V10.3249C19.488 10.2832 18.2797 10.0332 17.1881 9.51656C16.7131 9.29991 16.2714 9.02491 15.8381 8.74157C15.8298 11.1749 15.8464 13.6082 15.8214 16.0332C15.7548 17.1998 15.3714 18.3581 14.6964 19.3164C13.6048 20.9164 11.7131 21.9581 9.7715 21.9914C8.57986 22.0581 7.38819 21.7331 6.37154 21.1331C4.68823 20.1414 3.50492 18.3248 3.32992 16.3748C3.31325 15.9582 3.30492 15.5415 3.32158 15.1332C3.47158 13.5499 4.25491 12.0332 5.47156 10.9999C6.85488 9.7999 8.78817 9.22491 10.5965 9.56656C10.6131 10.7999 10.5631 12.0332 10.5631 13.2665C9.73816 12.9999 8.77151 13.0749 8.04652 13.5749C7.52153 13.9165 7.12154 14.4415 6.91319 15.0332C6.7382 15.4582 6.7882 15.9248 6.79654 16.3748C6.99654 17.7415 8.31318 18.8914 9.71316 18.7665C10.6465 18.7581 11.5381 18.2165 12.0215 17.4248C12.1798 17.1498 12.3548 16.8665 12.3631 16.5415C12.4465 15.0498 12.4131 13.5665 12.4215 12.0749C12.4298 8.71657 12.4131 5.36661 12.4381 2.01667Z" fill="#323544"/></svg>';

			case WPGL_Points_Source_Type::TELEGRAM_JOIN:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><path d="M21 4L3 11l5.5 2L18 7l-7 7.5 6.5 5z"></path><path d="M8.5 13v6l3-3.5"></path></svg>';

			case WPGL_Points_Source_Type::PRODUCT_REVIEW:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-star-icon lucide-star"><path d="M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z"/></svg>';

			case WPGL_Points_Source_Type::BIRTHDAY:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-cake-icon lucide-cake"><path d="M20 21v-8a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8"/><path d="M4 16s.5-1 2-1 2.5 2 4 2 2.5-2 4-2 2.5 2 4 2 2-1 2-1"/><path d="M2 21h20"/><path d="M7 8v3"/><path d="M12 8v3"/><path d="M17 8v3"/><path d="M7 4h.01"/><path d="M12 4h.01"/><path d="M17 4h.01" fill="#323544"/></svg>';

			case WPGL_Points_Source_Type::REFER_FRIEND:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-user-plus-icon lucide-user-plus"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11" fill="#323544"/></svg>';

			case WPGL_Points_Source_Type::MEMBERSHIP:
				return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="5" rx="2"/><path d="M12 12h.01"/><path d="M17 12h.01"/><path d="M7 12h.01"/></svg>';

			default:
				return '';
		}
	}

	/**
	 * Parse branding text placeholders
	 *
	 * @param string $text Text with placeholders
	 * @param int|null $user_id User ID (optional, defaults to current user)
	 * @return string Parsed text with placeholders replaced
	 */
	public static function parse_branding_placeholders($text, $user_id = null, $use_spans = false)
	{
		if (empty($text)) {
			return $text;
		}

		// Get user ID if not provided
		if ($user_id === null) {
			$user_id = get_current_user_id();
		}

		// Get user points
		$points = $user_id ? WPGL_Database::get_user_points($user_id) : 0;

		// Get points label
		$points_label = self::get_points_label($points);

		if ($use_spans) {
			// Wrap dynamic values in spans so translation plugins (TranslatePress)
			// can distinguish static text from dynamic values
			$replacements = [
				'{{points}}' => '<span class="sewpgens-loyalty-dynamic" data-trp-gettext>' . esc_html($points) . '</span>',
				'{{points_label}}' => '<span class="sewpgens-loyalty-dynamic" data-trp-gettext>' . esc_html($points_label) . '</span>',
			];
		} else {
			$replacements = [
				'{{points}}' => $points,
				'{{points_label}}' => $points_label,
			];
		}

		return str_replace(array_keys($replacements), array_values($replacements), $text);
	}

	/**
	 * Calculate points value in WooCommerce currency
	 *
	 * @param int $points Number of points
	 * @return string Formatted price string
	 */
	public static function calculate_points_value($points)
	{
		if (!function_exists('wc_price')) {
			return '0';
		}

		$settings = self::get_settings();
		if (!isset($settings['conversionRate']) || !isset($settings['conversionRateEnabled']) || !$settings['conversionRateEnabled']) {
			return '0';
		}

		$conversion = $settings['conversionRate'];
		$value = ($points / $conversion['points']) * $conversion['value'];
		return wc_price($value);
	}

	/**
	 * Process points redemption
	 * Shared logic for both AJAX and REST API endpoints
	 *
	 * @param int $user_id User ID
	 * @param string $redeem_action_id Redeem action ID
	 * @return array|WP_Error Array with success data or WP_Error on failure
	 */
	public static function process_redemption($user_id, $redeem_action_id)
	{
		// Validate user
		if (!$user_id || !get_userdata($user_id)) {
			return new WP_Error('invalid_user', __('Invalid user.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Get redeem action details
		$redeem_actions = get_option(WPGL_Points_Settings::OPTION_REDEEM_ACTIONS, array());
		$redeem_action = null;

		foreach ($redeem_actions as $action) {
			if ((string)$action['id'] === (string)$redeem_action_id && $action['enabled']) {
				$redeem_action = $action;
				break;
			}
		}

		if (!$redeem_action) {
			return new WP_Error('invalid_redeem_action', __('Invalid redemption reward.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		/**
		 * Filter to validate if a user can redeem points.
		 * Return WP_Error to prevent redemption with a custom error message.
		 *
		 * @since 1.0.0
		 * @param bool|WP_Error $can_redeem     True to allow, WP_Error to prevent with custom message
		 * @param int           $user_id        User ID attempting to redeem
		 * @param array         $redeem_action  The redeem action being processed
		 */
		$can_redeem = apply_filters('sewpgens_loyalty_can_redeem_points', true, $user_id, $redeem_action);

		if (is_wp_error($can_redeem)) {
			return $can_redeem;
		}

		// Check if user has enough points
		$user_points = WPGL_Database::get_user_points($user_id);
		if ($user_points < $redeem_action['points']) {
			return new WP_Error('insufficient_points', __('Not enough points.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Handle usage limit - default to 1 (one-time use), 0 means unlimited
		$usage_limit = isset($redeem_action['settings']['usageLimit']) ? intval($redeem_action['settings']['usageLimit']) : 1;
		if ($usage_limit === 0) {
			// 0 means unlimited - use null
			$usage_limit = null;
		}

		// Prepare coupon data
		$coupon_data = [
			'discount_type' => $redeem_action['settings']['type'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
			'amount' => $redeem_action['value'] ?? 0,
			'user_id' => $user_id,
			/* translators: %s: reward title/name */
			'description' => sprintf(__('Loyalty reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $redeem_action['title']),
			'usage_limit' => $usage_limit,
			'usage_limit_per_user' => $usage_limit,
			'individual_use' => true,
			'prefix' => !empty($redeem_action['settings']['prefix']) ? $redeem_action['settings']['prefix'] : '',
			'loyalty_meta' => [
				'_loyalty_source' => 'points',
			],
		];

		// Handle free shipping type
		// Check both the type field (legacy) and the freeShipping flag (set by admin UI)
		if (
			(isset($redeem_action['settings']['type']) && $redeem_action['settings']['type'] === WPGL_Coupon_Type::FREE_SHIPPING) ||
			!empty($redeem_action['settings']['freeShipping'])
		) {
			$coupon_data['discount_type'] = WPGL_Coupon_Type::CART_DISCOUNT;
			$coupon_data['amount'] = 0;
			$coupon_data['free_shipping'] = true;
		}

		// Add optional settings
		if (!empty($redeem_action['settings']['minimumSpent'])) {
			$coupon_data['minimum_amount'] = floatval($redeem_action['settings']['minimumSpent']);
		}
		if (!empty($redeem_action['settings']['duration'])) {
			$coupon_data['date_expires'] = strtotime('+' . intval($redeem_action['settings']['duration']) . ' days');
		}
		if (!empty($redeem_action['settings']['includeProducts'])) {
			$coupon_data['product_ids'] = array_map(function($item) {
				return is_array($item) ? intval($item['value']) : intval($item);
			}, $redeem_action['settings']['includeProducts']);
		}
		if (!empty($redeem_action['settings']['excludeProducts'])) {
			$coupon_data['excluded_product_ids'] = array_map(function($item) {
				return is_array($item) ? intval($item['value']) : intval($item);
			}, $redeem_action['settings']['excludeProducts']);
		}
		if (!empty($redeem_action['settings']['includeCategories'])) {
			$coupon_data['product_categories'] = array_map(function($item) {
				return is_array($item) ? intval($item['value']) : intval($item);
			}, $redeem_action['settings']['includeCategories']);
		}
		if (!empty($redeem_action['settings']['excludeCategories'])) {
			$coupon_data['excluded_product_categories'] = array_map(function($item) {
				return is_array($item) ? intval($item['value']) : intval($item);
			}, $redeem_action['settings']['excludeCategories']);
		}
		if (!empty($redeem_action['settings']['limitUsageToXItems'])) {
			$coupon_data['limit_usage_to_x_items'] = intval($redeem_action['settings']['limitUsageToXItems']);
		}

		// Create coupon using service
		$coupon = WPGL_Coupon_Service::create_coupon($coupon_data);

		if (is_wp_error($coupon)) {
			return $coupon;
		}

		$coupon_code = $coupon->get_code();
		$coupon_id = $coupon->get_id();

		// Deduct points
		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			-$redeem_action['points'],
			WPGL_Points_Activity_Type::DEDUCT,
			WPGL_Points_Source_Type::REWARD_CLAIMED,
			$coupon_id,
			/* translators: %s: reward title/name */
			sprintf(__('Redeemed points for %s', WPGENS_LOYALTY_TEXT_DOMAIN), $redeem_action['title'])
		);

		// Get new balance after deduction
		$new_points_balance = WPGL_Database::get_user_points($user_id);

		// Send reward redeemed email
		WPGL_Emails::send_reward_redeemed_email(
			$user_id,
			$redeem_action['title'],
			$redeem_action['points'],
			$coupon_code,
			$new_points_balance
		);

		// Fire action after successful redemption
		do_action('sewpgens_loyalty_reward_redeemed', $user_id, $redeem_action, $coupon_code, $coupon_id);

		// Return success data
		return [
			'success' => true,
			'coupon_code' => $coupon_code,
			'coupon_id' => $coupon_id,
			'amount' => $redeem_action['settings']['type'] === 'percent' ? $redeem_action['value'] . '%' : wc_price($redeem_action['value']),
			'expires' => !empty($redeem_action['settings']['duration']) ? date_i18n(get_option('date_format'), strtotime("+" . $redeem_action['settings']['duration'] . " days")) : null,
			'points_deducted' => $redeem_action['points'],
			'new_balance' => $new_points_balance,
		];
	}
}