<?php
/**
 * Central settings definitions for the referrals system
 */
class WPGL_Referrals_Settings
{
	const OPTION_REFERRALS_SETTINGS = 'sewpgens_loyalty_referrals_settings';
	const OPTION_REFERRALS_DB_VERSION = 'sewpgens_loyalty_referrals_db_version';
	const OPTION_PROGRAM_ACTIVE = 'sewpgens_loyalty_referrals_program_active';
	const OPTION_ADVOCATE_REWARD = 'sewpgens_loyalty_referrals_advocate_reward';
	const OPTION_FRIEND_REWARD = 'sewpgens_loyalty_referrals_friend_reward';

	public static function get_default_settings()
	{
		return [
			'general' => [
				'enableReferralCodes' => false,
				'hideReferralLink' => false,
				'noOrdersText' => '',
				'referralDescription' => 'For each friend you invite, we will send you a coupon code worth $20 that you can use to purchase or get a discount on any product on our site. Get started now, by sharing your referral link with your friends.',
				'cookieTime' => 0,
				'minimumReferralOrder' => 0,
				'deleteCookieAfterPurchase' => false,
				'referralFormat' => 'link', // 'link' or 'code'
			],
			'social' => [
				'enableSocialSharing' => false,
				'facebookShare' => false,
				'twitterShare' => false,
				'emailShare' => false,
				'whatsappShare' => false,
				'linkedinShare' => false,
				'copyLink' => false,
			],
			'landing' => [
				'enableLandingPage' => false,
				'landingPageTitle' => 'Refer a Friend',
				'landingPageDescription' => 'Share your referral link with friends and earn rewards when they make a purchase.',
				'landingPageUrl' => '',
			],
			'fraud' => [
				'enableFraudDetection' => false,
				'blockSameIP' => false,
				'blockSameDevice' => false,
				'blockSameEmail' => false,
				'blockTempEmail' => false,
				'requireMinimumTime' => false,
				'minimumTimeHours' => 24,
			],
			'wooSubscription' => [
				'enableIntegration' => false,
				'applyAllCoupons' => false,
				'excludeShipping' => false,
				'enablePartialCoupon' => false,
			],
		];
	}

	public static function get_default_advocate_reward()
	{
		return [
			'active' => '0',
			'type' => 'order_based',
			'settings' => [
				'rewardType' => 'percent',
				'amount' => 0,
				'minimumSpent' => 0,
				'limitUsageToXItems' => 0,
				'freeShipping' => false,
				'usageLimit' => 1,
				'prefix' => '',
				'includeProducts' => [],
				'excludeProducts' => [],
				'includeCategories' => [],
				'excludeCategories' => [],
			],
		];
	}

	public static function get_default_friend_reward()
	{
		return [
			'active' => '0',
			'type' => 'first_purchase',
			'settings' => [
				'rewardType' => 'percent',
				'amount' => 0,
				'minimumSpent' => 0,
				'limitUsageToXItems' => 0,
				'freeShipping' => false,
				'usageLimit' => 1,
				'prefix' => '',
				'includeProducts' => [],
				'excludeProducts' => [],
				'includeCategories' => [],
				'excludeCategories' => [],
			],
		];
	}

	/**
	 * Initialize default settings on plugin activation
	 */
	public static function init_default_settings()
	{
		$settings = get_option(self::OPTION_REFERRALS_SETTINGS, false);
		if ($settings === false) {
			$default_settings = self::get_default_settings();
			update_option(self::OPTION_REFERRALS_SETTINGS, wp_json_encode($default_settings));
		}

		$advocate_reward = get_option(self::OPTION_ADVOCATE_REWARD, false);
		if ($advocate_reward === false) {
			$default_advocate = self::get_default_advocate_reward();
			update_option(self::OPTION_ADVOCATE_REWARD, wp_json_encode($default_advocate));
		}

		$friend_reward = get_option(self::OPTION_FRIEND_REWARD, false);
		if ($friend_reward === false) {
			$default_friend = self::get_default_friend_reward();
			update_option(self::OPTION_FRIEND_REWARD, wp_json_encode($default_friend));
		}
	}
}