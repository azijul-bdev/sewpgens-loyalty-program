<?php

/**
 * Handles the processing and issuing of rank rewards when users reach new ranks
 */
class WPGL_Ranks_Rewards_Processor
{
	/**
	 * Process rank rewards for a user when they reach a new rank
	 *
	 * @param int $user_id User ID
	 * @param object $rank The rank object
	 * @param object|null $previous_rank The previous rank object (if any)
	 */
	public static function process_rank_rewards($user_id, $rank, $previous_rank = null)
	{
		if (!$user_id || !$rank) {
			return [];
		}

		// Skip if rank is not active
		if (!$rank->active) {
			return [];
		}

		// Get active rewards for this rank
		$rewards = WPGL_Ranks_Database::get_rank_rewards($rank->id, true);

		if (empty($rewards)) {
			return [];
		}

		$issued_rewards = [];
		foreach ($rewards as $reward) {
			// Skip already-claimed rewards to prevent duplicates if this function
			// is triggered multiple times for the same rank promotion
			if (WPGL_Ranks_Database::is_reward_claimed($user_id, $reward->id)) {
				WPGL_Logger::debug('Rank reward already claimed, skipping', [
					'user_id'   => $user_id,
					'reward_id' => $reward->id,
					'rank'      => $rank->name,
				]);
				continue;
			}
			$result = self::issue_reward($user_id, $reward, $rank);
			if ($result) {
				$issued_rewards[] = $result;
			}
		}

		return $issued_rewards;
	}

	/**
	 * Issue a specific reward to a user
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param object $rank Rank object
	 */
	public static function issue_reward($user_id, $reward, $rank)
	{
		$meta = json_decode($reward->meta, true) ?? [];

		WPGL_Logger::debug('Issuing reward', [
			'user_id' => $user_id,
			'reward_id' => $reward->id,
			'reward_type' => $reward->type,
			'reward_title' => $reward->title,
			'parsed_meta' => $meta
		]);

		switch ($reward->type) {
			case WPGL_Rank_Reward_Type::POINTS:
				return self::issue_points_reward($user_id, $reward, $meta, $rank);

			case WPGL_Rank_Reward_Type::DISCOUNT:
				return self::issue_discount_reward($user_id, $reward, $meta, $rank);

			case WPGL_Rank_Reward_Type::SHIPPING:
				return self::issue_shipping_reward($user_id, $reward, $meta, $rank);

			case WPGL_Rank_Reward_Type::MULTIPLIER:
				// Multipliers are passive - no issuing needed, just log
				self::log_reward_issued($user_id, $reward, $rank, 'Multiplier activated');
				break;

			case WPGL_Rank_Reward_Type::MANUAL:
				// Manual rewards are handled outside the system - just log
				self::log_reward_issued($user_id, $reward, $rank, 'Manual reward noted');
				break;
		}

		return null;
	}

	/**
	 * Issue points reward
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param array $meta Reward meta data
	 * @param object $rank Rank object
	 */
	private static function issue_points_reward($user_id, $reward, $meta, $rank)
	{
		$points = intval($meta['amount'] ?? 0);

		if ($points <= 0) {
			return;
		}

		// Apply points multiplier from user's current rank
		$multiplier = self::get_user_points_multiplier($user_id);
		$final_points = round($points * $multiplier);

		// Award points using the points system
		do_action(
			'sewpgens_loyalty_update_points',
			$user_id,
			$final_points,
			WPGL_Points_Activity_Type::EARN,
			WPGL_Points_Source_Type::MANUAL,
			$rank->id,
			sprintf('Rank reward: %s (reached %s rank)%s', $reward->title, $rank->name,
				$multiplier > 1 ? sprintf(' [%dx multiplier applied]', $multiplier) : '')
		);

		self::log_reward_issued($user_id, $reward, $rank, sprintf('%d points awarded%s',
			$final_points, $multiplier > 1 ? sprintf(' (base: %d, multiplier: %sx)', $points, $multiplier) : ''));

		return ['type' => 'points', 'title' => $reward->title, 'points' => $final_points];
	}

	/**
	 * Issue discount reward (create coupon)
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param array $meta Reward meta data
	 * @param object $rank Rank object
	 */
	private static function issue_discount_reward($user_id, $reward, $meta, $rank)
	{
		$user = get_user_by('id', $user_id);
		if (!$user) {
			return;
		}

		// Handle usage limit - default to 1 (one-time use), 0 means unlimited
		$usage_limit = isset($meta['usageLimit']) ? intval($meta['usageLimit']) : 1;
		if ($usage_limit === 0) {
			// 0 means unlimited - use a high number
			$usage_limit = null;
		}

		$coupon_args = [
			/* translators: %s: title of the rank reward */
			'description' => sprintf(__('Rank reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $reward->title),
			'discount_type' => $meta['rewardType'] ?? WPGL_Coupon_Type::CART_DISCOUNT,
			'amount' => floatval($meta['amount'] ?? 0),
			'user_id' => $user_id,
			'date_expires' => !empty($meta['duration']) ? strtotime('+' . intval($meta['duration']) . ' days') : null,
			'minimum_amount' => !empty($meta['minimumSpent']) ? floatval($meta['minimumSpent']) : null,
			'free_shipping' => !empty($meta['freeShipping']),
			'product_ids' => !empty($meta['includeProducts']) ? wp_list_pluck($meta['includeProducts'], 'value') : [],
			'excluded_product_ids' => !empty($meta['excludeProducts']) ? wp_list_pluck($meta['excludeProducts'], 'value') : [],
			'product_categories' => !empty($meta['includeCategories']) ? wp_list_pluck($meta['includeCategories'], 'value') : [],
			'excluded_product_categories' => !empty($meta['excludeCategories']) ? wp_list_pluck($meta['excludeCategories'], 'value') : [],
			'prefix' => $meta['prefix'] ?? '',
			'limit_usage_to_x_items' => !empty($meta['limitUsageToXItems']) ? intval($meta['limitUsageToXItems']) : null,
			'usage_limit' => $usage_limit,
			'usage_limit_per_user' => $usage_limit,
			'loyalty_meta' => [
				'_loyalty_source' => 'rank',
				'_loyalty_rank_id' => $rank->id,
			],
		];

		$coupon = WPGL_Coupon_Service::create_coupon($coupon_args);

		if (is_wp_error($coupon)) {
			WPGL_Logger::debug('Failed to create rank discount coupon', [
				'error' => $coupon->get_error_message(),
				'user_id' => $user_id,
				'reward_id' => $reward->id,
			]);
			return;
		}

		/** @var WC_Coupon $coupon */
		// Store coupon ID and code for linking purposes
		$reward_data = [
			'title' => $reward->title,
			'type' => $reward->type,
			'meta' => $meta,
			'coupon_id' => $coupon->get_id(),
			'coupon_code' => $coupon->get_code(),
			'issued_message' => sprintf('Coupon created: %s', $coupon->get_code())
		];

		self::log_reward_issued($user_id, $reward, $rank, sprintf('Coupon created: %s', $coupon->get_code()), $reward_data);

		// Send notification email if enabled
		self::send_reward_notification($user_id, $reward, $rank, [
			'coupon_code' => $coupon->get_code(),
			'type' => 'discount'
		]);

		return ['type' => 'discount', 'title' => $reward->title, 'coupon_code' => $coupon->get_code()];
	}

	/**
	 * Issue free shipping reward
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param array $meta Reward meta data
	 * @param object $rank Rank object
	 */
	private static function issue_shipping_reward($user_id, $reward, $meta, $rank)
	{
		$user = get_user_by('id', $user_id);
		if (!$user) {
			return;
		}

		$coupon_args = [
			/* translators: %s: title of the rank reward */
			'description' => sprintf(__('Rank reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $reward->title),
			'discount_type' => WPGL_Coupon_Type::CART_DISCOUNT,
			'amount' => 0,
			'free_shipping' => true,
			'user_id' => $user_id,
			'prefix' => $meta['prefix'] ?? '',
			'loyalty_meta' => [
				'_loyalty_source' => 'rank',
				'_loyalty_rank_id' => $rank->id,
			],
		];

		if (!empty($meta['rewardType']) && $meta['rewardType'] === 'order') {
			// Use usageLimit (new) with fallback to numUses (legacy) for backwards compatibility
			$usage_limit = isset($meta['usageLimit']) ? intval($meta['usageLimit']) : intval($meta['numUses'] ?? 1);
			// 0 means unlimited
			if ($usage_limit === 0) {
				$coupon_args['usage_limit'] = null;
				$coupon_args['usage_limit_per_user'] = null;
			} else {
				$coupon_args['usage_limit'] = $usage_limit;
				$coupon_args['usage_limit_per_user'] = $usage_limit;
			}
		} else {
			$coupon_args['usage_limit_per_user'] = 999;
		}

		if (!empty($meta['rewardType']) && $meta['rewardType'] === 'duration' && !empty($meta['duration'])) {
			$coupon_args['date_expires'] = strtotime('+' . intval($meta['duration']) . ' days');
		}

		$coupon = WPGL_Coupon_Service::create_coupon($coupon_args);

		if (is_wp_error($coupon)) {
			WPGL_Logger::debug('Failed to create rank shipping coupon', [
				'error' => $coupon->get_error_message(),
				'user_id' => $user_id,
				'reward_id' => $reward->id,
			]);
			return;
		}

		/** @var WC_Coupon $coupon */
		// Store coupon ID and code for linking purposes
		$reward_data = [
			'title' => $reward->title,
			'type' => $reward->type,
			'meta' => $meta,
			'coupon_id' => $coupon->get_id(),
			'coupon_code' => $coupon->get_code(),
			'issued_message' => sprintf('Free shipping coupon created: %s', $coupon->get_code())
		];

		self::log_reward_issued($user_id, $reward, $rank, sprintf('Free shipping coupon created: %s', $coupon->get_code()), $reward_data);

		// Send notification email if enabled
		self::send_reward_notification($user_id, $reward, $rank, [
			'coupon_code' => $coupon->get_code(),
			'type' => 'shipping'
		]);

		return ['type' => 'shipping', 'title' => $reward->title, 'coupon_code' => $coupon->get_code()];
	}

	/**
	 * Log reward issued and mark as claimed in database
	 * This is the single place for tracking both automatic and manual reward claims
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param object $rank Rank object
	 * @param string $message Log message
	 * @param array|null $custom_reward_data Custom reward data to store (optional)
	 */
	private static function log_reward_issued($user_id, $reward, $rank, $message, $custom_reward_data = null)
	{
		// Log to debug logs
		WPGL_Logger::debug('Rank Reward Issued', [
			'user_id' => $user_id,
			'rank_name' => $rank->name,
			'reward_title' => $reward->title,
			'message' => $message
		]);

		// Mark as claimed in database for trackable reward types
		// Manual rewards are excluded — they're fulfilled outside the system and we don't know when they're actually delivered
		$trackable_types = array_merge(WPGL_Rank_Reward_Type::get_claimable_types(), [WPGL_Rank_Reward_Type::MULTIPLIER]);
		if (in_array($reward->type, $trackable_types)) {
			// Use custom reward data if provided, otherwise build default data
			$reward_data_to_store = $custom_reward_data ?: [
				'title' => $reward->title,
				'type' => $reward->type,
				'meta' => $reward->meta ? json_decode($reward->meta, true) : null,
				'issued_message' => $message
			];

			$result = WPGL_Ranks_Database::mark_reward_claimed(
				$user_id,
				$rank->id,
				$reward->id,
				$reward_data_to_store
			);

			if ($result === false) {
				WPGL_Logger::debug('WARNING: Failed to mark reward as claimed in database', [
					'user_id' => $user_id,
					'rank_id' => $rank->id,
					'reward_id' => $reward->id,
					'reward_title' => $reward->title
				]);
			}
		}

		// Fire action for other integrations
		do_action('sewpgens_loyalty_rank_reward_issued', $user_id, $reward, $rank, $message);
	}

	/**
	 * Send reward notification email
	 *
	 * @param int $user_id User ID
	 * @param object $reward Reward object
	 * @param object $rank Rank object
	 * @param array $data Additional data
	 */
	private static function send_reward_notification($user_id, $reward, $rank, $data = [])
	{
		// TODO: Integrate with email system if enabled
		// This would send an email to the user notifying them of their new reward

		$user = get_user_by('id', $user_id);
		if (!$user) {
			return;
		}

		// For now, just trigger action for other plugins/integrations
		do_action('sewpgens_loyalty_rank_reward_notification', $user_id, $reward, $rank, $data);
	}

	/**
	 * Get user's active multiplier from their current rank
	 *
	 * @param int $user_id User ID
	 * @return float Multiplier value (1.0 = no multiplier)
	 */
	public static function get_user_points_multiplier($user_id)
	{
		$current_rank = WPGL_Ranks_Core::get_user_rank($user_id);

		if (!$current_rank) {
			return 1.0;
		}

		$rewards = WPGL_Ranks_Database::get_rank_rewards($current_rank->id, true);

		foreach ($rewards as $reward) {
			if ($reward->type === WPGL_Rank_Reward_Type::MULTIPLIER) {
				$meta = json_decode($reward->meta, true) ?? [];
				return floatval($meta['multiplier'] ?? 1.0);
			}
		}

		return 1.0;
	}
}