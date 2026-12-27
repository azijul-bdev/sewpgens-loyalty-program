<?php

/**
 * Earn Points Template
 */

if (!defined('ABSPATH')) {
	exit;
}

$user_id = get_current_user_id();
$settings = WPGL_Points_Core::get_settings();
$earning_actions = WPGL_Points_Core::get_earning_actions();

// Sort earning actions by points (descending) but keep PLACE_ORDER first
usort($earning_actions, function ($a, $b) {
	if ($a['type'] === WPGL_Points_Source_Type::PLACE_ORDER) return -1;
	if ($b['type'] === WPGL_Points_Source_Type::PLACE_ORDER) return 1;
	return $b['points'] - $a['points'];
});

// Get completed social actions
$completed_actions = get_user_meta($user_id, '_sewpgens_loyalty_completed_actions', true) ?: array();

// Check if this is being included from guest template
$is_guest = isset($is_guest_template) && $is_guest_template;
?>

<div class="sewpgens-loyalty-listing">
	<ul class="sewpgens-loyalty-listing-earn" data-tab-content="earn">
		<?php if (isset($earning_actions)): ?>
			<?php foreach ($earning_actions as $action): ?>
				<?php
				// The Telegram action is added automatically; hide it until the store enters its channel URL.
				if ($action['type'] === WPGL_Points_Source_Type::TELEGRAM_JOIN && empty($settings['telegramPageUrl'])) {
					continue;
				}
				?>
				<?php if ($action['enabled']): ?>
					<li class="sewpgens-loyalty-listing-item <?php echo esc_attr($action['type']); ?>">
						<?php
						$is_completed = in_array($action['type'], $completed_actions);
						$icon = WPGL_Points_Core::get_action_icon($action['type']);

						// Determine if title should be clickable and get URL
						$clickable_url = '';
						$is_refer_friend = ($action['type'] === WPGL_Points_Source_Type::REFER_FRIEND);
						$is_social_action = false;

						if (!$is_guest && !$is_completed) {
							switch ($action['type']) {
								case WPGL_Points_Source_Type::FACEBOOK_LIKE:
									$clickable_url = $settings['facebookPageUrl'] ?? '';
									$is_social_action = true;
									break;
								case WPGL_Points_Source_Type::TWITTER_FOLLOW:
									$clickable_url = $settings['twitterPageUrl'] ?? '';
									$is_social_action = true;
									break;
								case WPGL_Points_Source_Type::INSTAGRAM_LIKE:
									$clickable_url = $settings['instagramPageUrl'] ?? '';
									$is_social_action = true;
									break;
								case WPGL_Points_Source_Type::TIKTOK_LIKE:
									$clickable_url = $settings['tiktokPageUrl'] ?? '';
									$is_social_action = true;
									break;
								case WPGL_Points_Source_Type::TELEGRAM_JOIN:
									$clickable_url = $settings['telegramPageUrl'] ?? '';
									$is_social_action = true;
									break;
								case WPGL_Points_Source_Type::PLACE_ORDER:
									$clickable_url = $settings['placeOrderPageUrl'] ?? '';
									// The setting holds one fixed URL; point it at the visitor's current language
									// (WPML). Without a multilingual plugin, or for external URLs, it is unchanged.
									if ($clickable_url) {
										$clickable_url = apply_filters('wpml_permalink', $clickable_url, null);
									}
									break;
								case WPGL_Points_Source_Type::BIRTHDAY:
									// Check if birthday is set and points not yet awarded
									$birthday = get_user_meta($user_id, '_sewpgens_loyalty_birthday', true);
									if (empty($birthday) && !$is_completed) {
										// Use the my-account page URL with edit-account endpoint
										$myaccount_url = get_permalink(get_option('woocommerce_myaccount_page_id'));
										if ($myaccount_url) {
											$clickable_url = trailingslashit($myaccount_url) . 'edit-account';
										}
									}
									break;
								case WPGL_Points_Source_Type::REFER_FRIEND:
									// Get referral link for refer friend action
									$referral_id = get_user_meta($user_id, 'gens_referral_id', true);

									if ($referral_id) {
										$clickable_url = add_query_arg('raf', $referral_id, home_url());
									}
									break;
							}
						}

						?>

						<?php if ($icon): ?>
							<?php echo WPGL_HTML_Helpers::kses_svg($icon); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses_svg() sanitizes with wp_kses() ?>
						<?php endif; ?>

						<div class="sewpgens-loyalty-listing-cost">
							<?php
							if ($action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && function_exists('get_woocommerce_currency_symbol')) {
								$order_value = isset($action['orderValue']) ? floatval($action['orderValue']) : 1;
								if ($order_value <= 0) {
									$order_value = 1;
								}
								$order_value_display = ($order_value == floor($order_value)) ? number_format($order_value, 0) : number_format($order_value, 2);

								// Reflect the current user's rank points multiplier in the displayed rate,
								// matching what they actually earn at checkout (applied via the
								// sewpgens_loyalty_item_points_calculated filter in the ranks module).
								$rate_points = floatval($action['points']);
								if ($user_id && class_exists('WPGL_Ranks_Rewards_Processor')) {
									$multiplier = WPGL_Ranks_Rewards_Processor::get_user_points_multiplier($user_id);
									if ($multiplier > 1) {
										$rate_points = $rate_points * $multiplier;
									}
								}
								// Show whole numbers without decimals, fractional rates with up to 2 (e.g. 6.25).
								$points_number = ($rate_points == floor($rate_points))
									? number_format($rate_points, 0)
									: rtrim(rtrim(number_format($rate_points, 2), '0'), '.');
								echo esc_html(sprintf('%s %s = %s %s', $order_value_display, get_woocommerce_currency_symbol(), $points_number, WPGL_Points_Core::get_points_label($rate_points)));
							} else {
								echo esc_html(WPGL_Points_Core::format_points($action['points']));
							}
							?>
						</div>

						<div class="sewpgens-loyalty-listing-title">
							<?php if (!empty($clickable_url)): ?>
								<?php if ($is_refer_friend): ?>
									<a href="#"
									   class="sewpgens-loyalty-copy-link"
									   data-link="<?php echo esc_url($clickable_url); ?>">
										<?php echo esc_html(WPGL_Points_Core::translate_action_title($action['title'])); ?>
									</a>
								<?php else: ?>
									<a href="<?php echo esc_url($clickable_url); ?>"
									   class="sewpgens-loyalty-action-link<?php echo $is_social_action ? ' social-action' : ''; ?>"
									   data-action="<?php echo esc_attr($action['type']); ?>"
									   data-url="<?php echo esc_url($clickable_url); ?>"
									   target="_blank"
									   rel="noopener noreferrer">
										<?php echo esc_html(WPGL_Points_Core::translate_action_title($action['title'])); ?>
									</a>
								<?php endif; ?>
							<?php else: ?>
								<span><?php echo esc_html(WPGL_Points_Core::translate_action_title($action['title'])); ?></span>
							<?php endif; ?>

							<?php if ($is_completed && !$is_refer_friend): ?>
								<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="green" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-circle-check-big-icon lucide-circle-check-big"><path d="M21.801 10A10 10 0 1 1 17 3.335"/><path d="m9 11 3 3L22 4"/></svg>
							<?php endif; ?>
						</div>
					</li>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
	</ul>
</div>