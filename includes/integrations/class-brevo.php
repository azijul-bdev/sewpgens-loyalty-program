<?php

class WPGL_Brevo
{
	private static $instance = null;
	const INTEGRATION_KEY = 'brevo';

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'update_brevo_loyalty_points'], 10, 5);
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'fire_points_updated_event'], 10, 5);
		add_action('sewpgens_loyalty_birthday_saved', [__CLASS__, 'sync_birthday_to_brevo'], 10, 2);
		add_action('sewpgens_loyalty_user_rank_changed', [__CLASS__, 'fire_rank_achieved_event'], 10, 4);
	}

	private static function is_active()
	{
		$settings = self::get_settings();
		return isset($settings['enabled']) && $settings['enabled'] === '1' && !empty($settings['api_key']);
	}

	public static function get_settings()
	{
		$integrations = get_option('sewpgens_loyalty_integrations', '{}');
		$settings = json_decode($integrations, true);

		$default_settings = [
			'enabled' => '0',
			'api_key' => '',
		];

		return isset($settings[self::INTEGRATION_KEY])
			? wp_parse_args($settings[self::INTEGRATION_KEY], $default_settings)
			: $default_settings;
	}

	public static function save_settings($settings)
	{
		$sanitized_settings = [
			'enabled' => isset($settings['enabled']) ? sanitize_text_field($settings['enabled']) : '0',
			'api_key' => isset($settings['api_key']) ? sanitize_text_field($settings['api_key']) : '',
		];

		$sanitized_settings['enabled'] = in_array($sanitized_settings['enabled'], ['0', '1']) ? $sanitized_settings['enabled'] : '0';

		if ($sanitized_settings['enabled'] === '1' && empty($sanitized_settings['api_key'])) {
		}

		$integrations = get_option('sewpgens_loyalty_integrations', '{}');
		$all_settings = json_decode($integrations, true) ?: [];

		$all_settings[self::INTEGRATION_KEY] = wp_parse_args($sanitized_settings, self::get_settings());

		return update_option('sewpgens_loyalty_integrations', wp_json_encode($all_settings));
	}

	private function __construct()
	{
	}

	public static function sync_birthday_to_brevo($user_id, $birthday)
	{
		if (empty($birthday)) {
			return;
		}

		$settings = self::get_settings();
		$api_key  = $settings['api_key'];

		if (empty($api_key)) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$contact_data = array(
			'email'         => $user->user_email,
			'attributes'    => array(
				'LOYALTY_BIRTHDAY' => $birthday,
			),
			'updateEnabled' => true,
		);

		$response = wp_remote_post('https://api.brevo.com/v3/contacts', array(
			'headers' => array(
				'api-key'      => $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode($contact_data),
			'timeout' => 15,
		));

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Brevo birthday sync error: ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if ($response_code !== 201 && $response_code !== 204) {
			$response_body = wp_remote_retrieve_body($response);
			WPGL_Logger::debug("Brevo birthday sync error ($response_code)", ['response' => $response_body]);
		}
	}

	private static function map_reason_title($type, $source)
	{
		$type   = is_string($type) ? strtoupper($type) : '';
		$source = is_string($source) ? strtoupper($source) : '';

		if ($type === WPGL_Points_Activity_Type::EXPIRE || $source === WPGL_Points_Source_Type::POINTS_EXPIRED) {
			return 'Points expired';
		}

		switch ($source) {
			case WPGL_Points_Source_Type::PLACE_ORDER:     return 'Order purchase';
			case WPGL_Points_Source_Type::ORDER_DISCOUNT:  return 'Order discount';
			case WPGL_Points_Source_Type::ORDER_CANCELLED: return 'Order cancelled';
			case WPGL_Points_Source_Type::ORDER_REFUNDED:  return 'Order refunded';
			case WPGL_Points_Source_Type::PRODUCT_REVIEW:  return 'Product review';
			case WPGL_Points_Source_Type::REFER_FRIEND:    return 'Friend referral';
			case WPGL_Points_Source_Type::MANUAL:          return 'Manual adjustment';
			case WPGL_Points_Source_Type::REGISTRATION:    return 'Registration bonus';
			case WPGL_Points_Source_Type::BIRTHDAY:        return 'Birthday bonus';
			case WPGL_Points_Source_Type::IMPORT:          return 'Imported points';
			default:                                        return ucfirst(strtolower($type));
		}
	}

	private static function fire_event($email, $event_name, $properties)
	{
		$settings = self::get_settings();
		$api_key  = $settings['api_key'];

		if (empty($api_key)) {
			return;
		}

		$response = wp_remote_post('https://in-automate.brevo.com/api/v1/trackEvent', array(
			'headers' => array(
				'api-key'      => $api_key,
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode(array(
				'email'      => $email,
				'event'      => $event_name,
				'properties' => $properties,
			)),
			'timeout' => 15,
		));

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Brevo event error (' . $event_name . '): ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if ($response_code < 200 || $response_code >= 300) {
			WPGL_Logger::debug('Brevo event error (' . $event_name . ' / ' . $response_code . '): ' . wp_remote_retrieve_body($response));
		}
	}

	public static function fire_points_updated_event($user_id, $new_balance, $points_delta, $type, $source)
	{
		if ((int) $points_delta === 0) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		self::fire_event($user->user_email, 'Points Updated', array(
			'delta'        => (int) $points_delta,
			'balance_after' => (int) $new_balance,
			'reason_title' => self::map_reason_title($type, $source),
			'source'       => (string) $source,
			'awarded_at'   => gmdate('c'),
		));
	}

	public static function fire_rank_achieved_event($user_id, $new_rank, $previous_rank, $issued_rewards = [])
	{
		if (!$new_rank) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$properties = array(
			'rank_id'        => (int) $new_rank->id,
			'rank_name'      => $new_rank->name,
			'rank_milestone' => (int) $new_rank->milestone,
			'achieved_at'    => gmdate('c'),
		);

		if ($previous_rank) {
			$properties['previous_rank_name'] = $previous_rank->name;
		}

		$coupon_codes = array_column(array_filter($issued_rewards, fn($r) => !empty($r['coupon_code'])), 'coupon_code');
		if (!empty($coupon_codes)) {
			$properties['coupon_code'] = $coupon_codes[0];
			if (count($coupon_codes) > 1) {
				$properties['coupon_codes'] = $coupon_codes;
			}
		}

		self::fire_event($user->user_email, 'Rank Achieved', $properties);
	}

	public static function update_brevo_loyalty_points($user_id, $new_balance, $points_delta, $type, $source)
	{
		WPGL_Logger::debug('Brevo: update_brevo_loyalty_points called.', [
			'user_id' => $user_id,
			'new_balance' => $new_balance,
			'points_delta' => $points_delta,
			'type' => $type,
			'source' => $source
		]);

		$settings = self::get_settings();
		WPGL_Logger::debug('Brevo: Fetched settings.', $settings);
		$api_key = $settings['api_key'];

		if (empty($api_key)) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		// Brevo Date attributes only accept a plain date (YYYY-MM-DD) and silently ignore
		// anything else, such as a full ISO 8601 timestamp.
		$attributes = array(
			'LOYALTY_POINTS_BALANCE' => (int)$new_balance,
			'LOYALTY_POINTS_LAST_UPDATED' => wp_date('Y-m-d'),
		);

		// Birthdays are otherwise only sent when the customer saves them in My Account, so
		// include them here too; this also syncs birthdays saved before Brevo was enabled.
		$birthday = get_user_meta($user_id, '_sewpgens_loyalty_birthday', true);
		if (!empty($birthday)) {
			$attributes['LOYALTY_BIRTHDAY'] = $birthday;
		}

		// Include referral code if available
		if (class_exists('WPGL_Referral_Codes')) {
			$referral_code = get_user_meta($user_id, WPGL_Referral_Codes::META_KEY, true);
			if (!empty($referral_code)) {
				$attributes['LOYALTY_REFERRAL_CODE'] = $referral_code;
			}
		}

		$contact_data = array(
			'email' => $user->user_email,
			'attributes' => $attributes,
			'updateEnabled' => true
		);

		if (!empty($user->first_name)) {
			$contact_data['attributes']['FIRSTNAME'] = $user->first_name;
		}

		if (!empty($user->last_name)) {
			$contact_data['attributes']['LASTNAME'] = $user->last_name;
		}

		$response = wp_remote_post('https://api.brevo.com/v3/contacts', array(
			'headers' => array(
				'api-key' => $api_key,
				'Content-Type' => 'application/json',
				'Accept' => 'application/json',
			),
			'body' => wp_json_encode($contact_data),
			'timeout' => 15
		));

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Brevo connection error: ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if ($response_code !== 201 && $response_code !== 204) {
			$response_body = wp_remote_retrieve_body($response);
			WPGL_Logger::debug("Brevo API Error ($response_code)", ['response' => $response_body, 'request_body' => $contact_data]);
		}
	}
}