<?php

/**
 * Emails Class
 *
 * @since     1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_Emails
{
	/**
	 * Option name for email settings
	 */
	const OPTION_NAME = 'sewpgens_loyalty_emails';

	/**
	 * Get default email settings
	 *
	 * @return array Default email settings
	 */
	public static function get_default_settings()
	{
		return array(
			'pointsExpiryWarning' => array(
				'subject' => 'Your loyalty points are about to expire!',
				'template' => "Hello {{user_name}},\n\nYour {{points_balance}} loyalty points at {{store_name}} will expire on {{expiry_date}} due to inactivity.\n\nTo prevent your points from expiring, simply earn or redeem points before the expiration date. Any activity in your account will reset the expiration date.\n\nAll of your points will expire if you have not earned or redeemed points for a continuous period of {{expiration_period}} days.\n\nVisit our store to use your points before they expire:\n{{store_url}}\n\nThank you for your loyalty!\n\n{{store_name}}",
				'buttonLabel' => 'Use My Points',
				'buttonLink' => '{{store_url}}',
				'logoUrl' => '',
				'imageUrl' => '',
				'logoWidth' => 200,
				'imageWidth' => 400,
				'title' => 'Your Points Are About To Expire',
				'primaryColor' => '#2563EB',
				'enabled' => true,
			),
			'rewardRedeemed' => array(
				'subject' => 'Your Reward Has Been Redeemed',
				'template' => "Hello {{user_name}},\n\nCongratulations! You have successfully redeemed your reward: {{reward_name}}.\n\nReward Details:\n- Reward: {{reward_name}}\n- Points Used: {{points_used}}\n- Redemption Date: {{redemption_date}}\n- Reward Code: {{reward_code}}\n\nYour current points balance is now {{points_balance}}.\n\nThank you for your loyalty!\n\n{{store_name}}",
				'buttonLabel' => 'View My Account',
				'buttonLink' => '{{account_url}}',
				'logoUrl' => '',
				'imageUrl' => '',
				'logoWidth' => 200,
				'imageWidth' => 400,
				'title' => 'Reward Redeemed Successfully',
				'primaryColor' => '#2563EB',
				'enabled' => true,
			),
			'rankAchieved' => array(
				'subject' => 'You unlocked a new rank at {{store_name}}!',
				'template' => "Hello {{user_name}},\n\nGreat news! You've just reached the {{rank_name}} rank at {{store_name}}.\n\nHere are the rewards you've unlocked:\n{{rank_rewards}}\n\nYour current points balance is {{points_balance}}.\n\nVisit your account to explore your new benefits:\n{{account_url}}\n\nKeep earning points to unlock even more rewards!\n\n{{store_name}}",
				'buttonLabel' => 'View My Rewards',
				'buttonLink' => '{{account_url}}',
				'logoUrl' => '',
				'imageUrl' => '',
				'logoWidth' => 200,
				'imageWidth' => 400,
				'title' => 'New Rank Unlocked',
				'primaryColor' => '#2563EB',
				'enabled' => true,
			),
			'referralInvite' => array(
				'subject' => '{{sender_name}} invited you to join {{store_name}}!',
				'template' => "Hello!\n\n{{sender_name}} has invited you to join {{store_name}} and earn rewards!\n\nUse this special link to get started:\n{{referral_link}}\n\nBy using this link, both you and {{sender_name}} will earn rewards when you make your first purchase.\n\nStart shopping now and enjoy exclusive benefits!\n\nBest regards,\n{{store_name}}",
				'buttonLabel' => 'Start Shopping',
				'buttonLink' => '{{referral_link}}',
				'logoUrl' => '',
				'imageUrl' => '',
				'logoWidth' => 200,
				'imageWidth' => 400,
				'title' => 'You\'ve Been Invited!',
				'primaryColor' => '#2563EB',
				'enabled' => true,
			),
		);
	}

	/**
	 * Get email settings.
	 *
	 * Integrations (e.g. WPML) can transform the settings via the
	 * `sewpgens_loyalty_email_settings` filter.
	 *
	 * @return array Email settings
	 */
	public static function get_settings()
	{
		$settings = get_option(self::OPTION_NAME, '');

		if (empty($settings)) {
			$settings = self::get_default_settings();
		} else {
			if (is_string($settings)) {
				$settings = json_decode($settings, true);
			}
			$settings = wp_parse_args($settings, self::get_default_settings());
		}

		return apply_filters('sewpgens_loyalty_email_settings', $settings);
	}

	/**
	 * Save email settings
	 *
	 * @param array $settings Email settings to save
	 * @return bool Whether the settings were saved successfully
	 */
	public static function save_settings($settings)
	{
		$defaults = self::get_default_settings();
		$settings = wp_parse_args($settings, $defaults);

		// Sanitize settings
		if (isset($settings['pointsExpiryWarning'])) {
			$settings['pointsExpiryWarning'] = self::sanitize_email_settings($settings['pointsExpiryWarning']);
		}

		if (isset($settings['rewardRedeemed'])) {
			$settings['rewardRedeemed'] = self::sanitize_email_settings($settings['rewardRedeemed']);
		}

		if (isset($settings['rankAchieved'])) {
			$settings['rankAchieved'] = self::sanitize_email_settings($settings['rankAchieved']);
		}

		if (isset($settings['referralInvite'])) {
			$settings['referralInvite'] = self::sanitize_email_settings($settings['referralInvite']);
		}

		// Get the current option value
		$current_option = get_option(self::OPTION_NAME, '');
		$new_value = wp_json_encode($settings);

		// If the values are identical, skip the update but still fire the
		// saved hook so integrations can re-sync (e.g. WPML string registration).
		if ($current_option === $new_value) {
			do_action('sewpgens_loyalty_emails_saved', $settings);
			return true;
		}

		$saved = update_option(self::OPTION_NAME, $new_value);
		do_action('sewpgens_loyalty_emails_saved', $settings);
		return $saved;
	}

	/**
	 * Sanitize email settings
	 *
	 * @param array $settings Email settings to sanitize
	 * @return array Sanitized email settings
	 */
	private static function sanitize_email_settings($settings)
	{
		$sanitized = array();

		if (isset($settings['subject'])) {
			$sanitized['subject'] = sanitize_text_field($settings['subject']);
		}

		if (isset($settings['template'])) {
			$sanitized['template'] = wp_kses_post($settings['template']);
		}

		if (isset($settings['buttonLabel'])) {
			$sanitized['buttonLabel'] = sanitize_text_field($settings['buttonLabel']);
		}

		if (isset($settings['buttonLink'])) {
			// Allow template placeholders like {{referral_link}}, {{store_url}}, {{account_url}}
			if (strpos($settings['buttonLink'], '{{') !== false) {
				$sanitized['buttonLink'] = sanitize_text_field($settings['buttonLink']);
			} else {
				$sanitized['buttonLink'] = esc_url_raw($settings['buttonLink']);
			}
		}

		if (isset($settings['logoUrl'])) {
			$sanitized['logoUrl'] = esc_url_raw($settings['logoUrl']);
		}

		if (isset($settings['imageUrl'])) {
			$sanitized['imageUrl'] = esc_url_raw($settings['imageUrl']);
		}

		if (isset($settings['logoWidth'])) {
			$sanitized['logoWidth'] = absint($settings['logoWidth']);
		}

		if (isset($settings['imageWidth'])) {
			$sanitized['imageWidth'] = absint($settings['imageWidth']);
		}

		if (isset($settings['title'])) {
			$sanitized['title'] = sanitize_text_field($settings['title']);
		}

		if (isset($settings['primaryColor'])) {
			$sanitized['primaryColor'] = sanitize_hex_color($settings['primaryColor']);
		}

		if (isset($settings['enabled'])) {
			$sanitized['enabled'] = (bool) $settings['enabled'];
		}

		return $sanitized;
	}

	/**
	 * Send reward redeemed email
	 *
	 * @param int $user_id User ID (0 for guests when email/name provided)
	 * @param string $reward_name Name of the redeemed reward
	 * @param int $points_used Points used for the reward
	 * @param string $reward_code Unique code for the reward (if applicable)
	 * @param int $points_balance Current points balance after redemption
	 * @param string $guest_email Optional guest email (used when user_id is 0)
	 * @param string $guest_name Optional guest name (used when user_id is 0)
	 * @return bool Whether the email was sent successfully
	 */
	public static function send_reward_redeemed_email($user_id, $reward_name, $points_used, $reward_code = '', $points_balance = 0, $guest_email = '', $guest_name = '')
	{
		do_action('sewpgens_loyalty_before_send_email', 'rewardRedeemed', (int) $user_id);
		try {
		$settings = self::get_settings();

		if (!isset($settings['rewardRedeemed'])) {
			return false;
		}

		$email_settings = $settings['rewardRedeemed'];

		// Check if email is enabled
		if (isset($email_settings['enabled']) && !$email_settings['enabled']) {
			return false;
		}

		// Resolve recipient email and name (registered user or guest)
		$user = $user_id ? get_userdata($user_id) : null;
		if ($user) {
			$recipient_email = $user->user_email;
			$recipient_name = $user->display_name;
		} elseif (!empty($guest_email) && is_email($guest_email)) {
			$recipient_email = $guest_email;
			$recipient_name = $guest_name ?: __('Customer', WPGENS_LOYALTY_TEXT_DOMAIN);
		} else {
			return false;
		}

		$data = array(
			'user_name' => $recipient_name,
			'reward_name' => $reward_name,
			'points_used' => $points_used,
			'redemption_date' => date_i18n(get_option('date_format')),
			'reward_code' => $reward_code,
			'points_balance' => $points_balance,
			'store_name' => get_bloginfo('name'),
			'store_url' => home_url(),
			'account_url' => home_url('/my-account/'),
		);

		return WPGL_HTML_Email::send_email($recipient_email, $email_settings, $data);
		} finally {
			do_action('sewpgens_loyalty_after_send_email', 'rewardRedeemed', (int) $user_id);
		}
	}

	/**
	 * Send rank achieved email
	 *
	 * @param int   $user_id User ID
	 * @param mixed $rank    Rank object for the achieved rank
	 * @return bool Whether the email was sent successfully
	 */
	public static function send_rank_achieved_email($user_id, $rank)
	{
		if (!$rank) {
			return false;
		}

		do_action('sewpgens_loyalty_before_send_email', 'rankAchieved', (int) $user_id);
		try {
		$settings = self::get_settings();

		if (!isset($settings['rankAchieved'])) {
			return false;
		}

		$email_settings = $settings['rankAchieved'];

		if (isset($email_settings['enabled']) && !$email_settings['enabled']) {
			return false;
		}

		$user = get_userdata($user_id);
		if (!$user) {
			return false;
		}

		$rank_rewards = self::get_rank_rewards_placeholder($rank->id);

		if (empty($rank_rewards)) {
			$rank_rewards = '- ' . __('No additional rewards have been configured for this rank yet.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		$data = array(
			'user_name' => $user->display_name,
			'store_name' => get_bloginfo('name'),
			'account_url' => home_url('/my-account/'),
			'rank_name' => isset($rank->name) ? $rank->name : '',
			'rank_rewards' => $rank_rewards,
			'points_balance' => WPGL_Database::get_user_points($user_id),
		);

		return WPGL_HTML_Email::send_email($user->user_email, $email_settings, $data);
		} finally {
			do_action('sewpgens_loyalty_after_send_email', 'rankAchieved', (int) $user_id);
		}
	}

	/**
	 * Send referral invite email
	 *
	 * @param string $email Email address to send invite to
	 * @param string $referral_code Referral code of the inviting user
	 * @param int $user_id ID of the user sending the invite
	 * @return bool Whether the email was sent successfully
	 */
	public static function send_referral_invite($email, $referral_code, $user_id)
	{
		// Validate email
		if (!is_email($email)) {
			return false;
		}

		// Use sender's language — invitee isn't a user yet, so sender's locale is the best signal.
		do_action('sewpgens_loyalty_before_send_email', 'referralInvite', (int) $user_id);
		try {
		// Get email settings
		$settings = self::get_settings();
		if (!isset($settings['referralInvite'])) {
			return false;
		}

		$email_settings = $settings['referralInvite'];

		// Check if email is enabled
		if (isset($email_settings['enabled']) && !$email_settings['enabled']) {
			return false;
		}

		// Get the user who is sending the invite
		$user = get_userdata($user_id);
		if (!$user) {
			return false;
		}

		// Create referral link with landing page URL from settings
		$referral_settings = WPGL_Referrals_Core::get_settings();
		$landing_page_url = !empty($referral_settings['landing']['landingPageUrl'])
			? trailingslashit($referral_settings['landing']['landingPageUrl'])
			: home_url();
		$referral_link = add_query_arg('raf', $referral_code, $landing_page_url);

		// Data to replace in the template
		$data = array(
			'sender_name' => $user->display_name,
			'sender_email' => $user->user_email,
			'referral_code' => $referral_code,
			'referral_link' => $referral_link,
			'store_name' => get_bloginfo('name'),
			'store_url' => home_url(),
		);

		// Send the email
		return WPGL_HTML_Email::send_email($email, $email_settings, $data);
		} finally {
			do_action('sewpgens_loyalty_after_send_email', 'referralInvite', (int) $user_id);
		}
	}

	/**
	 * Build placeholder string for rank rewards list
	 *
	 * @param int $rank_id Rank ID
	 * @return string
	 */
	private static function get_rank_rewards_placeholder($rank_id)
	{
		if (!class_exists('WPGL_Ranks_Database')) {
			return '';
		}

		$rewards = WPGL_Ranks_Database::get_rank_rewards($rank_id, true);

		if (empty($rewards)) {
			return '';
		}

		$lines = array();

		foreach ($rewards as $reward) {
			$title = isset($reward->title) ? wp_strip_all_tags($reward->title) : '';
			if (empty($title) && isset($reward->type)) {
				$title = ucfirst(str_replace('_', ' ', $reward->type));
			}

			if (!empty($title)) {
				$lines[] = '- ' . $title;
			}
		}

		return implode("\n", $lines);
	}
}