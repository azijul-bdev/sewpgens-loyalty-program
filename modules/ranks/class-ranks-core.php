<?php

class WPGL_Ranks_Core implements WPGL_Module
{
	private static $instance = null;

	/**
	 * Whether the current rank change is triggered by a user action.
	 * Defaults to false (silent). Only set to true for real user actions
	 * (order status change, points earned) so that emails/rewards are sent.
	 * Bulk operations (cron, settings save, import) leave this false.
	 */
	private static $is_user_action = false;

	/** @var string ActionScheduler hook for bulk rank recalculation */
	const BULK_RECALC_HOOK = 'sewpgens_loyalty_bulk_recalculate_ranks';

	/** @var int Number of users to process per batch */
	const BULK_BATCH_SIZE = 50;

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}

		WPGL_Container::register('ranks', function () {
			return self::$instance;
		});

		// Hook into points system to apply rank multipliers
		add_filter('sewpgens_loyalty_item_points_calculated', [__CLASS__, 'apply_rank_multiplier_to_points'], 10, 2);

		// Hook into points update to check for rank changes (for points-based rankings)
		// Uses sewpgens_loyalty_points_updated (fires AFTER DB commit) instead of
		// sewpgens_loyalty_update_points (fires BEFORE save) to ensure points are
		// visible in the database when the rank query runs.
		add_action('sewpgens_loyalty_points_updated', [__CLASS__, 'check_for_rank_change_after_points'], 10, 5);

		// Hook into order status changes to check for rank changes (for revenue-based rankings)
		add_action('woocommerce_order_status_changed', [__CLASS__, 'check_for_rank_change_after_order'], 10, 4);

		// Register AJAX handlers for frontend rank functionality
		add_action('wp_ajax_sewpgens_claim_rank_rewards', [__CLASS__, 'handle_claim_rank_rewards']);
		add_action('wp_ajax_nopriv_sewpgens_claim_rank_rewards', [__CLASS__, 'handle_claim_rank_rewards_unauthorized']);

		// Add user rank as body class on frontend
		if (!is_admin()) {
			add_filter('body_class', [__CLASS__, 'add_user_rank_body_class']);
		}

		// Register ActionScheduler hook for bulk recalculation
		add_action(self::BULK_RECALC_HOOK, [__CLASS__, 'process_bulk_recalculate_batch'], 10, 1);

		// Recalculate ranks on daily cron (handles rolling year / calendar year window shifts)
		add_action('sewpgens_loyalty_daily_cron', [__CLASS__, 'schedule_bulk_recalculate']);

		// On upgrade: populate rank meta for all existing users (runs once)
		self::maybe_run_upgrade_recalc();
	}

	public static function is_active()
	{
		if (get_option(WPGL_Ranks_Settings::OPTION_PROGRAM_ACTIVE, '0') !== '1') {
			return false;
		}

		// Never treat ranks as active when the table is missing. Prevents a stale
		// program-active flag (e.g. Points-only build inheriting shared wp_options
		// state) from rendering the ranks tab and querying a non-existent table.
		return WPGL_Ranks_Database::table_exists();
	}

	/**
	 * Whether the ranks subsystem is usable — active AND its tables exist.
	 * Guards callers in split builds (Points-only) where the ranks DB
	 * install is skipped but the ranks classes are still autoloadable,
	 * and sites migrated from the full Loyalty plugin where the active
	 * flag may persist after tables are gone.
	 */
	public static function is_available()
	{
		static $available = null;

		if ($available !== null) {
			return $available;
		}

		if (!self::is_active()) {
			return $available = false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'sewpgens_loyalty_ranks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time table existence probe, cached per request
		$exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;

		return $available = $exists;
	}

	public static function get_settings()
	{
		$settings = get_option('sewpgens_loyalty_ranks_settings', '{}');
		$defaults = WPGL_Ranks_Settings::get_default_settings();

		if (is_array($settings)) {
			return wp_parse_args($settings, $defaults);
		}
		return wp_parse_args(json_decode($settings, true), $defaults);
	}

	/**
	 * Resolve the date range for rank calculations based on settings.
	 *
	 * @param int    $user_id    User ID being evaluated.
	 * @param string $ranking_by Ranking system (revenue|points).
	 * @return array{start_date: string|null, end_date: string|null}
	 */
	private static function get_rank_date_range($user_id, $ranking_by)
	{
		$settings = self::get_settings();
		$reset_period = $settings['rankResetPeriod'];
		$program_start = !empty($settings['startDate']) ? $settings['startDate'] : null;
		$start_date = null;
		$end_date = null;

		if ($reset_period === 'rolling_year') {
			// Use current_time to match the timezone used when storing points timestamps.
			$today_local = current_time('Y-m-d');
			$start_date = gmdate('Y-m-d', strtotime($today_local . ' -12 months'));
			$end_date = $today_local . ' 23:59:59';

			// Only clamp to program start if it's not in the future
			if ($program_start && $start_date < $program_start && $program_start <= $today_local) {
				$start_date = $program_start;
			}
		} elseif ($reset_period === 'calendar_year') {
			$current_year = intval(current_time('Y'));
			$program_start_year = $program_start ? intval(gmdate('Y', strtotime($program_start))) : $current_year;

			if ($current_year === $program_start_year) {
				$start_date = $program_start ?: $current_year . '-01-01';
				$end_date = $current_year . '-12-31 23:59:59';
			} else {
				$eval_year = $current_year - 1;
				$start_date = $eval_year . '-01-01';
				$end_date = $eval_year . '-12-31 23:59:59';
			}
		} else {
			// Lifetime — only bound by program start date
			$start_date = $program_start;
		}

		/**
		 * Filter the date range used for rank calculations.
		 *
		 * @param array  $period     {start_date, end_date, mode}
		 * @param int    $user_id    User ID being evaluated.
		 * @param string $ranking_by Ranking system (revenue|points).
		 * @param array  $settings   Rank settings array.
		 */
		$period = apply_filters('sewpgens_loyalty_rank_period', [
			'use_date_filter' => $reset_period !== 'lifetime',
			'start_date'      => $start_date,
			'end_date'        => $end_date,
			'mode'            => $reset_period,
		], $user_id, $ranking_by, $settings);

		if (!is_array($period)) {
			return ['start_date' => $start_date, 'end_date' => $end_date];
		}

		return [
			'start_date' => $period['start_date'] ?? $start_date,
			'end_date'   => $period['end_date'] ?? $end_date,
		];
	}

	/**
	 * Calculate the user's total (revenue or points) for rank determination.
	 * This is the heavy query — only called during rank recalculation, not on reads.
	 *
	 * @param int    $user_id    User ID
	 * @param string $ranking_by Ranking system (revenue|points)
	 * @return float|int|null User total
	 */
	private static function get_user_total($user_id, $ranking_by)
	{
		$range = self::get_rank_date_range($user_id, $ranking_by);
		$total = self::get_user_total_in_range($user_id, $ranking_by, $range['start_date'], $range['end_date']);

		// One calendar year: a rank earned in a year lasts for the rest of that year and the
		// whole next year. The range above covers the previous year (which keeps the rank
		// through this year), so also count this year's activity to promote immediately.
		$settings = self::get_settings();
		$current_year_start = current_time('Y') . '-01-01';
		if (($settings['rankResetPeriod'] ?? '') === 'calendar_year' && $range['start_date'] && $range['start_date'] < $current_year_start) {
			$current_year_total = self::get_user_total_in_range($user_id, $ranking_by, $current_year_start, current_time('Y-m-d') . ' 23:59:59');
			$total = max($total, $current_year_total);
		}

		return $total;
	}

	/**
	 * Get a user's rank total (revenue in the base currency, net of refunds, or earned
	 * points, following the ranking system setting) between two dates.
	 *
	 * Public helper for custom rank rules, e.g. in the sewpgens_loyalty_calculated_rank filter.
	 *
	 * @param int         $user_id User ID
	 * @param string|null $start   Start date (Y-m-d or Y-m-d H:i:s), or null for no lower bound
	 * @param string|null $end     End date (Y-m-d or Y-m-d H:i:s), or null for no upper bound
	 * @return float|int
	 */
	public static function get_user_total_between($user_id, $start = null, $end = null)
	{
		$settings = self::get_settings();
		return self::get_user_total_in_range((int) $user_id, $settings['rankingSystem'] ?? 'points', $start, $end);
	}

	/**
	 * Sum a user's revenue or earned points between two dates.
	 *
	 * @param int         $user_id    User ID
	 * @param string      $ranking_by Ranking system (revenue|points)
	 * @param string|null $start      Start date (inclusive), or null for no lower bound
	 * @param string|null $end        End date (inclusive), or null for no upper bound
	 * @return float|int
	 */
	private static function get_user_total_in_range($user_id, $ranking_by, $start, $end)
	{
		global $wpdb;

		if ($ranking_by === 'revenue') {
			// Query orders directly instead of wc_order_stats — the stats
			// table is synced async by WC Analytics and lags behind status changes.
			$hpos_controller = 'Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController';
			$hpos_enabled = class_exists($hpos_controller)
				&& wc_get_container()->get($hpos_controller)->custom_orders_table_usage_is_enabled();

			// Each order counts net of refunds and in the store's base currency, so ranks
			// compare like with like on multi-currency stores. Orders are converted with the
			// value saved on the order by the currency plugin at checkout: Aelia stores the
			// order total in the base currency, FOX/WOOCS stores the exchange rate. Orders
			// without either are counted as they are.
			$base_currency = get_option('woocommerce_currency');

			if ($hpos_enabled) {
				$net = "(o.total_amount + COALESCE((SELECT SUM(rf.total_amount) FROM {$wpdb->prefix}wc_orders rf
					 WHERE rf.parent_order_id = o.id AND rf.type = 'shop_order_refund'), 0))";
				$base = "SELECT SUM(CASE
						WHEN o.currency = %s OR o.total_amount = 0 THEN {$net}
						WHEN aelia.meta_value IS NOT NULL THEN {$net} * CAST(aelia.meta_value AS DECIMAL(20,6)) / o.total_amount
						WHEN CAST(woocs_rate.meta_value AS DECIMAL(20,6)) > 0 AND woocs_base.meta_value = %s THEN {$net} / CAST(woocs_rate.meta_value AS DECIMAL(20,6))
						ELSE {$net}
					 END)
					 FROM {$wpdb->prefix}wc_orders o
					 LEFT JOIN {$wpdb->prefix}wc_orders_meta aelia ON aelia.order_id = o.id AND aelia.meta_key = '_order_total_base_currency'
					 LEFT JOIN {$wpdb->prefix}wc_orders_meta woocs_rate ON woocs_rate.order_id = o.id AND woocs_rate.meta_key = '_woocs_order_rate'
					 LEFT JOIN {$wpdb->prefix}wc_orders_meta woocs_base ON woocs_base.order_id = o.id AND woocs_base.meta_key = '_woocs_order_base_currency'
					 WHERE o.customer_id = %d AND o.type = 'shop_order'
					 AND o.status IN ('wc-completed', 'wc-processing')";
				$params = [$base_currency, $base_currency, $user_id];

				if ($start) {
					$base .= ' AND o.date_created_gmt >= %s';
					$params[] = $start;
				}
				if ($end) {
					$base .= ' AND o.date_created_gmt <= %s';
					$params[] = $end;
				}
			} else {
				$total = 'CAST(pm_total.meta_value AS DECIMAL(20,6))';
				$net = "({$total} + COALESCE((SELECT SUM(CAST(rpm.meta_value AS DECIMAL(20,6))) FROM {$wpdb->posts} rp
					 INNER JOIN {$wpdb->postmeta} rpm ON rpm.post_id = rp.ID AND rpm.meta_key = '_order_total'
					 WHERE rp.post_parent = p.ID AND rp.post_type = 'shop_order_refund'), 0))";
				$base = "SELECT SUM(CASE
						WHEN pm_currency.meta_value IS NULL OR pm_currency.meta_value = %s OR {$total} = 0 THEN {$net}
						WHEN aelia.meta_value IS NOT NULL THEN {$net} * CAST(aelia.meta_value AS DECIMAL(20,6)) / {$total}
						WHEN CAST(woocs_rate.meta_value AS DECIMAL(20,6)) > 0 AND woocs_base.meta_value = %s THEN {$net} / CAST(woocs_rate.meta_value AS DECIMAL(20,6))
						ELSE {$net}
					 END)
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm_cust ON p.ID = pm_cust.post_id AND pm_cust.meta_key = '_customer_user'
					 INNER JOIN {$wpdb->postmeta} pm_total ON p.ID = pm_total.post_id AND pm_total.meta_key = '_order_total'
					 LEFT JOIN {$wpdb->postmeta} pm_currency ON p.ID = pm_currency.post_id AND pm_currency.meta_key = '_order_currency'
					 LEFT JOIN {$wpdb->postmeta} aelia ON p.ID = aelia.post_id AND aelia.meta_key = '_order_total_base_currency'
					 LEFT JOIN {$wpdb->postmeta} woocs_rate ON p.ID = woocs_rate.post_id AND woocs_rate.meta_key = '_woocs_order_rate'
					 LEFT JOIN {$wpdb->postmeta} woocs_base ON p.ID = woocs_base.post_id AND woocs_base.meta_key = '_woocs_order_base_currency'
					 WHERE p.post_type = 'shop_order'
					 AND p.post_status IN ('wc-completed', 'wc-processing')
					 AND pm_cust.meta_value = %d";
				$params = [$base_currency, $base_currency, $user_id];

				if ($start) {
					$base .= ' AND p.post_date_gmt >= %s';
					$params[] = $start;
				}
				if ($end) {
					$base .= ' AND p.post_date_gmt <= %s';
					$params[] = $end;
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with safe params
			return (float) $wpdb->get_var($wpdb->prepare($base, $params));
		}

		$base = "SELECT SUM(points) FROM {$wpdb->prefix}sewpgens_loyalty_points_log
			 WHERE user_id = %d AND type = 'EARN'";
		$params = [$user_id];

		if ($start) {
			$base .= ' AND timestamp >= %s';
			$params[] = $start;
		}
		if ($end) {
			$base .= ' AND timestamp <= %s';
			$params[] = $end;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic query built with safe params
		return (int) $wpdb->get_var($wpdb->prepare($base, $params));
	}

	/**
	 * Get the user's current rank.
	 * Reads from user meta (fast). Falls back to dynamic calculation if no meta exists yet,
	 * then saves to meta for future reads.
	 *
	 * @param int $user_id User ID
	 * @return object|null Rank row from DB, or null
	 */
	public static function get_user_rank($user_id)
	{
		global $wpdb;

		if (!self::is_available()) {
			return null;
		}

		$cached_rank_id = get_user_meta($user_id, '_sewpgens_loyalty_rank_id', true);

		if ($cached_rank_id !== '' && $cached_rank_id !== false) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core rank lookup by cached ID
			$rank = $wpdb->get_row($wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks
				 WHERE id = %d AND active = 1",
				intval($cached_rank_id)
			));

			if ($rank) {
				return $rank;
			}
		}

		$result = self::calculate_user_rank($user_id);
		$rank = $result['rank'];

		self::save_rank_meta($user_id, $rank, $result['total']);

		return $rank;
	}

	/**
	 * Persist rank ID and total to user meta for fast reads.
	 *
	 * @param int         $user_id User ID
	 * @param object|null $rank    Rank row or null
	 * @param float|int   $total   Computed total (points or revenue)
	 */
	private static function save_rank_meta($user_id, $rank, $total)
	{
		if ($rank) {
			update_user_meta($user_id, '_sewpgens_loyalty_rank_id', $rank->id);
		} else {
			delete_user_meta($user_id, '_sewpgens_loyalty_rank_id');
		}
		update_user_meta($user_id, '_sewpgens_loyalty_rank_total', $total);
	}

	/**
	 * Perform the full dynamic rank calculation (heavy query).
	 * Returns both the rank object and the computed total so callers don't need to re-query.
	 *
	 * @param int $user_id User ID
	 * @return array{rank: object|null, total: float|int} Rank row and computed total
	 */
	public static function calculate_user_rank($user_id)
	{
		global $wpdb;

		if (!self::is_available()) {
			return ['rank' => null, 'total' => 0];
		}

		$settings = self::get_settings();
		$ranking_by = $settings['rankingSystem'];
		$total = self::get_user_total($user_id, $ranking_by);

		if ($total === null) {
			return ['rank' => null, 'total' => 0];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core rank lookup query
		$rank = $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks
			 WHERE milestone <= %d AND active = 1
			 ORDER BY milestone DESC LIMIT 1",
			$total
		));

		/**
		 * Filter the rank calculated for a user.
		 *
		 * Use it for custom qualification rules, for example counting a higher rank's
		 * spending from a later date with WPGL_Ranks_Core::get_user_total_between().
		 * Return a rank row from the sewpgens_loyalty_ranks table, or null for no rank.
		 *
		 * @param object|null $rank     Rank row matched by the default rules.
		 * @param int         $user_id  User ID.
		 * @param float|int   $total    Total used for the default rules (revenue or points).
		 * @param array       $settings Rank settings.
		 */
		$rank = apply_filters('sewpgens_loyalty_calculated_rank', $rank, $user_id, $total, $settings);

		return ['rank' => $rank, 'total' => $total];
	}

	/**
	 * Check if a user has achieved a specific rank or higher.
	 *
	 * @param int        $user_id         User ID
	 * @param int|string $rank_id_or_slug Rank ID or slug to check
	 * @param bool       $or_higher       Whether to check for this rank or higher (default: true)
	 * @return bool
	 */
	public static function check_user_rank($user_id, $rank_id_or_slug, $or_higher = true)
	{
		global $wpdb;

		if (!self::is_available()) {
			return false;
		}

		if (is_numeric($rank_id_or_slug)) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core rank lookup by ID
			$target_rank = $wpdb->get_row($wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks WHERE id = %d AND active = 1",
				$rank_id_or_slug
			));
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core rank lookup by slug
			$target_rank = $wpdb->get_row($wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks WHERE slug = %s AND active = 1",
				$rank_id_or_slug
			));
		}

		if (!$target_rank) {
			return false;
		}

		$user_rank = self::get_user_rank($user_id);

		if (!$user_rank) {
			return false;
		}

		if ($or_higher) {
			return $user_rank->milestone >= $target_rank->milestone;
		}

		return intval($user_rank->id) === intval($target_rank->id);
	}

	public static function get_next_rank($user_id)
	{
		global $wpdb;

		if (!self::is_available()) {
			return null;
		}

		$current = self::get_user_rank($user_id);
		$current_milestone = $current ? $current->milestone : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core rank lookup query, real-time data required
		return $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks
			 WHERE milestone > %d AND active = 1
			 ORDER BY milestone ASC LIMIT 1",
			$current_milestone
		));
	}

	public static function get_rank_progress($user_id)
	{
		$current = self::get_user_rank($user_id);
		$next = self::get_next_rank($user_id);
		$current_milestone = $current ? $current->milestone : 0;
		$next_milestone = $next ? $next->milestone : 0;

		// Read cached total from meta (set during recalculation) — avoids heavy query on every page view
		$total = get_user_meta($user_id, '_sewpgens_loyalty_rank_total', true);
		$total = ($total !== '' && $total !== false) ? floatval($total) : 0;

		$progress = 100;
		$points_needed = 0;

		if ($next_milestone > 0) {
			$range = $next_milestone - $current_milestone;
			$progress = $range > 0 ? min(100, (($total - $current_milestone) / $range) * 100) : 100;
			$points_needed = max(0, $next_milestone - $total);
		}

		return [
			'current' => $current,
			'next' => $next,
			'progress' => round($progress),
			'points_needed' => $points_needed,
			'total' => $total,
		];
	}

	/**
	 * Check for rank changes and process any rank rewards.
	 * Performs the full dynamic calculation, updates user meta and log,
	 * and optionally sends email/rewards if $is_user_action is true.
	 *
	 * @param int $user_id User ID to check
	 */
	public static function check_and_process_rank_change($user_id)
	{
		global $wpdb;

		if (!self::is_available()) {
			return;
		}

		$settings = self::get_settings();
		$result = self::calculate_user_rank($user_id);
		$current_rank = $result['rank'];
		$total = $result['total'];

		// If rank is manually locked by admin, only update the cached total (for progress bar)
		// but do NOT overwrite the rank assignment.
		if (get_user_meta($user_id, '_sewpgens_loyalty_rank_locked', true)) {
			update_user_meta($user_id, '_sewpgens_loyalty_rank_total', $total);
			return;
		}

		// Read existing rank meta BEFORE saving, to detect pre-existing assignments
		// that have no log entry yet (e.g. ranks assigned before the log table existed).
		$existing_rank_id = get_user_meta($user_id, '_sewpgens_loyalty_rank_id', true);

		self::save_rank_meta($user_id, $current_rank, $total);

		if (!$current_rank) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking last rank change to prevent duplicate logs
		$last_log = $wpdb->get_row($wpdb->prepare(
			"SELECT new_rank_id, log_time FROM {$wpdb->prefix}sewpgens_loyalty_ranks_log
			 WHERE user_id = %d ORDER BY id DESC LIMIT 1",
			$user_id
		));

		$last_entry = $last_log ? $last_log->new_rank_id : null;
		$is_period_requalification = false;

		if ($last_entry && intval($last_entry) === intval($current_rank->id)) {
			// Same rank as last log - check if this is a new period re-qualification
			$reset_period = $settings['rankResetPeriod'] ?? 'lifetime';
			if ($reset_period === 'lifetime') {
				return;
			}

			$ranking_by = $settings['rankingSystem'] ?? 'points';
			$date_range = self::get_rank_date_range($user_id, $ranking_by);
			if ($last_log->log_time >= $date_range['start_date']) {
				return; // Already logged in current period
			}

			// User re-qualified for the same rank in a new period
			$is_period_requalification = true;
		}

		$ranking_by = $settings['rankingSystem'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert operation for logging rank changes
		$wpdb->insert("{$wpdb->prefix}sewpgens_loyalty_ranks_log", [
			'user_id'          => $user_id,
			'previous_rank_id' => $last_entry ?: null,
			'new_rank_id'      => $current_rank->id,
			'points_at_change' => $total,
			'ranking_basis'    => $ranking_by,
			'log_time'         => current_time('mysql'),
			'reference'        => $is_period_requalification ? 'period_requalification' : '',
		]);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Query to get previous rank for reward processing
		$previous_rank = $last_entry ? $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}sewpgens_loyalty_ranks WHERE id = %d",
			$last_entry
		)) : null;

		// If the user already had this rank in meta but no log entry existed,
		// this is a backfill — not a real promotion. Skip rewards and emails.
		if (!$last_entry && $existing_rank_id && intval($existing_rank_id) === intval($current_rank->id)) {
			WPGL_Logger::debug("Rank: Backfilled log for existing rank, skipping rewards", [
				'user_id' => $user_id,
				'rank' => $current_rank->name,
			]);
			do_action('sewpgens_loyalty_user_rank_changed', $user_id, $current_rank, $previous_rank);
			return;
		}

		$is_promotion = !$previous_rank || intval($current_rank->milestone) > intval($previous_rank->milestone) || $is_period_requalification;

		WPGL_Logger::debug("Rank: User rank changed", [
			'user_id' => $user_id,
			'previous_rank' => $previous_rank ? $previous_rank->name : 'none',
			'new_rank' => $current_rank->name,
			'total' => $total,
			'is_promotion' => $is_promotion,
		]);

		// Process rewards before firing the hook so integrations (Klaviyo, Brevo, etc.)
		// receive coupon codes as part of the rank_changed event.
		$issued_rewards = [];
		if ($is_promotion && !empty($settings['autoIssueRewards'])) {
			$issued_rewards = WPGL_Ranks_Rewards_Processor::process_rank_rewards($user_id, $current_rank, $previous_rank);
		}

		do_action('sewpgens_loyalty_user_rank_changed', $user_id, $current_rank, $previous_rank, $issued_rewards);

		if ($is_promotion) {
			if (self::$is_user_action) {
				$should_send_email = apply_filters('sewpgens_loyalty_should_send_rank_email', true, $user_id, $current_rank, $previous_rank);

				if ($should_send_email && class_exists('WPGL_Emails')) {
					WPGL_Emails::send_rank_achieved_email($user_id, $current_rank);
				}
			}
		}
	}

	/**
	 * Apply rank multiplier to product points
	 *
	 * @param int $points Calculated points
	 * @param WC_Product $product Product object
	 * @return int Modified points with multiplier applied
	 */
	public static function apply_rank_multiplier_to_points($points, $product)
	{
		// The signed-in customer, or the customer a staff member placed the order for
		$user_id = WPGL_Points_Core::$calculating_for_user ?? get_current_user_id();

		if (!$user_id) {
			return $points; // No user, no multiplier
		}

		// Get user's rank multiplier
		$multiplier = WPGL_Ranks_Rewards_Processor::get_user_points_multiplier($user_id);

		if ($multiplier <= 1) {
			return $points; // No multiplier to apply
		}

		$original_points = $points;
		// Not rounded here: item points are added up unrounded and the order total is rounded once.
		$final_points = $points * $multiplier;

		WPGL_Logger::points("Applied rank multiplier to purchase points", [
			'user_id' => $user_id,
			'product_id' => $product->get_id(),
			'original_points' => $original_points,
			'multiplier' => $multiplier,
			'final_points' => $final_points
		]);

		return $final_points;
	}

	/**
	 * Add user rank as a body class
	 *
	 * @param array $classes Existing body classes
	 * @return array Modified body classes with user rank
	 */
	public static function add_user_rank_body_class($classes)
	{
		// Only add rank class for logged-in users
		if (!is_user_logged_in()) {
			return $classes;
		}

		$user_id = get_current_user_id();
		$user_rank = self::get_user_rank($user_id);

		if ($user_rank && !empty($user_rank->slug)) {
			$classes[] = 'wpgl-rank-' . sanitize_html_class($user_rank->slug);
		}

		return $classes;
	}

	/**
	 * Hook callback to check for rank changes after points are saved.
	 * Hooked on sewpgens_loyalty_points_updated (fires after DB commit).
	 * Only relevant for points-based rankings.
	 *
	 * @param int    $user_id      User ID
	 * @param int    $new_balance  New points balance
	 * @param int    $points_delta Points change amount
	 * @param string $type         Activity type (EARN/DEDUCT)
	 * @param string $source       Source type
	 */
	public static function check_for_rank_change_after_points($user_id, $new_balance, $points_delta, $type, $source)
	{
		$settings = self::get_settings();

		// Only check for points-based rankings
		if ($settings['rankingSystem'] !== 'points') {
			return;
		}

		// Only check for rank changes when points are earned
		if ($type !== WPGL_Points_Activity_Type::EARN) {
			return;
		}

		// Skip emails for bulk/system operations (import, manual admin adjustments)
		$silent_sources = [WPGL_Points_Source_Type::IMPORT, WPGL_Points_Source_Type::MANUAL];
		$is_silent = in_array($source, $silent_sources, true);

		// Mark as user action so emails/rewards fire (unless silent source)
		self::$is_user_action = !$is_silent;

		// Check and process any rank changes
		self::check_and_process_rank_change($user_id);

		// Reset flag
		self::$is_user_action = false;
	}

	/**
	 * Hook callback to check for rank changes after order status changes
	 * Only relevant for revenue-based rankings
	 * This is a user action — emails and rewards will be sent on promotion.
	 *
	 * Runs on ALL status changes so the ranks log and user meta stay in sync
	 * (e.g. completed -> pending -> completed keeps everything accurate).
	 *
	 * @param int $order_id Order ID
	 * @param string $old_status Previous order status
	 * @param string $new_status New order status
	 * @param WC_Order $order Order object
	 */
	public static function check_for_rank_change_after_order($order_id, $old_status, $new_status, $order)
	{
		$settings = self::get_settings();

		// Only check for revenue-based rankings
		if ($settings['rankingSystem'] !== 'revenue') {
			return;
		}

		// Get user ID from order
		$user_id = $order->get_user_id();
		if (!$user_id) {
			return; // No user to rank
		}

		// Mark as user action so emails/rewards fire on promotion
		self::$is_user_action = true;

		// Check and process any rank changes
		self::check_and_process_rank_change($user_id);

		// Reset flag
		self::$is_user_action = false;
	}

	// ──────────────────────────────────────────────────
	// Bulk recalculation (background via ActionScheduler)
	// ──────────────────────────────────────────────────

	/**
	 * Schedule a bulk rank recalculation as a background job.
	 * Called from settings save and daily cron.
	 * Processes users in batches to avoid timeouts.
	 */
	public static function schedule_bulk_recalculate()
	{
		if (!function_exists('as_schedule_single_action')) {
			// ActionScheduler not available — run inline for small sites
			self::process_bulk_recalculate_batch(0);
			return;
		}

		// Unschedule any pending recalc to avoid duplicates
		as_unschedule_all_actions(self::BULK_RECALC_HOOK);

		// Schedule first batch immediately
		as_schedule_single_action(time(), self::BULK_RECALC_HOOK, [0]);
	}

	/**
	 * Process a single batch of users for rank recalculation.
	 * Schedules the next batch if there are more users.
	 *
	 * @param int $offset The offset to start processing from
	 */
	public static function process_bulk_recalculate_batch($offset = 0)
	{
		global $wpdb;

		$offset = intval($offset);
		$batch_size = self::BULK_BATCH_SIZE;

		// Get a batch of user IDs
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batch processing query
		$user_ids = $wpdb->get_col($wpdb->prepare(
			"SELECT ID FROM {$wpdb->users} ORDER BY ID ASC LIMIT %d OFFSET %d",
			$batch_size,
			$offset
		));

		if (empty($user_ids)) {
			return; // No more users — done
		}

		// Ensure $is_user_action is false (no emails/rewards during bulk)
		self::$is_user_action = false;

		foreach ($user_ids as $user_id) {
			self::check_and_process_rank_change(intval($user_id));
		}

		// If we got a full batch, there may be more users — schedule next batch
		if (count($user_ids) >= $batch_size) {
			$next_offset = $offset + $batch_size;

			if (function_exists('as_schedule_single_action')) {
				as_schedule_single_action(time() + 5, self::BULK_RECALC_HOOK, [$next_offset]);
			} else {
				// Inline fallback
				self::process_bulk_recalculate_batch($next_offset);
			}
		}
	}

	/**
	 * Run a one-time bulk recalculation after plugin upgrade.
	 * Checks a stored version option — if it doesn't match the current version
	 * that introduced rank meta caching, schedule a background recalc.
	 */
	private static function maybe_run_upgrade_recalc()
	{
		$option_key = 'sewpgens_loyalty_ranks_meta_version';
		$current_version = '2';

		if (get_option($option_key) === $current_version) {
			return; // Already ran
		}

		update_option($option_key, $current_version);
		self::schedule_bulk_recalculate();
	}

	/**
	 * Handle unauthorized claim reward attempts
	 */
	public static function handle_claim_rank_rewards_unauthorized()
	{
		wp_send_json_error([
			'message' => __('Please login to claim rank rewards.', WPGENS_LOYALTY_TEXT_DOMAIN)
		]);
	}

	/**
	 * Handle AJAX request for claiming rank rewards
	 */
	public static function handle_claim_rank_rewards()
	{
		// Get user ID
		$user_id = get_current_user_id();
		if (!$user_id) {
			wp_send_json_error([
				'message' => __('Please login to claim rewards.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Get and validate input
		$rank_id = isset($_POST['rank_id']) ? intval($_POST['rank_id']) : 0;
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';

		if (!$rank_id) {
			wp_send_json_error([
				'message' => __('Invalid rank ID.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Verify nonce
		if (!wp_verify_nonce($nonce, 'sewpgens_claim_rank_rewards_' . $rank_id)) {
			wp_send_json_error([
				'message' => __('Security check failed.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Get the rank
		$rank = WPGL_Ranks_Database::get_rank($rank_id);
		if (!$rank || !$rank->active) {
			wp_send_json_error([
				'message' => __('Invalid or inactive rank.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Check if user has achieved this rank
		$user_rank = self::get_user_rank($user_id);
		if (!$user_rank || $user_rank->milestone < $rank->milestone) {
			wp_send_json_error([
				'message' => __('You have not achieved this rank yet.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Get active rewards for this rank
		$rewards = WPGL_Ranks_Database::get_rank_rewards($rank_id, true);
		if (empty($rewards)) {
			wp_send_json_error([
				'message' => __('No rewards available for this rank.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		// Get already claimed rewards
		$claimed_reward_ids = WPGL_Ranks_Database::get_claimed_rewards_for_rank($user_id, $rank_id);

		// Find unclaimed rewards
		$unclaimed_rewards = [];
		foreach ($rewards as $reward) {
			if (!in_array($reward->id, $claimed_reward_ids)) {
				$unclaimed_rewards[] = $reward;
			}
		}

		if (empty($unclaimed_rewards)) {
			wp_send_json_error([
				'message' => __('All rewards for this rank have already been claimed.', WPGENS_LOYALTY_TEXT_DOMAIN)
			]);
		}

		$claimed_count = 0;
		$errors = [];
		$processed_reward_ids = [];

		foreach ($unclaimed_rewards as $reward) {
			try {
				WPGL_Ranks_Rewards_Processor::issue_reward($user_id, $reward, $rank);

				if (in_array($reward->type, WPGL_Rank_Reward_Type::get_claimable_types())) {
					$claimed_count++;
					$processed_reward_ids[] = intval($reward->id);
				}
			} catch (\Throwable $e) {
				/* translators: %1$s: reward title, %2$s: error message */
				$errors[] = sprintf(__('Error claiming %1$s: %2$s', WPGENS_LOYALTY_TEXT_DOMAIN), $reward->title, $e->getMessage());

				WPGL_Logger::debug('ERROR: Claiming rank reward failed', [
					'user_id' => $user_id,
					'rank_id' => $rank_id,
					'reward_id' => $reward->id,
					'error' => $e->getMessage(),
				]);
			}
		}

		if ($claimed_count === 0) {
			wp_send_json_error([
				'message' => __('Failed to claim any rewards.', WPGENS_LOYALTY_TEXT_DOMAIN),
				'errors' => $errors
			]);
		}

		// Read back claimed reward data from DB (includes coupon codes stored by the processor)
		$claimed_rewards = [];
		if (!empty($processed_reward_ids)) {
			$all_claimed = WPGL_Ranks_Database::get_user_claimed_rewards($user_id);
			foreach ($all_claimed as $claim) {
				if (in_array(intval($claim->reward_id), $processed_reward_ids, true)) {
					$data = $claim->reward_data ? json_decode($claim->reward_data, true) : null;
					if ($data) {
						$claimed_rewards[] = [
							'title'       => $data['title'] ?? '',
							'type'        => $data['type'] ?? '',
							'coupon_code' => $data['coupon_code'] ?? '',
							/* translators: %s: title of the rank reward */
							'description' => sprintf(__('Rank reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $data['title'] ?? ''),
						];
					}
				}
			}
		}

		$message = sprintf(
			/* translators: %d: number of rewards claimed */
			_n(
				'Successfully claimed %d reward. Check the "My Rewards" tab to see your new reward.',
				'Successfully claimed %d rewards. Check the "My Rewards" tab to see your new rewards.',
				$claimed_count,
				WPGENS_LOYALTY_TEXT_DOMAIN
			),
			$claimed_count
		);

		$response = [
			'message' => $message,
			'claimed_count' => $claimed_count,
			'total_rewards' => count($unclaimed_rewards),
			'rewards' => $claimed_rewards,
		];

		if (!empty($errors)) {
			$response['warnings'] = $errors;
		}

		wp_send_json_success($response);
	}
}
