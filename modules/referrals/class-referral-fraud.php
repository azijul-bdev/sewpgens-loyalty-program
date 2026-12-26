<?php

/**
 * Referral Fraud Detection
 * Handles all fraud detection logic for referrals
 */
class WPGL_Referral_Fraud
{
	/**
	 * Check if referral is fraudulent based on system rules and enabled fraud detection rules
	 */
	public static function is_referral_fraudulent($referrer_id, $referral_code)
	{
		$customer_id = get_current_user_id();
		$customer_email = '';

		// Get customer email
		if ($customer_id) {
			$customer = get_userdata($customer_id);
			$customer_email = $customer ? $customer->user_email : '';
		}

		// --- System Rules (always enforced, cannot be turned off) ---

		// System Rule: Email cannot be identical to advocate
		if (self::check_identical_email($referrer_id, $customer_email)) {
			WPGL_Logger::debug('System rule blocked: customer email identical to advocate', [
				'referrer_id' => $referrer_id,
				'customer_id' => $customer_id,
			]);
			return true;
		}

		// System Rule: Reward friends only once (even if they are using different referral links)
		if ($customer_id && self::check_already_referred($customer_id, $referrer_id)) {
			WPGL_Logger::debug('System rule blocked: friend was already referred', [
				'referrer_id' => $referrer_id,
				'customer_id' => $customer_id,
			]);
			return true;
		}

		// Note: "Reward advocates only for new customers without previous orders" is NOT checked here.
		// That rule only skips the advocate reward at order completion time (in process_first_time_referral),
		// but the friend should still get their referral discount at checkout.

		// --- Configurable Rules (only when fraud detection is enabled) ---

		$settings = WPGL_Referrals_Core::get_settings();
		$fraud_settings = $settings['fraud'] ?? [];

		if (empty($fraud_settings['enableFraudDetection'])) {
			return false;
		}

		$customer_ip = self::get_client_ip();

		// Check same IP fraud
		if (!empty($fraud_settings['blockSameIP']) && self::check_same_ip_fraud($referrer_id, $customer_ip)) {
			return true;
		}

		// Check similar email fraud
		if (!empty($fraud_settings['blockSameEmail']) && self::check_same_email_fraud($referrer_id, $customer_email)) {
			return true;
		}

		// Check temp email fraud
		if (!empty($fraud_settings['blockTempEmail']) && self::check_temp_email_fraud($customer_email)) {
			return true;
		}

		// Check same device fraud
		if (!empty($fraud_settings['blockSameDevice']) && self::check_same_device_fraud($referrer_id)) {
			return true;
		}

		// Check minimum time requirement
		if (!empty($fraud_settings['requireMinimumTime']) && self::check_minimum_time_fraud($referrer_id, $fraud_settings['minimumTimeHours'] ?? 24)) {
			return true;
		}

		return false;
	}

	/**
	 * System Rule: Check if customer email is identical to advocate's email
	 * This is always enforced and cannot be turned off.
	 */
	private static function check_identical_email($referrer_id, $customer_email)
	{
		if (!$referrer_id || !$customer_email) {
			return false;
		}

		$referrer = get_userdata($referrer_id);
		if (!$referrer) {
			return false;
		}

		return strtolower($referrer->user_email) === strtolower($customer_email);
	}

	/**
	 * System Rule: Check if customer was already referred by someone else
	 * "Reward friends only once (even if they are using different referral links)"
	 */
	private static function check_already_referred($customer_id, $referrer_id)
	{
		$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
		return $existing_referrer && intval($existing_referrer) !== intval($referrer_id);
	}

	/**
	 * Check if referrer and customer have same IP address
	 */
	private static function check_same_ip_fraud($referrer_id, $customer_ip)
	{
		if (!$referrer_id || !$customer_ip) {
			return false;
		}

		// Get referrer's last known IP
		$referrer_ip = get_user_meta($referrer_id, '_sewpgens_last_ip', true);

		if (!$referrer_ip) {
			// Store current IP for referrer if not exists
			update_user_meta($referrer_id, '_sewpgens_last_ip', $customer_ip);
			return false;
		}

		return $referrer_ip === $customer_ip;
	}

	/**
	 * Check if customer email is similar to referrer's email (configurable rule)
	 * Note: Identical email check is handled by the system rule check_identical_email()
	 */
	private static function check_same_email_fraud($referrer_id, $customer_email)
	{
		if (!$referrer_id || !$customer_email) {
			return false;
		}

		$referrer = get_userdata($referrer_id);
		if (!$referrer) {
			return false;
		}

		return self::are_emails_similar($referrer->user_email, $customer_email);
	}

	/**
	 * Check if emails are similar
	 */
	private static function are_emails_similar($email1, $email2)
	{
		if (!$email1 || !$email2) {
			return false;
		}

		// Extract usernames and domains
		$parts1 = explode('@', $email1);
		$parts2 = explode('@', $email2);

		if (count($parts1) !== 2 || count($parts2) !== 2) {
			return false;
		}

		$username1 = $parts1[0];
		$username2 = $parts2[0];
		$domain1 = $parts1[1];
		$domain2 = $parts2[1];

		// Same domain check
		if ($domain1 === $domain2) {
			// Calculate similarity percentage
			$similarity = 0;
			similar_text($username1, $username2, $similarity);

			// Consider similar if >85% similar
			return $similarity > 85;
		}

		return false;
	}

	/**
	 * Check if email is from a temporary email service
	 */
	private static function check_temp_email_fraud($customer_email)
	{
		if (!$customer_email) {
			return false;
		}

		// Common temporary email domains
		$temp_domains = [
			'10minutemail.com', 'guerrillamail.com', 'mailinator.com',
			'tempmail.org', 'yopmail.com', 'throwaway.email',
			'temp-mail.org', 'fakemailgenerator.com', 'dispostable.com',
			'trashmail.com', 'getnada.com', 'maildrop.cc',
			'sharklasers.com', 'guerrillamailblock.com', 'pokemail.net',
			'spam4.me', 'bccto.me', 'mailnesia.com', 'mintemail.com',
			'emkei.cf', 'temp-mail.io', 'mohmal.com', 'emailondeck.com'
		];

		$domain = substr(strrchr($customer_email, '@'), 1);
		return in_array(strtolower($domain), $temp_domains);
	}

	/**
	 * Check if referrer and customer are using same device
	 */
	private static function check_same_device_fraud($referrer_id)
	{
		if (!$referrer_id) {
			return false;
		}

		$current_user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
		if (!$current_user_agent) {
			return false;
		}

		// Get referrer's last known user agent
		$referrer_user_agent = get_user_meta($referrer_id, '_sewpgens_last_user_agent', true);

		if (!$referrer_user_agent) {
			// Store current user agent for referrer if not exists
			update_user_meta($referrer_id, '_sewpgens_last_user_agent', $current_user_agent);
			return false;
		}

		// Simple user agent comparison - can be enhanced with more sophisticated fingerprinting
		return $referrer_user_agent === $current_user_agent;
	}

	/**
	 * Check if minimum time has passed since referral link was generated
	 */
	private static function check_minimum_time_fraud($referrer_id, $minimum_hours)
	{
		if (!$referrer_id || !$minimum_hours) {
			return false;
		}

		// Get when referral code was first used/generated
		$first_use_time = get_user_meta($referrer_id, '_sewpgens_referral_first_use', true);

		if (!$first_use_time) {
			// Store first use time
			update_user_meta($referrer_id, '_sewpgens_referral_first_use', time());
			return false;
		}

		$time_diff = time() - $first_use_time;
		$minimum_seconds = $minimum_hours * 3600;

		return $time_diff < $minimum_seconds;
	}

	/**
	 * Get client IP address
	 */
	private static function get_client_ip()
	{
		$ip_keys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR'];

		foreach ($ip_keys as $key) {
			if (array_key_exists($key, $_SERVER) === true) {
				foreach (explode(',', sanitize_text_field(wp_unslash($_SERVER[$key]))) as $ip) {
					$ip = trim($ip);
					if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
						return $ip;
					}
				}
			}
		}

		return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
	}
}