<?php

/**
 * Simple WooCommerce Points and Rewards Migration Tool
 * 
 * Migrates points from WooCommerce Points and Rewards plugin to our system
 * Uses WooCommerce Action Scheduler for reliable background processing
 */
class WPGL_Migration
{
	private static $instance = null;
	const BATCH_SIZE = 500;
	const OPTION_STATUS = 'wpgl_migration_status';
	const OPTION_PROGRESS = 'wpgl_migration_progress';
	const ACTION_HOOK = 'wpgl_migration_process_batch';

	public static function init()
	{
		if (is_null(self::$instance)) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct()
	{
		// Hook into WooCommerce debug tools
		add_filter('woocommerce_debug_tools', [$this, 'add_debug_tool']);

		// Register action hook (only executes when explicitly scheduled)
		add_action(self::ACTION_HOOK, [$this, 'process_batch']);
	}



	/**
	 * Add migration tool to WooCommerce debug tools
	 */
	public function add_debug_tool($tools)
	{
		$status = get_option(self::OPTION_STATUS, 'idle');
		$progress = get_option(self::OPTION_PROGRESS, []);

		$tools['wpgl_migration'] = [
			'name' => __('Migrate WooCommerce Points & Rewards to Seative Points and Rewards', WPGENS_LOYALTY_TEXT_DOMAIN),
			'button' => $status === 'running'
				? __('Migration Running...', WPGENS_LOYALTY_TEXT_DOMAIN)
				: __('Start Migration', WPGENS_LOYALTY_TEXT_DOMAIN),
			'desc' => $this->get_tool_description($status, $progress),
			'callback' => 'WPGL_Migration::handle_migration_action',
			'disabled' => $status === 'running'
		];

		return $tools;
	}

	/**
	 * Get tool description based on current status
	 */
	private function get_tool_description($status, $progress)
	{
		$total_users = self::get_total_users_to_migrate();

		if ($total_users === 0) {
			return __('No users with points found in WooCommerce Points and Rewards.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		$base_desc = sprintf(
			// translators: %d is the number of users with points to migrate
			__('Found %d users with points to migrate from WooCommerce Points and Rewards to our loyalty system.', WPGENS_LOYALTY_TEXT_DOMAIN),
			$total_users
		);

		// Add program activation requirement
		$base_desc .= __(' <strong>Note:</strong> The points program must be enabled for migrations to work.', WPGENS_LOYALTY_TEXT_DOMAIN);

		switch ($status) {
			case 'running':
				$processed = isset($progress['processed']) ? $progress['processed'] : 0;
				return $base_desc . sprintf(
					// translators: %1$d is the number of users processed, %2$d is the total number of users
					__(' <strong>Status:</strong> Migration is running in background. Processed %1$d of %2$d users so far.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$processed,
					$total_users
				);

			case 'completed':
				$success = isset($progress['success']) ? $progress['success'] : 0;
				$errors = isset($progress['errors']) ? $progress['errors'] : 0;
				return $base_desc . sprintf(
					// translators: %1$d is the number of successfully migrated users, %2$d is the number of errors
					__(' <strong>Migration completed!</strong> Successfully migrated %1$d users with %2$d errors.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$success,
					$errors
				);

			default:
				return $base_desc . __(' <strong>Warning:</strong> This will run in background. Make sure to backup your database first.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}
	}

	/**
	 * Check if WooCommerce Points and Rewards table exists
	 */
	private static function table_exists()
	{
		global $wpdb;
		$table_name = $wpdb->prefix . 'wc_points_rewards_user_points_log';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name check
		$result = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name));
		return $result === $table_name;
	}

	/**
	 * Get total number of users to migrate
	 */
	private static function get_total_users_to_migrate()
	{
		global $wpdb;

		// Check if the source table exists first
		if (!self::table_exists()) {
			return 0;
		}

		$table_name = $wpdb->prefix . 'wc_points_rewards_user_points_log';
		$query = sprintf(
			"SELECT COUNT(DISTINCT pr.user_id) 
			 FROM %s pr 
			 JOIN %s u ON pr.user_id = u.ID 
			 WHERE pr.user_id IN (
				 SELECT user_id 
				 FROM %s 
				 GROUP BY user_id 
				 HAVING SUM(points) > 0
			 )",
			esc_sql($table_name),
		esc_sql($wpdb->users),
		esc_sql($table_name)
	);
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration count query, caching not applicable
	return (int) $wpdb->get_var($query);
	}

	/**
	 * Handle migration action from debug tools
	 */
	public static function handle_migration_action()
	{
		$status = get_option(self::OPTION_STATUS, 'idle');

		if ($status === 'running') {
			echo '<div class="notice notice-info"><p>' .
				esc_html__('Migration is already running in background.', WPGENS_LOYALTY_TEXT_DOMAIN) .
				'</p></div>';
			return false;
		}

		$total_users = self::get_total_users_to_migrate();

		if ($total_users === 0) {
			echo '<div class="notice notice-warning"><p>' .
				esc_html__('No users with points found to migrate.', WPGENS_LOYALTY_TEXT_DOMAIN) .
				'</p></div>';
			return false;
		}

		// Start migration
		self::start_migration($total_users);

		echo '<div class="notice notice-success"><p>' .
			sprintf(
				// translators: %d is the total number of users to process
				esc_html__('Migration started! Processing %d users in background. This page will show progress updates.', WPGENS_LOYALTY_TEXT_DOMAIN),
				esc_html($total_users)
			) .
			'</p></div>';

		return false;
	}

	/**
	 * Start the migration process
	 */
	private static function start_migration($total_users)
	{
		// Set status and progress
		update_option(self::OPTION_STATUS, 'running');
		update_option(self::OPTION_PROGRESS, [
			'total' => $total_users,
			'processed' => 0,
			'success' => 0,
			'errors' => 0,
			'current_offset' => 0,
			'started' => current_time('mysql')
		]);

		// Schedule first batch
		if (function_exists('as_schedule_single_action')) {
			as_schedule_single_action(time() + 10, self::ACTION_HOOK);
		}

		WPGL_Logger::debug('WooCommerce Points & Rewards migration started', [
			'total_users' => $total_users,
			'user_id' => get_current_user_id()
		]);
	}

	/**
	 * Process a batch of users (called by Action Scheduler)
	 */
	public function process_batch()
	{
		$status = get_option(self::OPTION_STATUS, 'idle');
		if ($status !== 'running') {
			return;
		}

		$progress = get_option(self::OPTION_PROGRESS, []);
		if (empty($progress)) {
			return;
		}

		$offset = $progress['current_offset'];

		// Get batch of users to process
		$users = $this->get_users_batch($offset, self::BATCH_SIZE);

		if (empty($users)) {
			// Migration completed
			$this->complete_migration($progress);
			return;
		}

		// Process the batch
		$batch_results = $this->process_users_batch($users);

		// Update progress
		$progress['processed'] += count($users);
		$progress['success'] += $batch_results['success'];
		$progress['errors'] += $batch_results['errors'];
		$progress['current_offset'] = $offset + self::BATCH_SIZE;

		update_option(self::OPTION_PROGRESS, $progress);

		WPGL_Logger::debug('Migration batch processed', [
			'batch_size' => count($users),
			'success' => $batch_results['success'],
			'errors' => $batch_results['errors'],
			'total_processed' => $progress['processed']
		]);

		// Schedule next batch
		if (function_exists('as_schedule_single_action')) {
			as_schedule_single_action(time() + 10, self::ACTION_HOOK);
		}
	}

	/**
	 * Get a batch of users to migrate
	 */
	private function get_users_batch($offset, $limit)
	{
		global $wpdb;

		// Check if the source table exists first
		if (!self::table_exists()) {
			return [];
		}

		$table_name = $wpdb->prefix . 'wc_points_rewards_user_points_log';

		$sql = sprintf(
			"SELECT pr.user_id, SUM(pr.points) as points_balance, u.user_email
			 FROM %s pr 
			 JOIN %s u ON pr.user_id = u.ID 
			 GROUP BY pr.user_id, u.user_email
			 HAVING SUM(pr.points) > 0
			 ORDER BY pr.user_id ASC
			 LIMIT %%d OFFSET %%d",
			esc_sql($table_name),
			esc_sql($wpdb->users)
		);
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$query = $wpdb->prepare($sql, $limit, $offset);
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration batch query, caching not applicable
	return $wpdb->get_results($query);
	}

	/**
	 * Process a batch of users
	 */
	private function process_users_batch($users)
	{
		$success_count = 0;
		$error_count = 0;

		foreach ($users as $user) {
			try {
				// Add the migrated points directly
				$result = WPGL_Database::update_user_points(
					$user->user_id,
					(int) $user->points_balance,
					WPGL_Points_Activity_Type::EARN,
					WPGL_Points_Source_Type::IMPORT,
					null,
					sprintf(
						// translators: %s is the number of points migrated
						__('Migrated from WooCommerce Points & Rewards (%s points)', WPGENS_LOYALTY_TEXT_DOMAIN),
						$user->points_balance
					)
				);

				if (is_wp_error($result)) {
					throw new Exception('Failed to add migrated points: ' . $result->get_error_message());
				}

				// Verify the points were added correctly
				$new_balance = WPGL_Database::get_user_points($user->user_id);

				if ($new_balance == $user->points_balance) {
					$success_count++;

					WPGL_Logger::debug('Successfully migrated user points', [
						'user_id' => $user->user_id,
						'user_email' => $user->user_email,
						'points_migrated' => $user->points_balance,
						'new_balance' => $new_balance
					]);
				} else {
					throw new Exception('Points balance verification failed');
				}
			} catch (Exception $e) {
				$error_count++;

				WPGL_Logger::debug('Migration error', [
					'user_id' => $user->user_id,
					'user_email' => $user->user_email,
					'error' => $e->getMessage()
				]);
			}
		}

		return [
			'success' => $success_count,
			'errors' => $error_count
		];
	}

	/**
	 * Complete the migration process
	 */
	private function complete_migration($progress)
	{
		update_option(self::OPTION_STATUS, 'completed');

		$progress['completed'] = current_time('mysql');
		update_option(self::OPTION_PROGRESS, $progress);

		WPGL_Logger::debug('WooCommerce Points & Rewards migration completed', [
			'total_processed' => $progress['processed'],
			'success' => $progress['success'],
			'errors' => $progress['errors'],
			'duration' => human_time_diff(strtotime($progress['started']))
		]);
	}
}

// Initialize the class
WPGL_Migration::init();
