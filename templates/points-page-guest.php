<?php

/**
 * Points Page Guest Template
 */

if (!defined('ABSPATH')) {
	exit;
}

// Get block attributes
$block_attributes = isset($block_attributes) ? $block_attributes : array(
	'showEarningActions' => true,
	'showRedemption' => true
);

// Get branding settings
$branding = WPGL_Points_Core::get_branding();

// Get earning actions and check if any are enabled
$earning_actions = WPGL_Points_Core::get_earning_actions();
$has_enabled_earning_actions = !empty(array_filter($earning_actions, function ($action) {
	return isset($action['enabled']) && $action['enabled'];
}));

// Get redeem actions and check if any are enabled
$redeem_actions = WPGL_Points_Core::get_redeem_actions();
$has_enabled_redeems = !empty(array_filter($redeem_actions, function ($action) {
	return isset($action['enabled']) && $action['enabled'];
}));

// Set guest template flag for included templates
$is_guest_template = true;

// Get settings
$settings = WPGL_Points_Core::get_settings();
$sign_in_url = wc_get_page_permalink('myaccount');
?>

<style>
	.sewpgens-loyalty-button,
	.sewpgens-loyalty-tabs span.tab-active,
	.sewpgens-loyalty-tabs span:hover,
	.sewpgens-loyalty-section-hero svg {
		color: <?php echo esc_attr($branding['primary_color']);
				?>;
	}

	.sewpgens-loyalty-button {
		background-color: <?php echo esc_attr($branding['primary_color']);
							?>;
		color: #fff;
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
				<h2 class="sewpgens-loyalty-section-title"><?php echo wp_kses_post(WPGL_Points_Core::parse_branding_placeholders($branding['title'], null, true)); ?></h2>
				<div class="sewpgens-loyalty-section-description">
					<p><?php echo esc_html($branding['subtitle']); ?></p>
				</div>
			</section>

			<div class="sewpgens-loyalty-guest-message">
				<p>
					<?php echo esc_html__('Sign in to start earning and redeeming points!', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</p>
				<a href="<?php echo esc_url($sign_in_url); ?>"
					class="sewpgens-loyalty-button sewpgens-loyalty-login-button">
					<?php echo esc_html__('Sign In', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</a>
			</div>

			<div class="sewpgens-loyalty-listing">
				<div class="sewpgens-loyalty-tabs">
					<?php if ($block_attributes['showEarningActions'] && $has_enabled_earning_actions): ?>
						<span tabindex="0" class="tab-active" role="button" data-tab="earn">
							<?php echo esc_html__('Earn Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
						</span>
					<?php endif; ?>

					<?php if ($block_attributes['showRedemption'] && $has_enabled_redeems): ?>
						<span tabindex="0"
							class="<?php echo !$block_attributes['showEarningActions'] || !$has_enabled_earning_actions ? 'tab-active' : ''; ?>"
							role="button" data-tab="redeem">
							<?php echo esc_html__('Redeem Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
						</span>
					<?php endif; ?>
				</div>

				<?php
				if ($block_attributes['showEarningActions'] && $has_enabled_earning_actions) {
					WPGL_Template_Loader::get_template('points-earn.php');
				}

				if ($block_attributes['showRedemption'] && $has_enabled_redeems) {
					WPGL_Template_Loader::get_template('points-redeem.php');
				}
				?>
			</div>
		</div>
	</section>
</div>