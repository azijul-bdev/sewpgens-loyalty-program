<?php

/**
 * Points Page Template
 */

if (!defined('ABSPATH')) {
	exit;
}

// Get block attributes
$block_attributes = isset($block_attributes) ? $block_attributes : array(
	'showPointsHistory' => true,
	'showEarningActions' => true,
	'showRedemption' => true
);

// Get branding settings (use defaults if Points program is not active)
$branding = class_exists('WPGL_Points_Core')
	? WPGL_Points_Core::get_branding()
	: WPGL_Points_Settings::get_default_branding();

// Get earning actions and check if any are enabled
$earning_actions = class_exists('WPGL_Points_Core')
	? WPGL_Points_Core::get_earning_actions()
	: [];
$has_enabled_earning_actions = !empty(array_filter($earning_actions, function ($action) {
	return isset($action['enabled']) && $action['enabled'];
}));

// Get redeem actions and check if any are enabled
$redeem_actions = class_exists('WPGL_Points_Core')
	? WPGL_Points_Core::get_redeem_actions()
	: [];
$has_enabled_redeems = !empty(array_filter($redeem_actions, function ($action) {
	return isset($action['enabled']) && $action['enabled'];
}));

// Check if modules are active
$points_active = class_exists('WPGL_Points_Core') && WPGL_Points_Core::is_active();
$referrals_active = class_exists('WPGL_Referrals_Core') && WPGL_Referrals_Core::is_active();
$ranks_active = class_exists('WPGL_Ranks_Core') && WPGL_Ranks_Core::is_active();

// Check if user is allowed (for restricting points-related features)
// Always call user_is_allowed() so the filter 'sewpgens_loyalty_user_can_participate' fires
$user_allowed_for_points = WPGL_Points_Roles::user_is_allowed(get_current_user_id());
// Get user's redeemed coupons (includes both points-redeemed and referral reward coupons)
$redeemed_coupons = [];
if (class_exists('WPGL_Points_Redeem')) {
	$points_redeem = new WPGL_Points_Redeem();
	$user = wp_get_current_user();
	$redeemed_coupons = $user->ID ? $points_redeem->get_user_redeemed_coupons() : array();
}
$has_rewards = !empty($redeemed_coupons);
$show_rewards_tab = $has_rewards && ($points_active && $user_allowed_for_points || $referrals_active);

// Dynamic CSS based on branding settings
?>
<style>
	:root {
		--branding-color: <?php echo esc_attr($branding['primary_color']); ?>;
		--branding-color-light: <?php echo esc_attr($branding['primary_color']) . '20'; ?>;
		--branding-color-bg: <?php echo esc_attr($branding['primary_color']) . '10'; ?>;
	}
</style>
<div class="sewpgens-loyalty-landing">
	<section id="lgPoints" class="sewpgens-loyalty-section">
		<div class="sewpgens-loyalty-container">
			<section class="sewpgens-loyalty-section-hero">
				<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1"
					stroke="currentColor">
					<path stroke-linecap="round" stroke-linejoin="round"
						d="M16.5 6v.75m0 3v.75m0 3v.75m0 3V18m-9-5.25h5.25M7.5 15h3M3.375 5.25c-.621 0-1.125.504-1.125 1.125v3.026a2.999 2.999 0 010 5.198v3.026c0 .621.504 1.125 1.125 1.125h17.25c.621 0 1.125-.504 1.125-1.125v-3.026a2.999 2.999 0 010-5.198V6.375c0-.621-.504-1.125-1.125-1.125H3.375z" />
				</svg>
				<h2 class="sewpgens-loyalty-section-title"><?php
					echo wp_kses_post(
						class_exists('WPGL_Points_Core')
							? WPGL_Points_Core::parse_branding_placeholders($branding['title'], null, true)
							: esc_html($branding['title'])
					);
				?></h2>
				<div class="sewpgens-loyalty-section-description">
					<p><?php echo esc_html($branding['subtitle']); ?></p>
				</div>
			</section>

			<div class="sewpgens-loyalty-listing">
				<div class="sewpgens-loyalty-tabs">
				<?php if ($block_attributes['showEarningActions'] && $has_enabled_earning_actions && $points_active && $user_allowed_for_points): ?>
					<span tabindex="0" class="tab-active" role="button"
						data-tab="earn"><?php echo esc_html__('Earn Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>

				<?php if ($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points): ?>
					<span tabindex="0"
						class="<?php echo !$block_attributes['showEarningActions'] || !$has_enabled_earning_actions || !$points_active || !$user_allowed_for_points ? 'tab-active' : ''; ?>"
						role="button"
						data-tab="redeem"><?php echo esc_html__('Redeem Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>

				<?php if ($show_rewards_tab): ?>
					<span tabindex="0"
						class="<?php echo ((!$block_attributes['showEarningActions'] || !$has_enabled_earning_actions || !$points_active || !$user_allowed_for_points) && !($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points)) ? 'tab-active' : ''; ?>"
						role="button"
						data-tab="rewards"><?php echo esc_html__('My Rewards', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>

				<?php if ($referrals_active): ?>
					<span tabindex="0"
							class="<?php echo ((!$block_attributes['showEarningActions'] || !$has_enabled_earning_actions || !$points_active || !$user_allowed_for_points) && !($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points) && !$show_rewards_tab) ? 'tab-active' : ''; ?>"
							role="button"
							data-tab="refer-a-friend"><?php echo esc_html__('Refer a Friend', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>

				<?php if ($ranks_active): ?>
					<span tabindex="0"
							class="<?php echo ((!$block_attributes['showEarningActions'] || !$has_enabled_earning_actions || !$points_active || !$user_allowed_for_points) && !($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points) && !$show_rewards_tab && !$referrals_active) ? 'tab-active' : ''; ?>"
							role="button"
							data-tab="ranks"><?php echo esc_html__('Ranks', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>

				<?php if ($block_attributes['showPointsHistory'] && $points_active && $user_allowed_for_points): ?>
					<span tabindex="0"
						class="<?php echo ((!$block_attributes['showEarningActions'] || !$has_enabled_earning_actions || !$points_active || !$user_allowed_for_points) && !($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points) && !$show_rewards_tab && !$referrals_active && !$ranks_active) ? 'tab-active' : ''; ?>"
						role="button"
						data-tab="stats"><?php echo esc_html__('Points History', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
				<?php endif; ?>
				</div>

				<?php
				if ($block_attributes['showEarningActions'] && $has_enabled_earning_actions && $points_active && $user_allowed_for_points) {
					WPGL_Template_Loader::get_template('points-earn.php');
				}

				if ($block_attributes['showRedemption'] && $has_enabled_redeems && $points_active && $user_allowed_for_points) {
					WPGL_Template_Loader::get_template('points-redeem.php');
				}

				if ($show_rewards_tab) {
					echo '<div data-tab-content="rewards">';
					WPGL_Template_Loader::get_template('points-rewards.php');
					echo '</div>';
				}

				if ($referrals_active) {
					WPGL_Template_Loader::get_template('refer-a-friend.php');
				}

				if ($ranks_active) {
					WPGL_Template_Loader::get_template('points-ranks.php');
				}

				if ($block_attributes['showPointsHistory'] && $points_active && $user_allowed_for_points) {
					WPGL_Template_Loader::get_template('points-stats.php');
				}
				?>
			</div>
		</div>
	</section>
</div>