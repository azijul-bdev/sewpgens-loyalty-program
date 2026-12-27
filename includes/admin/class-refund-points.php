<?php

/**
 * Handles refunding orders in store credits/points
 */
class WPGL_Refund_Points
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
			self::register_hooks();
		}
	}

	private static function register_hooks()
	{
		// Add AJAX handler
		add_action('wp_ajax_sewpgens_refund_order_points', [__CLASS__, 'handle_refund_points']);

		// Add order status change handlers
		add_action('woocommerce_order_status_refunded', [__CLASS__, 'handle_refunded_order_points']);
		add_action('woocommerce_order_partially_refunded', [__CLASS__, 'handle_partial_refund_points'], 10, 2);

		// Get cancelled-like statuses that should trigger full points restoration
		$cancelled_statuses = apply_filters('sewpgens_loyalty_cancelled_order_statuses', ['cancelled']);

		// Add handlers for each cancelled-like status
		foreach ($cancelled_statuses as $status) {
			add_action('woocommerce_order_status_' . $status, [__CLASS__, 'handle_cancelled_order_points']);
		}

		// Handle failed orders separately - points are returned but can be re-deducted on payment retry
		add_action('woocommerce_order_status_failed', [__CLASS__, 'handle_failed_order_points']);

		// Re-deduct returned points when a failed or cancelled order is paid later. Listens to every
		// status change (not only failed_to_*) so late payments on cancelled orders and indirect
		// paths like failed → pending → processing are also covered.
		add_action('woocommerce_order_status_changed', [__CLASS__, 'handle_restored_order_paid'], 10, 3);

		// Enqueue admin scripts
		add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_scripts']);
	}

	public static function enqueue_admin_scripts($hook)
	{
		// Only load on order edit page
		if ('post.php' !== $hook && 'woocommerce_page_wc-orders' !== $hook) {
			return;
		}

		// Get current screen
		$screen = get_current_screen();
		if (!$screen || ('shop_order' !== $screen->post_type && 'woocommerce_page_wc-orders' !== $screen->id)) {
			return;
		}

		// Enqueue our script
		wp_enqueue_script(
			'sewpgens-refund-points',
			plugin_dir_url(dirname(dirname(__FILE__))) . 'assets/js/admin/refund-points.js',
			['jquery'],
			filemtime(plugin_dir_path(dirname(dirname(__FILE__))) . 'assets/js/admin/refund-points.js'),
			true
		);

		// Localize script
		wp_localize_script(
			'sewpgens-refund-points',
			'sewpgensRefundPoints',
			array(
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('wc-admin-nonce')
			)
		);
	}

	public static function handle_refund_points()
	{
		check_ajax_referer('wc-admin-nonce', 'nonce');

		// Check user capabilities
		if (!current_user_can('edit_shop_orders')) {
			wp_send_json_error(['message' => 'Insufficient permissions']);
		}

		// Get and validate order ID
		$order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
		if (!$order_id) {
			wp_send_json_error(['message' => 'Invalid order ID']);
		}

		// Get order
		$order = wc_get_order($order_id);
		if (!$order) {
			wp_send_json_error(['message' => 'Order not found']);
		}

		// Get user ID (the customer, also when a sales representative placed the order)
		$user_id = WPGL_Points_Core::get_order_points_user_id($order);
		if (!$user_id) {
			wp_send_json_error(['message' => 'Order has no associated user']);
		}

		// Get refund amount
		$refund_amount = isset($_POST['refund_amount']) ? floatval($_POST['refund_amount']) : 0;
		if ($refund_amount <= 0) {
			wp_send_json_error(['message' => 'Invalid refund amount']);
		}

		// Get order total and existing refunds
		$order_total = $order->get_total();
		$existing_refunds = $order->get_total_refunded();
		$available_for_refund = $order_total - $existing_refunds;

		// Validate refund amount against available amount
		if ($refund_amount > $available_for_refund) {
			wp_send_json_error(['message' => sprintf(
				/* translators: %s: Available refund amount */
				'Refund amount cannot exceed available amount (%s)',
				$available_for_refund
			)]);
		}

		// Store credit is worth what the points redeem for, so use the redemption
		// conversion rate (e.g. 100 points = 1.00), not the earning rate.
		$settings = WPGL_Points_Core::get_settings();
		if (empty($settings['conversionRateEnabled'])) {
			wp_send_json_error(['message' => 'Points redemption is turned off, so there is no conversion rate to refund in store credits.']);
		}
		$points_to_award = (int) WPGL_Points_Core::calculate_points_for_amount($refund_amount);
		if ($points_to_award <= 0) {
			wp_send_json_error(['message' => 'The refund amount is worth less than 1 point.']);
		}

		// Create refund first
		$refund = wc_create_refund(array(
			'amount' => $refund_amount,
			'reason' => 'Refunded in store credits',
			'order_id' => $order_id,
			'line_items' => array(),
			'refund_payment' => false,
			'restock_items' => false,
		));

		if (is_wp_error($refund)) {
			wp_send_json_error(['message' => $refund->get_error_message()]);
		}

		// Only award points if refund was successful
		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			$points_to_award,
			WPGL_Points_Activity_Type::EARN,
			WPGL_Points_Source_Type::ORDER_REFUNDED,
			$order_id,
			sprintf('Order refunded in store credits (%s)', number_format($refund_amount, 2))
		);

		wp_send_json_success([
			'message' => sprintf(
				'Successfully refunded %s points to user',
				$points_to_award
			)
		]);
	}



	/**
	 * Handle points for cancelled orders
	 * - Removes earned points if they were awarded
	 * - Restores all redeemed points
	 *
	 * @param int $order_id Order ID
	 */
	public static function handle_cancelled_order_points($order_id)
	{
		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		$user_id = $order->get_user_id();
		if (!$user_id) return;

		// Earned points are taken back from whoever received them (the customer, on staff orders
		// awarded to them); redeemed points go back to the order's user, who spent them.
		$earner_id = (int) $order->get_meta(WPGL_Points_Core::ORDER_POINTS_OWNER_META) ?: $user_id;

		// Check if points were already returned when order was in "failed" status
		$already_restored = $order->get_meta('_sewpgens_loyalty_points_redeemed_pending');

		// Handle earned points removal
		$points_earned = $order->get_meta('_sewpgens_loyalty_points_amount');
		if ($points_earned && $order->get_meta('_sewpgens_loyalty_points_awarded')) {
			WPGL_Logger::order("Removing earned points from cancelled order", [
				'order_id' => $order_id,
				'points_earned' => $points_earned,
				'user_id' => $user_id
			]);

			// Remove the earned points
			do_action(
				'sewpgens_loyalty_update_points',
				$earner_id,
				-$points_earned,
				WPGL_Points_Activity_Type::DEDUCT,
				WPGL_Points_Source_Type::ORDER_CANCELLED,
				$order_id
			);

			// Remove the meta to prevent double deduction
			$order->delete_meta_data('_sewpgens_loyalty_points_amount');
			$order->delete_meta_data('_sewpgens_loyalty_points_awarded');
			$order->delete_meta_data(WPGL_Points_Core::ORDER_POINTS_OWNER_META);
		}

		// Handle redeemed points restoration (skip if already restored on failed status)
		if (!$already_restored) {
			$points_redeemed = $order->get_meta('_sewpgens_loyalty_points_redeemed');
			if ($points_redeemed) {
				WPGL_Logger::order("Restoring redeemed points from cancelled order", [
					'order_id' => $order_id,
					'points_redeemed' => $points_redeemed,
					'user_id' => $user_id
				]);

				// Restore the redeemed points
				do_action(
					'sewpgens_loyalty_update_points',
					$user_id,
					$points_redeemed,
					WPGL_Points_Activity_Type::EARN,
					WPGL_Points_Source_Type::ORDER_CANCELLED,
					$order_id
				);

				// Keep a backup so the points can be re-deducted if the cancelled order is paid later
				// (WooCommerce's payment_complete() accepts cancelled orders, e.g. a late gateway
				// notification after the unpaid order was auto-cancelled).
				$order->update_meta_data('_sewpgens_loyalty_points_redeemed_pending', $points_redeemed);
			}
		}

		// Clean up points meta; the pending backup (if any) is kept for a later payment
		$order->delete_meta_data('_sewpgens_loyalty_points_redeemed');
		$order->delete_meta_data('_sewpgens_loyalty_points_discount_amount');
		$order->delete_meta_data('_sewpgens_loyalty_points_user_id');

		// Save the order with updated meta
		$order->save();
	}

	/**
	 * Handle points for failed orders.
	 * Returns points to the user but keeps a backup in case the customer retries payment on the same order.
	 *
	 * @param int $order_id Order ID
	 */
	public static function handle_failed_order_points($order_id)
	{
		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		$user_id = $order->get_user_id();
		if (!$user_id) return;

		// Earned points are taken back from whoever received them (the customer, on staff orders
		// awarded to them); redeemed points go back to the order's user, who spent them.
		$earner_id = (int) $order->get_meta(WPGL_Points_Core::ORDER_POINTS_OWNER_META) ?: $user_id;

		// Prevent double restoration if order goes to failed multiple times
		if ($order->get_meta('_sewpgens_loyalty_points_redeemed_pending')) {
			return;
		}

		// Handle earned points removal (same as cancelled)
		$points_earned = $order->get_meta('_sewpgens_loyalty_points_amount');
		if ($points_earned && $order->get_meta('_sewpgens_loyalty_points_awarded')) {
			WPGL_Logger::order("Removing earned points from failed order", [
				'order_id' => $order_id,
				'points_earned' => $points_earned,
				'user_id' => $user_id
			]);

			do_action(
				'sewpgens_loyalty_update_points',
				$earner_id,
				-$points_earned,
				WPGL_Points_Activity_Type::DEDUCT,
				WPGL_Points_Source_Type::ORDER_CANCELLED,
				$order_id
			);

			$order->delete_meta_data('_sewpgens_loyalty_points_amount');
			$order->delete_meta_data('_sewpgens_loyalty_points_awarded');
			$order->delete_meta_data(WPGL_Points_Core::ORDER_POINTS_OWNER_META);
		}

		// Handle redeemed points - return them but keep backup for potential payment retry
		$points_redeemed = $order->get_meta('_sewpgens_loyalty_points_redeemed');
		if ($points_redeemed) {
			WPGL_Logger::order("Restoring redeemed points from failed order", [
				'order_id' => $order_id,
				'points_redeemed' => $points_redeemed,
				'user_id' => $user_id
			]);

			do_action(
				'sewpgens_loyalty_update_points',
				$user_id,
				$points_redeemed,
				WPGL_Points_Activity_Type::EARN,
				WPGL_Points_Source_Type::ORDER_CANCELLED,
				$order_id
			);

			// Save backup so we can re-deduct if customer retries payment on this order
			$order->update_meta_data('_sewpgens_loyalty_points_redeemed_pending', $points_redeemed);
			$order->delete_meta_data('_sewpgens_loyalty_points_redeemed');
			$order->delete_meta_data('_sewpgens_loyalty_points_discount_amount');
			$order->delete_meta_data('_sewpgens_loyalty_points_user_id');
		}

		$order->save();
	}

	/**
	 * Re-deduct points that were returned when an order failed or was cancelled, once that
	 * order is paid after all (payment retry, late gateway notification, manual status change).
	 *
	 * If the customer has spent the returned points in the meantime, only the available balance
	 * is deducted and the shortfall is recorded in an order note so the store can follow up.
	 *
	 * @param int    $order_id Order ID
	 * @param string $from     Previous status (without wc- prefix)
	 * @param string $to       New status (without wc- prefix)
	 */
	public static function handle_restored_order_paid($order_id, $from, $to)
	{
		/**
		 * Filter the statuses that count as "paid" for re-deducting previously returned points.
		 *
		 * @param array $statuses Paid statuses. Default processing, completed and on-hold.
		 */
		$paid_statuses = apply_filters('sewpgens_loyalty_rededuct_points_statuses', array_merge(wc_get_is_paid_statuses(), ['on-hold']));
		if (!in_array($to, $paid_statuses, true)) {
			return;
		}

		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		$user_id = $order->get_user_id();
		if (!$user_id) return;

		$points_pending = (int) $order->get_meta('_sewpgens_loyalty_points_redeemed_pending');
		if ($points_pending <= 0) {
			return;
		}

		$balance = WPGL_Database::get_user_points($user_id);
		$points_to_deduct = min($points_pending, $balance);
		$shortfall = $points_pending - $points_to_deduct;

		WPGL_Logger::order("Re-deducting returned points after order was paid", [
			'order_id' => $order_id,
			'from' => $from,
			'to' => $to,
			'points' => $points_pending,
			'balance' => $balance,
			'shortfall' => $shortfall,
			'user_id' => $user_id
		]);

		$deducted = 0;
		if ($points_to_deduct > 0) {
			$result = WPGL_Database::update_user_points(
				$user_id,
				-$points_to_deduct,
				WPGL_Points_Activity_Type::DEDUCT,
				WPGL_Points_Source_Type::ORDER_DISCOUNT,
				$order_id
			);
			if (!is_wp_error($result)) {
				$deducted = $points_to_deduct;
			}
		}

		$order->delete_meta_data('_sewpgens_loyalty_points_redeemed_pending');
		if ($deducted > 0) {
			$order->update_meta_data('_sewpgens_loyalty_points_redeemed', $deducted);
		}

		$missing = $points_pending - $deducted;
		if ($missing > 0) {
			$order->update_meta_data('_sewpgens_loyalty_points_redeem_shortfall', $missing);
			$order->add_order_note(sprintf(
				/* translators: 1: points that could not be deducted, 2: points the discount was based on */
				__('Loyalty: this order was paid after its redeemed points had been returned to the customer, but only part of them could be deducted again. %1$s of %2$s points are missing from the customer\'s balance - please review this order.', WPGENS_LOYALTY_TEXT_DOMAIN),
				$missing,
				$points_pending
			));

			/**
			 * Fires when points returned on a failed/cancelled order could not be fully re-deducted
			 * after the order was paid.
			 *
			 * @param WC_Order $order          The order.
			 * @param int      $user_id        Customer ID.
			 * @param int      $missing        Points that could not be deducted.
			 * @param int      $points_pending Points originally redeemed on the order.
			 */
			do_action('sewpgens_loyalty_points_rededuct_shortfall', $order, $user_id, $missing, $points_pending);
		} else {
			$order->add_order_note(sprintf(
				/* translators: %s: points deducted */
				__('Loyalty: %s redeemed points deducted again after the order was paid.', WPGENS_LOYALTY_TEXT_DOMAIN),
				$deducted
			));
		}

		$order->save();
	}

	/**
	 * Handle points for partial refunds.
	 * Calculates deduction based on the specific refund amount relative to the original order total.
	 *
	 * @param int $order_id Order ID
	 * @param int $refund_id Refund ID
	 */
	public static function handle_partial_refund_points($order_id, $refund_id)
	{
		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		$user_id = $order->get_user_id();
		if (!$user_id) return;

		// Earned points are taken back from whoever received them (the customer, on staff orders
		// awarded to them); redeemed points go back to the order's user, who spent them.
		$earner_id = (int) $order->get_meta(WPGL_Points_Core::ORDER_POINTS_OWNER_META) ?: $user_id;

		if (!apply_filters('sewpgens_loyalty_handle_refund_points', true, $order_id, $user_id)) {
			return;
		}

		$refund = wc_get_order($refund_id);
		if (!$refund) return;

		$refund_amount = abs(floatval($refund->get_total()));
		$order_total = floatval($order->get_total());

		if ($order_total <= 0 || $refund_amount <= 0) return;

		$refund_percentage = $refund_amount / $order_total;

		// Handle earned points deduction
		$points_remaining = $order->get_meta('_sewpgens_loyalty_points_amount');
		if ($points_remaining && $order->get_meta('_sewpgens_loyalty_points_awarded')) {
			// Store original points on first partial refund for accurate ratio calculations
			$original_points = $order->get_meta('_sewpgens_loyalty_points_amount_original');
			if (!$original_points) {
				$original_points = $points_remaining;
				$order->update_meta_data('_sewpgens_loyalty_points_amount_original', $original_points);
			}

			if (apply_filters('sewpgens_loyalty_deduct_earned_points_on_refund', true, $order_id, $user_id, $original_points)) {
				$points_to_remove = round(floatval($original_points) * $refund_percentage);
				$points_to_remove = min($points_to_remove, floatval($points_remaining));

				if ($points_to_remove > 0) {
					WPGL_Logger::order("Removing earned points for partial refund", [
						'order_id' => $order_id,
						'refund_id' => $refund_id,
						'refund_amount' => $refund_amount,
						'points_to_remove' => $points_to_remove,
						'user_id' => $user_id
					]);

					do_action(
						'sewpgens_loyalty_update_points',
						$earner_id,
						-$points_to_remove,
						WPGL_Points_Activity_Type::DEDUCT,
						WPGL_Points_Source_Type::ORDER_REFUNDED,
						$order_id
					);

					$remaining = floatval($points_remaining) - $points_to_remove;
					if ($remaining > 0) {
						$order->update_meta_data('_sewpgens_loyalty_points_amount', $remaining);
					} else {
						$order->delete_meta_data('_sewpgens_loyalty_points_amount');
					}
				}
			}
		}

		// Handle redeemed points return
		$redeemed_remaining = $order->get_meta('_sewpgens_loyalty_points_redeemed');
		if ($redeemed_remaining) {
			$original_redeemed = $order->get_meta('_sewpgens_loyalty_points_redeemed_original');
			if (!$original_redeemed) {
				$original_redeemed = $redeemed_remaining;
				$order->update_meta_data('_sewpgens_loyalty_points_redeemed_original', $original_redeemed);
			}

			if (apply_filters('sewpgens_loyalty_return_redeemed_points_on_refund', true, $order_id, $user_id, $original_redeemed)) {
				$points_to_return = round(floatval($original_redeemed) * $refund_percentage);
				$points_to_return = min($points_to_return, floatval($redeemed_remaining));

				if ($points_to_return > 0) {
					WPGL_Logger::order("Returning redeemed points for partial refund", [
						'order_id' => $order_id,
						'refund_id' => $refund_id,
						'refund_amount' => $refund_amount,
						'points_to_return' => $points_to_return,
						'user_id' => $user_id
					]);

					do_action(
						'sewpgens_loyalty_update_points',
						$user_id,
						$points_to_return,
						WPGL_Points_Activity_Type::EARN,
						WPGL_Points_Source_Type::ORDER_REFUNDED,
						$order_id
					);

					$remaining = floatval($redeemed_remaining) - $points_to_return;
					if ($remaining > 0) {
						$order->update_meta_data('_sewpgens_loyalty_points_redeemed', $remaining);
					} else {
						$order->delete_meta_data('_sewpgens_loyalty_points_redeemed');
					}
				}
			}
		}

		$order->save();
	}

	/**
	 * Handle points for fully refunded orders (order status changed to "refunded").
	 * - Removes earned points proportionally to refund amount
	 * - Returns redeemed points proportionally to refund amount
	 *
	 * @param int $order_id Order ID
	 */
	public static function handle_refunded_order_points($order_id)
	{
		/** @disregard */
		$order = wc_get_order($order_id);
		if (!$order) return;

		$user_id = $order->get_user_id();
		if (!$user_id) return;

		// Earned points are taken back from whoever received them (the customer, on staff orders
		// awarded to them); redeemed points go back to the order's user, who spent them.
		$earner_id = (int) $order->get_meta(WPGL_Points_Core::ORDER_POINTS_OWNER_META) ?: $user_id;

		/**
		 * Filter to completely disable automatic points handling on refund.
		 * Return false to disable all automatic points adjustments when an order is refunded.
		 *
		 * @param bool $enabled Whether automatic refund points handling is enabled. Default true.
		 * @param int  $order_id The order ID being refunded.
		 * @param int  $user_id The user ID associated with the order.
		 */
		if (!apply_filters('sewpgens_loyalty_handle_refund_points', true, $order_id, $user_id)) {
			return;
		}

		$refunds = $order->get_refunds();
		$total_refund_amount = 0;

		foreach ($refunds as $refund) {
			$total_refund_amount += abs($refund->get_total());
		}

		// Calculate what percentage of the order was refunded
		$order_total = $order->get_total();
		$refund_percentage = $order_total > 0 ? ($total_refund_amount / $order_total) : 1;

		// Handle earned points deduction
		$points_earned = $order->get_meta('_sewpgens_loyalty_points_amount');

		/**
		 * Filter to disable deducting earned points on refund.
		 * Return false to prevent earned points from being deducted when an order is refunded.
		 *
		 * @param bool $enabled Whether to deduct earned points on refund. Default true.
		 * @param int  $order_id The order ID being refunded.
		 * @param int  $user_id The user ID associated with the order.
		 * @param int  $points_earned The points originally earned from this order.
		 */
		if ($points_earned && $order->get_meta('_sewpgens_loyalty_points_awarded') && apply_filters('sewpgens_loyalty_deduct_earned_points_on_refund', true, $order_id, $user_id, $points_earned)) {
			// Calculate points to remove
			$points_to_remove = round($points_earned * $refund_percentage);

			if ($points_to_remove > 0) {
				// Remove the proportional amount of points
				do_action(
					'sewpgens_loyalty_update_points',
					$earner_id,
					-$points_to_remove,
					WPGL_Points_Activity_Type::DEDUCT,
					WPGL_Points_Source_Type::ORDER_REFUNDED,
					$order_id
				);

				// Update the points meta to reflect remaining points
				$remaining_points = $points_earned - $points_to_remove;
				if ($remaining_points > 0) {
					$order->update_meta_data('_sewpgens_loyalty_points_amount', $remaining_points);
				} else {
					$order->delete_meta_data('_sewpgens_loyalty_points_amount');
				}
				$order->save();
			}
		}

		// Handle returning spent points
		$points_spent = $order->get_meta('_sewpgens_loyalty_points_redeemed');

		/**
		 * Filter to disable returning redeemed points on refund.
		 * Return false to prevent redeemed points from being returned when an order is refunded.
		 *
		 * @param bool $enabled Whether to return redeemed points on refund. Default true.
		 * @param int  $order_id The order ID being refunded.
		 * @param int  $user_id The user ID associated with the order.
		 * @param int  $points_spent The points originally redeemed on this order.
		 */
		if ($points_spent && apply_filters('sewpgens_loyalty_return_redeemed_points_on_refund', true, $order_id, $user_id, $points_spent)) {
			// Calculate points to return based on refund percentage
			$points_to_return = round($points_spent * $refund_percentage);

			if ($points_to_return > 0) {
				// Return the proportional amount of points
				do_action(
					'sewpgens_loyalty_update_points',
					$user_id,
					$points_to_return,
					WPGL_Points_Activity_Type::EARN,
					WPGL_Points_Source_Type::ORDER_REFUNDED,
					$order_id
				);

				// Update the points meta to reflect remaining spent points
				$remaining_spent = $points_spent - $points_to_return;
				if ($remaining_spent > 0) {
					$order->update_meta_data('_sewpgens_loyalty_points_redeemed', $remaining_spent);
				} else {
					$order->delete_meta_data('_sewpgens_loyalty_points_redeemed');
				}
				$order->save();
			}
		}
	}
}

