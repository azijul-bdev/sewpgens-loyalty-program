<?php

/**
 * Backfill points for historical orders.
 *
 * Adds a WooCommerce -> Status -> Tools entry that walks every order created on
 * or after a chosen date and runs it through the SAME idempotent pipeline the
 * live checkout uses:
 *
 *   1. WPGL_Points_Checkout::calculate_order_points()  -> stores _sewpgens_loyalty_points_amount
 *   2. WPGL_Points_Hooks::award_order_points()          -> awards / stores guest points
 *
 * Because both steps are idempotent (they short-circuit on
 * _sewpgens_loyalty_points_amount / _sewpgens_loyalty_points_awarded), the tool is
 * safe to re-run. Guest completed orders get _sewpgens_loyalty_guest_points which
 * is later claimed on user_register by WPGL_Points_Hooks::award_registration_points().
 *
 * Work is chunked through Action Scheduler (same pattern as the ranks bulk
 * recalculation) so large stores never hit a request timeout.
 *
 * During the bulk run we suppress ALL plugin emails and pause the marketing
 * integrations (Klaviyo/Brevo/Omnisend/Mailchimp) so a backfill of hundreds of
 * historical orders does not blast customers with rank emails or hammer
 * external APIs. Rank reward coupons are still issued (product decision).
 *
 * @package Seative_Loyalty
 */

if (!defined('ABSPATH')) {
	exit;
}

class WPGL_Points_Backfill
{
	/** Action Scheduler hook for a single batch. */
	const ACTION_HOOK = 'sewpgens_loyalty_backfill_batch';

	/** Option holding the current backfill state/progress. */
	const STATE_OPTION = 'sewpgens_loyalty_backfill_state';

	/** Orders processed per batch. Kept small so each Action Scheduler run
	 *  finishes well within PHP time/memory limits and progress is saved often. */
	const BATCH_SIZE = 20;

	/** Marketing callbacks temporarily removed during a batch, for restoration. */
	private static $paused_callbacks = [];

	/**
	 * Write a "Backfill:" log line to WooCommerce > Status > Logs
	 * (source: wp-gens-points-and-rewards). Central helper so the whole flow is
	 * traceable from one place.
	 *
	 * @param string $message
	 * @param array  $context
	 */
	private static function log($message, array $context = array())
	{
		if (class_exists('WPGL_Logger')) {
			WPGL_Logger::debug('Backfill: ' . $message, $context);
		}
	}

	/**
	 * Wire up hooks. Called unconditionally (admin + the Action Scheduler
	 * runner context), tool UI is gated to admin screens internally.
	 */
	public static function init()
	{
		// Batch runner must be registered in every context so the Action
		// Scheduler loopback/cron request can execute it.
		add_action(self::ACTION_HOOK, [__CLASS__, 'process_batch'], 10, 1);

		// Progress polling for the tools screen.
		add_action('wp_ajax_sewpgens_backfill_status', [__CLASS__, 'ajax_status']);

		if (is_admin()) {
			add_filter('woocommerce_debug_tools', [__CLASS__, 'register_tools']);
			add_action('admin_footer', [__CLASS__, 'render_ui']);
		}
	}

	// ──────────────────────────────────────────────────
	// WooCommerce Tools entries
	// ──────────────────────────────────────────────────

	/**
	 * Register the Start/Cancel tools on WooCommerce -> Status -> Tools.
	 *
	 * @param array $tools Existing tools.
	 * @return array
	 */
	public static function register_tools($tools)
	{
		$state = self::get_state();

		$tools['sewpgens_backfill_points'] = array(
			'name'        => __('Backfill Loyalty Points', WPGENS_LOYALTY_TEXT_DOMAIN),
			'button'      => __('Start Backfill', WPGENS_LOYALTY_TEXT_DOMAIN),
			'desc'        => __('Award loyalty points for existing orders created on or after the selected date. Completed orders are awarded immediately; processing/on-hold orders get their points pre-calculated so they are awarded when they reach a completed state; guest orders store points that are claimed when the customer registers. This tool is safe to re-run — already-awarded orders are skipped. Emails and marketing sync are disabled while it runs.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'status_text' => self::status_label($state),
			'callback'    => array(__CLASS__, 'start_tool'),
		);

		$tools['sewpgens_backfill_points_cancel'] = array(
			'name'     => __('Cancel Loyalty Points Backfill', WPGENS_LOYALTY_TEXT_DOMAIN),
			'button'   => __('Cancel Backfill', WPGENS_LOYALTY_TEXT_DOMAIN),
			'desc'     => __('Stop a running backfill. Orders already processed keep their points; remaining orders are left untouched and can be processed by starting again.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'disabled' => ($state['status'] !== 'running'),
			'callback' => array(__CLASS__, 'cancel_tool'),
		);

		return $tools;
	}

	/**
	 * "Start Backfill" callback. WooCommerce has already verified the
	 * debug_action nonce before dispatching here.
	 *
	 * @return string
	 */
	public static function start_tool()
	{
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('You do not have permission to use this tool.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		if (!function_exists('wc_get_orders')) {
			return __('WooCommerce is not available.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		// Read + validate the "since" date (Y-m-d) submitted by the injected input.
		$since_raw = isset($_GET['sewpgens_backfill_since']) ? sanitize_text_field(wp_unslash($_GET['sewpgens_backfill_since'])) : '';
		$since_ts  = $since_raw ? strtotime($since_raw . ' 00:00:00') : false;

		self::log('start requested', array(
			'since_raw'      => $since_raw,
			'since_ts'       => $since_ts,
			'php_timezone'   => date_default_timezone_get(),
			'wp_timezone'    => wp_timezone_string(),
			'is_admin'       => is_admin() ? 'yes' : 'no',
		));

		if (!$since_ts) {
			return __('Please choose a valid "since" date before starting the backfill.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		$since = gmdate('Y-m-d', $since_ts);

		// Pre-flight: if the "Place Order" earning action is disabled, every order
		// calculates to 0 points and nothing would be awarded. Warn instead of
		// silently running a no-op backfill (the common cause of "0 awarded").
		if (!self::is_place_order_earning_enabled()) {
			self::log('start rejected — Place Order earning action is disabled');
			return __('The "Place Order" earning action is disabled, so no points would be awarded. Enable it under Loyalty > Points > Earning Actions, then run the backfill again.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		// Don't start a second run on top of a genuinely live one. A run counts as
		// live only if it still has a queued Action Scheduler batch; if the status
		// is 'running' but nothing is queued, the previous run was interrupted
		// (e.g. a PHP timeout) and we let this Start resume it — already-processed
		// orders are skipped, so restarting is safe.
		$existing = self::get_state();
		if ($existing['status'] === 'running') {
			$has_pending = function_exists('as_next_scheduled_action') && as_next_scheduled_action(self::ACTION_HOOK) !== false;
			if ($has_pending) {
				return __('A backfill is already running. Cancel it before starting a new one.', WPGENS_LOYALTY_TEXT_DOMAIN);
			}
			self::log('resuming an interrupted run (running but no queued batch)', array('existing' => $existing));
		}

		$statuses = self::get_processed_statuses();
		$total    = self::count_orders($since_ts);

		self::log('counted eligible orders', array(
			'since'    => $since,
			'since_ts' => (int) $since_ts,
			'statuses' => $statuses,
			'total'    => $total,
		));

		if ($total < 1) {
			self::log('nothing to backfill — 0 eligible orders', array('since' => $since));
			return sprintf(
				/* translators: %s: date */
				__('No eligible orders found on or after %s. Nothing to backfill.', WPGENS_LOYALTY_TEXT_DOMAIN),
				$since
			);
		}

		// Guard against WooCommerce Tools re-submitting the same GET action on a
		// page refresh: if a batch is already queued, don't pile up duplicates.
		if (function_exists('as_next_scheduled_action') && as_next_scheduled_action(self::ACTION_HOOK) !== false) {
			return __('A backfill batch is already queued. Please wait for it to finish.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		$now = time();
		self::save_state(array(
			'status'    => 'running',
			'since'     => $since,
			'since_ts'  => (int) $since_ts, // fixed boundary — reused by every batch, immune to timezone/context drift
			'total'     => $total,
			'processed' => 0,
			'awarded'   => 0,
			'guest'     => 0,
			'started'   => $now,
			'updated'   => $now,
		));

		self::log('run started', array('since' => $since, 'total' => $total, 'batch_size' => self::BATCH_SIZE));

		self::schedule(0);

		return sprintf(
			/* translators: 1: order count, 2: date */
			__('Backfill started for %1$d order(s) created on or after %2$s. It runs in the background via Scheduled Actions — the progress line in the Backfill Loyalty Points row updates automatically, or check WooCommerce > Status > Scheduled Actions (hook: sewpgens_loyalty_backfill_batch).', WPGENS_LOYALTY_TEXT_DOMAIN),
			$total,
			$since
		);
	}

	/**
	 * "Cancel Backfill" callback.
	 *
	 * @return string
	 */
	public static function cancel_tool()
	{
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('You do not have permission to use this tool.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(self::ACTION_HOOK);
		}

		$state = self::get_state();
		self::log('cancel requested', array('state' => $state));
		if ($state['status'] === 'running') {
			$state['status']  = 'cancelled';
			$state['updated'] = time();
			self::save_state($state);
		}

		return __('Backfill cancelled. Already-processed orders keep their points.', WPGENS_LOYALTY_TEXT_DOMAIN);
	}

	// ──────────────────────────────────────────────────
	// Background processing
	// ──────────────────────────────────────────────────

	/**
	 * Process a single batch of orders and schedule the next one.
	 *
	 * @param int $offset Order offset to start from.
	 */
	public static function process_batch($offset = 0)
	{
		$offset = max(0, intval($offset));

		$state = self::get_state();

		self::log('batch fired', array(
			'offset'       => $offset,
			'status'       => $state['status'],
			'processed'    => $state['processed'],
			'total'        => $state['total'],
			'doing_cron'   => (defined('DOING_CRON') && DOING_CRON) ? 'yes' : 'no',
			'php_timezone' => date_default_timezone_get(),
		));

		if ($state['status'] !== 'running') {
			return; // Cancelled or already finished.
		}

		if (!function_exists('wc_get_orders') || !class_exists('WPGL_Points_Checkout') || !class_exists('WPGL_Points_Hooks')) {
			self::log('batch aborted — required classes/functions missing', array(
				'wc_get_orders'       => function_exists('wc_get_orders') ? 'yes' : 'no',
				'WPGL_Points_Checkout' => class_exists('WPGL_Points_Checkout') ? 'yes' : 'no',
				'WPGL_Points_Hooks'    => class_exists('WPGL_Points_Hooks') ? 'yes' : 'no',
			));
			return;
		}

		// Reuse the exact boundary computed at start (fixed timestamp), so the
		// batch query can never diverge from the initial count due to a
		// timezone/context difference between the admin request and WP-Cron.
		$since_ts  = !empty($state['since_ts']) ? (int) $state['since_ts'] : strtotime($state['since'] . ' 00:00:00');
		$statuses  = self::get_processed_statuses();
		$query_args = array(
			'type'         => 'shop_order',
			'status'       => $statuses,
			'date_created' => '>=' . $since_ts,
			'orderby'      => 'date',
			'order'        => 'ASC',
			'limit'        => self::BATCH_SIZE,
			'offset'       => $offset,
			'return'       => 'ids',
		);
		$order_ids = wc_get_orders($query_args);

		self::log('batch query executed', array(
			'query_args' => $query_args,
			'found'      => is_array($order_ids) ? count($order_ids) : 0,
			'ids'        => is_array($order_ids) ? array_slice($order_ids, 0, 20) : $order_ids,
		));

		if (empty($order_ids)) {
			// Diagnostic: finding nothing at the very first offset while the
			// start-time count was positive means the two queries disagreed.
			if ($offset === 0 && (int) $state['total'] > 0) {
				self::log('batch query returned 0 orders despite a positive start count', array(
					'since'          => $state['since'],
					'since_ts'       => $since_ts,
					'statuses'       => $statuses,
					'total_at_start' => (int) $state['total'],
					'recount_now'    => self::count_orders($since_ts),
				));
			}
			$state['status']  = 'done';
			$state['updated'] = time();
			self::save_state($state);
			self::log('run finished (no more orders)', array('processed' => $state['processed'], 'awarded' => $state['awarded'], 'guest' => $state['guest']));
			return;
		}

		// Silence side-effects for the whole batch.
		self::force_test_mode_off();
		self::suppress_emails();
		self::pause_marketing();

		foreach ($order_ids as $order_id) {
			try {
				$before = self::order_awarded($order_id);

				WPGL_Points_Checkout::calculate_order_points($order_id);
				WPGL_Points_Hooks::award_order_points($order_id);

				$state['processed']++;

				if (!$before && self::order_awarded($order_id)) {
					$state['awarded']++;
				} elseif (self::order_has_guest_points($order_id)) {
					$state['guest']++;
				}
			} catch (\Throwable $e) {
				$state['processed']++;
				self::log('ERROR processing order', array(
					'order_id' => $order_id,
					'error'    => $e->getMessage(),
					'file'     => $e->getFile() . ':' . $e->getLine(),
				));
			}

			// Persist progress after EVERY order. If the batch is later killed by
			// a PHP time/memory limit (not catchable by try/catch), the saved
			// count still reflects the awards already committed to the database,
			// so the UI never gets stuck showing 0 after work was done.
			$state['updated'] = time();
			self::save_state($state);
		}

		self::resume_marketing();
		self::restore_emails();
		self::restore_test_mode();

		$state['updated'] = time();

		if (count($order_ids) >= self::BATCH_SIZE) {
			self::save_state($state);
			self::log('batch complete — more orders remain, scheduling next', array(
				'processed' => $state['processed'],
				'awarded'   => $state['awarded'],
				'guest'     => $state['guest'],
				'next_offset' => $offset + self::BATCH_SIZE,
			));
			self::schedule($offset + self::BATCH_SIZE);
		} else {
			$state['status'] = 'done';
			self::save_state($state);
			self::log('run finished', array(
				'processed' => $state['processed'],
				'awarded'   => $state['awarded'],
				'guest'     => $state['guest'],
			));
		}
	}

	/**
	 * Schedule the next batch, or run it inline if Action Scheduler is missing.
	 *
	 * @param int $offset
	 */
	private static function schedule($offset)
	{
		if (function_exists('as_schedule_single_action')) {
			as_schedule_single_action(time() + 2, self::ACTION_HOOK, array($offset));
		} else {
			// Small-site fallback: process synchronously.
			self::log('Action Scheduler unavailable — running batch inline', array('offset' => $offset));
			self::process_batch($offset);
		}
	}

	/**
	 * Whether an enabled "Place Order" earning action exists. Mirrors the guard
	 * in WPGL_Points_Checkout::calculate_order_points(): with no enabled
	 * PLACE_ORDER action, every order calculates to 0 points. Fails open (returns
	 * true) if the config can't be read, so we never block on uncertainty.
	 *
	 * @return bool
	 */
	private static function is_place_order_earning_enabled()
	{
		if (!class_exists('WPGL_Points_Core')) {
			return true;
		}

		$actions = WPGL_Points_Core::get_earning_actions();
		if (!is_array($actions)) {
			return true;
		}

		foreach ($actions as $action) {
			if (
				isset($action['type'])
				&& $action['type'] === WPGL_Points_Source_Type::PLACE_ORDER
				&& !empty($action['enabled'])
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Statuses to process: award-eligible statuses (from settings) plus the
	 * transitional ones so their points get pre-calculated (mirrors the live
	 * checkout, which calculates on order creation regardless of status).
	 * Cancelled/refunded/failed orders are intentionally excluded.
	 *
	 * @return array
	 */
	private static function get_processed_statuses()
	{
		$award = array('completed');
		if (class_exists('WPGL_Points_Core')) {
			$settings = WPGL_Points_Core::get_settings();
			if (!empty($settings['orderStatuses']) && is_array($settings['orderStatuses'])) {
				$award = $settings['orderStatuses'];
			}
		}

		$statuses = array_merge($award, array('completed', 'processing', 'on-hold', 'pending'));

		return array_values(array_unique($statuses));
	}

	/**
	 * Count eligible orders on or after the given timestamp.
	 *
	 * @param int $since_ts Unix timestamp boundary.
	 * @return int
	 */
	private static function count_orders($since_ts)
	{
		// Count the actual matching IDs with the SAME query shape the batch uses,
		// rather than the paginate ->total (which over-reports on some WC versions
		// by not applying the date_created filter to the count query). This keeps
		// the start count in lockstep with what process_batch will iterate.
		$ids = wc_get_orders(array(
			'type'         => 'shop_order',
			'status'       => self::get_processed_statuses(),
			'date_created' => '>=' . (int) $since_ts,
			'limit'        => -1,
			'return'       => 'ids',
		));

		return is_array($ids) ? count($ids) : 0;
	}

	// ──────────────────────────────────────────────────
	// Test mode bypass
	// ──────────────────────────────────────────────────

	/**
	 * Force the loyalty Test Mode option to read as OFF for the duration of the
	 * batch, so points are awarded to real (non-admin) customers even when the
	 * store keeps Test Mode enabled during setup. Uses the core pre_option_
	 * short-circuit — the stored option and the frontend gate are untouched.
	 * Both gates (calculate_order_points + WPGL_Database::update_user_points)
	 * read the option directly, so this covers the whole award path.
	 */
	private static function force_test_mode_off()
	{
		add_filter('pre_option_' . WPGL_Points_Settings::OPTION_TEST_MODE, array(__CLASS__, 'return_test_mode_off'), 999);
	}

	private static function restore_test_mode()
	{
		remove_filter('pre_option_' . WPGL_Points_Settings::OPTION_TEST_MODE, array(__CLASS__, 'return_test_mode_off'), 999);
	}

	/**
	 * pre_option_ callback: return a non-false value to short-circuit get_option().
	 *
	 * @return string
	 */
	public static function return_test_mode_off()
	{
		return '0';
	}

	// ──────────────────────────────────────────────────
	// Email suppression
	// ──────────────────────────────────────────────────

	private static function suppress_emails()
	{
		add_filter('sewpgens_loyalty_should_send_rank_email', '__return_false', 999);
		add_filter('sewpgens_loyalty_email_settings', array(__CLASS__, 'disable_all_emails'), 999);
	}

	private static function restore_emails()
	{
		remove_filter('sewpgens_loyalty_should_send_rank_email', '__return_false', 999);
		remove_filter('sewpgens_loyalty_email_settings', array(__CLASS__, 'disable_all_emails'), 999);
	}

	/**
	 * Force every configured email type off for the duration of the batch.
	 *
	 * @param array $settings
	 * @return array
	 */
	public static function disable_all_emails($settings)
	{
		if (is_array($settings)) {
			foreach ($settings as $key => $value) {
				if (is_array($value)) {
					$settings[$key]['enabled'] = false;
				}
			}
		}
		return $settings;
	}

	// ──────────────────────────────────────────────────
	// Marketing integration pause
	// ──────────────────────────────────────────────────

	/**
	 * Temporarily remove marketing integration callbacks from the points/rank
	 * events so a bulk run does not fire hundreds of external API calls.
	 * Only callbacks belonging to known integration classes are touched; the
	 * internal rank recalc and activity tracking keep running.
	 *
	 * @return int Number of callbacks paused.
	 */
	private static function pause_marketing()
	{
		global $wp_filter;

		self::$paused_callbacks = array();

		$hooks   = array('sewpgens_loyalty_points_updated', 'sewpgens_loyalty_user_rank_changed');
		$classes = apply_filters('sewpgens_loyalty_backfill_marketing_classes', array(
			'WPGL_Klaviyo',
			'WPGL_Brevo',
			'WPGL_OmniSend',
			'WPGL_Mailchimp',
		));

		foreach ($hooks as $hook) {
			if (empty($wp_filter[$hook]) || empty($wp_filter[$hook]->callbacks)) {
				continue;
			}

			// Collect matches first, then remove (avoid mutating while iterating).
			$to_remove = array();
			foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
				foreach ($callbacks as $cb) {
					$fn  = $cb['function'];
					$cls = self::callback_class($fn);
					if ($cls && in_array($cls, $classes, true)) {
						$to_remove[] = array(
							'priority'      => $priority,
							'function'      => $fn,
							'accepted_args' => $cb['accepted_args'],
						);
					}
				}
			}

			foreach ($to_remove as $entry) {
				remove_action($hook, $entry['function'], $entry['priority']);
				self::$paused_callbacks[] = array(
					'hook'          => $hook,
					'priority'      => $entry['priority'],
					'function'      => $entry['function'],
					'accepted_args' => $entry['accepted_args'],
				);
			}
		}

		return count(self::$paused_callbacks);
	}

	/**
	 * Re-add the marketing callbacks removed by pause_marketing().
	 */
	private static function resume_marketing()
	{
		foreach (self::$paused_callbacks as $entry) {
			add_action($entry['hook'], $entry['function'], $entry['priority'], $entry['accepted_args']);
		}
		self::$paused_callbacks = array();
	}

	/**
	 * Resolve the class name behind a hook callback (static or instance).
	 *
	 * @param mixed $fn
	 * @return string|null
	 */
	private static function callback_class($fn)
	{
		if (is_array($fn) && isset($fn[0])) {
			return is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0];
		}
		if (is_string($fn) && strpos($fn, '::') !== false) {
			return explode('::', $fn)[0];
		}
		return null;
	}

	// ──────────────────────────────────────────────────
	// Order meta helpers
	// ──────────────────────────────────────────────────

	private static function order_awarded($order_id)
	{
		$order = wc_get_order($order_id);
		return $order ? (bool) $order->get_meta('_sewpgens_loyalty_points_awarded') : false;
	}

	private static function order_has_guest_points($order_id)
	{
		$order = wc_get_order($order_id);
		return $order ? (bool) $order->get_meta('_sewpgens_loyalty_guest_points') : false;
	}

	// ──────────────────────────────────────────────────
	// State + UI
	// ──────────────────────────────────────────────────

	/**
	 * @return array Normalized state.
	 */
	private static function get_state()
	{
		$defaults = array(
			'status'    => 'idle',
			'since'     => '',
			'since_ts'  => 0,
			'total'     => 0,
			'processed' => 0,
			'awarded'   => 0,
			'guest'     => 0,
			'started'   => 0,
			'updated'   => 0,
		);

		$state = get_option(self::STATE_OPTION, array());
		if (!is_array($state)) {
			$state = array();
		}

		return wp_parse_args($state, $defaults);
	}

	private static function save_state(array $state)
	{
		// autoload = false: written frequently, not needed on every page load.
		update_option(self::STATE_OPTION, $state, false);
	}

	/**
	 * Human-readable progress line for the tools screen.
	 *
	 * @param array $state
	 * @return string
	 */
	private static function status_label($state)
	{
		switch ($state['status']) {
			case 'running':
				// If the status is 'running' but no batch is queued and there has
				// been no progress for a while, the run stalled (e.g. a PHP
				// timeout). Tell the user they can resume by starting again.
				$has_pending = function_exists('as_next_scheduled_action') && as_next_scheduled_action(self::ACTION_HOOK) !== false;
				if (!$has_pending && (time() - (int) $state['updated']) > 60) {
					return sprintf(
						/* translators: 1: processed, 2: total, 3: awarded, 4: guest */
						__('Interrupted at %1$d of %2$d (%3$d awarded, %4$d guest). Click "Start Backfill" to resume — already-processed orders are skipped.', WPGENS_LOYALTY_TEXT_DOMAIN),
						$state['processed'],
						$state['total'],
						$state['awarded'],
						$state['guest']
					);
				}
				return sprintf(
					/* translators: 1: processed, 2: total, 3: awarded, 4: guest */
					__('Running — %1$d of %2$d processed (%3$d awarded, %4$d guest).', WPGENS_LOYALTY_TEXT_DOMAIN),
					$state['processed'],
					$state['total'],
					$state['awarded'],
					$state['guest']
				);
			case 'done':
				return sprintf(
					/* translators: 1: total, 2: awarded, 3: guest */
					__('Done — %1$d processed (%2$d awarded, %3$d guest).', WPGENS_LOYALTY_TEXT_DOMAIN),
					$state['processed'],
					$state['awarded'],
					$state['guest']
				);
			case 'cancelled':
				return sprintf(
					/* translators: 1: processed, 2: total */
					__('Cancelled — %1$d of %2$d processed.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$state['processed'],
					$state['total']
				);
			default:
				return '';
		}
	}

	/**
	 * AJAX progress endpoint used by the tools-screen poller.
	 */
	public static function ajax_status()
	{
		if (!current_user_can('manage_woocommerce')) {
			wp_send_json_error();
		}
		check_ajax_referer('sewpgens_backfill_status', '_wpnonce');

		$state          = self::get_state();
		$state['label'] = self::status_label($state);

		wp_send_json_success($state);
	}

	/**
	 * Inject the date picker into the tool row and poll for progress. Rendered
	 * only on the WooCommerce Status -> Tools screen. The date input carries a
	 * `form="form_sewpgens_backfill_points"` attribute so it submits with the
	 * tool's GET form even though WooCommerce strips inputs from the description.
	 */
	public static function render_ui()
	{
		if (!function_exists('get_current_screen')) {
			return;
		}
		$screen = get_current_screen();
		if (!$screen || $screen->id !== 'woocommerce_page_wc-status') {
			return;
		}
		if (!isset($_GET['tab']) || $_GET['tab'] !== 'tools') {
			return;
		}
		if (!current_user_can('manage_woocommerce')) {
			return;
		}

		$state = self::get_state();
		$since = $state['since'] ? $state['since'] : gmdate('Y-m-d', strtotime('-1 year'));
		$nonce = wp_create_nonce('sewpgens_backfill_status');
		$is_running = ($state['status'] === 'running');
		?>
		<script>
		(function () {
			var since   = <?php echo wp_json_encode($since); ?>;
			var nonce   = <?php echo wp_json_encode($nonce); ?>;
			var running = <?php echo $is_running ? 'true' : 'false'; ?>;

			var cell = document.querySelector('tr.sewpgens_backfill_points td.run-tool');
			if (!cell) { return; }

			if (!document.querySelector('input[name="sewpgens_backfill_since"]')) {
				var wrap = document.createElement('span');
				wrap.style.cssText = 'display:inline-flex;gap:6px;align-items:center;margin-right:8px;';
				var label = document.createElement('label');
				label.style.fontWeight = '600';
				label.textContent = <?php echo wp_json_encode(__('Since:', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>;
				var input = document.createElement('input');
				input.type = 'date';
				input.name = 'sewpgens_backfill_since';
				input.required = true;
				input.value = since;
				input.setAttribute('form', 'form_sewpgens_backfill_points');
				wrap.appendChild(label);
				wrap.appendChild(input);
				cell.insertBefore(wrap, cell.firstChild);
			}

			var statusSpan = cell.querySelector('.run-tool-status');
			function poll() {
				if (!statusSpan) { return; }
				var url = ajaxurl + '?action=sewpgens_backfill_status&_wpnonce=' + encodeURIComponent(nonce);
				fetch(url, { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						if (!res || !res.success || !res.data) { return; }
						if (res.data.label) { statusSpan.textContent = res.data.label; }
						if (res.data.status === 'running') { setTimeout(poll, 3000); }
					})
					.catch(function () {});
			}
			if (running) { setTimeout(poll, 3000); }
		})();
		</script>
		<?php
	}
}
