<?php

/**
 * Points Redeem Class
 */

if (!defined('ABSPATH')) {
	exit;
}

class WPGL_Points_Redeem
{
	private static $instance = null;

	/**
	 * Initialize the class
	 */
	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
	}

	/**
	 * Constructor
	 */
	public function __construct()
	{
		add_action('wp_ajax_sewpgens_redeem_points', array($this, 'redeem_points'));
		add_action('wp_ajax_nopriv_sewpgens_redeem_points', array($this, 'redeem_points_unauthorized'));
	}

	/**
	 * Handle unauthorized redeem attempts
	 */
	public function redeem_points_unauthorized()
	{
		wp_send_json_error(array(
			'message' => __('Please login to redeem points.', WPGENS_LOYALTY_TEXT_DOMAIN)
		));
	}

	/**
	 * Handle points redemption
	 */
	public function redeem_points()
	{
		check_ajax_referer('loyalty_points_nonce', 'nonce');

		$redeem_id = isset($_POST['redeem_id']) ? sanitize_text_field(wp_unslash($_POST['redeem_id'])) : '';
		if (empty($redeem_id)) {
			wp_send_json_error(array(
				'message' => __('Invalid redemption ID.', WPGENS_LOYALTY_TEXT_DOMAIN)
			));
		}

		// Get user info
		$user = wp_get_current_user();
		if (!$user->ID) {
			wp_send_json_error(array(
				'message' => __('User not found.', WPGENS_LOYALTY_TEXT_DOMAIN)
			));
		}

		// Process redemption using shared service
		$result = WPGL_Points_Core::process_redemption($user->ID, $redeem_id);

		// Handle errors
		if (is_wp_error($result)) {
			wp_send_json_error(array(
				'message' => $result->get_error_message()
			));
		}

		// Return success
		/** @disregard */
		wp_send_json_success(array(
			'message' => __('Points redeemed successfully! Your coupon code is: ', WPGENS_LOYALTY_TEXT_DOMAIN) . $result['coupon_code'],
			'coupon_code' => $result['coupon_code'],
			'amount' => $result['amount'],
			'expires' => $result['expires'],
			'points' => $result['points_deducted']
		));
	}


	/**
	 * Get user's redeemed coupons.
	 * Queries by WooCommerce email restriction (customer_email) rather than
	 * custom _loyalty_user_id meta — works for both guest and registered users.
	 */
	public function get_user_redeemed_coupons()
	{
		$user = wp_get_current_user();
		if (!$user || !$user->user_email) {
			return array();
		}

		$args = array(
			'posts_per_page' => -1,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'post_type'      => 'shop_coupon',
			'post_status'    => 'publish',
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => '_loyalty_reward',
					'value'   => '1',
					'compare' => '='
				),
				array(
					'key'     => 'customer_email',
					'value'   => strtolower($user->user_email),
					'compare' => 'LIKE'
				)
			)
		);

		$coupons = get_posts($args);
		$formatted_coupons = array();

		foreach ($coupons as $coupon) {

			/** @disregard */
			$wc_coupon = new WC_Coupon($coupon->ID);

			// Check if coupon is fully used (compare usage count against usage limit)
			$usage_count = $wc_coupon->get_usage_count();
			$usage_limit = $wc_coupon->get_usage_limit();
			// If usage_limit is 0 or empty, it's unlimited - never "used"
			// Otherwise, it's "used" when usage_count >= usage_limit
			$is_used = $usage_limit > 0 && $usage_count >= $usage_limit;

			$formatted_coupons[] = array(
				'code' => $wc_coupon->get_code(),
				'amount' => $wc_coupon->get_amount(),
				'type' => $wc_coupon->get_discount_type(),
				'description' => $wc_coupon->get_description(),
				'expires' => $wc_coupon->get_date_expires() ? $wc_coupon->get_date_expires()->date('Y-m-d') : null,
				'used' => $is_used,
				'usage_count' => $usage_count,
				'usage_limit' => $usage_limit,
				'source' => $wc_coupon->get_meta('_loyalty_source') ?: 'points',
			);
		}

		return $formatted_coupons;
	}
}

new WPGL_Points_Redeem();