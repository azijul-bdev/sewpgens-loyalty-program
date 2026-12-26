<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This is a database abstraction layer, direct queries are intentional and necessary
class WPGL_Ranks_Database
{
	public static $table_prefix = 'sewpgens_';

	public static function install()
	{
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		$sql = self::get_table_schema($charset_collate);

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
		dbDelta($sql);

		// Create default ranks if none exist
		self::create_default_ranks();
	}

	/**
	 * Whether the core ranks table physically exists.
	 *
	 * Guards against state mismatches where the ranks program-active flag is set
	 * (e.g. inherited in wp_options from a previous full Loyalty install, or a
	 * cloned DB) while the table itself was never created — as is always the case
	 * in the Points-only build, which strips ranks table creation from activate().
	 * Result is cached per request.
	 *
	 * @return bool
	 */
	public static function table_exists()
	{
		global $wpdb;
		static $exists = null;

		if ($exists !== null) {
			return $exists;
		}

		$table_name = $wpdb->prefix . self::$table_prefix . 'loyalty_ranks';
		$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));
		$exists = ($found === $table_name);

		return $exists;
	}

	private static function get_table_schema($charset_collate)
	{
		global $wpdb;
		$sql = [];

		// Ranks definition table
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_ranks (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			slug VARCHAR(50) NOT NULL UNIQUE,
			name VARCHAR(100) NOT NULL,
			milestone INT NOT NULL,
			badge_url VARCHAR(255) DEFAULT NULL,
			active TINYINT(1) NOT NULL DEFAULT 1,
			order_priority INT DEFAULT 0,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY milestone (milestone),
			KEY active (active)
		) $charset_collate;";

		// Rank Rewards Table
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_rank_rewards (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			rank_id BIGINT UNSIGNED NOT NULL,
			type VARCHAR(50) NOT NULL COMMENT 'See WPGL_Rank_Reward_Type class constants',
			title VARCHAR(255) NOT NULL,
			meta JSON DEFAULT NULL,
			active TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY rank_id (rank_id),
			KEY active (active)
		) $charset_collate;";

		// User Ranks Log Table (history)
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_ranks_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			previous_rank_id BIGINT UNSIGNED DEFAULT NULL,
			new_rank_id BIGINT UNSIGNED NOT NULL,
			points_at_change INT NOT NULL,
			ranking_basis VARCHAR(20) DEFAULT 'points',
			log_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			reference TEXT NULL,
			PRIMARY KEY (id),
			KEY user_id (user_id),
			KEY new_rank_id (new_rank_id),
			KEY previous_rank_id (previous_rank_id)
		) $charset_collate;";

		// User Claimed Rank Rewards Table
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_rank_rewards_claimed (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			rank_id BIGINT UNSIGNED NOT NULL,
			reward_id BIGINT UNSIGNED NOT NULL,
			claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			reward_data JSON DEFAULT NULL COMMENT 'Snapshot of reward data at time of claiming',
			PRIMARY KEY (id),
			UNIQUE KEY user_rank_reward (user_id, rank_id, reward_id),
			KEY user_id (user_id),
			KEY rank_id (rank_id),
			KEY reward_id (reward_id)
		) $charset_collate;";

		return implode("\n", $sql);
	}

	private static function create_default_ranks()
	{
		global $wpdb;

		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		// Check if any ranks exist
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		$count = $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ($count > 0) {
			return; // Ranks already exist
		}

		// Use settings class for consistent default ranks
		$default_ranks_from_settings = WPGL_Ranks_Settings::get_default_ranks();
		$default_ranks = [];

		foreach ($default_ranks_from_settings as $index => $rank) {
			$default_ranks[] = [
				'slug' => sanitize_title($rank['name']),
				'name' => $rank['name'],
				'milestone' => $rank['points_required'],
				'active' => $rank['active'],
				'order_priority' => $index + 1
			];
		}

		foreach ($default_ranks as $rank) {
			$wpdb->insert($table_name, $rank);
		}
	}

	// CRUD Helper Methods
	public static function get_ranks($active_only = false)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		$where = $active_only ? "WHERE active = 1" : "";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $table_name is built with safe hardcoded table prefix
		$sql = "SELECT * FROM {$table_name} {$where} ORDER BY order_priority ASC, milestone ASC";

		return $wpdb->get_results($sql);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function get_rank($id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		return $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE id = %d",
			$id
		));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function create_rank($data)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		$defaults = [
			'slug' => '',
			'name' => '',
			'milestone' => 0,
			'badge_url' => null,
			'active' => 1,
			'order_priority' => 0
		];

		$data = wp_parse_args($data, $defaults);

		// Generate slug if not provided
		if (empty($data['slug']) && !empty($data['name'])) {
			$data['slug'] = sanitize_title($data['name']);
		}

		$result = $wpdb->insert($table_name, $data);

		if ($result === false) {
			return false;
		}

		return $wpdb->insert_id;
	}

	public static function update_rank($id, $data)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		// Generate slug if name changed
		if (isset($data['name']) && (!isset($data['slug']) || empty($data['slug']))) {
			$data['slug'] = sanitize_title($data['name']);
		}

		return $wpdb->update(
			$table_name,
			$data,
			['id' => $id],
			null,
			['%d']
		);
	}

	public static function delete_rank($id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_ranks";

		return $wpdb->delete(
			$table_name,
			['id' => $id],
			['%d']
		);
	}

	// Rank Rewards CRUD Methods
	public static function get_rank_rewards($rank_id, $active_only = false)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		$where = "WHERE rank_id = %d";
		$params = [$rank_id];

		if ($active_only) {
			$where .= " AND active = 1";
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $table_name is built with safe hardcoded table prefix
		$sql = "SELECT * FROM {$table_name} {$where} ORDER BY id ASC";

		return $wpdb->get_results($wpdb->prepare($sql, $params));
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function get_rank_reward($id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		return $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE id = %d",
			$id
		));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function create_rank_reward($data)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		$reward_data = [
			'rank_id' => intval($data['rank_id'] ?? 0),
			'type' => sanitize_text_field($data['type'] ?? ''),
			'title' => sanitize_text_field($data['title'] ?? ''),
			'meta' => isset($data['meta']) ? wp_json_encode($data['meta']) : null,
			'active' => isset($data['active']) ? (bool)$data['active'] : true
		];

		$result = $wpdb->insert($table_name, $reward_data);

		if ($result === false) {
			return false;
		}

		return $wpdb->insert_id;
	}

	public static function update_rank_reward($id, $data)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		$reward_data = [];

		if (isset($data['type'])) {
			$reward_data['type'] = sanitize_text_field($data['type']);
		}
		if (isset($data['title'])) {
			$reward_data['title'] = sanitize_text_field($data['title']);
		}
		if (isset($data['meta'])) {
			$reward_data['meta'] = wp_json_encode($data['meta']);
		}
		if (isset($data['active'])) {
			$reward_data['active'] = (bool)$data['active'];
		}

		if (empty($reward_data)) {
			return true;
		}

		return $wpdb->update(
			$table_name,
			$reward_data,
			['id' => $id],
			null,
			['%d']
		);
	}

	public static function delete_rank_reward($id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		return $wpdb->delete(
			$table_name,
			['id' => $id],
			['%d']
		);
	}

	public static function delete_rank_rewards_by_rank($rank_id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards";

		return $wpdb->delete(
			$table_name,
			['rank_id' => $rank_id],
			['%d']
		);
	}

	// Claimed Rank Rewards Methods

	/**
	 * Mark a reward as claimed by a user
	 *
	 * @param int $user_id User ID
	 * @param int $rank_id Rank ID
	 * @param int $reward_id Reward ID
	 * @param array $reward_data Snapshot of reward data
	 * @return bool|int Insert ID on success, false on failure
	 */
	public static function mark_reward_claimed($user_id, $rank_id, $reward_id, $reward_data = null)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards_claimed";

		$data = [
			'user_id' => intval($user_id),
			'rank_id' => intval($rank_id),
			'reward_id' => intval($reward_id),
			'reward_data' => $reward_data ? wp_json_encode($reward_data) : null
		];

		$result = $wpdb->insert($table_name, $data);

		if ($result === false) {
			return false;
		}

		return $wpdb->insert_id;
	}

	/**
	 * Check if a user has claimed a specific reward
	 *
	 * @param int $user_id User ID
	 * @param int $reward_id Reward ID
	 * @return bool True if claimed, false otherwise
	 */
	public static function is_reward_claimed($user_id, $reward_id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards_claimed";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		$count = $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM {$table_name} WHERE user_id = %d AND reward_id = %d",
			$user_id, $reward_id
		));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $count > 0;
	}

	/**
	 * Get all claimed rewards for a user
	 *
	 * @param int $user_id User ID
	 * @return array Array of claimed reward records
	 */
	public static function get_user_claimed_rewards($user_id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards_claimed";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		return $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE user_id = %d ORDER BY claimed_at DESC",
			$user_id
		));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get claimed rewards for a specific rank
	 *
	 * @param int $user_id User ID
	 * @param int $rank_id Rank ID
	 * @return array Array of claimed reward IDs
	 */
	public static function get_claimed_rewards_for_rank($user_id, $rank_id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::$table_prefix . "loyalty_rank_rewards_claimed";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, built from prefix
		$results = $wpdb->get_results($wpdb->prepare(
			"SELECT reward_id FROM {$table_name} WHERE user_id = %d AND rank_id = %d",
			$user_id, $rank_id
		));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map(function($item) { return intval($item->reward_id); }, $results);
	}

	/**
	 * Get unclaimed rewards for ranks that user has achieved
	 *
	 * @param int $user_id User ID
	 * @return array Array of rank IDs with unclaimed rewards
	 */
	public static function get_ranks_with_unclaimed_rewards($user_id)
	{
		global $wpdb;

		// Get user's current rank
		$user_rank = WPGL_Ranks_Core::get_user_rank($user_id);
		if (!$user_rank) {
			return [];
		}

		// Get all ranks user has achieved (milestone <= user's current milestone)
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- self::$table_prefix is a hardcoded constant
		$achieved_ranks = $wpdb->get_results($wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}" . self::$table_prefix . "loyalty_ranks
			 WHERE milestone <= %d AND active = 1
			 ORDER BY milestone ASC",
			$user_rank->milestone
		));
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if (empty($achieved_ranks)) {
			return [];
		}

		$ranks_with_unclaimed = [];

		foreach ($achieved_ranks as $rank) {
			// Get all active rewards for this rank
			$active_rewards = self::get_rank_rewards($rank->id, true);

			if (empty($active_rewards)) {
				continue;
			}

			// Get claimed rewards for this rank
			$claimed_reward_ids = self::get_claimed_rewards_for_rank($user_id, $rank->id);

			// Check if there are unclaimed rewards
			foreach ($active_rewards as $reward) {
				if (!in_array($reward->id, $claimed_reward_ids)) {
					$ranks_with_unclaimed[] = intval($rank->id);
					break; // Found at least one unclaimed reward for this rank
				}
			}
		}

		return array_unique($ranks_with_unclaimed);
	}


}