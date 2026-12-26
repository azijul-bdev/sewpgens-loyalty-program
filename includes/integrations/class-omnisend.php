<?php

/**
 * OmniSend Integration
 */
class WPGL_OmniSend
{
	private static $instance = null;
	const INTEGRATION_KEY = 'omnisend';

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}

		// Register hooks
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'update_omnisend_loyalty_points'], 10, 5);
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'fire_points_updated_event'], 10, 5);
		add_action('sewpgens_loyalty_birthday_saved', [__CLASS__, 'sync_birthday_to_omnisend'], 10, 2);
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
		// Sanitize settings
		$sanitized_settings = [
			'enabled' => isset($settings['enabled']) ? sanitize_text_field($settings['enabled']) : '0',
			'api_key' => isset($settings['api_key']) ? sanitize_text_field($settings['api_key']) : '',
		];

		// Validate enabled is only 0 or 1
		$sanitized_settings['enabled'] = in_array($sanitized_settings['enabled'], ['0', '1']) ? $sanitized_settings['enabled'] : '0';

		// Validate API key format (should be non-empty when enabled)
		if ($sanitized_settings['enabled'] === '1' && empty($sanitized_settings['api_key'])) {
			return false;
		}

		$integrations = get_option('sewpgens_loyalty_integrations', '{}');
		$all_settings = json_decode($integrations, true) ?: [];

		$all_settings[self::INTEGRATION_KEY] = wp_parse_args($sanitized_settings, self::get_settings());

		return update_option('sewpgens_loyalty_integrations', wp_json_encode($all_settings));
	}

	public static function sync_birthday_to_omnisend($user_id, $birthday)
	{
		if (empty($birthday)) {
			return;
		}

		$settings = self::get_settings();
		$api_key  = $settings['api_key'];

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$response = wp_remote_request(
			'https://api.omnisend.com/v5/contacts?email=' . urlencode($user->user_email),
			array(
				'method'  => 'PATCH',
				'headers' => array(
					'X-API-KEY'    => $api_key,
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(array(
					'customProperties' => array(
						'loyaltyBirthday' => $birthday,
					),
				)),
				'timeout' => 15,
			)
		);

		if (is_wp_error($response)) {
			WPGL_Logger::debug('OmniSend birthday sync error: ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				$body = wp_remote_retrieve_body($response);
				WPGL_Logger::debug("OmniSend birthday sync error ($status_code)", ['response' => $body]);
			}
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

	private static function fire_event($email, $event_name, $fields)
	{
		$settings = self::get_settings();
		$api_key  = $settings['api_key'];

		$response = wp_remote_post('https://api.omnisend.com/v5/events', array(
			'headers' => array(
				'X-API-KEY'    => $api_key,
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode(array(
				'email'     => $email,
				'eventName' => $event_name,
				'fields'    => $fields,
			)),
			'timeout' => 15,
		));

		if (is_wp_error($response)) {
			WPGL_Logger::debug('OmniSend event error (' . $event_name . '): ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				WPGL_Logger::debug('OmniSend event error (' . $event_name . ' / ' . $status_code . '): ' . wp_remote_retrieve_body($response));
			}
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

		$fields = array(
			'rank_id'        => (int) $new_rank->id,
			'rank_name'      => $new_rank->name,
			'rank_milestone' => (int) $new_rank->milestone,
			'achieved_at'    => gmdate('c'),
		);

		if ($previous_rank) {
			$fields['previous_rank_name'] = $previous_rank->name;
		}

		$coupon_codes = array_column(array_filter($issued_rewards, fn($r) => !empty($r['coupon_code'])), 'coupon_code');
		if (!empty($coupon_codes)) {
			$fields['coupon_code'] = $coupon_codes[0];
			if (count($coupon_codes) > 1) {
				$fields['coupon_codes'] = $coupon_codes;
			}
		}

		self::fire_event($user->user_email, 'Rank Achieved', $fields);
	}

	public static function update_omnisend_loyalty_points($user_id, $new_balance, $points_delta, $type, $source)
	{
		// 1. Get user email and name
		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) return;

		// 2. Get OmniSend API settings
		$settings = self::get_settings();
		$omnisend_api_key = $settings['api_key'];
		$endpoint = 'https://api.omnisend.com/v5/contacts?email=' . urlencode($user->user_email);

		// 3. Prepare contact data
		$contact_data = [
			'customProperties' => [
				'loyaltyPointsBalance' => (int)$new_balance,
				'loyaltyPointsLastUpdated' => gmdate('c') // ISO 8601 timestamp
			]
		];

		// 4. Configure headers
		$args = [
			'method' => 'PATCH',
			'headers' => [
				'X-API-KEY' => $omnisend_api_key,
				'Content-Type' => 'application/json',
				'Accept' => 'application/json'
			],
			'body' => wp_json_encode($contact_data),
			'timeout' => 15 // Prevent long delays
		];

		// 5. Execute API call
		$response = wp_remote_request($endpoint, $args);

		// 6. Error handling
		if (is_wp_error($response)) {
			WPGL_Logger::debug('OmniSend connection error: ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				$body = wp_remote_retrieve_body($response);
				WPGL_Logger::debug("OmniSend API Error ($status_code)", ['response' => $body]);
			}
		}
	}
}