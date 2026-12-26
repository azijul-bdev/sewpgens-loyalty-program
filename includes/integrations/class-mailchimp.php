<?php

/**
 * Mailchimp Integration
 */
class WPGL_Mailchimp
{
	private static $instance = null;
	const INTEGRATION_KEY = 'mailchimp';

	public static function init()
	{
		if (is_null(self::$instance)) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct()
	{
		add_action('sewpgens_loyalty_points_updated', array($this, 'update_mailchimp_loyalty_points'), 10, 2);
		add_action('sewpgens_loyalty_points_updated', array($this, 'fire_points_updated_event'), 10, 5);
		add_action('sewpgens_loyalty_birthday_saved', array($this, 'sync_birthday_to_mailchimp'), 10, 2);
		add_action('sewpgens_loyalty_user_rank_changed', array($this, 'fire_rank_achieved_event'), 10, 4);
	}

	public function update_mailchimp_loyalty_points($user_id, $points)
	{
		if (!self::is_active()) {
			return;
		}

		$settings = self::get_settings();
		$api_key  = $settings['api_key'];
		$list_id  = $settings['list_id'];

		if (empty($list_id)) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$dc = substr($api_key, strrpos($api_key, '-') + 1);

		$contact_data = array(
			'email_address' => $user->user_email,
			'status' => 'subscribed',
			'merge_fields' => array(
				'LOYALTYPTS' => $points,
				'PTSUPDATE' => current_time('mysql'),
			),
		);

		$subscriber_hash = md5(strtolower($user->user_email));

		$response = wp_remote_request('https://' . $dc . '.api.mailchimp.com/3.0/lists/' . $list_id . '/members/' . $subscriber_hash, array(
			'method' => 'PUT',
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode('user:' . $api_key),
				'Content-Type' => 'application/json',
			),
			'body' => wp_json_encode($contact_data),
			'timeout' => 15,
		));

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Mailchimp API Error: ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if (!in_array($response_code, array(200, 201, 202, 204))) {
			$response_body = wp_remote_retrieve_body($response);
			WPGL_Logger::debug('Mailchimp API Error (' . $response_code . ') | Context: ' . $response_body);
		}
	}

	public function sync_birthday_to_mailchimp($user_id, $birthday)
	{
		if (empty($birthday) || !self::is_active()) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$settings = self::get_settings();
		$api_key  = $settings['api_key'];
		$list_id  = $settings['list_id'];

		if (empty($list_id)) {
			return;
		}

		// Extract datacenter from API key (format: key-dc, e.g. abc123-us20)
		$dc = substr($api_key, strrpos($api_key, '-') + 1);

		// Convert birthday from Y-m-d to MM/DD (Mailchimp birthday merge field format)
		$birthday_formatted = date('m/d', strtotime($birthday));

		$subscriber_hash = md5(strtolower($user->user_email));

		$response = wp_remote_request(
			'https://' . $dc . '.api.mailchimp.com/3.0/lists/' . $list_id . '/members/' . $subscriber_hash,
			array(
				'method'  => 'PATCH',
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode('user:' . $api_key),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(array(
					'merge_fields' => array(
						'BIRTHDAY' => $birthday_formatted,
					),
				)),
				'timeout' => 15,
			)
		);

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Mailchimp birthday sync error: ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if (!in_array($response_code, array(200, 201, 202, 204))) {
			$response_body = wp_remote_retrieve_body($response);
			WPGL_Logger::debug('Mailchimp birthday sync error (' . $response_code . '): ' . $response_body);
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

	private function fire_event($user_email, $event_name, $properties)
	{
		if (!self::is_active()) {
			return;
		}

		$settings = self::get_settings();
		$api_key  = $settings['api_key'];
		$list_id  = $settings['list_id'];

		if (empty($list_id)) {
			return;
		}

		$dc              = substr($api_key, strrpos($api_key, '-') + 1);
		$subscriber_hash = md5(strtolower($user_email));

		$response = wp_remote_post(
			'https://' . $dc . '.api.mailchimp.com/3.0/lists/' . $list_id . '/members/' . $subscriber_hash . '/events',
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode('user:' . $api_key),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(array(
					'name'       => $event_name,
					'properties' => $properties,
				)),
				'timeout' => 15,
			)
		);

		if (is_wp_error($response)) {
			WPGL_Logger::debug('Mailchimp event error (' . $event_name . '): ' . $response->get_error_message());
			return;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		if (!in_array($response_code, array(200, 201, 202, 204))) {
			WPGL_Logger::debug('Mailchimp event error (' . $event_name . ' / ' . $response_code . '): ' . wp_remote_retrieve_body($response));
		}
	}

	public function fire_points_updated_event($user_id, $new_balance, $points_delta, $type, $source)
	{
		if ((int) $points_delta === 0) {
			return;
		}

		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		$this->fire_event($user->user_email, 'points_updated', array(
			'delta'        => (int) $points_delta,
			'balance_after' => (int) $new_balance,
			'reason_title' => self::map_reason_title($type, $source),
			'source'       => (string) $source,
			'awarded_at'   => gmdate('c'),
		));
	}

	public function fire_rank_achieved_event($user_id, $new_rank, $previous_rank, $issued_rewards = [])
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

		$this->fire_event($user->user_email, 'rank_achieved', $properties);
	}

	private static function is_active()
	{
		$settings = self::get_settings();
		return isset($settings['enabled']) && $settings['enabled'] === '1' && !empty($settings['api_key']) && !empty($settings['list_id']);
	}

	public static function get_settings()
	{
		$integrations = get_option('sewpgens_loyalty_integrations', '{}');
		$settings = json_decode($integrations, true);

		$default_settings = [
			'enabled' => '0',
			'api_key' => '',
			'list_id' => '',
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
			'list_id' => isset($settings['list_id']) ? sanitize_text_field($settings['list_id']) : '',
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
}