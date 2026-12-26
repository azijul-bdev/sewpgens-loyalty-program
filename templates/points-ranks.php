<?php

/**
 * Points Ranks Template
 */

if (!defined('ABSPATH')) {
	exit;
}

// Get all active ranks
$ranks = WPGL_Ranks_Database::get_ranks(true);

// Get user's current rank and progress
$user_id = get_current_user_id();
$rank_progress = null;
if ($user_id) {
	$rank_progress = WPGL_Ranks_Core::get_rank_progress($user_id);
}

// Sort ranks by milestone
if ($ranks) {
	usort($ranks, function ($a, $b) {
		return $a->milestone - $b->milestone;
	});
}

// Get rank settings for ranking system
$rank_settings = WPGL_Ranks_Core::get_settings();
$ranking_system = $rank_settings['rankingSystem'] ?? 'points';
$currency_symbol = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
?>

<div class="sewpgens-loyalty-listing" data-tab-content="ranks">
	<?php if (!empty($ranks)): ?>

		<?php if ($rank_progress && $rank_progress['next']): ?>
			<div class="sewpgens-loyalty-rank-progress">
				<h4><?php echo esc_html__('Progress to Next Rank', WPGENS_LOYALTY_TEXT_DOMAIN); ?></h4>
				<div class="sewpgens-loyalty-progress-info">
					<?php // translators: %s: name of the next rank ?>
					<span class="sewpgens-loyalty-next-rank"><?php echo esc_html(sprintf(__('Next: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $rank_progress['next']->name)); ?></span>
					<span class="sewpgens-loyalty-points-needed">
						<?php
						if ($ranking_system === 'revenue') {
							/* translators: %1$s: currency symbol, %2$s: formatted amount needed */
							echo esc_html(sprintf(__('%1$s%2$s more needed', WPGENS_LOYALTY_TEXT_DOMAIN), $currency_symbol, number_format($rank_progress['points_needed'])));
						} else {
							/* translators: %s: formatted points amount needed */
							echo esc_html(sprintf(__('%s more points needed', WPGENS_LOYALTY_TEXT_DOMAIN), number_format($rank_progress['points_needed'])));
						}
						?>
					</span>
				</div>
				<div class="sewpgens-loyalty-progress-bar">
					<div class="sewpgens-loyalty-progress-fill" style="width: <?php echo esc_attr($rank_progress['progress']); ?>%"></div>
				</div>
			</div>
		<?php endif; ?>

		<div class="sewpgens-loyalty-ranks-container">
			<?php foreach ($ranks as $rank): ?>
				<?php
				// Get rewards for this rank
				$rewards = WPGL_Ranks_Database::get_rank_rewards($rank->id, true);

				// Check if this is the user's current rank
				$is_current_rank = false;
				$is_achieved = false;

				if ($rank_progress && $rank_progress['current']) {
					$is_current_rank = (int)$rank_progress['current']->id === (int)$rank->id;
					// Mark all ranks up to and including the current rank as achieved
					// This handles manually assigned ranks where total may be lower than milestone
					$is_achieved = (int)$rank->milestone <= (int)$rank_progress['current']->milestone;
				}

				// Check for unclaimed rewards if user has achieved this rank
				$has_unclaimed_rewards = false;
				$claimed_reward_ids = [];
				if ($user_id && $is_achieved && !empty($rewards)) {
					$claimed_reward_ids = WPGL_Ranks_Database::get_claimed_rewards_for_rank($user_id, $rank->id);

					foreach ($rewards as $reward) {
						// Only check claimable rewards that have not been claimed
						if (in_array($reward->type, WPGL_Rank_Reward_Type::get_claimable_types()) && !in_array($reward->id, $claimed_reward_ids)) {
							$has_unclaimed_rewards = true;
							break;
						}
					}
				}
				?>

				<div class="sewpgens-loyalty-rank-card <?php echo $is_current_rank ? 'current-rank' : ''; ?> <?php echo $is_achieved ? 'achieved' : ''; ?>">
					<div class="sewpgens-loyalty-rank-header">
						<div class="sewpgens-loyalty-rank-badge">
							<?php if ($rank->badge_url): ?>
								<img src="<?php echo esc_url($rank->badge_url); ?>" alt="<?php echo esc_attr($rank->name); ?>" class="sewpgens-loyalty-rank-image" />
							<?php else: ?>
								<div class="sewpgens-loyalty-rank-icon">
									<?php if ($is_achieved): ?>
										<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-star-icon lucide-star"><path d="M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z"/></svg>
									<?php else: ?>
										<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-star-icon lucide-star"><path d="M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z"/></svg>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</div>

						<div class="sewpgens-loyalty-rank-info">
							<h3 class="sewpgens-loyalty-rank-title">
								<?php echo esc_html($rank->name); ?>
							</h3>

							<?php if ($is_current_rank): ?>
								<div class="sewpgens-loyalty-current-badge"><?php echo esc_html__('Current', WPGENS_LOYALTY_TEXT_DOMAIN); ?></div>
							<?php endif; ?>

							<div class="sewpgens-loyalty-rank-requirement">
								<?php if ($rank->milestone == 0): ?>
									<?php echo esc_html__('Starting rank', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
								<?php else: ?>
									<?php
									if ($ranking_system === 'revenue') {
										/* translators: %1$s: currency symbol, %2$s: formatted milestone amount */
										echo esc_html(sprintf(__('Spend %1$s%2$s', WPGENS_LOYALTY_TEXT_DOMAIN), $currency_symbol, number_format($rank->milestone)));
									} else {
										/* translators: %s: formatted milestone points amount */
										echo esc_html(sprintf(__('Earn %s points', WPGENS_LOYALTY_TEXT_DOMAIN), number_format($rank->milestone)));
									}
									?>
								<?php endif; ?>
							</div>
						</div>
					</div>

					<?php if (!empty($rewards)): ?>
						<div class="sewpgens-loyalty-rank-rewards">
							<h4 class="sewpgens-loyalty-rewards-title"><?php echo esc_html__('Rewards & Benefits', WPGENS_LOYALTY_TEXT_DOMAIN); ?></h4>
							<ul class="sewpgens-loyalty-rewards-list" data-rank-id="<?php echo esc_attr($rank->id); ?>">
								<?php foreach ($rewards as $reward): ?>
									<?php if ($reward->active): ?>
										<?php
										$is_reward_claimed = $user_id ? in_array($reward->id, $claimed_reward_ids) : false;
										?>
										<li class="sewpgens-loyalty-reward-item" data-reward-id="<?php echo esc_attr($reward->id); ?>">
											<div class="sewpgens-loyalty-reward-text">
												<span class="sewpgens-loyalty-reward-title"><?php echo esc_html($reward->title); ?></span>
												<?php
												// Parse meta for additional details
												$meta = $reward->meta ? json_decode($reward->meta, true) : null;
												if ($meta && isset($meta['description']) && !empty($meta['description'])) {
													echo '<span class="sewpgens-loyalty-reward-description">' . esc_html($meta['description']) . '</span>';
												}
												?>
											</div>
										</li>
									<?php endif; ?>
								<?php endforeach; ?>
							</ul>

							<?php if ($user_id && $is_achieved): ?>
								<div class="sewpgens-loyalty-claim-rewards-section">
									<?php if ($has_unclaimed_rewards): ?>
										<button class="sewpgens-loyalty-button sewpgens-loyalty-claim-rewards-btn"
												data-rank-id="<?php echo esc_attr($rank->id); ?>"
												data-nonce="<?php echo esc_attr(wp_create_nonce('sewpgens_claim_rank_rewards_' . $rank->id)); ?>">
											<?php echo esc_html__('Claim Rewards', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
										</button>
									<?php else: ?>
										<button class="sewpgens-loyalty-button sewpgens-loyalty-claim-rewards-btn claimed" disabled>
											<?php echo esc_html__('Claimed', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
										</button>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</div>
					<?php else: ?>
						<div class="sewpgens-loyalty-rank-rewards">
							<p class="sewpgens-loyalty-no-rewards"><?php echo esc_html__('No special rewards for this rank yet.', WPGENS_LOYALTY_TEXT_DOMAIN); ?></p>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>

	<?php else: ?>
		<div class="sewpgens-loyalty-no-ranks">
			<p><?php echo esc_html__('No ranks are currently available.', WPGENS_LOYALTY_TEXT_DOMAIN); ?></p>
		</div>
	<?php endif; ?>
</div>