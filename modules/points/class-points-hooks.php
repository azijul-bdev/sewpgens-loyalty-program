<?php

/**
 * Handles all WordPress and WooCommerce hook integrations for the points system
 */
class WPGL_Points_Hooks
{
	private static $instance = null;

	/**
	 * Initialize the class and check if WooCommerce is active
	 * Creates singleton instance if not already created
	 */
	public static function init()
	{
		// Ensure WooCommerce is active
		if (!function_exists('WC')) {
			return;
		}

		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_hooks();
	}

	/**
	 * Register all WordPress hooks for the points system
	 * - Points earning hooks for registration and order completion
	 * - Display hooks for showing points in orders and products
	 * - Points expiration cron job
	 * - My Account page integration
	 */
	public static function register_hooks()
	{
		// Points earning hooks
		add_action('user_register', [__CLASS__, 'award_registration_points']);
		add_action('woocommerce_order_status_changed', [__CLASS__, 'award_order_points']);

		add_action('comment_post', [__CLASS__, 'award_product_review_points'], 10, 3);
		add_action('transition_comment_status', [__CLASS__, 'handle_comment_status_change'], 10, 3);
		add_action('sewpgens_loyalty_daily_cron', [__CLASS__, 'process_birthday_points']);

		// User deletion hook - clean up points data when user is deleted
		add_action('delete_user', [__CLASS__, 'cleanup_user_points']);

		// AJAX handlers
		add_action('wp_ajax_sewpgens_loyalty_social_action', [__CLASS__, 'handle_social_action']);

		// Display hooks
		add_filter('woocommerce_get_order_item_totals', [__CLASS__, 'add_points_earned_to_order'], 10, 2);

		// Account hooks
		add_action('woocommerce_edit_account_form', [__CLASS__, 'add_birthday_field']);
		add_action('woocommerce_save_account_details', [__CLASS__, 'save_birthday_field']);
		// Note: My Account tab registration moved to WPGL_Loyalty_Hooks for cross-module support

		// Admin order display hooks
		// @todo We need to improve this, show as separate box in order screen.
		add_action('woocommerce_admin_order_totals_after_total', [__CLASS__, 'display_points_in_admin_order'], 10, 1);
	}

	/**
	 * Award points when a new user registers
	 * - Gets registration action from earning actions
	 * - Checks if registration points are enabled
	 * - Awards points using the loyalty_update_points action
	 *
	 * @param int $user_id New user ID
	 */
	public static function award_registration_points($user_id)
	{
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$registration_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::REGISTRATION && $action['enabled'];
		});

		if (!empty($registration_action)) {
			$action = reset($registration_action);
			$points = $action['points'];

			if ($points > 0) {
				do_action(
					'sewpgens_loyalty_update_points',
					$user_id,
					$points,
					WPGL_Points_Activity_Type::EARN,
					WPGL_Points_Source_Type::REGISTRATION,
					null
				);
			}
		}

		// Check for guest order points to award
		$settings = WPGL_Points_Core::get_settings();
		if (!$settings['assignToGuests']) {
			return;
		}

		// Get user email
		$user = get_userdata($user_id);
		if (!$user || !$user->user_email || !function_exists('wc_get_orders')) {
			return;
		}

		// Find orders with this email that have guest points
		// Exclude refunded, cancelled, and failed orders
		$orders = wc_get_orders(array(
			'billing_email' => $user->user_email,
			'meta_key' => '_sewpgens_loyalty_guest_points',
			'meta_compare' => 'EXISTS',
			'status' => array('wc-completed', 'wc-processing', 'wc-on-hold'),
		));

		foreach ($orders as $order) {
			$guest_points = $order->get_meta('_sewpgens_loyalty_guest_points');
			if ($guest_points > 0) {
				// Award the points
				do_action(
					'sewpgens_loyalty_update_points',
					$user_id,
					$guest_points,
					WPGL_Points_Activity_Type::EARN,
					WPGL_Points_Source_Type::PLACE_ORDER,
					$order->get_id()
				);

				// Remove the guest points meta to prevent double awarding
				$order->delete_meta_data('_sewpgens_loyalty_guest_points');
				$order->save();

				// Add awarded flag
				$order->update_meta_data('_sewpgens_loyalty_points_awarded', true);
				$order->update_meta_data('_sewpgens_loyalty_points_amount', $guest_points);
				if ($order->get_user_id() && (int) $order->get_user_id() !== (int) $user_id) {
					// Placed by staff: refunds must take the points back from this customer.
					$order->update_meta_data(WPGL_Points_Core::ORDER_POINTS_OWNER_META, $user_id);
				}
				$order->save();
			}
		}
	}

	/**
	 * Award points when an order status changes
	 * - Uses pre-calculated points from order meta
	 * - Prevents duplicate points awards
	 *
	 * @param int $order_id WooCommerce order ID
	 */
	public static function award_order_points($order_id)
	{
		// Debug logging
		WPGL_Logger::order("Started awarding points for order", [
			'order_id' => $order_id
		]);

		// Ensure WooCommerce is loaded
		if (!function_exists('wc_get_order')) {
			WPGL_Logger::order("WooCommerce not loaded, aborting points awarding");
			return;
		}

		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) {
			WPGL_Logger::order("Order not found", [
				'order_id' => $order_id
			]);
			return;
		}

		// Get settings
		$settings = WPGL_Points_Core::get_settings();
		$allowed_statuses = isset($settings['orderStatuses']) ? $settings['orderStatuses'] : ['completed'];
		$assign_to_guests = isset($settings['assignToGuests']) ? $settings['assignToGuests'] : false;

		// Check if current order status is allowed
		if (!in_array($order->get_status(), $allowed_statuses)) {
			WPGL_Logger::order("Order status not in allowed statuses", [
				'order_id' => $order_id,
				'status' => $order->get_status(),
				'allowed_statuses' => $allowed_statuses
			]);
			return;
		}

		// Skip if points were already awarded
		if ($order->get_meta('_sewpgens_loyalty_points_awarded')) {
			WPGL_Logger::order("Points already awarded", [
				'order_id' => $order_id
			]);
			return;
		}

		// Get pre-calculated points
		$total_points = $order->get_meta('_sewpgens_loyalty_points_amount');

		// Points are calculated when the order is placed through the WooCommerce checkout.
		// Orders created another way (Razorpay Magic Checkout and other one-click checkouts,
		// POS plugins, the REST API, the admin) can be created before their items are added,
		// so nothing was stored. Calculate them now, from the order itself.
		if (!$total_points) {
			WPGL_Points_Checkout::calculate_order_points($order_id);
			$order = wc_get_order($order_id);
			$total_points = $order->get_meta('_sewpgens_loyalty_points_amount');
		}

		if (!$total_points) {
			WPGL_Logger::order("No pre-calculated points found", [
				'order_id' => $order_id
			]);
			return;
		}

		// Customer who earns the points. Orders placed by a sales representative belong to the
		// customer with the billing email, not to the representative's own account.
		$user_id = WPGL_Points_Core::get_order_points_user_id($order);
		$is_staff_order = $order->get_user_id() && $user_id !== (int) $order->get_user_id();

		// If no user ID but assignToGuests is enabled, try to find user by email
		if (!$user_id && $assign_to_guests) {
			$billing_email = $order->get_billing_email();
			if ($billing_email) {
				// Try to find a user with this email
				$user = get_user_by('email', $billing_email);
				if ($user) {
					$user_id = $user->ID;
					WPGL_Logger::order("Found registered user by email for guest order", [
						'order_id' => $order_id,
						'email' => $billing_email,
						'user_id' => $user_id
					]);
				}
			}
		}

		// If still no user ID and not assigning to guests, exit
		if (!$user_id && !$assign_to_guests) {
			WPGL_Logger::order("No user ID found and assignToGuests is disabled", [
				'order_id' => $order_id
			]);
			return;
		}

		WPGL_Logger::points("Awarding points for order", [
			'order_id' => $order_id,
			'total_points' => $total_points,
			'user_id' => $user_id ?: 'guest'
		]);

		// If we have a user ID, award points to that user
		if ($user_id) {
			// Get balance before to verify if points were actually awarded
			$balance_before = WPGL_Database::get_user_points($user_id);

			do_action(
				'sewpgens_loyalty_update_points',
				$user_id,
				$total_points,
				WPGL_Points_Activity_Type::EARN,
				WPGL_Points_Source_Type::PLACE_ORDER,
				$order_id
			);

			// Check if balance actually changed (do_action returns void, so we compare balances)
			$balance_after = WPGL_Database::get_user_points($user_id);
			$points_actually_awarded = ($balance_after - $balance_before) > 0;

			if ($points_actually_awarded) {
				$order->update_meta_data('_sewpgens_loyalty_points_awarded', true);
				if ($is_staff_order) {
					$order->update_meta_data(WPGL_Points_Core::ORDER_POINTS_OWNER_META, $user_id);
				}
				$order->save();

				if ($is_staff_order) {
					$order->add_order_note(sprintf(
						/* translators: 1: points awarded, 2: customer name, 3: customer user ID */
						__('Loyalty: %1$s points awarded to %2$s (customer #%3$d) for this order placed by staff.', WPGENS_LOYALTY_TEXT_DOMAIN),
						$total_points,
						get_userdata($user_id)->display_name,
						$user_id
					));
				}

				WPGL_Logger::order("Successfully awarded points", [
					'order_id' => $order_id,
					'total_points' => $total_points,
					'balance_before' => $balance_before,
					'balance_after' => $balance_after
				]);
			} else {
				WPGL_Logger::order("Points were not awarded (test mode or other restriction)", [
					'order_id' => $order_id,
					'total_points' => $total_points,
					'balance_before' => $balance_before,
					'balance_after' => $balance_after
				]);
			}
		} else {
			// For guest orders with assignToGuests enabled, store points with order
			// These can be claimed later if the guest creates an account
			$order->update_meta_data('_sewpgens_loyalty_guest_points', $total_points);
			$order->save();

			WPGL_Logger::order("Stored points for guest order", [
				'order_id' => $order_id,
				'points' => $total_points
			]);
		}
	}

	/**
	 * Clean up points data when a user is deleted
	 * Prevents orphaned data in the database
	 *
	 * @param int $user_id User ID being deleted
	 */
	public static function cleanup_user_points($user_id)
	{
		WPGL_Logger::points("Cleaning up points data for deleted user", [
			'user_id' => $user_id
		]);

		WPGL_Database::delete_user_points($user_id);
	}

	/**
	 * Add points information to order totals display
	 * Shows points earned in customer emails and my account order view
	 *
	 * @param array $total_rows Existing order total rows
	 * @param WC_Order $order Order object
	 * @return array Modified total rows
	 */
	public static function add_points_earned_to_order($total_rows, $order)
	{
		// Skip if no points or if in admin
		if (is_admin() || !($points_earned = $order->get_meta('_sewpgens_loyalty_points_amount'))) {
			return $total_rows;
		}

		// Test mode check - don't show points earned for non-admin users
		if (WPGL_Loyalty_Hooks::is_test_mode_active()) {
			$user_id = $order->get_user_id();
			$user = get_userdata($user_id);
			if (!$user || !in_array('administrator', (array) $user->roles)) {
				return $total_rows;
			}
		}

		$total_rows['points_earned'] = array(
			'label' => sprintf(
				/* translators: %s: Points label */
				__('%s earned:', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::get_points_label($points_earned)
			),
			'value' => sprintf(
				'%d',
				$points_earned
			)
		);

		return $total_rows;
	}

	/**
	 * Add birthday field to account details
	 */
	public static function add_birthday_field()
	{
		// Check if WooCommerce is active
		if (!function_exists('woocommerce_form_field')) {
			return;
		}

		$user_id = get_current_user_id();
		$birthday = get_user_meta($user_id, '_sewpgens_loyalty_birthday', true);

		// Check if birthday points are enabled
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$birthday_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::BIRTHDAY && $action['enabled'];
		});

		if (empty($birthday_action)) {
			return;
		}

		// Add before the save button
		echo '<fieldset>';
		echo '<legend>' . esc_html__('Loyalty Program', WPGENS_LOYALTY_TEXT_DOMAIN) . '</legend>';

		/** @disregard */
		woocommerce_form_field('sewpgens_loyalty_birthday', array(
			'type' => 'date',
			'class' => array('form-row-wide'),
			'label' => esc_html__('Birthday', WPGENS_LOYALTY_TEXT_DOMAIN),
			'required' => false,
			'clear' => true
		), $birthday);

		echo '</fieldset>';
	}

	/**
	 * Save birthday field from account details
	 */
	public static function save_birthday_field($user_id = null)
	{
		// Get user ID if not provided (WooCommerce doesn't pass it)
		if (!$user_id) {
			$user_id = get_current_user_id();
		}

		// Verify nonce for account details form
		if (!isset($_POST['save-account-details-nonce']) || !wp_verify_nonce(sanitize_key($_POST['save-account-details-nonce']), 'save_account_details')) {
			return;
		}

		if (isset($_POST['sewpgens_loyalty_birthday'])) {
			$birthday = sanitize_text_field(wp_unslash($_POST['sewpgens_loyalty_birthday']));

			// Validate and normalize the date format to Y-m-d
			if (!empty($birthday)) {
				$date = DateTime::createFromFormat('Y-m-d', $birthday);
				if ($date && $date->format('Y-m-d') === $birthday) {
					update_user_meta($user_id, '_sewpgens_loyalty_birthday', $birthday);

					/**
					 * Fires after a user's birthday is saved.
					 *
					 * @param int    $user_id  The user ID.
					 * @param string $birthday The birthday in Y-m-d format.
					 */
					do_action('sewpgens_loyalty_birthday_saved', $user_id, $birthday);
				}
			}
		}
	}

	/**
	 * Process birthday points daily
	 * - Runs via cron job
	 * - Checks for users with birthdays today
	 * - Awards points if not already awarded this year
	 */
	public static function process_birthday_points()
	{
		global $wpdb;

		// Get birthday action from earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$birthday_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::BIRTHDAY && $action['enabled'];
		});

		if (empty($birthday_action)) {
			return;
		}

		$action = reset($birthday_action);
		$points = $action['points'];

		if ($points <= 0) return;

		// Get current month and day (use site timezone consistently)
		$today = current_time('Y-m-d');
		$current_month_day = current_time('m-d');
		$current_year = current_time('Y');

		// Direct query is used for performance with large user bases
		// Caching is not beneficial as this runs infrequently via cron and data changes regularly
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		// Get users with birthdays today
		$users = $wpdb->get_results($wpdb->prepare(
			"SELECT user_id, meta_value as birthday
			FROM {$wpdb->usermeta}
			WHERE meta_key = '_sewpgens_loyalty_birthday'
			AND DATE_FORMAT(meta_value, '%%m-%%d') = %s",
			$current_month_day
		));
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ($users as $user) {
			// Check if points were already awarded this year
			$last_birthday_points = get_user_meta($user->user_id, '_sewpgens_loyalty_last_birthday_points', true);

			if ($last_birthday_points === $current_year) {
				continue;
			}

			// Award points
			do_action(
				'sewpgens_loyalty_update_points',
				$user->user_id,
				$points,
				WPGL_Points_Activity_Type::EARN,
				WPGL_Points_Source_Type::BIRTHDAY,
				null
			);

			// Mark points as awarded for this year
			update_user_meta($user->user_id, '_sewpgens_loyalty_last_birthday_points', $current_year);
		}
	}


	/**
	 * Display points in admin order totals section
	 * Shows breakdown of points per product
	 *
	 * @param int $order_id Order ID
	 */
	public static function display_points_in_admin_order($order_id)
	{
		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		// Check if points were actually awarded
		$points_awarded = $order->get_meta('_sewpgens_loyalty_points_awarded');
		$points_earned = $order->get_meta('_sewpgens_loyalty_points_amount');

		// If in test mode, only show for admin users
		$test_mode = get_option(WPGL_Points_Settings::OPTION_TEST_MODE, '0') === '1';
		$user_id = $order->get_user_id();
		$user = get_userdata($user_id);

		if ($test_mode && (!$user || !in_array('administrator', (array) $user->roles))) {
			return;
		}

		if (!$points_earned) return;

		echo '<tr>';
		echo '<td class="label">' . esc_html__('Points Earned:', WPGENS_LOYALTY_TEXT_DOMAIN) . '</td>';
		echo '<td width="1%"></td>';
		echo '<td class="total">';

		// Display total points with awarded status
		echo '<strong>' . esc_html($points_earned) . ' ' . esc_html__('points', WPGENS_LOYALTY_TEXT_DOMAIN);
		if ($test_mode) {
			echo ' (' . esc_html__('Test Mode', WPGENS_LOYALTY_TEXT_DOMAIN) . ')';
		}
		if (!$points_awarded) {
			echo ' (' . esc_html__('Not Awarded', WPGENS_LOYALTY_TEXT_DOMAIN) . ')';
		}
		echo '</strong><br/>';

		// Display points breakdown per item
		foreach ($order->get_items() as $item) {
			$item_points = $item->get_meta('_sewpgens_loyalty_points_earned');
			if ($item_points) {
				$product_total = $item->get_total();
				/** @disregard */
				$message = sprintf(
					/* translators: %1$s: Product name, %2$d: Points earned, %3$s: Formatted price */
					esc_html__('→ %1$s: %2$d points (%3$s)', WPGENS_LOYALTY_TEXT_DOMAIN),
					esc_html($item->get_name()),
					(int) round((float) $item_points),
					// phpcs:ignore WordPress.VIP.ValidatedSanitizedInput.InputNotValidated, WordPress.WP.I18n.NonSingularStringLiteralText
					wc_price($product_total)
				);
				echo '<small>' . wp_kses_post($message) . '</small><br/>';
			}
		}

		echo '</td>';
		echo '</tr>';
	}



	/**
	 * Award points when a user leaves a product review
	 * - Checks if review is for a product
	 * - Verifies user is logged in
	 * - Awards points using the loyalty_update_points action
	 *
	 * @param int $comment_id Comment/review ID
	 * @param int $comment_approved Comment approval status
	 * @param array $commentdata Comment data array
	 */
	public static function award_product_review_points($comment_id, $comment_approved, $commentdata)
	{
		// Debug logging
		WPGL_Logger::order("Starting review points calculation", [
			'comment_id' => $comment_id,
			'comment_approved' => $comment_approved,
			'comment_type' => isset($commentdata['comment_type']) ? $commentdata['comment_type'] : 'not set',
			'user_id_from_data' => isset($commentdata['user_id']) ? $commentdata['user_id'] : 'not set'
		]);

		// Check if this is a product review
		if (empty($commentdata['comment_type']) || $commentdata['comment_type'] !== 'review') {
			WPGL_Logger::order("Not a product review, skipping", [
				'comment_type' => isset($commentdata['comment_type']) ? $commentdata['comment_type'] : 'not set'
			]);
			return;
		}

		// Require user ID from comment data
		if (empty($commentdata['user_id'])) {
			WPGL_Logger::order("No user ID in comment data, skipping", [
				'comment_id' => $comment_id
			]);
			return;
		}
		$user_id = $commentdata['user_id'];

		// Only award points for approved reviews
		if ($comment_approved !== 1) {
			WPGL_Logger::order("Review not approved, skipping", [
				'comment_id' => $comment_id,
				'approval_status' => $comment_approved
			]);
			return;
		}

		// Get review action from earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$review_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::PRODUCT_REVIEW && $action['enabled'];
		});

		if (empty($review_action)) {
			WPGL_Logger::order("No review points action found or disabled", [
				'comment_id' => $comment_id
			]);
			return;
		}

		$action = reset($review_action);
		$points = $action['points'];

		if ($points <= 0) {
			WPGL_Logger::order("Review points set to 0 or negative, skipping", [
				'comment_id' => $comment_id,
				'points' => $points
			]);
			return;
		}

		// Get total approved reviews for this user
		$total_reviews = get_comments([
			'user_id' => $user_id,
			'type' => 'review',
			'status' => 'approve',
			'count' => true,
			'comment__not_in' => [$comment_id]
		]);

		// Allow filtering whether to award points based on total reviews
		$should_award_points = apply_filters('sewpgens_loyalty_should_award_review_points', true, [
			'user_id' => $user_id,
			'comment_id' => $comment_id,
			'product_id' => $commentdata['comment_post_ID'],
			'total_reviews' => $total_reviews,
			'points' => $points
		]);

		if (!$should_award_points) {
			WPGL_Logger::order("Points award blocked by filter", [
				'comment_id' => $comment_id,
				'user_id' => $user_id,
				'total_reviews' => $total_reviews
			]);
			return;
		}

		WPGL_Logger::order("Awarding review points", [
			'comment_id' => $comment_id,
			'user_id' => $user_id,
			'product_id' => $commentdata['comment_post_ID'],
			'points' => $points,
			'total_reviews' => $total_reviews
		]);

		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			$points,
			WPGL_Points_Activity_Type::EARN,
			WPGL_Points_Source_Type::PRODUCT_REVIEW,
			$comment_id
		);
	}

	// Note: My Account tab and endpoint methods have been moved to WPGL_Loyalty_Hooks
	// for cross-module support (so tab shows when any module is active)

	/**
	 * Handle social action points award via AJAX
	 */
	public static function handle_social_action()
	{
		check_ajax_referer('loyalty_points_nonce', 'nonce');

		$user_id = get_current_user_id();
		if (!$user_id) {
			wp_send_json_error(__('You must be logged in to perform this action.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		if (!isset($_POST['social_action'])) {
			wp_send_json_error(__('Missing social action parameter.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		$social_action = sanitize_text_field(wp_unslash($_POST['social_action']));
		if (!$social_action) {
			wp_send_json_error(__('Invalid action.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Get completed actions
		$completed_actions = get_user_meta($user_id, '_sewpgens_loyalty_completed_actions', true) ?: array();
		if (in_array($social_action, $completed_actions)) {
			wp_send_json_error(__('You have already completed this action.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Get action details
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$action = array_filter($earning_actions, function ($a) use ($social_action) {
			return $a['type'] === $social_action && $a['enabled'];
		});

		if (empty($action)) {
			wp_send_json_error(__('Invalid or disabled action.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		$action = reset($action);
		$points = $action['points'];

		if ($points <= 0) {
			wp_send_json_error(__('No points available for this action.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Award points. Called directly because the action returns nothing: when the award is refused
		// (e.g. test mode) the customer must still be able to claim it later.
		$result = WPGL_Database::update_user_points(
			$user_id,
			$points,
			WPGL_Points_Activity_Type::EARN,
			$social_action
		);
		if (is_wp_error($result)) {
			wp_send_json_error(__('Points could not be awarded. Please try again later.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Mark action as completed
		$completed_actions[] = $social_action;
		update_user_meta($user_id, '_sewpgens_loyalty_completed_actions', $completed_actions);

		wp_send_json_success(__('Points awarded successfully!', WPGENS_LOYALTY_TEXT_DOMAIN));
	}

	/**
	 * Handle comment status changes to award points when a review is approved
	 *
	 * @param string $new_status New comment status
	 * @param string $old_status Old comment status
	 * @param WP_Comment $comment Comment object
	 */
	public static function handle_comment_status_change($new_status, $old_status, $comment)
	{
		// Only proceed if status is changing to approved
		if ($new_status !== 'approved' || $old_status === 'approved') {
			return;
		}

		// Debug logging
		WPGL_Logger::order("Comment status changed to approved", [
			'comment_id' => $comment->comment_ID,
			'old_status' => $old_status,
			'new_status' => $new_status,
			'comment_author_id' => $comment->user_id
		]);

		// Get the actual review author's user ID
		$author_id = $comment->user_id;
		if (!$author_id) {
			// If no user ID, try to get it from the email
			$user = get_user_by('email', $comment->comment_author_email);
			if ($user) {
				$author_id = $user->ID;
			}
		}

		if (!$author_id) {
			WPGL_Logger::order("Could not find user ID for review author", [
				'comment_id' => $comment->comment_ID,
				'author_email' => $comment->comment_author_email
			]);
			return;
		}

		// Call the existing award function with the comment data
		self::award_product_review_points(
			$comment->comment_ID,
			1, // comment_approved = 1 for approved
			[
				'comment_type' => $comment->comment_type,
				'comment_post_ID' => $comment->comment_post_ID,
				'user_id' => $author_id
			]
		);
	}
}
