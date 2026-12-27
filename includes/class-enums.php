<?php

/**
 * Points activity types enum
 */
class WPGL_Points_Activity_Type
{
	const EARN = 'EARN';
	const EXPIRE = 'EXPIRE';
	const DEDUCT = 'DEDUCT';
}

/**
 * Points source types enum
 */
class WPGL_Points_Source_Type
{
	// Order related
	const PLACE_ORDER = 'PLACE_ORDER';
	const ORDER_DISCOUNT = 'ORDER_DISCOUNT';
	const ORDER_CANCELLED = 'ORDER_CANCELLED';
	const ORDER_REFUNDED = 'ORDER_REFUNDED';
	const REWARD_CLAIMED = 'REWARD_CLAIMED';

	// Social actions
	const FACEBOOK_LIKE = 'FACEBOOK_LIKE';
	const TWITTER_FOLLOW = 'TWITTER_FOLLOW';
	const INSTAGRAM_LIKE = 'INSTAGRAM_LIKE';
	const TIKTOK_LIKE = 'TIKTOK_LIKE';
	const TELEGRAM_JOIN = 'TELEGRAM_JOIN';

	// Other actions
	const REGISTRATION = 'REGISTRATION';
	const PRODUCT_REVIEW = 'PRODUCT_REVIEW';
	const BIRTHDAY = 'BIRTHDAY';
	const REFER_FRIEND = 'REFER_FRIEND';
	const MEMBERSHIP = 'MEMBERSHIP';
	const IMPORT = 'IMPORT';
	const MANUAL = 'MANUAL';
	const POINTS_EXPIRED = 'POINTS_EXPIRED';
}

/**
 * Rank reward types enum
 */
class WPGL_Rank_Reward_Type
{
	const POINTS = 'points';
	const DISCOUNT = 'discount';
	const SHIPPING = 'shipping';
	const MULTIPLIER = 'multiplier';
	const MANUAL = 'manual';

	/**
	 * Returns an array of reward types that are claimable by the user.
	 *
	 * @return string[]
	 */
	public static function get_claimable_types()
	{
		return [
			self::POINTS,
			self::DISCOUNT,
			self::SHIPPING,
		];
	}
}

/**
 * WooCommerce coupon types enum
 */
class WPGL_Coupon_Type
{
	const PRODUCT_DISCOUNT = 'fixed_product';
	const CART_DISCOUNT = 'fixed_cart';
	const PERCENTAGE_DISCOUNT = 'percent';
	const PERCENTAGE_ORDER = 'order_percent';
	const FREE_SHIPPING = 'free_shipping';
}