<?php

/**
 * Klaviyo Integration
 */
class WPGL_Klaviyo
{
	private static $instance = null;
	const INTEGRATION_KEY = 'klaviyo';
	// Klaviyo API revision sent with every request. Each revision is supported for two years.
	const API_REVISION = '2026-10-15';

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}

		// Register hooks
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'update_klaviyo_loyalty_points'], 10, 5);
		add_action('sewpgens_loyalty_user_rank_changed', [__CLASS__, 'update_klaviyo_user_rank'], 10, 4);
		add_action('sewpgens_loyalty_birthday_saved', [__CLASS__, 'sync_birthday_to_klaviyo'], 10, 2);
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

	/**
	 * Map internal activity type/source to user-facing reason title
	 *
	 * @param string $type   One of WPGL_Points_Activity_Type::*
	 * @param string $source One of WPGL_Points_Source_Type::*
	 * @return string
	 */
	private static function map_reason_title($type, $source)
	{
		// Normalize inputs for safety
		$type = is_string($type) ? strtoupper($type) : '';
		$source = is_string($source) ? strtoupper($source) : '';

		// Expiration has priority regardless of source
		if ($type === WPGL_Points_Activity_Type::EXPIRE || $source === WPGL_Points_Source_Type::POINTS_EXPIRED) {
			return 'Points expired';
		}

		switch ($source) {
			case WPGL_Points_Source_Type::PLACE_ORDER:
				return 'Order purchase';
			case WPGL_Points_Source_Type::ORDER_DISCOUNT:
				return 'Order discount';
			case WPGL_Points_Source_Type::ORDER_CANCELLED:
				return 'Order cancelled';
			case WPGL_Points_Source_Type::ORDER_REFUNDED:
				return 'Order refunded';
			case WPGL_Points_Source_Type::PRODUCT_REVIEW:
				return 'Product review';
			case WPGL_Points_Source_Type::REFER_FRIEND:
				return 'Friend referral';
			case WPGL_Points_Source_Type::MANUAL:
				return 'Manual adjustment';
			case WPGL_Points_Source_Type::REGISTRATION:
				return 'Registration bonus';
			case WPGL_Points_Source_Type::BIRTHDAY:
				return 'Birthday bonus';
			case WPGL_Points_Source_Type::IMPORT:
				return 'Imported points';
			default:
				// Fallback to Title Case of $type
				return ucfirst(strtolower($type));
		}
	}

	/**
	 * Compute expiry date (ISO8601) if expiration is enabled.
	 * - For EXPIRE events, returns the awarded_at timestamp.
	 * - Otherwise, calculates last_activity + expiration_period days.
	 *
	 * @param int $user_id
	 * @param string $type
	 * @param string $awarded_at_iso
	 * @return string|null ISO8601 or null if not applicable
	 */
	private static function compute_expires_at($user_id, $type, $awarded_at_iso)
	{
		if (!class_exists('WPGL_Points_Expiry') || !WPGL_Points_Expiry::is_expiration_enabled()) {
			return null;
		}

		// If this is an expiration event, use the event time
		if ($type === WPGL_Points_Activity_Type::EXPIRE) {
			return $awarded_at_iso;
		}

		$days = (int) WPGL_Points_Expiry::get_expiration_period();
		if ($days <= 0) {
			return null;
		}

		$last_activity = get_user_meta($user_id, WPGL_Points_Expiry::LAST_ACTIVITY_META_KEY, true);
		if (empty($last_activity)) {
			$base_ts = time();
		} else {
			$base_ts = strtotime($last_activity);
			if ($base_ts === false) {
				$base_ts = time();
			}
		}

		$expires_ts = $base_ts + ($days * DAY_IN_SECONDS);
		return gmdate('c', $expires_ts);
	}



	public static function update_klaviyo_loyalty_points($user_id, $new_balance, $points_delta, $type, $source)
	{
		// Skip no-op updates
		if ((int)$points_delta === 0) return;

		// 1. Get user email and name
		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) return;

		// 2. Get Klaviyo API settings
		$settings = self::get_settings();
		$klaviyo_api_key = $settings['api_key'];
		$endpoint = 'https://a.klaviyo.com/api/profile-import';

		// 3. Prepare profile data with names and minimal properties
		$awarded_at_iso = gmdate('c');
		$expires_at_iso = self::compute_expires_at($user_id, $type, $awarded_at_iso);

		$profile_properties = [
			'loyalty_points_balance' => (int)$new_balance,
			'loyalty_points_last_updated' => $awarded_at_iso,
		];

		// Add expiration date to profile if expiration is enabled
		if ($expires_at_iso !== null) {
			$profile_properties['loyalty_points_expires_at'] = $expires_at_iso;
		}

		// Include referral code if available
		if (class_exists('WPGL_Referral_Codes')) {
			$referral_code = get_user_meta($user_id, WPGL_Referral_Codes::META_KEY, true);
			if (!empty($referral_code)) {
				$profile_properties['loyalty_referral_code'] = $referral_code;
			}
		}

		$profile_data = [
			'email' => $user->user_email,
			'properties' => $profile_properties
		];

		// Add first name if available
		if (!empty($user->first_name)) {
			$profile_data['first_name'] = $user->first_name;
		}

		// Add last name if available
		if (!empty($user->last_name)) {
			$profile_data['last_name'] = $user->last_name;
		}

		// 4. Create the full API request data
		$data = [
			'data' => [
				'type' => 'profile',
				'attributes' => $profile_data
			]
		];

		// 5. Configure headers
		$args = [
			'headers' => [
				'Authorization' => 'Klaviyo-API-Key ' . $klaviyo_api_key,
				'Content-Type' => 'application/vnd.api+json',
				'Accept' => 'application/vnd.api+json',
				'revision' => self::API_REVISION,
			],
			'body' => wp_json_encode($data),
			'timeout' => 15 // Prevent long delays
		];

		// 6. Execute API call (profile import)
		$response = wp_remote_post($endpoint, $args);

		// 7. Error handling (profile)
		if (is_wp_error($response)) {
			WPGL_Logger::debug('Klaviyo connection error (profile): ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				$body = wp_remote_retrieve_body($response);
				WPGL_Logger::debug("Klaviyo API Error (profile) ($status_code)", ['response' => $body]);
			} else {
				WPGL_Logger::debug('Klaviyo profile updated successfully', [
					'user_id' => $user_id,
					'email' => $user->user_email,
					'balance' => $new_balance,
					'status_code' => $status_code
				]);
			}
		}

		// 8. Emit event: "Points Updated"
		$reason_title = self::map_reason_title($type, $source);
		$unique_id = hash('sha256', implode('|', [
			strtolower($user->user_email),
			(string) $type,
			(string) $source,
			(int) $points_delta,
			(int) $new_balance
		]));

		$event_payload = [
			'data' => [
				'type' => 'event',
				'attributes' => [
					'time' => $awarded_at_iso,
					'value' => (int) $points_delta,
					'unique_id' => $unique_id,
					'properties' => array_filter([
						'delta' => (int) $points_delta,
						'balance_after' => (int) $new_balance,
						'reason_title' => $reason_title,
						'source' => $source,
						'awarded_at' => $awarded_at_iso,
						'expires_at' => $expires_at_iso,
						'unique_id' => $unique_id,
					]),
					'metric' => [
						'data' => [
							'type' => 'metric',
							'attributes' => [
								'name' => 'Points Updated',
							],
						],
					],
					'profile' => [
						'data' => [
							'type' => 'profile',
							'attributes' => [
								'email' => $user->user_email,
							],
						],
					],
				],
			],
		];

		$events_endpoint = 'https://a.klaviyo.com/api/events/';
		$event_args = [
			'headers' => [
				'Authorization' => 'Klaviyo-API-Key ' . $klaviyo_api_key,
				'Content-Type' => 'application/vnd.api+json',
				'Accept' => 'application/vnd.api+json',
				'revision' => self::API_REVISION,
			],
			'body' => wp_json_encode($event_payload),
			'timeout' => 15,
		];

		$event_response = wp_remote_post($events_endpoint, $event_args);
		if (is_wp_error($event_response)) {
			WPGL_Logger::debug('Klaviyo connection error (event): ' . $event_response->get_error_message());
		} else {
			$event_status = wp_remote_retrieve_response_code($event_response);
			if ($event_status < 200 || $event_status >= 300) {
				$event_body = wp_remote_retrieve_body($event_response);
				WPGL_Logger::debug("Klaviyo API Error (event) ($event_status)", ['response' => $event_body]);
			} else {
				WPGL_Logger::debug('Klaviyo event created successfully', [
					'user_id' => $user_id,
					'email' => $user->user_email,
					'points_delta' => $points_delta,
					'balance_after' => $new_balance,
					'reason' => $reason_title,
					'status_code' => $event_status
				]);
			}
		}
	}

	/**
	 * Update Klaviyo profile with user rank and fire "Rank Achieved" event
	 *
	 * @param int $user_id User ID
	 * @param object $new_rank New rank object
	 * @param object|null $previous_rank Previous rank object (or null if first rank)
	 */
	public static function update_klaviyo_user_rank($user_id, $new_rank, $previous_rank, $issued_rewards = [])
	{
		// Skip if no new rank
		if (!$new_rank) {
			return;
		}

		// 1. Get user email and name
		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		// 2. Get Klaviyo API settings
		$settings = self::get_settings();
		$klaviyo_api_key = $settings['api_key'];
		$endpoint = 'https://a.klaviyo.com/api/profile-import';

		// 3. Prepare profile data with rank information
		$profile_data = [
			'email' => $user->user_email,
			'properties' => [
				'loyalty_rank_id' => (int) $new_rank->id,
				'loyalty_rank_name' => $new_rank->name,
				'loyalty_rank_slug' => $new_rank->slug,
				'loyalty_rank_milestone' => (int) $new_rank->milestone,
				'loyalty_rank_last_updated' => gmdate('c')
			]
		];

		// Add first name if available
		if (!empty($user->first_name)) {
			$profile_data['first_name'] = $user->first_name;
		}

		// Add last name if available
		if (!empty($user->last_name)) {
			$profile_data['last_name'] = $user->last_name;
		}

		// 4. Create the full API request data
		$data = [
			'data' => [
				'type' => 'profile',
				'attributes' => $profile_data
			]
		];

		// 5. Configure headers
		$args = [
			'headers' => [
				'Authorization' => 'Klaviyo-API-Key ' . $klaviyo_api_key,
				'Content-Type' => 'application/vnd.api+json',
				'Accept' => 'application/vnd.api+json',
				'revision' => self::API_REVISION,
			],
			'body' => wp_json_encode($data),
			'timeout' => 15
		];

		// 6. Execute API call (profile import)
		$response = wp_remote_post($endpoint, $args);

		// 7. Error handling (profile)
		if (is_wp_error($response)) {
			WPGL_Logger::debug('Klaviyo connection error (rank profile): ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				$body = wp_remote_retrieve_body($response);
				WPGL_Logger::debug("Klaviyo API Error (rank profile) ($status_code)", ['response' => $body]);
			} else {
				WPGL_Logger::debug('Klaviyo rank profile updated successfully', [
					'user_id' => $user_id,
					'email' => $user->user_email,
					'rank_name' => $new_rank->name,
					'status_code' => $status_code
				]);
			}
		}

		// 8. Emit event: "Rank Achieved"
		$achieved_at_iso = gmdate('c');
		$unique_id = hash('sha256', implode('|', [
			strtolower($user->user_email),
			'rank_achieved',
			(int) $new_rank->id,
			$achieved_at_iso
		]));

		$event_properties = [
			'rank_id' => (int) $new_rank->id,
			'rank_name' => $new_rank->name,
			'rank_slug' => $new_rank->slug,
			'rank_milestone' => (int) $new_rank->milestone,
			'achieved_at' => $achieved_at_iso,
			'unique_id' => $unique_id,
		];

		// Add previous rank info if available
		if ($previous_rank) {
			$event_properties['previous_rank_id'] = (int) $previous_rank->id;
			$event_properties['previous_rank_name'] = $previous_rank->name;
			$event_properties['previous_rank_slug'] = $previous_rank->slug;
			$event_properties['previous_rank_milestone'] = (int) $previous_rank->milestone;
		} else {
			$event_properties['is_first_rank'] = true;
		}

		// Add coupon codes from issued rewards
		$coupon_codes = array_column(array_filter($issued_rewards, fn($r) => !empty($r['coupon_code'])), 'coupon_code');
		if (!empty($coupon_codes)) {
			$event_properties['coupon_code'] = $coupon_codes[0];
			if (count($coupon_codes) > 1) {
				$event_properties['coupon_codes'] = $coupon_codes;
			}
		}

		$event_payload = [
			'data' => [
				'type' => 'event',
				'attributes' => [
					'time' => $achieved_at_iso,
					'value' => (int) $new_rank->milestone,
					'unique_id' => $unique_id,
					'properties' => $event_properties,
					'metric' => [
						'data' => [
							'type' => 'metric',
							'attributes' => [
								'name' => 'Rank Achieved',
							],
						],
					],
					'profile' => [
						'data' => [
							'type' => 'profile',
							'attributes' => [
								'email' => $user->user_email,
							],
						],
					],
				],
			],
		];

		$events_endpoint = 'https://a.klaviyo.com/api/events/';
		$event_args = [
			'headers' => [
				'Authorization' => 'Klaviyo-API-Key ' . $klaviyo_api_key,
				'Content-Type' => 'application/vnd.api+json',
				'Accept' => 'application/vnd.api+json',
				'revision' => self::API_REVISION,
			],
			'body' => wp_json_encode($event_payload),
			'timeout' => 15,
		];

		$event_response = wp_remote_post($events_endpoint, $event_args);
		if (is_wp_error($event_response)) {
			WPGL_Logger::debug('Klaviyo connection error (rank event): ' . $event_response->get_error_message());
		} else {
			$event_status = wp_remote_retrieve_response_code($event_response);
			if ($event_status < 200 || $event_status >= 300) {
				$event_body = wp_remote_retrieve_body($event_response);
				WPGL_Logger::debug("Klaviyo API Error (rank event) ($event_status)", ['response' => $event_body]);
			} else {
				WPGL_Logger::debug('Klaviyo rank event created successfully', [
					'user_id' => $user_id,
					'email' => $user->user_email,
					'rank_name' => $new_rank->name,
					'previous_rank' => $previous_rank ? $previous_rank->name : 'none',
					'status_code' => $event_status
				]);
			}
		}
	}

	/**
	 * Sync customer birthday to Klaviyo profile as a date property
	 *
	 * @param int    $user_id  The user ID.
	 * @param string $birthday The birthday in Y-m-d format.
	 */
	public static function sync_birthday_to_klaviyo($user_id, $birthday)
	{
		if (empty($birthday)) {
			return;
		}

		// 1. Get user email
		$user = get_userdata($user_id);
		if (!$user || !$user->user_email) {
			return;
		}

		// 2. Get Klaviyo API settings
		$settings = self::get_settings();
		$klaviyo_api_key = $settings['api_key'];
		$endpoint = 'https://a.klaviyo.com/api/profile-import';

		// 3. Prepare profile data with birthday
		$profile_data = [
			'email' => $user->user_email,
			'properties' => [
				'loyalty_birthday' => $birthday,
			]
		];

		// Add first name if available
		if (!empty($user->first_name)) {
			$profile_data['first_name'] = $user->first_name;
		}

		// Add last name if available
		if (!empty($user->last_name)) {
			$profile_data['last_name'] = $user->last_name;
		}

		// 4. Create the full API request data
		$data = [
			'data' => [
				'type' => 'profile',
				'attributes' => $profile_data
			]
		];

		// 5. Configure headers
		$args = [
			'headers' => [
				'Authorization' => 'Klaviyo-API-Key ' . $klaviyo_api_key,
				'Content-Type' => 'application/vnd.api+json',
				'Accept' => 'application/vnd.api+json',
				'revision' => self::API_REVISION,
			],
			'body' => wp_json_encode($data),
			'timeout' => 15
		];

		// 6. Execute API call (profile import)
		$response = wp_remote_post($endpoint, $args);

		// 7. Error handling
		if (is_wp_error($response)) {
			WPGL_Logger::debug('Klaviyo connection error (birthday): ' . $response->get_error_message());
		} else {
			$status_code = wp_remote_retrieve_response_code($response);
			if ($status_code < 200 || $status_code >= 300) {
				$body = wp_remote_retrieve_body($response);
				WPGL_Logger::debug("Klaviyo API Error (birthday) ($status_code)", ['response' => $body]);
			} else {
				WPGL_Logger::debug('Klaviyo birthday synced successfully', [
					'user_id' => $user_id,
					'email' => $user->user_email,
					'birthday' => $birthday,
					'status_code' => $status_code
				]);
			}
		}
	}
}
