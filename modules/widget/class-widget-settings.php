<?php

/**
 * Widget Settings class
 * Manages widget configuration and settings
 */
class WPGL_Widget_Settings
{
	/**
	 * Get default widget settings
	 */
	public static function get_default_settings()
	{
		return array(
			'enabled' => false,
			'position' => 'bottom-right',
			'hide_on_mobile' => false,
			'side_spacing' => 20,
			'bottom_spacing' => 20,
			'test_mode' => false,
			'primary_color' => '#3bbeb4',
			'text_color' => '#ffffff',
			// Launcher settings
			'launcher_type' => 'icon', // icon, text, icon-text
			'launcher_text' => 'Rewards',
			// Header texts
			'header_title' => 'Loyalty Program',
			'header_subtitle' => 'Earn points with every purchase and unlock exclusive rewards',
			// Points Program texts
			'points_title' => 'Points Program',
			'points_description' => 'Earn points and unlock rewards with every purchase',
			'points_earn_btn' => 'Ways to Earn',
			'points_redeem_btn' => 'Redeem Points',
			'points_redeem_button_text' => 'Redeem',
			'points_reward_success_text' => 'Congratulations! Your reward code is ready to use.',
			// Referral texts
			'referral_title' => 'Refer a Friend',
			'referral_description' => 'Share your link and earn rewards when friends shop',
			'referral_top_title' => 'Share Your Link',
			'referral_top_text' => 'Invite friends and earn rewards when they make their first purchase',
			'referral_format' => 'link', // 'link' or 'code'
			// Ranks texts
			'ranks_title' => 'Rank Tiers',
			'ranks_description' => 'Progress through our loyalty ranks and unlock exclusive benefits',
			// Coupons texts
			'coupons_title' => 'Your Rewards',
			'coupons_description' => 'Redeem your earned points for these exclusive discounts',
			// Earn Points texts
			'earn_title' => 'Ways to Earn Points',
			'earn_back_btn' => 'Back',
			// Redeem Points texts
			'redeem_title' => 'Redeem Your Points',
			'redeem_description' => 'Choose a reward below and claim it with your points',
			'redeem_claim_btn' => 'Claim Reward',
			// Guest Block settings
			'guest_title' => 'Join Our Loyalty Program',
			'guest_description' => 'Please log in to your account to access your loyalty points, rewards, and referral benefits.',
			'guest_link' => '', // Will default to WooCommerce my account page
			'guest_button_color' => '#5C28FF',
			'guest_button_text' => 'Log In / Register',
		);
	}

	/**
	 * Initialize default settings if not set
	 * Should only be called during plugin activation
	 */
	public static function init_default_settings()
	{
		$existing = get_option('sewpgens_loyalty_widget_settings', false);
		if ($existing === false) {
			update_option('sewpgens_loyalty_widget_settings', self::get_default_settings());
		}
	}

	/**
	 * Get widget settings
	 */
	public static function get_settings($request)
	{
		$saved_settings = get_option('sewpgens_loyalty_widget_settings', array());
		$defaults = self::get_default_settings();
		$settings = wp_parse_args($saved_settings, $defaults);
		return new WP_REST_Response($settings, 200);
	}

	/**
	 * Update widget settings
	 */
	public static function update_settings($request)
	{
		$data = $request->get_json_params();

		if (empty($data)) {
			return new WP_REST_Response(array('message' => 'No data provided'), 400);
		}

		// Validate and sanitize settings
		$defaults = self::get_default_settings();
		$settings = array(
			'enabled' => !empty($data['enabled']),
			'position' => in_array($data['position'] ?? '', ['bottom-right', 'bottom-left']) ? $data['position'] : 'bottom-right',
			'hide_on_mobile' => !empty($data['hide_on_mobile']),
			'side_spacing' => absint($data['side_spacing'] ?? 20),
			'bottom_spacing' => absint($data['bottom_spacing'] ?? 20),
			'test_mode' => !empty($data['test_mode']),
			'primary_color' => sanitize_hex_color($data['primary_color'] ?? $defaults['primary_color']),
			'text_color' => sanitize_hex_color($data['text_color'] ?? $defaults['text_color']),
			// Launcher settings
			'launcher_type' => in_array($data['launcher_type'] ?? '', ['icon', 'text', 'icon-text']) ? $data['launcher_type'] : 'icon',
			'launcher_text' => sanitize_text_field($data['launcher_text'] ?? $defaults['launcher_text']),
			// Header texts
			'header_title' => sanitize_text_field($data['header_title'] ?? $defaults['header_title']),
			'header_subtitle' => sanitize_text_field($data['header_subtitle'] ?? $defaults['header_subtitle']),
			// Points Program texts
			'points_title' => sanitize_text_field($data['points_title'] ?? $defaults['points_title']),
			'points_description' => sanitize_text_field($data['points_description'] ?? $defaults['points_description']),
			'points_earn_btn' => sanitize_text_field($data['points_earn_btn'] ?? $defaults['points_earn_btn']),
			'points_redeem_btn' => sanitize_text_field($data['points_redeem_btn'] ?? $defaults['points_redeem_btn']),
			'points_redeem_button_text' => sanitize_text_field($data['points_redeem_button_text'] ?? $defaults['points_redeem_button_text']),
			'points_reward_success_text' => sanitize_text_field($data['points_reward_success_text'] ?? $defaults['points_reward_success_text']),
			// Referral texts
			'referral_title' => sanitize_text_field($data['referral_title'] ?? $defaults['referral_title']),
			'referral_description' => sanitize_text_field($data['referral_description'] ?? $defaults['referral_description']),
			'referral_top_title' => sanitize_text_field($data['referral_top_title'] ?? $defaults['referral_top_title']),
			'referral_top_text' => sanitize_text_field($data['referral_top_text'] ?? $defaults['referral_top_text']),
			'referral_format' => in_array($data['referral_format'] ?? '', ['link', 'code']) ? $data['referral_format'] : 'link',
			// Ranks texts
			'ranks_title' => sanitize_text_field($data['ranks_title'] ?? $defaults['ranks_title']),
			'ranks_description' => sanitize_text_field($data['ranks_description'] ?? $defaults['ranks_description']),
			// Coupons texts
			'coupons_title' => sanitize_text_field($data['coupons_title'] ?? $defaults['coupons_title']),
			'coupons_description' => sanitize_text_field($data['coupons_description'] ?? $defaults['coupons_description']),
			// Earn Points texts
			'earn_title' => sanitize_text_field($data['earn_title'] ?? $defaults['earn_title']),
			'earn_back_btn' => sanitize_text_field($data['earn_back_btn'] ?? $defaults['earn_back_btn']),
			// Redeem Points texts
			'redeem_title' => sanitize_text_field($data['redeem_title'] ?? $defaults['redeem_title']),
			'redeem_description' => sanitize_text_field($data['redeem_description'] ?? $defaults['redeem_description']),
			'redeem_claim_btn' => sanitize_text_field($data['redeem_claim_btn'] ?? $defaults['redeem_claim_btn']),
			// Guest Block settings
			'guest_title' => sanitize_text_field($data['guest_title'] ?? $defaults['guest_title']),
			'guest_description' => sanitize_text_field($data['guest_description'] ?? $defaults['guest_description']),
			'guest_link' => esc_url_raw($data['guest_link'] ?? $defaults['guest_link']),
			'guest_button_color' => sanitize_hex_color($data['guest_button_color'] ?? $defaults['guest_button_color']),
			'guest_button_text' => sanitize_text_field($data['guest_button_text'] ?? $defaults['guest_button_text']),
		);

		update_option('sewpgens_loyalty_widget_settings', $settings);

		return new WP_REST_Response($settings, 200);
	}
}

