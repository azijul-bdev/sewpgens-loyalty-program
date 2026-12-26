<?php

/**
 * Service class for creating and managing coupons.
 */
class WPGL_Coupon_Service
{
	/**
	 * Create a WooCommerce coupon with loyalty-specific meta.
	 *
	 * @param array $args Coupon arguments.
	 * @return WC_Coupon|WP_Error
	 */
	public static function create_coupon($args)
	{
		if (!class_exists('WC_Coupon')) {
			return new WP_Error('woocommerce_not_active', __('WooCommerce is not active.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		$defaults = [
			'code' => '',
			'description' => '',
			'discount_type' => WPGL_Coupon_Type::CART_DISCOUNT,
			'amount' => 0,
			'free_shipping' => false,
			'usage_limit' => 1, // null for unlimited
			'usage_limit_per_user' => 1, // null for unlimited
			'user_id' => 0,
			'email' => '',
			'date_expires' => null,
			'minimum_amount' => null,
			'maximum_amount' => null,
			'individual_use' => true,
			'exclude_sale_items' => false,
			'product_ids' => [],
			'excluded_product_ids' => [],
			'product_categories' => [],
			'excluded_product_categories' => [],
			'loyalty_meta' => [],
			'prefix' => '', // Add prefix as a top-level argument
			'limit_usage_to_x_items' => null,
		];

		$args = wp_parse_args($args, $defaults);

		$coupon_email = '';
		$user = get_user_by('id', $args['user_id']);
		if ($user) {
			$coupon_email = $user->user_email;
		} elseif (!empty($args['email']) && is_email($args['email'])) {
			$coupon_email = $args['email'];
		} else {
			return new WP_Error('invalid_user', __('Invalid user or email for coupon creation.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		// Generate a unique code if not provided
		$code = !empty($args['code']) ? $args['code'] : self::generate_unique_coupon_code($args['prefix']);

		/** @disregard */
		$coupon = new WC_Coupon();
		$coupon->set_code($code);
		$coupon->set_description($args['description']);
		$coupon->set_discount_type($args['discount_type']);
		$coupon->set_amount($args['amount']);
		$coupon->set_free_shipping($args['free_shipping']);
		// Only set usage limits if they are not null (null = unlimited)
		if ($args['usage_limit'] !== null) {
			$coupon->set_usage_limit($args['usage_limit']);
		}
		if ($args['usage_limit_per_user'] !== null) {
			$coupon->set_usage_limit_per_user($args['usage_limit_per_user']);
		}
		$coupon->set_email_restrictions([$coupon_email]);
		$coupon->set_individual_use($args['individual_use']);
		$coupon->set_exclude_sale_items($args['exclude_sale_items']);

		if ($args['date_expires']) {
			$coupon->set_date_expires($args['date_expires']);
		}
		if ($args['minimum_amount']) {
			$coupon->set_minimum_amount($args['minimum_amount']);
		}
		if ($args['maximum_amount']) {
			$coupon->set_maximum_amount($args['maximum_amount']);
		}
		if (!empty($args['product_ids'])) {
			$coupon->set_product_ids($args['product_ids']);
		}
		if (!empty($args['excluded_product_ids'])) {
			$coupon->set_excluded_product_ids($args['excluded_product_ids']);
		}
		if (!empty($args['product_categories'])) {
			$coupon->set_product_categories($args['product_categories']);
		}
		if (!empty($args['excluded_product_categories'])) {
			$coupon->set_excluded_product_categories($args['excluded_product_categories']);
		}
		if (!empty($args['limit_usage_to_x_items'])) {
			$coupon->set_limit_usage_to_x_items($args['limit_usage_to_x_items']);
		}

		$coupon->update_meta_data('_loyalty_reward', true);

		foreach ($args['loyalty_meta'] as $key => $value) {
			$coupon->update_meta_data($key, $value);
		}

		$coupon->save();

		return $coupon;
	}

	/**
	 * Generate a unique coupon code.
	 *
	 * @param string $prefix
	 * @return string
	 */
	public static function generate_unique_coupon_code($prefix = '')
	{
		// Get global prefix from settings if not provided
		if (empty($prefix)) {
			$settings = get_option(WPGL_Points_Settings::OPTION_POINTS_SETTINGS, '{}');
			$settings = json_decode($settings, true);
			$prefix = isset($settings['couponPrefix']) ? $settings['couponPrefix'] : 'loyalty';
		}

		if (function_exists('wc_unique_coupon_code')) {
			return wc_unique_coupon_code($prefix . '_');
		}

		return strtoupper($prefix . '_' . wp_generate_password(6, false));
	}
} 