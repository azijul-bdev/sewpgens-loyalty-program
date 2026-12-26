<?php

/**
 * Referral Codes Manager
 * Handles generation, retrieval, and management of user referral codes
 */
class WPGL_Referral_Codes
{
	const META_KEY = 'gens_referral_id';

	/**
	 * Generate a unique referral code for a user
	 */
	public static function generate_referral_code($user_id)
	{
		$user = get_user_by('id', $user_id);
		if (!$user) {
			return false;
		}

		// Keep generating until we find a unique code
		do {
			$code = self::generate_random_code($user);
		} while (self::code_exists($code));

		update_user_meta($user_id, self::META_KEY, $code);

		WPGL_Logger::debug('Referral code generated', [
			'user_id' => $user_id,
			'code' => $code
		]);

		return apply_filters('sewpgens_raf_code', $code);
	}

	/**
	 * Generate a random referral code
	 */
	private static function generate_random_code($user)
	{
		return strtoupper(substr($user->user_login, 0, 4) . substr(md5($user->ID . time() . wp_rand()), 0, 6));
	}

	/**
	 * Get user's referral code
	 */
	public static function get_user_referral_code($user_id)
	{
		$code = get_user_meta($user_id, self::META_KEY, true);
		if (!$code) {
			// For existing users without codes, generate one
			$code = self::generate_referral_code($user_id);
		}
		return $code;
	}

	/**
	 * Find user by referral code
	 */
	public static function get_user_by_referral_code($referral_code)
	{
		// Don't match empty or whitespace-only codes
		if (empty($referral_code) || trim($referral_code) === '') {
			return false;
		}

		$users = get_users(array(
			'meta_key' => self::META_KEY,
			'meta_value' => $referral_code,
			'fields' => 'ID'
		));

		return !empty($users) ? $users[0] : false;
	}

	/**
	 * Check if referral code exists
	 */
	public static function code_exists($referral_code)
	{
		return self::get_user_by_referral_code($referral_code) !== false;
	}

	/**
	 * Delete user's referral code
	 */
	public static function delete_user_referral_code($user_id)
	{
		return delete_user_meta($user_id, self::META_KEY);
	}

	/**
	 * Regenerate user's referral code
	 */
	public static function regenerate_user_referral_code($user_id)
	{
		self::delete_user_referral_code($user_id);
		return self::generate_referral_code($user_id);
	}

	/**
	 * Get all users with referral codes
	 */
	public static function get_users_with_codes()
	{
		return get_users(array(
			'meta_key' => self::META_KEY,
			'fields' => 'ID'
		));
	}

	/**
	 * Validate referral code format
	 */
	public static function is_valid_code_format($code)
	{
		// Check if code is alphanumeric and proper length
		return preg_match('/^[A-Z0-9]{6,12}$/', $code);
	}
}