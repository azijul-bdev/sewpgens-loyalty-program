<?php

/**
 * Points Rewards Template
 */

if (!defined('ABSPATH')) {
	exit;
}

// Get user's redeemed coupons
$points_redeem = new WPGL_Points_Redeem();
$user = wp_get_current_user();
$available_rewards = $user->ID ? $points_redeem->get_user_redeemed_coupons() : array();

// If no redeemed coupons, return early
if (empty($available_rewards)) {
	return;
}
?>

<div class="sewpgens-loyalty-listing-inner rewards-listing">
	<ul class="sewpgens-loyalty-listing-redeem" data-tab-content="rewards">
		<?php foreach ($available_rewards as $coupon): ?>
			<li data-source="<?php echo esc_attr($coupon['source'] ?? 'points'); ?>">
				<div class="sewpgens-loyalty-listing-redeem-info">
					<div class="sewpgens-loyalty-reward-icon">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1"
							stroke="currentColor">
							<path stroke-linecap="round" stroke-linejoin="round"
								d="M16.5 6v.75m0 3v.75m0 3v.75m0 3V18m-9-5.25h5.25M7.5 15h3M3.375 5.25c-.621 0-1.125.504-1.125 1.125v3.026a2.999 2.999 0 010 5.198v3.026c0 .621.504 1.125 1.125 1.125h17.25c.621 0 1.125-.504 1.125-1.125v-3.026a2.999 2.999 0 010-5.198V6.375c0-.621-.504-1.125-1.125-1.125H3.375z">
							</path>
						</svg>
					</div>
					<div>
						<div class="sewpgens-loyalty-listing-title">
							<?php
							$description = isset($coupon['description']) ? $coupon['description'] : '';
							$prefixes = [
								sprintf(__('Loyalty reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), ''),
								sprintf(__('Referral reward: %s', WPGENS_LOYALTY_TEXT_DOMAIN), ''),
								'Loyalty reward: ',
								'Referral reward: ',
							];
							$description = str_replace($prefixes, '', $description);
							echo esc_html($description);
							?>
						</div>
						<div class="sewpgens-loyalty-listing-cost">
							<?php if (isset($coupon['amount']) && $coupon['amount']): ?>
								<span class="sewpgens-loyalty-reward-amount">
									<?php
									if (isset($coupon['type']) && $coupon['type'] === 'percent') {
										echo esc_html($coupon['amount']) . '%';
									} else {
										echo wp_kses_post(wc_price($coupon['amount']));
									}
									?> <?php echo esc_html__('off coupon', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
								</span>
							<?php endif; ?>
							<?php if (isset($coupon['expires']) && $coupon['expires']): ?>
								<span class="sewpgens-loyalty-reward-expiry">
									<?php
									/* translators: %s: Formatted expiration date */
									echo esc_html(sprintf(__('Expires: %s', WPGENS_LOYALTY_TEXT_DOMAIN), date_i18n(get_option('date_format'), strtotime($coupon['expires']))));
									?>
								</span>
							<?php endif; ?>
						</div>
					</div>
				</div>
				<?php if (isset($coupon['used']) && !$coupon['used']): ?>
					<button class="sewpgens-loyalty-button coupon-code available"
						data-coupon="<?php echo esc_attr($coupon['code']); ?>">
						<?php echo esc_html($coupon['code']); ?>
					</button>
				<?php else: ?>
					<span class="sewpgens-loyalty-button used">
						<?php echo esc_html__('Used', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
					</span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</div>