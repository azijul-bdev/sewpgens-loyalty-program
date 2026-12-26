<?php

/**
 * Paid Memberships Pro integration
 * Awards points when a user receives a new membership level.
 *
 * Requires the "Membership" earning action to be added and enabled
 * in Points > Earning Actions with type MEMBERSHIP.
 *
 * Supports per-level points via the membershipLevels field:
 *   { "1": 100, "2": 200 }
 * Falls back to the default points amount if no level-specific value is set.
 */
class WPGL_Paid_Memberships_Pro
{
	private static $instance = null;

	public static function init()
	{
		if (!function_exists('pmpro_hasMembershipLevel')) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::add_hooks();
	}

	private static function add_hooks()
	{
		add_action('pmpro_after_change_membership_level', [__CLASS__, 'award_membership_points'], 10, 2);
	}

	/**
	 * Award points when user gets a new membership level
	 *
	 * @param int $level_id New membership level ID (0 = cancellation)
	 * @param int $user_id  WordPress user ID
	 */
	public static function award_membership_points($level_id, $user_id)
	{
		// Skip cancellations (level_id 0)
		if (empty($level_id) || empty($user_id)) {
			return;
		}

		// Get earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();

		// Find enabled membership action
		$membership_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::MEMBERSHIP && !empty($action['enabled']);
		});

		if (empty($membership_action)) {
			return;
		}

		$action = reset($membership_action);

		// Check per-level points first, fall back to default
		$points = intval($action['points']);
		if (!empty($action['membershipLevels']) && is_array($action['membershipLevels'])) {
			$level_key = (string) $level_id;
			if (isset($action['membershipLevels'][$level_key])) {
				$points = intval($action['membershipLevels'][$level_key]);
			}
		}

		if ($points <= 0) {
			return;
		}

		// Prevent duplicate points for the same level assignment
		$last_level = get_user_meta($user_id, '_sewpgens_loyalty_last_pmpro_level', true);
		if (intval($last_level) === intval($level_id)) {
			return;
		}
		update_user_meta($user_id, '_sewpgens_loyalty_last_pmpro_level', $level_id);

		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			$points,
			WPGL_Points_Activity_Type::EARN,
			WPGL_Points_Source_Type::MEMBERSHIP,
			$level_id,
			/* translators: %s: membership level name */
			sprintf(__('Membership: %s', WPGENS_LOYALTY_TEXT_DOMAIN), self::get_level_name($level_id))
		);

		WPGL_Logger::debug('PMPro: Membership points awarded', [
			'user_id' => $user_id,
			'level_id' => $level_id,
			'points' => $points,
		]);
	}

	/**
	 * Get PMPro level name by ID
	 */
	private static function get_level_name($level_id)
	{
		if (function_exists('pmpro_getLevel')) {
			$level = pmpro_getLevel($level_id);
			if ($level && !empty($level->name)) {
				return $level->name;
			}
		}
		return '#' . $level_id;
	}

	/**
	 * Get all PMPro membership levels (for admin UI)
	 *
	 * @return array Array of [ 'id' => int, 'name' => string ]
	 */
	public static function get_levels()
	{
		if (!function_exists('pmpro_getAllLevels')) {
			return [];
		}

		$levels = pmpro_getAllLevels(false, true);
		$result = [];

		foreach ($levels as $level) {
			$result[] = [
				'id' => intval($level->id),
				'name' => sanitize_text_field($level->name),
			];
		}

		return $result;
	}
}
