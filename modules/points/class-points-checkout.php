<?php

/**
 * Handles points redemption during checkout process
 */
class WPGL_Points_Checkout
{
	private static $instance = null;
	const COUPON_PREFIX = 'loyalty_points_';
	// Backing data lifetime for a virtual points coupon. Kept well above a typical
	// WC session (48h) so the coupon's transient does not expire while the coupon
	// code is still applied to the cart, which would otherwise orphan it.
	const EXPIRATION_TIME = 172800; // 48 hours in seconds

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_hooks();
	}

	public static function register_hooks()
	{
		// Points earning display - before proceed to checkout button and before checkout form
		add_action('woocommerce_proceed_to_checkout', [__CLASS__, 'display_points_to_be_earned'], 5);
		add_action('woocommerce_checkout_order_review', [__CLASS__, 'display_points_to_be_earned'], 10);

		// Points conversion notice
		add_action('woocommerce_checkout_order_review', [__CLASS__, 'display_points_conversion_notice']);
		add_action('woocommerce_after_cart_totals', [__CLASS__, 'display_cart_points_conversion_notice']);

		// CheckoutWC (Checkout for WooCommerce) compatibility
		// woocommerce_checkout_order_review is never fired by CheckoutWC. Its cart summary is React-rendered,
		// so only hooks captured via cfw_get_action_output() make it into the JS-rendered UI.
		// cfw_coupon_module_end is one such captured hook (same pattern used by WooCommerce Gift Cards).
		if (defined('CFW_VERSION')) {
			add_action('cfw_coupon_module_end', [__CLASS__, 'display_points_conversion_notice']);
			// The earning box was previously hooked to cfw_after_cart_summary_totals. That hook IS
			// captured server-side (its HTML is present in CheckoutWC's localized data), but CFW's
			// React checkout summary never renders the cart totals "actions" slot, so the box never
			// appeared. cfw_coupon_module_end is rendered in the checkout_cart_summary context (the
			// same region the redeem box uses), so we attach the earning box there too, at a later
			// priority so it renders after the redeem block.
			add_action('cfw_coupon_module_end', [__CLASS__, 'display_points_to_be_earned'], 20);
		}

		add_filter('woocommerce_update_order_review_fragments', [__CLASS__, 'update_points_conversion_fragments']);

		// AJAX handlers
		add_action('wp_ajax_apply_points_discount', [__CLASS__, 'apply_points_discount']);
		add_action('wp_ajax_remove_points_discount', [__CLASS__, 'remove_points_discount']);
		add_action('wp_ajax_check_points_applied', [__CLASS__, 'check_points_applied']);

		// Cleanup hooks
		add_action('woocommerce_cart_emptied', [__CLASS__, 'clear_points_discount']);

		// Self-heal orphaned virtual points coupons. A points coupon lives only as a
		// transient + WC session entry (never a real coupon post). If its backing data
		// disappears while the coupon code is still applied to the cart (e.g. transient
		// expiry, object-cache eviction, or a persisted cart reloaded on another device),
		// WooCommerce keeps the orphaned code applied and the block/Store API checkout
		// then fails validation silently - the page scrolls to the top with no notice.
		// The plugin itself can no longer "see" the coupon (get_applied_points_coupon()
		// returns false), so no Remove button is shown and the shopper is stuck. Dropping
		// the orphan on cart load and again at checkout keeps the cart in a valid state.
		add_action('woocommerce_cart_loaded_from_session', [__CLASS__, 'cleanup_orphaned_points_coupons']);

		// Pre-creation validation - blocks checkout before an order is created
		// so we never end up with a cancelled-then-revived order in "processing" status.
		add_action('woocommerce_check_cart_items', [__CLASS__, 'validate_points_at_checkout']);

		// Points deduction - only when order is actually being processed
		add_action('woocommerce_checkout_order_processed', [__CLASS__, 'process_points_deduction'], 20, 3);
		add_action('woocommerce_store_api_checkout_order_processed', [__CLASS__, 'process_points_deduction'], 20, 3);

		// Calculate points when order is created
		add_action('woocommerce_new_order', [__CLASS__, 'calculate_order_points'], 10, 1);
		add_action('woocommerce_checkout_order_processed', [__CLASS__, 'calculate_order_points'], 10, 1);

		// Calculate points for subscription renewal orders
		add_action('woocommerce_subscription_renewal_payment_complete', [__CLASS__, 'calculate_renewal_points'], 10, 2);

		// Localize script data
		add_action('wp_enqueue_scripts', [__CLASS__, 'localize_points_data']);

		// Handle virtual coupon validation
		add_filter('woocommerce_get_shop_coupon_data', [__CLASS__, 'get_virtual_coupon_data'], 10, 2);

		// Add shipping discount as fee when points include shipping
		add_action('woocommerce_cart_calculate_fees', [__CLASS__, 'add_shipping_discount_fee']);

		// Customize coupon display for standard checkout
		add_filter('woocommerce_cart_totals_coupon_label', [__CLASS__, 'customize_coupon_label'], 10, 2);

		// Add this method to support AJAX fragment updates
		add_filter('woocommerce_update_order_review_fragments', [__CLASS__, 'update_points_earning_fragment']);

		// Allow virtual points coupons to work with individual_use coupons
		add_filter('woocommerce_apply_with_individual_use_coupon', [__CLASS__, 'allow_loyalty_with_individual_use'], 10, 4);
		add_filter('woocommerce_apply_individual_use_coupon', [__CLASS__, 'keep_loyalty_when_individual_use_applied'], 10, 3);
	}

	/**
	 * Get applied points coupon data from cart
	 *
	 * @return array|false Coupon data or false if no points coupon applied
	 */
	private static function get_applied_points_coupon()
	{
		if (!function_exists('WC')) {
			return false;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return false;
		}

		$applied_coupons = $cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$coupon_data = self::read_coupon_session_data($coupon_code);
				if ($coupon_data && $coupon_data['user_id'] === get_current_user_id()) {
					return array_merge($coupon_data, ['coupon_code' => $coupon_code]);
				}
			}
		}

		return false;
	}

	/**
	 * Read virtual coupon data from transient with WC session fallback.
	 *
	 * The transient can be unavailable mid-request (object cache lag, eviction,
	 * popup/mini-cart fragment refresh hitting before transient is committed),
	 * which causes is_valid() to fail on a second pass even when the apply
	 * succeeded. WC session is request-coherent and per-customer, so it's a
	 * reliable fallback.
	 *
	 * @param string $coupon_code Coupon code
	 * @return array|false
	 */
	public static function read_coupon_session_data($coupon_code)
	{
		$data = get_transient('loyalty_coupon_' . $coupon_code);
		if ($data) {
			return $data;
		}
		if (function_exists('WC') && WC()->session) {
			$session_data = WC()->session->get('loyalty_coupon_' . $coupon_code);
			if ($session_data) {
				return $session_data;
			}
		}
		return false;
	}

	/**
	 * Persist virtual coupon data to both transient and WC session.
	 */
	public static function write_coupon_session_data($coupon_code, $data)
	{
		set_transient('loyalty_coupon_' . $coupon_code, $data, self::EXPIRATION_TIME);
		if (function_exists('WC') && WC()->session) {
			WC()->session->set('loyalty_coupon_' . $coupon_code, $data);
		}
	}

	/**
	 * Clear virtual coupon data from both transient and WC session.
	 */
	public static function delete_coupon_session_data($coupon_code)
	{
		delete_transient('loyalty_coupon_' . $coupon_code);
		if (function_exists('WC') && WC()->session) {
			WC()->session->__unset('loyalty_coupon_' . $coupon_code);
		}
	}

	/**
	 * Check if a loyalty reward coupon (from Redeem Reward) is applied to the cart
	 * These are real WooCommerce coupons with _loyalty_reward meta, different from
	 * virtual points coupons that use the COUPON_PREFIX.
	 *
	 * @return array|false Coupon data array or false if no reward coupon is applied
	 */
	private static function get_applied_reward_coupon()
	{
		if (!function_exists('WC')) {
			return false;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return false;
		}

		$applied_coupons = $cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon_code) {
			// Skip virtual points coupons - those are handled by get_applied_points_coupon()
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				continue;
			}

			/** @disregard */
			$coupon = new \WC_Coupon($coupon_code);
			if ($coupon->get_id() && $coupon->get_meta('_loyalty_reward')) {
				return [
					'coupon_code' => $coupon_code,
					'coupon_id' => $coupon->get_id(),
					'amount' => $coupon->get_amount(),
					'discount_type' => $coupon->get_discount_type(),
					'user_id' => get_current_user_id(),
					'type' => 'reward',
				];
			}
		}

		return false;
	}

	/**
	 * Core method to apply points discount - used by both block and non-block
	 *
	 * @param int $points Points to apply
	 * @param bool $is_block Whether this is called from block checkout
	 * @return array|WP_Error Array with points and amount on success, WP_Error on failure
	 */
	private static function apply_points_discount_core($points, $is_block = false)
	{
		$user_id = get_current_user_id();

		if (!$user_id) {
			return $is_block ? ['error' => 'User not logged in'] : wp_send_json_error('User not logged in');
		}

		$settings = WPGL_Points_Core::get_settings();
		if (!$settings['conversionRateEnabled']) {
			return $is_block ? ['error' => 'Points redemption disabled'] : wp_send_json_error('Points redemption disabled');
		}

		$user_points = WPGL_Database::get_user_points($user_id);
		$conversion_rate = $settings['conversionRate'];

		WPGL_Logger::points("Starting points discount application", [
			'user_id' => $user_id,
			'user_points' => $user_points,
			'requested_points' => $points,
			'conversion_rate' => $conversion_rate,
			'is_block' => $is_block
		]);

		// Check minimum points requirement
		if ($user_points < $conversion_rate['minPoints']) {
			return $is_block ? ['error' => 'Not enough points'] : wp_send_json_error('Not enough points');
		}

		/**
		 * Filter to validate if a user can apply points at checkout.
		 * Return WP_Error to prevent applying points with a custom error message.
		 *
		 * @since 1.0.0
		 * @param bool|WP_Error $can_apply_points True to allow, WP_Error to prevent with custom message
		 * @param int           $user_id          User ID attempting to apply points
		 * @param int           $points           Points attempting to apply
		 * @param array         $conversion_rate  Conversion rate settings
		 */
		$can_apply_points = apply_filters('sewpgens_loyalty_can_apply_points_at_checkout', true, $user_id, $points, $conversion_rate);

		if (is_wp_error($can_apply_points)) {
			$error_message = $can_apply_points->get_error_message();
			return $is_block ? ['error' => $error_message] : wp_send_json_error($error_message);
		}

		// Get cart total - check if WooCommerce is active
		if (!function_exists('WC') || !function_exists('wc_price')) {
			return $is_block ? ['error' => 'WooCommerce not active'] : wp_send_json_error('WooCommerce not active');
		}
		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return $is_block ? ['error' => 'Cart not available'] : wp_send_json_error('Cart not available');
		}

		// Validate requested points
		if ($points < $conversion_rate['minPoints']) {
			return $is_block ? ['error' => 'Minimum points requirement not met'] : wp_send_json_error('Minimum points requirement not met');
		}

		if ($points > $user_points) {
			return $is_block ? ['error' => 'Not enough points'] : wp_send_json_error('Not enough points');
		}

		if ($points > $conversion_rate['maxPoints']) {
			$points = $conversion_rate['maxPoints'];
		}

		// Calculate discount amount (1 point = 1 currency)
		$discount_amount = ($points / $conversion_rate['points']) * $conversion_rate['value'];

		// Allow product-level multipliers to adjust the discount calculation
		$discount_amount = apply_filters('sewpgens_loyalty_calculate_points_discount', $discount_amount, $points, $conversion_rate);

		// Get cart total for validation
		$cart_total = $cart->get_total('edit');

		// Adjust cart total for discount calculation based on shipping setting
		$cart_total_for_discount = $cart_total;
		if (!$conversion_rate['includeShipping']) {
			$cart_total_for_discount -= $cart->get_shipping_total() + $cart->get_shipping_tax();
		}

		// Cap discount at appropriate cart total
		if ($discount_amount > $cart_total_for_discount) {
			$discount_amount = $cart_total_for_discount;
			$points = ceil(($cart_total_for_discount * $conversion_rate['points']) / $conversion_rate['value']);
		}

		// Remove existing points coupon if any
		self::remove_existing_points_coupon();

		// Create and apply virtual coupon
		$coupon_code = self::COUPON_PREFIX . $user_id . '_' . time();
		$coupon_applied = self::apply_virtual_coupon($coupon_code, $discount_amount, $points);

		if (!$coupon_applied) {
			return $is_block ? ['error' => 'Failed to apply discount'] : wp_send_json_error('Failed to apply discount');
		}

		WPGL_Logger::points("Successfully applied points coupon", [
			'coupon_code' => $coupon_code,
			'discount_amount' => $discount_amount,
			'points' => $points
		]);

		$result = [
			'points' => $points,
			'amount' => $discount_amount
		];

		return $is_block ? $result : wp_send_json_success($result);
	}

	/**
	 * Apply virtual coupon to cart
	 *
	 * @param string $coupon_code Coupon code
	 * @param float $discount_amount Discount amount
	 * @param int $points Points being redeemed
	 * @return bool Success status
	 */
	private static function apply_virtual_coupon($coupon_code, $discount_amount, $points)
	{
		if (!function_exists('WC')) {
			return false;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return false;
		}

		// Get settings for includeShipping configuration
		$settings = WPGL_Points_Core::get_settings();

		// Store coupon data for virtual coupon
		self::write_coupon_session_data($coupon_code, [
			'amount' => $discount_amount,
			'points' => $points,
			'user_id' => get_current_user_id(),
			'created' => time(),
			'include_shipping' => isset($settings['conversionRate']['includeShipping']) ? $settings['conversionRate']['includeShipping'] : false
		]);

		// Apply the coupon
		$result = $cart->apply_coupon($coupon_code);

		if ($result) {
			// Force cart calculation
			$cart->calculate_totals();

			// Refresh calculated points in session to prevent stale data
			self::calculate_cart_points_earning();
		}

		return $result;
	}

	/**
	 * Remove existing points coupon from cart
	 */
	private static function remove_existing_points_coupon()
	{
		if (!function_exists('WC')) {
			return;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return;
		}

		$applied_coupons = $cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$cart->remove_coupon($coupon_code);
				self::delete_coupon_session_data($coupon_code);
			}
		}
	}

	/**
	 * Remove any applied virtual points coupon whose backing data can no longer be
	 * read. Such a coupon is a "ghost": WooCommerce still lists the code in the
	 * cart, but get_virtual_coupon_data() cannot rebuild it, so it fails checkout
	 * validation while remaining invisible to the plugin's own UI. Removing it
	 * restores a valid cart and unblocks checkout.
	 */
	public static function cleanup_orphaned_points_coupons()
	{
		if (!function_exists('WC')) {
			return;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return;
		}

		foreach ($cart->get_applied_coupons() as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) !== 0) {
				continue;
			}

			// Data readable (transient or WC session) - coupon is still valid, keep it.
			if (self::read_coupon_session_data($coupon_code)) {
				continue;
			}

			// Orphaned code with no backing data - drop it before it breaks checkout.
			$cart->remove_coupon($coupon_code);
			self::delete_coupon_session_data($coupon_code);

			WPGL_Logger::points("Removed orphaned points coupon with no backing data", [
				'coupon_code' => $coupon_code,
			]);
		}
	}

	/**
	 * Get virtual coupon data for WooCommerce
	 *
	 * @param array|false $coupon_data Existing coupon data
	 * @param string $coupon_code Coupon code
	 * @return array|false Coupon data or false
	 */
	public static function get_virtual_coupon_data($coupon_data, $coupon_code)
	{
		// This is a global WooCommerce filter (woocommerce_get_shop_coupon_data) that fires
		// on every coupon-data lookup. WooCommerce normally passes a string code, but edge
		// cases and other plugins can pass a WP_Error (or other non-string), which would fatal
		// strpos() below and take down checkout. Bail out safely instead of crashing.
		if (!is_string($coupon_code)) {
			return $coupon_data;
		}

		// Check if this is our virtual coupon
		if (strpos($coupon_code, self::COUPON_PREFIX) !== 0) {
			return $coupon_data;
		}

		// Get coupon data (transient with WC session fallback)
		$stored_data = self::read_coupon_session_data($coupon_code);
		if (!$stored_data) {
			return false;
		}

		// Verify user — only enforce when we have a logged-in user in this request
		// context. Some Store API / fragment-refresh calls run without auth and
		// would otherwise invalidate a coupon owned by the actual customer.
		$current_user_id = get_current_user_id();
		if ($current_user_id && (int) $stored_data['user_id'] !== $current_user_id) {
			return false;
		}

		// Return virtual coupon configuration
		return [
			'id' => $coupon_code,
			'amount' => $stored_data['amount'],
			'individual_use' => false,
			'product_ids' => [],
			'exclude_product_ids' => [],
			// 0 = skip Store API usage validation. A non-zero usage_limit on a virtual
			// coupon can trip block-checkout coupon validation; the referral virtual
			// coupons already use 0 for the same reason.
			'usage_limit' => 0,
			'usage_limit_per_user' => 0,
			'limit_usage_to_x_items' => '',
			'usage_count' => 0,
			'expiry_date' => '',
			'apply_before_tax' => 'yes',
			'free_shipping' => false,
			'product_categories' => [],
			'exclude_product_categories' => [],
			'exclude_sale_items' => false,
			'minimum_amount' => '',
			'maximum_amount' => '',
			'customer_email' => '',
			'discount_type' => WPGL_Coupon_Type::CART_DISCOUNT,
			'description' => isset($stored_data['description']) ? $stored_data['description'] : WPGL_Points_Core::format_points($stored_data['points'])
		];
	}

	/**
	 * Apply points discount via Store API (block checkout)
	 */
	public static function handle_apply_points_discount($points)
	{
		return self::apply_points_discount_core($points, true);
	}

	/**
	 * Apply points discount via AJAX (standard checkout)
	 */
	public static function apply_points_discount()
	{
		check_ajax_referer('loyalty_points_nonce', 'nonce');
		$points = isset($_POST['points']) ? absint($_POST['points']) : 0;
		return self::apply_points_discount_core($points, false);
	}

	/**
	 * Core method to remove points discount - used by both block and non-block
	 *
	 * @param bool $is_block Whether this is called from block checkout
	 * @return array|void Array on success for block, void for non-block
	 */
	private static function remove_points_discount_core($is_block = false)
	{
		// Simply remove existing points coupon
		self::remove_existing_points_coupon();

		// Force cart recalculation
		if (function_exists('WC')) {
			/** @disregard */
			$cart = WC()->cart;
			if ($cart) {
				$cart->calculate_totals();

				// Refresh calculated points in session to prevent stale data
				self::calculate_cart_points_earning();
			}
		}

		return $is_block ? ['success' => true] : wp_send_json_success();
	}

	/**
	 * Remove points discount via Store API (block checkout)
	 */
	public static function handle_remove_points_discount()
	{
		return self::remove_points_discount_core(true);
	}

	/**
	 * Remove points discount via AJAX (standard checkout)
	 */
	public static function remove_points_discount()
	{
		check_ajax_referer('loyalty_points_nonce', 'nonce');
		return self::remove_points_discount_core(false);
	}

	public static function check_points_applied()
	{
		check_ajax_referer('loyalty_points_nonce', 'nonce');
		$applied_coupon = self::get_applied_points_coupon();
		wp_send_json_success(['applied' => !empty($applied_coupon)]);
	}

	public static function clear_points_discount()
	{
		// Simply remove existing points coupon
		self::remove_existing_points_coupon();
	}

	/**
	 * Validate that the user still has enough points to cover any applied loyalty
	 * points coupon, BEFORE the order is created. Adds a WC notice on failure,
	 * which blocks both classic and Blocks checkout submission.
	 */
	public static function validate_points_at_checkout()
	{
		// Only meaningful on the checkout submission path
		if (!function_exists('WC') || (!is_checkout() && !defined('WOOCOMMERCE_CHECKOUT') && !(defined('REST_REQUEST') && REST_REQUEST))) {
			return;
		}

		// Drop any ghost points coupon before validating, so an orphaned code can never
		// abort the (block) checkout silently. woocommerce_check_cart_items runs on the
		// Store API /checkout POST, which is the path that was failing.
		self::cleanup_orphaned_points_coupons();

		$applied_coupon = self::get_applied_points_coupon();
		if (empty($applied_coupon)) {
			return;
		}

		$settings = WPGL_Points_Core::get_settings();
		$user_id = $applied_coupon['user_id'];

		if (!$user_id && !empty($settings['assignToGuests'])) {
			// Guest flow: we can only check at deduction time, no balance to validate against
			return;
		}

		if (!$user_id) {
			return;
		}

		$current_points = WPGL_Database::get_user_points($user_id);
		if ($current_points < $applied_coupon['points']) {
			WPGL_Logger::points("Checkout blocked - insufficient points for applied coupon", [
				'user_id' => $user_id,
				'current_points' => $current_points,
				'points_needed' => $applied_coupon['points'],
				'coupon_code' => $applied_coupon['coupon_code'],
			]);
			wc_add_notice(
				esc_html__('You no longer have enough points to redeem the applied loyalty discount. Please remove it and try again.', WPGENS_LOYALTY_TEXT_DOMAIN),
				'error'
			);
		}
	}

	public static function process_points_deduction($order_id_or_order, $posted_data = null)
	{
		// Handle both order ID and order object
		if (is_object($order_id_or_order) && is_a($order_id_or_order, 'WC_Order')) {
			$order = $order_id_or_order;
			$order_id = $order->get_id();
		} else {
			// We were passed just an order ID
			$order_id = $order_id_or_order;
			$order = wc_get_order($order_id);
		}

		// Ensure we have a valid order
		if (!$order || !$order_id) {
			WPGL_Logger::points("No valid order found for points deduction", [
				'order_id' => $order_id,
				'is_object' => is_object($order_id_or_order),
				'is_wc_order' => is_object($order_id_or_order) && is_a($order_id_or_order, 'WC_Order')
			]);
			return;
		}

		// Get points data from applied coupon
		$applied_coupon = self::get_applied_points_coupon();

		if (empty($applied_coupon)) {
			WPGL_Logger::points("No loyalty points coupon applied", [
				'order_id' => $order_id
			]);
			return;
		}

		$settings = WPGL_Points_Core::get_settings();
		$user_id = $applied_coupon['user_id'];

		// Handle guest users if enabled
		if (!$user_id && $settings['assignToGuests']) {
			$billing_email = $order->get_billing_email();
			$user = get_user_by('email', $billing_email);
			if ($user) {
				$user_id = $user->ID;
			}
		}

		if (!$user_id) {
			WPGL_Logger::points("No user ID found for points deduction", [
				'assign_to_guests' => $settings['assignToGuests']
			]);
			return;
		}

		// Verify user still has enough points before processing.
		// Pre-creation validation in woocommerce_check_cart_items should already block this,
		// but we re-check here as a defense-in-depth race-condition guard. Previously we
		// called $order->update_status('cancelled', ...) and returned — but this hook fires
		// before the payment gateway runs, and gateways that call payment_complete() (incl.
		// COD) overwrite the status back to "processing", leaving the discount applied for
		// free with only a stale order note. Throwing aborts the rest of the checkout flow.
		$current_points = WPGL_Database::get_user_points($user_id);
		if ($current_points < $applied_coupon['points']) {
			WPGL_Logger::points("Insufficient points at deduction stage - aborting checkout", [
				'order_id' => $order_id,
				'user_id' => $user_id,
				'current_points' => $current_points,
				'points_needed' => $applied_coupon['points']
			]);
			$order->update_status('failed', __('Insufficient points balance for applied loyalty discount.', WPGENS_LOYALTY_TEXT_DOMAIN));
			throw new Exception(esc_html__('Not enough points to redeem the applied loyalty discount. Please remove it and try again.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Store points info in order meta first
		$order->update_meta_data('_sewpgens_loyalty_points_redeemed', $applied_coupon['points']);
		$order->update_meta_data('_sewpgens_loyalty_points_discount_amount', $applied_coupon['amount']);
		$order->update_meta_data('_sewpgens_loyalty_points_user_id', $user_id);
		// WooCommerce reuses a failed/pending order when the customer resubmits checkout. Points are
		// deducted fresh below, so drop the backup from the earlier failure to avoid a double deduction
		// when the order is paid.
		$order->delete_meta_data('_sewpgens_loyalty_points_redeemed_pending');
		$order->save();

		// Deduct points using the loyalty_update_points hook
		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			-$applied_coupon['points'],
			WPGL_Points_Activity_Type::DEDUCT,
			WPGL_Points_Source_Type::ORDER_DISCOUNT,
			$order_id
		);

		// Fire specific hook for checkout redemption
		do_action('sewpgens_loyalty_points_redeemed_at_checkout', $user_id, $applied_coupon['points'], $applied_coupon['amount'], $order_id, $order);

		// Clean up coupon data
		self::delete_coupon_session_data($applied_coupon['coupon_code']);
	}

	/**
	 * Display points that will be earned for current order
	 */
	public static function display_points_to_be_earned()
	{
		if (!function_exists('WC')) return;

		// Role restriction check - always check so custom filters can run
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		$branding = WPGL_Points_Core::get_branding();
		// Tip: This settings field is for both cart and checkout page even tho its named cart
		if ($branding['showPointsEarningInCart'] !== true) return;

		// Check if user is logged in or if guest points are enabled
		$settings = WPGL_Points_Core::get_settings();
		if (!is_user_logged_in() && !$settings['assignToGuests']) return;

		// Allow filtering to hide points earning box
		$should_show = apply_filters('wpgl_show_points_earning_box', true);
		if (!$should_show) {
			return;
		}

		$total_points = self::calculate_cart_points_earning();

		if ($total_points > 0) {
			echo '<div class="sewpgens-points-earning-notice sewpgens-points-earning-notice-fragment">';
			echo '<div class="sewpgens-points-earning-notice-inner">';
			echo '<div class="sewpgens-points-earning-notice-icon">';
			// @phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo WPGL_HTML_Helpers::kses_svg(WPGL_Points_Core::get_points_icon());
			echo '</div>';
			echo '<div class="sewpgens-points-earning-notice-content">';
			echo '<h3 class="sewpgens-points-earning-notice-title">' . sprintf(
				/* translators: %s: Points amount */
				esc_html__('Complete this purchase to earn up to %s', WPGENS_LOYALTY_TEXT_DOMAIN),
				wp_kses_post(WPGL_Points_Core::format_points($total_points))
			) . '</h3>';
			echo '<div class="sewpgens-points-earning-notice-subtitle">' .
				sprintf(
					/* translators: %s: Points label */
					esc_html__('Use your %s to redeem a discount on your next order.', WPGENS_LOYALTY_TEXT_DOMAIN),
					esc_html(WPGL_Points_Core::get_points_label(2))
				) .
				'</div>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
		}
	}

	// Add this method to support AJAX fragment updates
	public static function update_points_earning_fragment($fragments)
	{
		ob_start();
		self::display_points_to_be_earned();
		$fragments['.sewpgens-points-earning-notice-fragment'] = ob_get_clean();
		return $fragments;
	}

	/**
	 * Calculate maximum points needed for cart considering product multipliers
	 *
	 * @param float $cart_total Cart total to cover
	 * @param array $conversion_rate Conversion rate settings
	 * @return int Maximum points that can be used
	 */
	private static function calculate_max_points_for_cart($cart_total, $conversion_rate)
	{
		if (!function_exists('WC') || !WC()->cart) {
			return ceil(($cart_total * $conversion_rate['points']) / $conversion_rate['value']);
		}

		$cart = WC()->cart;
		$cart_items = $cart->get_cart();

		if (empty($cart_items)) {
			return ceil(($cart_total * $conversion_rate['points']) / $conversion_rate['value']);
		}

		// Check if any products have custom multipliers
		$has_custom_multipliers = false;
		foreach ($cart_items as $cart_item) {
			$product = $cart_item['data'];
			if (!$product) continue;

			// Skip points-only products
			if (class_exists('WPGL_Points_Products') && method_exists('WPGL_Points_Products', 'is_points_only_product')) {
				if (WPGL_Points_Products::is_points_only_product($product)) {
					continue;
				}
			}

			// Check for custom multiplier
			if ($product->is_type('variation')) {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
				if ($multiplier === '' || $multiplier === false) {
					$parent = wc_get_product($product->get_parent_id());
					if ($parent) {
						$multiplier = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					}
				}
			} else {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			}

			if ($multiplier !== '' && $multiplier !== false) {
				$has_custom_multipliers = true;
				break;
			}
		}

		// If no custom multipliers, use default calculation
		if (!$has_custom_multipliers) {
			return ceil(($cart_total * $conversion_rate['points']) / $conversion_rate['value']);
		}

		// Calculate total points needed considering product multipliers
		$total_points_needed = 0;
		foreach ($cart_items as $cart_item) {
			$product = $cart_item['data'];
			if (!$product) continue;

			// Skip points-only products
			if (class_exists('WPGL_Points_Products') && method_exists('WPGL_Points_Products', 'is_points_only_product')) {
				if (WPGL_Points_Products::is_points_only_product($product)) {
					continue;
				}
			}

			// Get multiplier (custom or default)
			$multiplier = null;
			if ($product->is_type('variation')) {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
				if ($multiplier === '' || $multiplier === false) {
					$parent = wc_get_product($product->get_parent_id());
					if ($parent) {
						$multiplier = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					}
				}
			} else {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			}

			// If no custom multiplier, use default from conversion rate
			if ($multiplier === '' || $multiplier === false) {
				$multiplier = $conversion_rate['points'] / $conversion_rate['value'];
			} else {
				$multiplier = floatval($multiplier);
			}

			$price = wc_get_price_to_display($product) * $cart_item['quantity'];
			$total_points_needed += $price * $multiplier;
		}

		return ceil($total_points_needed);
	}

	/**
	 * Calculate points data for display and localization
	 *
	 * @return array|false Array with points data or false if calculation not possible
	 */
	private static function calculate_points_data()
	{
		// Check if WooCommerce functions are available
		if (!function_exists('WC') || !function_exists('wc_get_page_permalink') || !function_exists('is_cart') || !function_exists('is_checkout')) {
			return false;
		}

		// Only proceed if we're on cart or checkout page
		if (!is_cart() && !is_checkout()) return false;

		// Get settings and conversion rate
		$settings = WPGL_Points_Core::get_settings();
		$conversion_rate = $settings['conversionRate'];
		$branding = WPGL_Points_Core::get_branding();

		// Get user points if logged in
		$user_id = get_current_user_id();
		$points = $user_id ? WPGL_Database::get_user_points($user_id) : 0;

		// Get my account page URL
		$myaccount_url = wc_get_page_permalink('myaccount');

		// For non-logged in users, return basic data
		if (!$user_id) {
			// Build sign in URL with redirect parameter
			$sign_in_url = !empty($settings['signInPageUrl']) ? $settings['signInPageUrl'] : $myaccount_url;
			$checkout_url = wc_get_checkout_url();
			$sign_in_url_with_redirect = add_query_arg('redirect_to', urlencode($checkout_url), $sign_in_url);

			return [
				'points' => 0,
				'usable_points' => 0,
				'potential_discount' => 0,
				'cart_total' => 0,
				'conversion_rate' => $conversion_rate,
				'points_applied' => false,
				'applied_points' => 0,
				'applied_amount' => 0,
				'settings' => [
					'branding' => $branding,
					'conversionRate' => $conversion_rate,
					'conversionRateEnabled' => $settings['conversionRateEnabled'] ?? false
				],
				'points_label' => WPGL_Points_Core::get_points_label(0),
				'signInPageUrl' => $sign_in_url_with_redirect,
				/* translators: %1$s: Points amount, %2$s: Monetary value */
				'pointsAvailableText' => esc_html__('You have %1$s points available (worth %2$s)', WPGENS_LOYALTY_TEXT_DOMAIN)
			];
		}

		// For logged in users, check minimum points requirement
		if ($points < $conversion_rate['minPoints']) return false;

		// Calculate usable points
		$usable_points = min($points, $conversion_rate['maxPoints']); // Limit to max points
		$potential_discount = ($usable_points / $conversion_rate['points']) * $conversion_rate['value'];

		// Get cart total for max points calculation
		if (!function_exists('WC') || !function_exists('wc_price')) return false;
		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) return false;

		// Get cart total (coupons handle tax automatically, so we use the simple total)
		$cart_total = $cart->get_total('edit');

		// Adjust cart total for discount calculation based on shipping setting
		$cart_total_for_discount = $cart_total;
		if (!$conversion_rate['includeShipping']) {
			$cart_total_for_discount -= $cart->get_shipping_total() + $cart->get_shipping_tax();
		}

		// Cap discount at appropriate cart total
		if ($potential_discount > $cart_total_for_discount) {
			$potential_discount = $cart_total_for_discount;
			// Calculate max points considering product multipliers
			$usable_points = self::calculate_max_points_for_cart($cart_total_for_discount, $conversion_rate);
		}

		// Check if points are already applied
		$applied_coupon = self::get_applied_points_coupon();
		$points_applied = !empty($applied_coupon);

		return [
			'points' => $points,
			'usable_points' => $usable_points,
			'potential_discount' => $potential_discount,
			'cart_total' => $cart_total,
			'conversion_rate' => $conversion_rate,
			'points_applied' => $points_applied,
			'applied_points' => $points_applied ? $applied_coupon['points'] : 0,
			'applied_amount' => $points_applied ? $applied_coupon['amount'] : 0,
			'settings' => [
				'branding' => $branding,
				'conversionRate' => $conversion_rate,
				'conversionRateEnabled' => $settings['conversionRateEnabled'] ?? false
			],
			'points_label' => WPGL_Points_Core::get_points_label($points),
			/* translators: %1$s: Points amount, %2$s: Monetary value */
			'pointsAvailableText' => esc_html__('You have %1$s points available (worth %2$s)', WPGENS_LOYALTY_TEXT_DOMAIN)
		];
	}

	/**
	 * Localize points data for frontend scripts
	 */
	public static function localize_points_data()
	{
		// Test mode check - only admins can see in test mode
		if (WPGL_Loyalty_Hooks::is_test_mode_active() && !current_user_can('manage_options')) {
			return;
		}

		// Role restriction check - always check so custom filters can run (for block checkout)
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		$data = self::calculate_points_data();
		if (!$data) return;

		// Calculate points to be earned using our helper
		$points_to_earn = self::calculate_cart_points_earning();

		$localized_data = [
			'conversionRate' => $data['conversion_rate'],
			'cartTotal' => $data['cart_total'],
			'userPoints' => $data['points'],
			'usablePoints' => $data['usable_points'],
			'potentialDiscount' => $data['potential_discount'],
			'pointsIcon' => WPGL_Points_Core::get_points_icon(),
			'minPointsMessage' => sprintf(
				/* translators: %s: Points label */
				__('Minimum %s required', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::get_points_label($data['conversion_rate']['minPoints'])
			),
			'applyingText' => __('Applying...', WPGENS_LOYALTY_TEXT_DOMAIN),
			'applyDiscountText' => __('Apply Discount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'errorText' => __('Error applying discount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'nonce' => wp_create_nonce('loyalty_points_nonce'),
			'primaryColor' => $data['settings']['branding']['primary_color'] ?? '#be8b3b',
			'hidePointsBoxZeroBalance' => isset($data['settings']['branding']['hidePointsBoxZeroBalance']) ? (bool)$data['settings']['branding']['hidePointsBoxZeroBalance'] : false,
			'conversionRateEnabled' => $data['settings']['conversionRateEnabled'] ?? false,
			'autoOpenPointsRedemption' => isset($data['settings']['branding']['autoOpenPointsRedemption']) ? (bool)$data['settings']['branding']['autoOpenPointsRedemption'] : false,
			// Guest-related data
			'isLoggedIn' => is_user_logged_in(),
			'guestMessage' => __('Log in to view your points balance and discover rewards available for redemption.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'loginText' => __('Log In', WPGENS_LOYALTY_TEXT_DOMAIN),
			'signInPageUrl' => $data['signInPageUrl'] ?? '',
			// New strings for the checkout block
			'applyPointsTitle' => sprintf(
				/* translators: %s: Points label */
				__('Apply %s discount?', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::get_points_label($data['usable_points'])
			),
			'pointsAppliedText' => sprintf(
				/* translators: %s: Points label */
				__('%s have been applied.', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::get_points_label($data['applied_points'])
			),
			'removeDiscountText' => __('Remove Discount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'pointsAvailableText' => sprintf(
				/* translators: %1$s: Points amount, %2$s: Monetary value */
				esc_html__('You have %1$s points available (worth %2$s)', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::format_points($data['points']),
				WPGL_Points_Core::calculate_points_value($data['points'])
			),
			'enterPointsText' => sprintf(
				/* translators: %s: Points label */
				__('Enter the amount of %s you want to apply as discount for this order.', WPGENS_LOYALTY_TEXT_DOMAIN),
				WPGL_Points_Core::get_points_label($data['usable_points'])
			),
			'enterAmountText' => __('Enter amount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'applyText' => __('Apply', WPGENS_LOYALTY_TEXT_DOMAIN),
			// Add points_applied flag
			'points_applied' => $data['points_applied'],
			'applied_points' => $data['applied_points'],
			'applied_amount' => $data['applied_amount'],
			// Add points earning data
			'pointsToEarn' => $points_to_earn > 0 ? WPGL_Points_Core::format_points($points_to_earn) : '',
			'pointsToEarnText' => sprintf(
				/* translators: %s: Points amount */
				esc_html__('Complete this purchase to earn up to %s', WPGENS_LOYALTY_TEXT_DOMAIN),
				'{points}'
			),
			'pointsEarningSubtitle' => sprintf(
				/* translators: %s: Points label */
				esc_html__('Use your %s to redeem a discount on your next order.', WPGENS_LOYALTY_TEXT_DOMAIN),
				esc_html(WPGL_Points_Core::get_points_label(2))
			)
		];

		if ($data['points_applied']) {
			$localized_data['applyingText'] = __('Removing...', WPGENS_LOYALTY_TEXT_DOMAIN);
			$localized_data['applyDiscountText'] = __('Remove Discount', WPGENS_LOYALTY_TEXT_DOMAIN);
			$localized_data['errorText'] = __('Error removing discount', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		wp_localize_script('sewpgens-loyalty-frontend', 'loyaltyPointsConversion', $localized_data);
	}

	/**
	 * Generate points conversion HTML
	 *
	 * @return string|false HTML content or false if no data
	 */
	private static function generate_points_conversion_html()
	{
		$data = self::calculate_points_data();
		if (!$data) return false;

		// Don't show HTML if conversion rate is disabled
		if (!$data['settings']['conversionRateEnabled']) return false;

		// Get branding settings for auto-open and hidePointsBoxZeroBalance
		$branding = WPGL_Points_Core::get_branding();
		$auto_open = isset($branding['autoOpenPointsRedemption']) ? $branding['autoOpenPointsRedemption'] : false;

		// Check hidePointsBoxZeroBalance for guests - they have 0 points
		$hide_zero_balance = isset($branding['hidePointsBoxZeroBalance']) ? $branding['hidePointsBoxZeroBalance'] : false;
		if (!is_user_logged_in() && $hide_zero_balance) {
			return false;
		}

		// Build the HTML content
		ob_start();

		// If points are applied, display the applied points notice
		if ($data['points_applied']) {
			echo '<div class="sewpgens-accordion sewpgens-points-redemption-block">';
			echo '<div class="sewpgens-accordion sewpgens-points-checkout-ui show">';
			echo '<h3>';
			echo '<span class="sewpgens-accordion-title">' . sprintf(
				/* translators: %s: Points amount */
				esc_html__('Apply %s discount?', WPGENS_LOYALTY_TEXT_DOMAIN),
				esc_html(WPGL_Points_Core::get_points_label($data['usable_points']))
			) . '</span>';
			echo '<span class="caret"><svg width="12" height="8" viewBox="0 0 12 8" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.41 0.590088L6 5.17009L10.59 0.590088L12 2.00009L6 8.00009L0 2.00009L1.41 0.590088Z" fill="#212121"/></svg></span>';
			echo '</h3>';
			echo '<div class="sewpgens-accordion-inner" style="display: block;">';
			echo '<div class="sewpgens-accordion-content">';
			echo '<div class="sewpgens-points-user-balance">';
			echo '<div><strong>' . esc_html($data['applied_points']) . '</strong> ' . sprintf(
				/* translators: %s: Points amount */
				esc_html__('%s have been applied.', WPGENS_LOYALTY_TEXT_DOMAIN),
				esc_html(WPGL_Points_Core::get_points_label($data['applied_points']))
			) . '</div>';
			echo '</div>';
			echo '<button type="button" class="sewpgens-loyalty-button sewpgens-loyalty-remove-discount-btn">' .
				esc_html__('Remove Discount', WPGENS_LOYALTY_TEXT_DOMAIN) .
				'</button>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
		} else {
			// Create the notice HTML with accordion structure
			echo '<div class="sewpgens-accordion sewpgens-points-redemption-block">';
			echo '<div class="sewpgens-accordion sewpgens-points-checkout-ui' . ($auto_open ? ' show' : '') . '">';
			echo '<h3>';
			echo '<span class="sewpgens-accordion-title">' . sprintf(
				/* translators: %s: Points amount */
				esc_html__('Apply %s discount?', WPGENS_LOYALTY_TEXT_DOMAIN),
				wp_kses_post(WPGL_Points_Core::get_points_label($data['usable_points']))
			) . '</span>';
			echo '<span class="caret"><svg width="12" height="8" viewBox="0 0 12 8" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1.41 0.590088L6 5.17009L10.59 0.590088L12 2.00009L6 8.00009L0 2.00009L1.41 0.590088Z" fill="#212121"/></svg></span>';
			echo '</h3>';
			echo '<div class="sewpgens-accordion-inner" style="display: ' . ($auto_open ? 'block' : 'none') . ';">';
			echo '<div class="sewpgens-accordion-content">';

			// Check if user is logged in
			if (!is_user_logged_in()) {
				echo '<p class="sewpgens-points-guest-message">' .
					esc_html__('Log in to view your points balance and discover rewards available for redemption.', WPGENS_LOYALTY_TEXT_DOMAIN) .
					'</p>';
				echo '<div class="sewpgens-points-login-button-wrapper">';
				echo '<a href="' . esc_url($data['signInPageUrl']) . '" class="sewpgens-loyalty-button sewpgens-loyalty-login-button">' .
					esc_html__('Log In', WPGENS_LOYALTY_TEXT_DOMAIN) .
					'</a>';
				echo '</div>';
			} else {
				// Points balance
				echo '<div class="sewpgens-points-user-balance">';
				echo '<div>' . sprintf(
					/* translators: %1$s: Points amount, %2$s: Monetary value */
					esc_html__('You have %1$s points available (worth %2$s)', WPGENS_LOYALTY_TEXT_DOMAIN),
					'<strong>' . wp_kses_post(WPGL_Points_Core::format_points($data['points'])) . '</strong>',
					wp_kses_post(WPGL_Points_Core::calculate_points_value($data['points']))
				) . '</div>';
				echo '</div>';

				// Instructions
				echo '<p class="sewpgens-points-instructions">' . sprintf(
					/* translators: %s: Points amount */
					esc_html__('Enter the amount of %s you want to apply as discount for this order.', WPGENS_LOYALTY_TEXT_DOMAIN),
					wp_kses_post(WPGL_Points_Core::get_points_label($data['usable_points']))
				) . '</p>';

				// Input field and button
				echo '<div id="sewpgens_redeem_points" class="sewpgens-redeem-points-form-field sewpgens-checkout-form-button-field">';
				echo '<p class="form-row form-row-first sewpgens-form-control-wrapper sewpgens-col-left-half">';
				echo '<label htmlFor="points_amount"></label>';
				echo '<input type="text" class="input-text sewpgens-loyalty-points-input" placeholder="' . esc_attr__('Enter amount', WPGENS_LOYALTY_TEXT_DOMAIN) . '" value="' . esc_attr($data['usable_points']) . '" />';
				echo '</p>';
				echo '<p class="form-row form-row-last sewpgens-col-left-half sewpgens_points_btn_wrap">';
				echo '<label class="sewpgens-form-control-label"></label>';
				echo '<button type="button" class="sewpgens-loyalty-button sewpgens-loyalty-apply-discount-btn">' . esc_html__('Apply', WPGENS_LOYALTY_TEXT_DOMAIN) . '</button>';
				echo '</p>';
				echo '</div>';
			}

			echo '</div>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
		}

		return ob_get_clean();
	}

	/**
	 * Display points conversion notice in cart and checkout
	 */
	public static function display_points_conversion_notice()
	{
		// Test mode check - only admins can see in test mode
		if (WPGL_Loyalty_Hooks::is_test_mode_active() && !current_user_can('manage_options')) {
			return;
		}

		// Role restriction check - always check so custom filters can run
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		/**
		 * Allow developers to control if the points redemption block should be shown at checkout.
		 *
		 *
		 * @param bool $show Whether to show the points redemption block. Default true.
		 * @example add_filter('sewpgens_loyalty_show_points_redemption_block', '__return_false');
		 */
		$show_points_redemption_block = apply_filters('sewpgens_loyalty_show_points_redemption_block', true);
		if (!$show_points_redemption_block) {
			return;
		}

		$html = self::generate_points_conversion_html();
		if ($html) {
			// We are using wp_localize_script to add the nonce, so we don't need to escape the output
			// @phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $html;
		}
	}

	/**
	 * Display points conversion notice on cart page
	 */
	public static function display_cart_points_conversion_notice()
	{
		// Check branding setting
		$branding = WPGL_Points_Core::get_branding();
		$show_on_cart = isset($branding['showPointsRedemptionOnCart']) ? $branding['showPointsRedemptionOnCart'] : false;
		if (!$show_on_cart) {
			return;
		}

		// Test mode check
		if (WPGL_Loyalty_Hooks::is_test_mode_active() && !current_user_can('manage_options')) {
			return;
		}

		// Role restriction check
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		$html = self::generate_points_conversion_html();
		if ($html) {
			// Wrap in a cart-specific container so JS can detect context
			// @phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="sewpgens-cart-points-redemption">' . $html . '</div>';
		}
	}

	public static function update_points_conversion_fragments($fragments)
	{
		/**
		 * Allow developers to control if the points redemption block should be shown at checkout.
		 *
		 *
		 * @param bool $show Whether to show the points redemption block. Default true.
		 * @example add_filter('sewpgens_loyalty_show_points_redemption_block', '__return_false');
		 */
		$show_points_redemption_block = apply_filters('sewpgens_loyalty_show_points_redemption_block', true);
		if (!$show_points_redemption_block) {
			return $fragments;
		}

		$html = self::generate_points_conversion_html();
		if ($html) {
			// Add to fragments with a selector that targets our points redemption block
			$fragments['.sewpgens-points-redemption-block'] = $html;
		}
		return $fragments;
	}

	/**
	 * Per-unit price to calculate a cart/order line's points from.
	 *
	 * Returns null by default, so points are calculated from the product's catalog price.
	 * Integrations whose products are priced per line (e.g. composite and bundle plugins,
	 * where the order line amount differs from the catalog price) return the price actually
	 * charged per unit instead.
	 *
	 * @param array|WC_Order_Item_Product $item Cart item array or order line item
	 * @param string $context 'cart' or 'order'
	 * @return float|null
	 */
	private static function get_item_unit_price($item, $context)
	{
		// Integrations decide first (null = no opinion); otherwise use the price charged on the line.
		$unit_price = apply_filters('sewpgens_loyalty_item_unit_price', null, $item, $context);
		if ($unit_price === null) {
			$unit_price = self::get_line_unit_price($item, $context);
		}
		return is_numeric($unit_price) ? (float) $unit_price : null;
	}

	/**
	 * Price charged per unit on a cart or order line, before coupons.
	 *
	 * Pricing plugins (Dynamic Pricing, quantity discounts, bundles) change the price on the
	 * line only, so the product's catalog price is often more than the customer paid. Coupons
	 * are left out here because the cart/order discount ratio already accounts for them.
	 * Tax is included when the shop shows prices with tax, like wc_get_price_to_display().
	 *
	 * @param array|WC_Order_Item_Product $item Cart item array or order line item
	 * @param string $context 'cart' or 'order'
	 * @return float|null Unit price, or null to use the catalog price
	 */
	private static function get_line_unit_price($item, $context)
	{
		$include_tax = get_option('woocommerce_tax_display_shop') === 'incl';

		if ($context === 'cart') {
			// Lines that haven't been through calculate_totals() yet have no amounts.
			if (!is_array($item) || !isset($item['line_subtotal'])) {
				return null;
			}
			$quantity = (float) ($item['quantity'] ?? 0);
			$amount = (float) $item['line_subtotal'] + ($include_tax ? (float) ($item['line_subtotal_tax'] ?? 0) : 0);
		} elseif ($item instanceof WC_Order_Item_Product) {
			// Line amounts are in the order's currency, and conversion to the base currency
			// works from the active currency. When they differ (e.g. recalculating an order
			// paid in another currency from the admin), keep the catalog price.
			$order = $item->get_order();
			if ($order && function_exists('get_woocommerce_currency') && $order->get_currency() !== get_woocommerce_currency()) {
				return null;
			}
			$quantity = (float) $item->get_quantity();
			$amount = (float) $item->get_subtotal() + ($include_tax ? (float) $item->get_subtotal_tax() : 0);
		} else {
			return null;
		}

		if ($quantity <= 0) {
			return null;
		}

		// Round to cents first: with prices including tax, the net amount is unrounded.
		return round($amount, wc_get_price_decimals()) / $quantity;
	}

	/**
	 * Calculate points for a single cart/order item
	 * Simplified since we no longer need complex tax handling
	 *
	 * @param WC_Product $product Product object
	 * @param int $quantity Item quantity
	 * @param float|null $unit_price Price charged per unit on the line, or null for the catalog price
	 * @return int|false Points earned for this item or false if not eligible
	 */
	private static function calculate_item_points($product, $quantity, $unit_price = null)
	{
		if (!$product) return false;

		// Apply filter for third-party plugin compatibility
		$should_calculate_points = apply_filters('sewpgens_loyalty_should_calculate_item_points', true, $product, $quantity);
		if (!$should_calculate_points) {
			WPGL_Logger::points("Item points skipped by filter", [
				'product_id' => $product->get_id(),
			]);
			return false;
		}

		// Get points using product-level settings or fallback to general settings
		// Unrounded: the cart/order total is rounded once in round_points_total().
		$product_points = WPGL_Points_Products::get_product_points($product, $unit_price, true);

		if ($product_points !== false) {
			$final_points = $product_points * $quantity;

			// Allow third-party plugins to override the final points calculation
			$final_points = apply_filters('sewpgens_loyalty_item_points_calculated', $final_points, $product, $quantity, $product_points);

			WPGL_Logger::points("Item points calculated", [
				'product_id' => $product->get_id(),
				'product_name' => $product->get_name(),
				'per_unit_points' => $product_points,
				'quantity' => $quantity,
				'total_item_points' => $final_points,
			]);

			return $final_points;
		}

		WPGL_Logger::points("Item points returned false (disabled or no rate)", [
			'product_id' => $product->get_id(),
			'product_name' => $product->get_name(),
		]);

		return false;
	}

	/**
	 * Calculate total points that will be earned for current cart
	 *
	 * @return int Total points to be earned
	 */
	private static function calculate_cart_points_earning()
	{
		if (!function_exists('WC')) return 0;

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) return 0;

		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$order_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && $action['enabled'];
		});

		if (empty($order_action)) return 0;

		$total_points = 0;
		$discount_ratio = 1.0;

		// Calculate points per product — get_product_points() handles all scenarios:
		// fixed points, custom per-product rate, and global rate (any orderValue)
		$item_details = [];
		foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
			$product = $cart_item['data'];
			if (!$product) continue;

			$item_points = self::calculate_item_points($product, $cart_item['quantity'], self::get_item_unit_price($cart_item, 'cart'));

			$item_details[] = [
				'product_id' => $product->get_id(),
				'product_name' => $product->get_name(),
				'price' => wc_get_price_to_display($product),
				'quantity' => $cart_item['quantity'],
				'points' => $item_points,
			];

			if ($item_points !== false) {
				$total_points += $item_points;
			}
		}

		WPGL_Logger::points("Cart per-item points breakdown", [
			'items' => $item_details,
			'total_points_before_discount' => $total_points,
		]);

		// Allow third-party plugins to modify total cart points before discount calculations
		$total_points = apply_filters('sewpgens_loyalty_cart_points_before_discount', $total_points, $cart);

		// If a coupon is applied, reduce points proportionally. Same product-line amounts,
		// rounded to cents, as calculate_order_points() uses.
		$cart_subtotal = round((float) $cart->get_subtotal() + (float) $cart->get_subtotal_tax(), wc_get_price_decimals());
		$cart_items_total = round((float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax(), wc_get_price_decimals());
		if ($cart_subtotal > 0) {
			$discount_ratio = $cart_items_total / $cart_subtotal;

			if ($discount_ratio < 1.0) {
				$points_before = $total_points;
				$total_points = $total_points * $discount_ratio;

				WPGL_Logger::points("Cart discount ratio applied", [
					'cart_subtotal' => $cart_subtotal,
					'cart_items_total' => $cart_items_total,
					'discount_ratio' => $discount_ratio,
					'points_before' => $points_before,
					'points_after' => $total_points,
				]);
			}
		}

		// Round once for the whole cart/order (items were added up unrounded).
		$total_points = WPGL_Points_Products::round_points_total($total_points);

		// Allow third-party plugins to modify final cart points after discount calculations
		$total_points = apply_filters('sewpgens_loyalty_cart_points_after_discount', $total_points, $cart, $discount_ratio);

		// Check if earning should be disabled when points/reward coupons are used
		// This must happen BEFORE storing in session so calculate_order_points gets the correct value
		$applied_coupon = self::get_applied_points_coupon();
		if (!empty($applied_coupon)) {
			// Virtual points coupon is applied - check if we should disable all earning
			$disable_earning = apply_filters('sewpgens_loyalty_disable_earning_when_points_used', false, $applied_coupon);
			if ($disable_earning) {
				// Store 0 in session so calculate_order_points doesn't use stale data
				if (function_exists('WC') && WC()->session) {
					WC()->session->set('sewpgens_calculated_points', 0);
				}
				return 0;
			}
		}

		// Also check for loyalty reward coupons (coupons created via Redeem Reward)
		$reward_coupon = self::get_applied_reward_coupon();
		if (!empty($reward_coupon)) {
			$disable_earning = apply_filters('sewpgens_loyalty_disable_earning_when_points_used', false, $reward_coupon);
			if ($disable_earning) {
				// Store 0 in session so calculate_order_points doesn't use stale data
				if (function_exists('WC') && WC()->session) {
					WC()->session->set('sewpgens_calculated_points', 0);
				}
				return 0;
			}
		}

		// Store calculated points in session for cart/checkout display.
		// Always overwrite, including 0, so a previous cart cannot leak a stale earn amount.
		if (function_exists('WC') && WC()->session) {
			WPGL_Logger::points("Storing calculated points in session", [
				'total_points' => $total_points
			]);
			WC()->session->set('sewpgens_calculated_points', (int) $total_points);
		}

		return $total_points;
	}

	/**
	 * Calculate and store points when an order is created
	 * Moved from class-points-hooks.php for consistency
	 *
	 * @param int $order_id WooCommerce order ID
	 */
	public static function calculate_order_points($order_id)
	{
		// Debug logging
		WPGL_Logger::order("Starting points calculation for new order", [
			'order_id' => $order_id
		]);

		$order = wc_get_order($order_id);

		// Check if points were already calculated for this order to prevent duplicate processing
		$existing_points = $order->get_meta('_sewpgens_loyalty_points_amount');
		if ($existing_points) {
			WPGL_Logger::order("Points already calculated for this order", [
				'order_id' => $order_id,
				'existing_points' => $existing_points
			]);
			return;
		}

		// Check if user is allowed to earn points. For orders placed by staff this is the customer.
		$user_id = WPGL_Points_Core::get_order_points_user_id($order);
		if ($user_id) {
			// Test mode check - skip calculation for non-admin users
			if (WPGL_Loyalty_Hooks::is_test_mode_active()) {
				$user = get_userdata($user_id);
				if (!$user || !in_array('administrator', (array) $user->roles)) {
					WPGL_Logger::order("Test mode active - skipping points calculation for non-admin user", [
						'order_id' => $order_id,
						'user_id' => $user_id
					]);
					return;
				}
			}

			$should_allow_points = apply_filters('sewpgens_loyalty_should_allow_points_for_user', true, $user_id, WPGL_Points_Source_Type::PLACE_ORDER, WPGL_Points_Activity_Type::EARN, 0);
			if (!$should_allow_points) {
				WPGL_Logger::order("User not allowed to earn points, skipping calculation", [
					'order_id' => $order_id,
					'user_id' => $user_id
				]);
				return;
			}
		} else {
			// Guest orders only get points when "Assign points to guests" is on. Without this the
			// points were stored on the order and its items (and shown by e.g. Klaviyo) but never
			// awarded. In test mode guests are skipped like any non-admin.
			$settings = WPGL_Points_Core::get_settings();
			if (empty($settings['assignToGuests']) || WPGL_Loyalty_Hooks::is_test_mode_active()) {
				WPGL_Logger::order("Guest order and points aren't assigned to guests, skipping calculation", [
					'order_id' => $order_id
				]);
				return;
			}
		}

		// Get order action from earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$order_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && $action['enabled'];
		});

		if (empty($order_action)) {
			WPGL_Logger::order("No enabled PLACE_ORDER action found in earning actions");
			return;
		}

		$total_points = 0;
		$discount_ratio = 1.0;

		WPGL_Logger::points("Calculating points from order items", [
			'order_id' => $order_id
		]);

		// The rank multiplier normally follows the signed-in user; on staff orders use the customer's.
		if ($user_id !== (int) $order->get_user_id()) {
			WPGL_Points_Core::$calculating_for_user = $user_id;
		}

		$item_details = [];
		foreach ($order->get_items() as $item) {
			$product = $item->get_product();
			if (!$product) continue;

			$item_points = self::calculate_item_points($product, $item->get_quantity(), self::get_item_unit_price($item, 'order'));

			$item_details[] = [
				'product_id' => $product->get_id(),
				'product_name' => $product->get_name(),
				'price' => wc_get_price_to_display($product),
				'quantity' => $item->get_quantity(),
				'subtotal' => (float) $item->get_subtotal(),
				'total' => (float) $item->get_total(),
				'points' => $item_points,
			];

			if ($item_points !== false) {
				$total_points += $item_points;
			}
		}

		WPGL_Logger::points("Order per-item points breakdown", [
			'order_id' => $order_id,
			'items' => $item_details,
			'total_points_before_discount' => $total_points,
		]);

		$total_points = apply_filters('sewpgens_loyalty_order_points_before_discount', $total_points, $order);

		// If a coupon is applied, reduce points proportionally. Both amounts come from the product
		// lines, so shipping, shipping tax and fees can't change them, and are rounded to cents:
		// with prices including tax, the net amounts are unrounded but the taxes are not, which
		// leaves e.g. 19.997346 instead of 20.00 and rounds 95.01 points up to 96.
		$order_subtotal = 0.0;
		$order_items_total = 0.0;
		foreach ($order->get_items('line_item') as $line_item) {
			$order_subtotal += (float) $line_item->get_subtotal() + (float) $line_item->get_subtotal_tax();
			$order_items_total += (float) $line_item->get_total() + (float) $line_item->get_total_tax();
		}
		$order_subtotal = round($order_subtotal, wc_get_price_decimals());
		$order_items_total = round($order_items_total, wc_get_price_decimals());

		if ($order_subtotal > 0) {
			$discount_ratio = $order_items_total / $order_subtotal;

			if ($discount_ratio < 1.0) {
				$points_before = $total_points;
				$total_points = $total_points * $discount_ratio;

				WPGL_Logger::points("Order discount ratio applied", [
					'order_id' => $order_id,
					'order_subtotal' => $order_subtotal,
					'order_items_total' => $order_items_total,
					'discount_ratio' => $discount_ratio,
					'points_before' => $points_before,
					'points_after' => $total_points,
				]);
			}
		}

		// Round once for the whole cart/order (items were added up unrounded).
		$total_points = WPGL_Points_Products::round_points_total($total_points);

		WPGL_Logger::points("Order final points", [
			'order_id' => $order_id,
			'total_points' => $total_points,
		]);

		// Allow third-party plugins to modify final order points after discount calculations
		$total_points = apply_filters('sewpgens_loyalty_order_points_after_discount', $total_points, $order, $discount_ratio);

		// Check if earning should be disabled when a loyalty reward coupon was used on this order
		$order_coupons = $order->get_coupon_codes();
		foreach ($order_coupons as $coupon_code) {
			/** @disregard */
			$coupon = new \WC_Coupon($coupon_code);
			if ($coupon->get_id() && $coupon->get_meta('_loyalty_reward')) {
				$reward_coupon_data = [
					'coupon_code' => $coupon_code,
					'coupon_id' => $coupon->get_id(),
					'amount' => $coupon->get_amount(),
					'discount_type' => $coupon->get_discount_type(),
					'user_id' => $order->get_user_id(),
					'type' => 'reward',
				];
				$disable_earning = apply_filters('sewpgens_loyalty_disable_earning_when_points_used', false, $reward_coupon_data);
				if ($disable_earning) {
					$total_points = 0;
					WPGL_Logger::points("Earning disabled - loyalty reward coupon used on order", [
						'order_id' => $order_id,
						'coupon_code' => $coupon_code
					]);
					break;
				}
			}
		}

		// If we have points, store item-level points for consistency
		if ($total_points > 0) {
			foreach ($order->get_items() as $item) {
				$product = $item->get_product();
				$item_points = self::calculate_item_points($product, $item->get_quantity(), self::get_item_unit_price($item, 'order'));

				if ($item_points !== false) {
					$item->update_meta_data('_sewpgens_loyalty_points_earned', round($item_points, 2));
					$item->save();
				}
			}
		}

		WPGL_Points_Core::$calculating_for_user = null;

		// Store total points in order meta
		if ($total_points > 0) {
			$order->update_meta_data('_sewpgens_loyalty_points_amount', $total_points);
			$order->save();

			WPGL_Logger::order("Successfully stored calculated points", [
				'order_id' => $order_id,
				'total_points' => $total_points,
			]);
		} else {
			WPGL_Logger::order("No points to store", [
				'order_id' => $order_id
			]);
		}

		if (function_exists('WC') && WC()->session) {
			WC()->session->__unset('sewpgens_calculated_points');
			WPGL_Logger::points("Cleared session data after order points calculation", [
				'order_id' => $order_id
			]);
		}
	}

	/**
	 * Calculate and store points for subscription renewal orders
	 *
	 * @param WC_Subscription $subscription Subscription object
	 * @param WC_Order $last_order Order object representing the renewal
	 */
	public static function calculate_renewal_points($subscription, $last_order)
	{
		// Extract order ID from the renewal order
		$order_id = $last_order->get_id();

		WPGL_Logger::order("Processing subscription renewal points calculation", [
			'subscription_id' => $subscription->get_id(),
			'renewal_order_id' => $order_id
		]);

		// Call the existing calculate_order_points method
		// This method will handle the fallback calculation since no session exists
		self::calculate_order_points($order_id);
	}

	/**
	 * Customize coupon display for standard checkout
	 */
	public static function customize_coupon_label($label, $coupon)
	{
		// Guard against non-coupon input from the filter (WP_Error, string, etc.) so we
		// never fatal on ->get_code() or strpos() during cart/checkout rendering.
		$coupon_code = (is_object($coupon) && method_exists($coupon, 'get_code')) ? $coupon->get_code() : $coupon;
		if (!is_string($coupon_code)) {
			return $label;
		}

		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			$coupon_data = self::read_coupon_session_data($coupon_code);
			if ($coupon_data && isset($coupon_data['points'])) {
				return WPGL_Points_Core::get_points_icon('20px', 'sub') . ' ' . WPGL_Points_Core::format_points($coupon_data['points']);
			}
			return __('Points Applied', WPGENS_LOYALTY_TEXT_DOMAIN);
		}
		return $label;
	}

	/**
	 * Add shipping discount as fee when points include shipping
	 */
	public static function add_shipping_discount_fee()
	{
		if (!function_exists('WC')) {
			return;
		}

		// Early return if include_shipping is disabled globally
		$settings = WPGL_Points_Core::get_settings();
		if (!isset($settings['conversionRate']['includeShipping']) || !$settings['conversionRate']['includeShipping']) {
			return;
		}

		/** @disregard */
		$cart = WC()->cart;
		if (!$cart) {
			return;
		}

		// Check if we have any points coupons applied
		$applied_coupons = $cart->get_applied_coupons();
		$points_coupon_found = false;

		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$points_coupon_found = true;
				break;
			}
		}

		// Early return if no points coupons
		if (!$points_coupon_found) {
			return;
		}

		// Apply shipping discount for points coupons
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$coupon_data = self::read_coupon_session_data($coupon_code);
				if ($coupon_data) {
					// Calculate shipping discount - this is the difference between full discount and subtotal discount
					$shipping_total = $cart->get_shipping_total() + $cart->get_shipping_tax();
					$subtotal = $cart->get_subtotal();

					// The coupon already applies to subtotal, so we need to add shipping discount as fee
					if ($shipping_total > 0) {
						$shipping_discount = min($shipping_total, $coupon_data['amount'] - $subtotal);
						if ($shipping_discount > 0) {
							$cart->add_fee(__('Points Shipping Discount', WPGENS_LOYALTY_TEXT_DOMAIN), -$shipping_discount);
						}
					}
				}
				break; // Only one points coupon should be applied
			}
		}
	}

	/**
	 * Allow loyalty points coupons to be applied alongside individual_use coupons
	 *
	 * This filter is called when trying to apply a new coupon while an individual_use coupon exists.
	 * By returning true, we allow our loyalty points coupons to coexist with individual_use coupons.
	 *
	 * @param bool $allow Whether to allow the coupon (default false)
	 * @param WC_Coupon $the_coupon The coupon being applied
	 * @param WC_Coupon $coupon The existing individual_use coupon
	 * @param array $applied_coupons All currently applied coupons
	 * @return bool Whether to allow the coupon
	 */
	public static function allow_loyalty_with_individual_use($allow, $the_coupon, $coupon, $applied_coupons)
	{
		// Check if the coupon being applied is our loyalty points coupon
		$coupon_code = $the_coupon->get_code();
		if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
			// Allow our loyalty points coupon to be applied even with individual_use coupons
			return true;
		}

		return $allow;
	}

	/**
	 * Keep loyalty points coupons when an individual_use coupon is applied
	 *
	 * This filter is called when applying an individual_use coupon. It returns an array
	 * of coupon codes that should NOT be removed. We include our loyalty points coupons
	 * so they stay in the cart.
	 *
	 * @param array $coupons_to_keep Coupons to keep (default empty)
	 * @param WC_Coupon $the_coupon The individual_use coupon being applied
	 * @param array $applied_coupons All currently applied coupons
	 * @return array Coupons to keep
	 */
	public static function keep_loyalty_when_individual_use_applied($coupons_to_keep, $the_coupon, $applied_coupons)
	{
		// Find all loyalty points coupons currently applied
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, self::COUPON_PREFIX) === 0) {
				$coupons_to_keep[] = $coupon_code;
			}
		}

		return $coupons_to_keep;
	}
}