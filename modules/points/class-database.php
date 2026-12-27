<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This is a database abstraction layer, direct queries are intentional and necessary
class WPGL_Database
{
	public static $table_prefix = 'sewpgens_';

	public static function init()
	{
		add_action('plugins_loaded', array(__CLASS__, 'check_version'));
	}

	public static function install()
	{
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// Create tables using dbDelta
		$sql = self::get_table_schema($charset_collate);

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
		dbDelta($sql);

		update_option('sewpgens_loyalty_db_version', WPGENS_LOYALTY_DB_VERSION);
	}

	private static function get_table_schema($charset_collate)
	{
		global $wpdb;

		$sql = array();

		// Points Balance Table
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_balance (
			user_id BIGINT UNSIGNED NOT NULL,
			points_balance INT NOT NULL DEFAULT 0,
			last_updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (user_id),
			INDEX points_amount (points_balance)
		) {$charset_collate};";

		// Points Log Table
		$sql[] = "CREATE TABLE {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_log (
			log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			points INT NOT NULL,
			type VARCHAR(20) NOT NULL COMMENT 'earn, spend, expire, adjust',
			source VARCHAR(50) NOT NULL COMMENT 'order, registration, referral, manual, etc',
			description TEXT,
			reference_id BIGINT UNSIGNED,
			timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (log_id),
			INDEX user_id (user_id),
			INDEX type_source (type, source),
			INDEX user_type_timestamp (user_id, type, timestamp)
		) {$charset_collate};";

		return implode("\n", $sql);
	}

	public static function check_version()
	{
		// Get current version
		$current_version = get_option(WPGL_Points_Settings::OPTION_DB_VERSION, '0');

		// If no version change, exit early
		if (version_compare($current_version, WPGENS_LOYALTY_DB_VERSION, '==')) {
			return;
		}

		WPGL_Logger::db("Database version check", [
			'current_version' => $current_version,
			'target_version' => WPGENS_LOYALTY_DB_VERSION
		]);

		// Always ensure tables exist and are up to date
		self::install();

		// Run version-specific migrations if needed
		if (version_compare($current_version, '1.0.6', '<')) {
			WPGL_Logger::db("Running migration to 1.0.6 - adding composite index");
			self::migrate_add_composite_index();
		}

		// Add future version migrations here
		// if (version_compare($current_version, '2.0.0', '<')) {
		//     self::migrate_to_2_0_0();
		// }

		// Update stored version to current
		update_option(WPGL_Points_Settings::OPTION_DB_VERSION, WPGENS_LOYALTY_DB_VERSION);

		WPGL_Logger::db("Database update complete", [
			'from_version' => $current_version,
			'to_version' => WPGENS_LOYALTY_DB_VERSION
		]);
	}

	/**
	 * Migration to version 1.0.0
	 *
	 * Adds composite index for improved ranks query performance
	 */
	private static function migrate_add_composite_index()
	{
		global $wpdb;

		$table_name = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';
		$index_name = 'user_type_timestamp';

		try {
			// Check if index already exists
			$existing_index = $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
				 WHERE table_schema = %s AND table_name = %s AND index_name = %s",
				DB_NAME, $table_name, $index_name
			));

			if ($existing_index > 0) {
				WPGL_Logger::db("Composite index already exists, skipping migration");
				return;
			}

			// Add the composite index
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $table_name and $index_name are safe hardcoded values
			$sql = "ALTER TABLE `{$table_name}` ADD INDEX `{$index_name}` (`user_id`, `type`, `timestamp`)";
			$result = $wpdb->query($sql);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

			if ($result === false) {
				WPGL_Logger::db("Failed to add composite index", [
					'table' => $table_name,
					'index' => $index_name,
					'error' => $wpdb->last_error
				]);
			} else {
				WPGL_Logger::db("Successfully added composite index", [
					'table' => $table_name,
					'index' => $index_name
				]);
			}

		} catch (Exception $e) {
			WPGL_Logger::db("Error during index migration", [
				'error' => $e->getMessage(),
				'table' => $table_name
			]);
		}
	}

	/**
	 * @todo Uninstall function - not hooked by default
	 */
	public static function uninstall()
	{
		global $wpdb;

		// Only drop tables if explicitly configured
		// if (get_option('loyalty_delete_data_on_uninstall', false)) {
		// 	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// 	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_balance");
		// 	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// 	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_log");

		// 	delete_option('sewpgens_loyalty_db_version');
		// }
	}

	/**
	 * Update user points balance
	 *
	 * @param int $user_id User ID
	 * @param int $points_delta Points to add (positive) or subtract (negative)
	 * @param string $type Activity type (EARN, DEDUCT, EXPIRE)
	 * @param string $source Source of points (REGISTRATION, PLACE_ORDER, etc.)
	 * @param int|null $reference_id Optional reference ID (like order number)
	 * @param string|null $description Optional description
	 * @return int|WP_Error New balance on success, WP_Error on failure
	 */
	public static function update_user_points($user_id, $points_delta, $type, $source, $reference_id = null, $description = null)
	{
		WPGL_Logger::points("Updating points", [
			'user_id' => $user_id,
			'points_delta' => $points_delta,
			'type' => $type,
			'source' => $source,
			'reference_id' => $reference_id
		]);

		global $wpdb;

		// Check test mode
		$test_mode = get_option(WPGL_Points_Settings::OPTION_TEST_MODE, '0');
		WPGL_Logger::points("Test mode check", [
			'test_mode' => $test_mode,
			'source' => $source,
			'user_id' => $user_id
		]);

		if ($test_mode === '1') {
			// Allow manual and import points adjustments for any user even in test mode
			if ($source !== WPGL_Points_Source_Type::MANUAL && $source !== WPGL_Points_Source_Type::IMPORT) {
				// For other sources, only allow admins in test mode
				$user = get_userdata($user_id);
				$is_admin = $user && in_array('administrator', (array) $user->roles);

				WPGL_Logger::points("Test mode restriction check", [
					'source' => $source,
					'user_id' => $user_id,
					'is_admin' => $is_admin ? 'yes' : 'no',
					'user_roles' => $user ? $user->roles : 'user not found'
				]);

				if (!$user || !$is_admin) {
					WPGL_Logger::points("Points update rejected - test mode active and user not admin");
					return new WP_Error('test_mode', 'Points can only be awarded to administrators in test mode');
				}
			} else {
				WPGL_Logger::points("Test mode bypass for manual/import", [
					'source' => $source,
					'user_id' => $user_id
				]);
			}
		}

		// Start transaction
		$wpdb->query('START TRANSACTION');

		try {
			// 1. Lock and get current balance (or create if new user)
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
			$balance = $wpdb->get_var($wpdb->prepare(
				"SELECT points_balance
				FROM {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_balance
				WHERE user_id = %d
				FOR UPDATE",
				$user_id
			));
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

			// 2. Handle new users with no existing balance
			if ($balance === null) {
				WPGL_Logger::db("Creating new points balance record for user", [
					'user_id' => $user_id
				]);

				$wpdb->insert(
					$wpdb->prefix . self::$table_prefix . 'loyalty_points_balance',
					[
						'user_id' => $user_id,
						'points_balance' => 0,
						'last_updated' => current_time('mysql')
					],
					['%d', '%d', '%s']
				);
				$balance = 0;
			}

			// 3. Calculate new balance with boundary checks
			$new_balance = $balance + $points_delta;
			if ($new_balance < 0) {
				WPGL_Logger::points("Points update rejected - would result in negative balance", [
					'current_balance' => $balance,
					'points_delta' => $points_delta
				]);
				throw new Exception('Insufficient points balance');
			}

			// 4. Update balance atomically
			$updated = $wpdb->update(
				$wpdb->prefix . self::$table_prefix . 'loyalty_points_balance',
				[
					'points_balance' => $new_balance,
					'last_updated' => current_time('mysql')
				],
				['user_id' => $user_id],
				['%d', '%s'],
				['%d']
			);

			if ($updated === false) {
				WPGL_Logger::db("Failed to update points balance", [
					'user_id' => $user_id,
					'db_error' => $wpdb->last_error
				]);
				throw new Exception('Failed to update points balance');
			}

			// 5. Add log entry
			$log_data = [
				'user_id' => $user_id,
				'points' => $points_delta,
				'type' => $type,
				'source' => $source,
				'reference_id' => $reference_id,
				'description' => $description,
				'timestamp' => current_time('mysql')
			];

			$log_formats = ['%d', '%d', '%s', '%s', '%d', '%s', '%s'];

			$log_insert = $wpdb->insert(
				$wpdb->prefix . self::$table_prefix . 'loyalty_points_log',
				$log_data,
				$log_formats
			);

			if ($log_insert === false) {
				WPGL_Logger::db("Failed to insert points log entry", [
					'user_id' => $user_id,
					'db_error' => $wpdb->last_error
				]);
				throw new Exception('Failed to insert points log entry');
			}

			// 6. Commit transaction
			$wpdb->query('COMMIT');

			// Trigger points updated action for other modules
			do_action('sewpgens_loyalty_points_updated', $user_id, $new_balance, $points_delta, $type, $source);

			WPGL_Logger::points("Successfully updated points", [
				'user_id' => $user_id,
				'new_balance' => $new_balance,
				'previous_balance' => $balance,
				'points_delta' => $points_delta
			]);

			return $new_balance;
		} catch (Exception $e) {
			// Rollback on failure
			$wpdb->query('ROLLBACK');
			WPGL_Logger::db("Points update failed", [
				'error' => $e->getMessage(),
				'db_error' => $wpdb->last_error
			]);
			return new WP_Error('points_update_failed', $e->getMessage());
		}
	}

	/**
	 * Get points activity with pagination and filters
	 *
	 * @param array $args Query arguments (page, limit, filter, sort)
	 * @return array Activity data with pagination meta
	 */
	public static function get_points_activity($args = [])
	{
		global $wpdb;
		$table = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';

		// Default args
		$args = wp_parse_args($args, [
			'page' => 1,
			'limit' => 10,
			'filter' => null,
			'sort_by' => null
		]);

		// Column mapping
		$column_map = [
			'created_date' => 'timestamp',
			'points_amount' => 'points',
			'external_order_number' => 'reference_id'
		];

		// Build where conditions
		$where = ['1=1'];
		$params = [];

		if ($args['filter'] && is_string($args['filter'])) {
			$filter_data = json_decode($args['filter'], true);
			if (is_array($filter_data)) {
				foreach ($filter_data as $key => $value) {
					if ($key === 'date_range' && !empty($value)) {
						$date_range = json_decode($value, true);
						if (isset($date_range['start']) && isset($date_range['end'])) {
							$where[] = "pl.timestamp BETWEEN %s AND %s";
							$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['start']));
							$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['end']));
						}
					} elseif ($key === 'member_email' && !empty($value)) {
						$where[] = "u.user_email LIKE %s";
						$params[] = '%' . $wpdb->esc_like($value) . '%';
					} elseif ($key === 'source' && !empty($value)) {
						$where[] = "pl.source = %s";
						$params[] = $value;
					} elseif ($key === 'external_order_number') {
						if (empty($value)) {
							// Show all records when filter is empty
							continue;
						}
						// Only filter if there's a value
						$where[] = "pl.reference_id LIKE %s";
						$params[] = '%' . $wpdb->esc_like($value) . '%';
					} elseif (isset($column_map[$key])) {
						$db_column = $column_map[$key];
						$where[] = "pl." . esc_sql($db_column) . " LIKE %s";
						$params[] = '%' . $wpdb->esc_like($value) . '%';
					}
				}
			}
		}

		// Reason for disabling: The query is prepared and the params are merged
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.DirectQuery
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$count_query = $wpdb->prepare(
			"SELECT COUNT(*)
			FROM $table pl
			LEFT JOIN {$wpdb->users} u ON pl.user_id = u.ID
			WHERE " . implode(' AND ', $where),
			$params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$total_items = (int)$wpdb->get_var($count_query);
		$total_pages = max(1, ceil($total_items / $args['limit']));

		// Handle edge case when there are no results
		if ($total_items === 0) {
			return [
				'items' => [],
				'total_items' => 0,
				'total_pages' => 0,
				'current_page' => 1,
				'per_page' => $args['limit']
			];
		}

		// Ensure page is within valid range
		$page = max(1, min($args['page'], $total_pages));

		// Build main query
		$select = "SELECT SQL_CALC_FOUND_ROWS
			pl.log_id as id,
			pl.timestamp as created_date,
			u.user_email as member_email,
			pl.type,
			pl.points as points_amount,
			pl.reference_id as external_order_number,
			pl.source,
			pl.description";

		// Handle sorting
		$order = "ORDER BY pl.timestamp DESC";
		if ($args['sort_by'] && is_string($args['sort_by'])) {
			$sort_data = json_decode($args['sort_by'], true);
			if (
				is_array($sort_data) &&
				isset($sort_data['id']) &&
				(isset($column_map[$sort_data['id']]) || in_array($sort_data['id'], ['type', 'source']))
			) {
				$direction = !empty($sort_data['desc']) ? 'DESC' : 'ASC';
				$db_column = isset($column_map[$sort_data['id']]) ? $column_map[$sort_data['id']] : $sort_data['id'];
				$order = "ORDER BY pl." . esc_sql($db_column) . " " . $direction;
			}
		}

		// Calculate offset
		$offset = ($page - 1) * $args['limit'];

		// Reason for disabling: The query is prepared and the params are merged with array_merge
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$query = $wpdb->prepare(
			"$select
			FROM $table pl
			LEFT JOIN {$wpdb->users} u ON pl.user_id = u.ID
			WHERE " . implode(' AND ', $where) . "
			$order
			LIMIT %d OFFSET %d",
			array_merge($params, [$args['limit'], $offset])
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$items = $wpdb->get_results($query);

		return [
			'items' => array_map(function ($item) {
				$item->created_date = mysql2date('c', $item->created_date);
				return $item;
			}, $items),
			'total_items' => $total_items,
			'total_pages' => $total_pages,
			'current_page' => $page,
			'per_page' => $args['limit']
		];
	}

	/**
	 * Get points statistics with optional filters
	 *
	 * @param string|null $filter JSON encoded filter string
	 * @return object Stats object with total_earned, total_spent, and redemption_rate
	 */
	public static function get_points_stats($filter = null)
	{
		global $wpdb;
		$table = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';

		// Build base query conditions
		$where = ['1=1'];
		$params = [];

		// Add filter conditions
		if ($filter && is_string($filter)) {
			$filter_data = json_decode($filter, true);
			if (is_array($filter_data)) {
				foreach ($filter_data as $key => $value) {
					if ($key === 'date_range' && !empty($value)) {
						$date_range = json_decode($value, true);
						if (isset($date_range['start']) && isset($date_range['end'])) {
							$where[] = "pl.timestamp BETWEEN %s AND %s";
							$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['start']));
							$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['end']));
						}
					} elseif ($key === 'member_email' && !empty($value)) {
						$where[] = "u.user_email LIKE %s";
						$params[] = '%' . $wpdb->esc_like($value) . '%';
					}
				}
			}
		}


		// Reason for disabling: The query is prepared and the params are merged
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$stats_query = $wpdb->prepare(
			"SELECT
				SUM(CASE WHEN type = %s THEN points ELSE 0 END) as total_earned,
				SUM(CASE WHEN type = %s THEN ABS(points) ELSE 0 END) as total_spent
			FROM $table pl
			LEFT JOIN {$wpdb->users} u ON pl.user_id = u.ID
			WHERE " . implode(' AND ', $where),
			array_merge([WPGL_Points_Activity_Type::EARN, WPGL_Points_Activity_Type::DEDUCT], $params)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$stats = $wpdb->get_row($stats_query);

		// Convert to integers and calculate rate
		$total_earned = (int)($stats->total_earned ?? 0);
		$total_spent = (int)($stats->total_spent ?? 0);
		$redemption_rate = $total_earned > 0 ? ($total_spent / $total_earned) * 100 : 0;

		return (object)[
			'total_earned' => $total_earned,
			'total_spent' => $total_spent,
			'redemption_rate' => $redemption_rate
		];
	}

	/**
	 * Helper method to get user points balance
	 *
	 * @param int $user_id User ID
	 * @return int Current points balance
	 */
	public static function get_user_points($user_id)
	{
		global $wpdb;

		return (int) $wpdb->get_var(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT points_balance
			FROM {$wpdb->prefix}" . self::$table_prefix . "loyalty_points_balance
			WHERE user_id = %d",
				$user_id
			)
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		) ?? 0;
	}

	/**
	 * Get all points activity for CSV export
	 *
	 * @param array $args Query arguments (filters)
	 * @return array Activity data
	 */
	public static function get_points_activity_for_export($args = [])
	{
		global $wpdb;
		$table = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';

		// Build where conditions
		$where = ['1=1'];
		$params = [];

		if (!empty($args['filter'])) {
			$filter_data = json_decode($args['filter'], true);
			if (is_array($filter_data)) {
				if (!empty($filter_data['date_range'])) {
					$date_range = json_decode($filter_data['date_range'], true);
					if (isset($date_range['start']) && isset($date_range['end'])) {
						$where[] = "pl.timestamp BETWEEN %s AND %s";
						$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['start']));
						$params[] = gmdate('Y-m-d H:i:s', strtotime($date_range['end']));
					}
				}
			}
		}

		// Reason for disabling: The query is prepared and the params are merged
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$query = $wpdb->prepare(
			"SELECT
				pl.timestamp,
				u.user_email,
				pl.points,
				pl.type,
				pl.source,
				pl.reference_id,
				pl.description
			FROM $table pl
			LEFT JOIN {$wpdb->users} u ON pl.user_id = u.ID
			WHERE " . implode(' AND ', $where) . "
			ORDER BY pl.timestamp DESC",
			$params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results($query);
	}

	public static function get_members($args = [])
	{
		global $wpdb;
		$points_balance_table = $wpdb->prefix . self::$table_prefix . 'loyalty_points_balance';
		$points_log_table = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';

		// Default args
		$args = wp_parse_args($args, [
			'page' => 1,
			'limit' => 10,
			'filter' => null,
			'sort_by' => null,
			'for_export' => false, // New parameter for CSV export
			'include_names' => true // New parameter to toggle name fetching
		]);

		// Calculate pagination
		$page = max(1, intval($args['page']));
		$limit = max(1, intval($args['limit']));
		$offset = ($page - 1) * $limit;

		// Build where conditions
		$where = ['1=1'];
		$params = [];

		if ($args['filter'] && is_string($args['filter'])) {
			$filter_data = json_decode($args['filter'], true);
			if (is_array($filter_data)) {
				if (!empty($filter_data['search'])) {
					$where[] = "u.user_email LIKE %s";
					$search_term = '%' . $wpdb->esc_like($filter_data['search']) . '%';
					$params[] = $search_term;
				}
			}
		}

		// Fast query for basic user data without names
		$select_query = "SELECT SQL_CALC_FOUND_ROWS
			u.ID as id,
			u.user_email as email,
			COALESCE(pb.points_balance, 0) as points_balance
		FROM {$wpdb->users} u
		LEFT JOIN $points_balance_table pb ON u.ID = pb.user_id
		WHERE " . implode(' AND ', $where);

		// Build order clause
		$order = "ORDER BY u.ID DESC";
		if ($args['sort_by'] && is_string($args['sort_by'])) {
			$sort_data = json_decode($args['sort_by'], true);
			if (is_array($sort_data) && isset($sort_data['id'])) {
				$direction = !empty($sort_data['desc']) ? 'DESC' : 'ASC';
				switch ($sort_data['id']) {
					case 'email':
						$order = "ORDER BY u.user_email " . $direction;
						break;
					case 'points_balance':
						$order = "ORDER BY points_balance " . $direction;
						break;
					// Can't sort by name since we get them in a separate query
				}
			}
		}

		// Add sorting and pagination
		$select_query .= " $order";

		if (!$args['for_export']) {
			$select_query .= " LIMIT %d OFFSET %d";
			$prepared_query = $wpdb->prepare(
				$select_query,
				array_merge($params, [$limit, $offset])
			);
		} else {
			$prepared_query = $wpdb->prepare($select_query, $params);
		}

		// Get the users with pagination
		$users = $wpdb->get_results($prepared_query);

		if (empty($users)) {
			return [
				'items' => [],
				'current_page' => $page,
				'per_page' => $limit,
				'total_items' => 0,
				'total_pages' => 0
			];
		}

		// Get total count for pagination
		$total_items = (int)$wpdb->get_var("SELECT FOUND_ROWS()");
		$total_pages = max(1, ceil($total_items / $limit));

		// Extract user IDs for points calculation
		$user_ids = array_map(function($user) {
			return $user->id;
		}, $users);

		if (empty($user_ids)) {
			return [
				'items' => [],
				'current_page' => $page,
				'per_page' => $limit,
				'total_items' => $total_items,
				'total_pages' => $total_pages
			];
		}

		// Format IDs for IN clause
		$placeholders = implode(',', array_fill(0, count($user_ids), '%d'));

		// Get user first and last names in a single efficient query if needed
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$names_map = [];
		if ($args['include_names']) {
			$names_query = $wpdb->prepare(
				"SELECT user_id, meta_key, meta_value
				FROM {$wpdb->usermeta}
				WHERE user_id IN ($placeholders)
				AND meta_key IN ('first_name', 'last_name')",
				$user_ids
			);
			$names_data = $wpdb->get_results($names_query);

			// Organize the data into a user-indexed map
			foreach ($names_data as $data) {
				if (!isset($names_map[$data->user_id])) {
					$names_map[$data->user_id] = ['first_name' => '', 'last_name' => ''];
				}
				$names_map[$data->user_id][$data->meta_key] = $data->meta_value;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Get points collected in a single query for just these users
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$points_earned_query = $wpdb->prepare(
			"SELECT user_id, SUM(points) as total_earned
			FROM $points_log_table
			WHERE type = %s AND user_id IN ($placeholders)
			GROUP BY user_id",
			array_merge([WPGL_Points_Activity_Type::EARN], $user_ids)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$earned_points = $wpdb->get_results($points_earned_query);
		$earned_map = [];

		foreach ($earned_points as $record) {
			$earned_map[$record->user_id] = (int)$record->total_earned;
		}

		// Get points redeemed in a single query for just these users
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$points_redeemed_query = $wpdb->prepare(
			"SELECT user_id, ABS(SUM(points)) as total_redeemed
			FROM $points_log_table
			WHERE type = %s AND user_id IN ($placeholders)
			GROUP BY user_id",
			array_merge([WPGL_Points_Activity_Type::DEDUCT], $user_ids)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$redeemed_points = $wpdb->get_results($points_redeemed_query);
		$redeemed_map = [];

		foreach ($redeemed_points as $record) {
			$redeemed_map[$record->user_id] = (int)$record->total_redeemed;
		}

		// Get rank data and locked status for all users at once
		$ranks_map = [];
		$rank_locked_map = [];
		if (class_exists('WPGL_Ranks_Core') && WPGL_Ranks_Core::is_available()) {
			foreach ($user_ids as $user_id) {
				$ranks_map[$user_id] = WPGL_Ranks_Core::get_user_rank($user_id);
				$rank_locked_map[$user_id] = (bool) get_user_meta($user_id, '_sewpgens_loyalty_rank_locked', true);
			}
		}

		// Combine the data
		$items = array_map(function($user) use ($earned_map, $redeemed_map, $names_map, $ranks_map, $rank_locked_map) {
			$user->points_collected = isset($earned_map[$user->id]) ? $earned_map[$user->id] : 0;
			$user->points_redeemed = isset($redeemed_map[$user->id]) ? $redeemed_map[$user->id] : 0;

			$user->first_name = isset($names_map[$user->id]['first_name']) ? $names_map[$user->id]['first_name'] : '';
			$user->last_name = isset($names_map[$user->id]['last_name']) ? $names_map[$user->id]['last_name'] : '';

			$user_rank = isset($ranks_map[$user->id]) ? $ranks_map[$user->id] : null;
			$user->rank = $user_rank ? [
				'id' => intval($user_rank->id),
				'name' => $user_rank->name,
				'milestone' => intval($user_rank->milestone),
				'badgeUrl' => $user_rank->badge_url
			] : null;
			$user->rank_locked = !empty($rank_locked_map[$user->id]);

			return $user;
		}, $users);

		return [
			'items' => $items,
			'current_page' => $page,
			'per_page' => $limit,
			'total_items' => $total_items,
			'total_pages' => $total_pages
		];
	}

	/**
	 * Reset all points data
	 * - Clears points balance and log tables
	 * - Removes all points-related user meta
	 * - Removes all points-related order meta
	 *
	 * @return bool True on success, false on failure
	 */
	/**
	 * Delete all points data for a specific user
	 * Called when a user is deleted from WordPress
	 *
	 * @param int $user_id User ID being deleted
	 * @return bool True on success, false on failure
	 */
	public static function delete_user_points($user_id)
	{
		global $wpdb;

		if (empty($user_id)) {
			return false;
		}

		try {
			// Delete points balance
			$wpdb->delete(
				$wpdb->prefix . self::$table_prefix . 'loyalty_points_balance',
				['user_id' => $user_id],
				['%d']
			);

			// Delete points log entries
			$wpdb->delete(
				$wpdb->prefix . self::$table_prefix . 'loyalty_points_log',
				['user_id' => $user_id],
				['%d']
			);

			// Delete user meta related to points
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query($wpdb->prepare(
				"DELETE FROM {$wpdb->usermeta}
				WHERE user_id = %d
				AND meta_key IN (
					'_sewpgens_loyalty_birthday',
					'_sewpgens_loyalty_last_birthday_points',
					'_sewpgens_loyalty_last_activity_date',
					'_sewpgens_loyalty_next_expiry_date',
					'_sewpgens_loyalty_expiry_warning_sent'
				)",
				$user_id
			));
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

			WPGL_Logger::db("Deleted points data for user", [
				'user_id' => $user_id
			]);

			return true;
		} catch (Exception $e) {
			WPGL_Logger::db("Failed to delete user points", [
				'user_id' => $user_id,
				'error' => $e->getMessage(),
				'db_error' => $wpdb->last_error
			]);
			return false;
		}
	}

	public static function reset_points_data()
	{
		global $wpdb;

		try {
			// Start transaction
			$wpdb->query('START TRANSACTION');

			// Clear points balance table
			$table_balance = $wpdb->prefix . self::$table_prefix . 'loyalty_points_balance';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query("TRUNCATE TABLE {$table_balance}");
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// Clear points log table
			$table_log = $wpdb->prefix . self::$table_prefix . 'loyalty_points_log';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query("TRUNCATE TABLE {$table_log}");
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// Clear user meta
			$wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (
				'_sewpgens_loyalty_birthday',
				'_sewpgens_loyalty_last_birthday_points',
				'_sewpgens_loyalty_last_activity_date',
				'_sewpgens_loyalty_next_expiry_date',
				'_sewpgens_loyalty_expiry_warning_sent'
			)");

			// Clear order meta
			$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (
				'_sewpgens_loyalty_guest_points',
				'_sewpgens_loyalty_points_awarded',
				'_sewpgens_loyalty_points_owner_id',
				'_sewpgens_loyalty_points_amount',
				'_sewpgens_loyalty_points_rate',
				'_sewpgens_loyalty_points_redeemed',
				'_sewpgens_loyalty_points_discount_amount',
				'_sewpgens_loyalty_points_user_id',
				'_sewpgens_loyalty_points_redeemed_pending',
				'_sewpgens_loyalty_points_redeem_shortfall'
			)");

			// Commit transaction
			$wpdb->query('COMMIT');

			return true;
		} catch (Exception $e) {
			// Rollback on failure
			$wpdb->query('ROLLBACK');
			WPGL_Logger::db("Points reset failed", [
				'error' => $e->getMessage(),
				'db_error' => $wpdb->last_error
			]);
			return false;
		}
	}
}
