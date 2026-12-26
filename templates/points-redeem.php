<?php

/**
 * Points Redeem Template
 */

if (!defined('ABSPATH')) {
	exit;
}

$user_id = get_current_user_id();
$user_points = WPGL_Database::get_user_points($user_id);
$redeem_actions = WPGL_Points_Core::get_redeem_actions();
?>

<div class="sewpgens-loyalty-listing-inner redeem-listing">
	<ul class="sewpgens-loyalty-listing-redeem" data-tab-content="redeem">
		<?php if (isset($redeem_actions)): ?>
			<?php foreach ($redeem_actions as $action): ?>
				<?php if ($action['enabled']): ?>
					<li>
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
								<div class="sewpgens-loyalty-listing-title"><?php echo esc_html(WPGL_Points_Core::translate_action_title($action['title'])); ?></div>
								<div class="sewpgens-loyalty-listing-cost">
									<?php echo esc_html(WPGL_Points_Core::format_points($action['points'])); ?>
								</div>
							</div>
						</div>
						<button class="sewpgens-loyalty-button" data-redeem-id="<?php echo esc_attr($action['id']); ?>"
							<?php echo ($user_points < $action['points'] || !is_user_logged_in()) ? 'disabled' : ''; ?>>
							<?php echo esc_html__('Redeem', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
						</button>
					</li>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
	</ul>
</div>