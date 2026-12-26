<?php
class WPGL_Points_Admin
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		add_action('admin_init', [__CLASS__, 'register_settings']);
	}

	public static function register_settings()
	{
		// Register settings for REST API and Settings API compatibility
		$prefix = 'sewpgens_loyalty_';

		// Points settings (JSON object)
		// phpcs:ignore PluginCheck.CodeAnalysis.SettingSanitization.register_settingDynamic
		register_setting(
			$prefix . 'points',
			$prefix . 'points_settings',
			[
				'type' => 'string',
				'sanitize_callback' => [__CLASS__, 'sanitize_json_setting'],
				'default' => '{}'
			]
		);

		// Branding settings (JSON object)
		// phpcs:ignore PluginCheck.CodeAnalysis.SettingSanitization.register_settingDynamic
		register_setting(
			$prefix . 'points',
			$prefix . 'branding',
			[
				'type' => 'string',
				'sanitize_callback' => [__CLASS__, 'sanitize_json_setting'],
				'default' => wp_json_encode([
					'title' => 'You have {{points}} {{points_label}}',
					'subtitle' => 'Earn points for purchases and actions you take on our website. Redeem them at checkout for discounts.',
					'primary_color' => '#be8b3b'
				])
			]
		);

		// Program active status (boolean)
		// phpcs:ignore PluginCheck.CodeAnalysis.SettingSanitization.register_settingDynamic
		register_setting(
			$prefix . 'points',
			$prefix . 'points_program_active',
			[
				'type' => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default' => false
			]
		);

		// Earning actions (array)
		// phpcs:ignore PluginCheck.CodeAnalysis.SettingSanitization.register_settingDynamic
		register_setting(
			$prefix . 'points',
			$prefix . 'points_earning_actions',
			[
				'type' => 'array',
				'sanitize_callback' => [__CLASS__, 'sanitize_earning_actions'],
				'default' => []
			]
		);

		// Redeem actions (array)
		// phpcs:ignore PluginCheck.CodeAnalysis.SettingSanitization.register_settingDynamic
		register_setting(
			$prefix . 'points',
			$prefix . 'points_redeem_actions',
			[
				'type' => 'array',
				'sanitize_callback' => [__CLASS__, 'sanitize_redeem_actions'],
				'default' => []
			]
		);
	}

	/**
	 * Sanitize JSON settings
	 */
	public static function sanitize_json_setting($input)
	{
		if (is_string($input)) {
			$decoded = json_decode($input, true);
			if (json_last_error() === JSON_ERROR_NONE) {
				// Sanitize individual fields
				$sanitized = [];
				foreach ($decoded as $key => $value) {
					$key = sanitize_key($key);
					if (is_array($value)) {
						$sanitized[$key] = array_map('sanitize_text_field', $value);
					} else {
						$sanitized[$key] = sanitize_text_field($value);
					}
				}
				return wp_json_encode($sanitized);
			}
		}
		return '{}';
	}

	/**
	 * Sanitize earning actions array
	 */
	public static function sanitize_earning_actions($input)
	{
		if (!is_array($input)) {
			return [];
		}

		return array_map(function ($action) {
			$sanitized = [
				'id' => isset($action['id']) ? absint($action['id']) : 0,
				'type' => isset($action['type']) ? sanitize_key($action['type']) : '',
				'title' => isset($action['title']) ? sanitize_text_field($action['title']) : '',
				'points' => isset($action['points']) ? absint($action['points']) : 0,
				'enabled' => isset($action['enabled']) ? rest_sanitize_boolean($action['enabled']) : false
			];

			// Preserve orderValue for PLACE_ORDER actions (currency amount per points, e.g. 200 EUR = 1 point)
			if (isset($action['orderValue'])) {
				$sanitized['orderValue'] = floatval($action['orderValue']);
			}

			// Preserve referFriendIsPercent for REFER_FRIEND actions
			if (isset($action['referFriendIsPercent'])) {
				$sanitized['referFriendIsPercent'] = rest_sanitize_boolean($action['referFriendIsPercent']);
			}

			// Preserve membershipLevels for MEMBERSHIP actions
			if (isset($action['membershipLevels']) && is_array($action['membershipLevels'])) {
				$levels = [];
				foreach ($action['membershipLevels'] as $level_id => $points) {
					$levels[(string) absint($level_id)] = absint($points);
				}
				$sanitized['membershipLevels'] = $levels;
			}

			return $sanitized;
		}, $input);
	}

	/**
	 * Sanitize redeem actions array
	 */
	public static function sanitize_redeem_actions($input)
	{
		if (!is_array($input)) {
			return [];
		}

		return array_map(function ($action) {
			$sanitized = [
				'id' => isset($action['id']) ? sanitize_text_field($action['id']) : '',
				'title' => isset($action['title']) ? sanitize_text_field($action['title']) : '',
				'points' => isset($action['points']) ? absint($action['points']) : 0,
				'value' => isset($action['value']) ? floatval($action['value']) : 0.0,
				'enabled' => isset($action['enabled']) ? rest_sanitize_boolean($action['enabled']) : false,
				'settings' => []
			];

			// Sanitize settings if they exist
			if (isset($action['settings']) && is_array($action['settings'])) {
				$sanitized['settings'] = [
					'type' => isset($action['settings']['type']) ? sanitize_key($action['settings']['type']) : '',
					'freeShipping' => isset($action['settings']['freeShipping']) ? rest_sanitize_boolean($action['settings']['freeShipping']) : false,
					'minimumSpent' => isset($action['settings']['minimumSpent']) ? floatval($action['settings']['minimumSpent']) : 0.0,
					'duration' => isset($action['settings']['duration']) ? absint($action['settings']['duration']) : 0,
					'limitUsageToXItems' => isset($action['settings']['limitUsageToXItems']) ? absint($action['settings']['limitUsageToXItems']) : 0,
					'usageLimit' => isset($action['settings']['usageLimit']) ? absint($action['settings']['usageLimit']) : 1,
					'prefix' => isset($action['settings']['prefix']) ? sanitize_text_field($action['settings']['prefix']) : '',
					'includeProducts' => isset($action['settings']['includeProducts']) ? array_map('absint', (array)$action['settings']['includeProducts']) : [],
					'excludeProducts' => isset($action['settings']['excludeProducts']) ? array_map('absint', (array)$action['settings']['excludeProducts']) : [],
					'includeCategories' => isset($action['settings']['includeCategories']) ? array_map('absint', (array)$action['settings']['includeCategories']) : [],
					'excludeCategories' => isset($action['settings']['excludeCategories']) ? array_map('absint', (array)$action['settings']['excludeCategories']) : []
				];
			}

			return $sanitized;
		}, $input);
	}
}
