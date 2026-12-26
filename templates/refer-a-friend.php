<?php

/**
 * Refer a Friend Template
 */

if (!defined('ABSPATH')) {
	exit;
}

$user_id = get_current_user_id();

// Get referral settings
$referral_settings = WPGL_Referrals_Core::get_settings();
$advocate_reward = WPGL_Referrals_Core::get_advocate_reward();
$friend_reward = WPGL_Referrals_Core::get_friend_reward();

// Get user's referral code
$referral_code = '';
if ($user_id) {
	$referral_code = WPGL_Referral_Codes::get_user_referral_code($user_id);
}

// Build referral link with landing page URL from settings
$landing_page_url = !empty($referral_settings['landing']['landingPageUrl'])
	? trailingslashit($referral_settings['landing']['landingPageUrl'])
	: home_url();
$referral_link = $referral_code ? add_query_arg('raf', $referral_code, $landing_page_url) : '';

// Check if user has orders (for hiding referral link setting)
$has_orders = false;
if ($user_id && function_exists('wc_get_orders')) {
	$orders = wc_get_orders(array(
		'customer_id' => $user_id,
		'limit' => 1,
		'status' => array('wc-completed', 'wc-processing', 'wc-on-hold')
	));
	$has_orders = !empty($orders);
}

// Check if we should hide referral for users without orders
$should_hide_referral = !empty($referral_settings['general']['hideReferralLink']) && !$has_orders;

// Get referral statistics for the current user
$referral_stats = WPGL_Referrals_Core::get_user_referral_stats($user_id);

// Get reward display values from coupon settings
// wp_parse_args only does shallow merge, so we need to merge settings separately
$default_settings = [
	'rewardType' => 'percent',
	'amount' => 0,
];

$advocate_settings = wp_parse_args($advocate_reward['settings'] ?? [], $default_settings);
$friend_settings = wp_parse_args($friend_reward['settings'] ?? [], $default_settings);

$advocate_percentage = '';
if (($advocate_reward['active'] ?? '0') === '1' && !empty($advocate_settings['amount'])) {
	$advocate_percentage = in_array($advocate_settings['rewardType'], ['percent', 'order_percent'], true)
		? $advocate_settings['amount'] . '%'
		: wc_price($advocate_settings['amount']);
}

// If no coupon reward for advocate, check if points are awarded via REFER_FRIEND earning action
if (empty($advocate_percentage) && class_exists('WPGL_Points_Core')) {
	$earning_actions = WPGL_Points_Core::get_earning_actions();
	$referral_action = array_filter($earning_actions, function ($action) {
		return $action['type'] === WPGL_Points_Source_Type::REFER_FRIEND && $action['enabled'];
	});
	if (!empty($referral_action)) {
		$action = reset($referral_action);
		$points = $action['points'];
		if (!empty($action['referFriendIsPercent']) && $action['referFriendIsPercent']) {
			$advocate_percentage = $points . '% ' . __('in', WPGENS_LOYALTY_TEXT_DOMAIN) . ' ' . WPGL_Points_Core::get_points_label($points);
		} else {
			$advocate_percentage = WPGL_Points_Core::format_points($points);
		}
	}
}

$friend_percentage = '';
if (($friend_reward['active'] ?? '0') === '1' && !empty($friend_settings['amount'])) {
	$friend_percentage = in_array($friend_settings['rewardType'], ['percent', 'order_percent'], true)
		? $friend_settings['amount'] . '%'
		: wc_price($friend_settings['amount']);
}

// Check if we're in a WooCommerce product tab context
$tab_attribute = is_product() ? '' : ' data-tab-content="refer-a-friend"';

?>

<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $tab_attribute is a safe, hardcoded attribute ?>
<div class="sewpgens-loyalty-refer-a-friend"<?php echo $tab_attribute; ?>>

	<div class="sewpgens-raf-text">
		<h2><?php esc_html_e('Referral Program', WPGENS_LOYALTY_TEXT_DOMAIN); ?></h2>
		<?php if (!empty($referral_settings['general']['referralDescription'])): ?>
			<p><?php echo wp_kses_post($referral_settings['general']['referralDescription']); ?></p>
		<?php endif; ?>

		<!-- Referral Count -->
		<?php if ($referral_stats['total_referrals'] > 0): ?>
		<p class="sewpgens-raf-count">
			<?php
			printf(
				esc_html(_n(
					'You have successfully referred %s person',
					'You have successfully referred %s people',
					$referral_stats['total_referrals'],
					WPGENS_LOYALTY_TEXT_DOMAIN
				)),
				'<strong>' . esc_html($referral_stats['total_referrals']) . '</strong>'
			);
			?>
		</p>
		<?php endif; ?>
	</div>

	<div class="sewpgens-raf-body">

		<div class="sewpgens-raf-reward">
			<div><?php esc_html_e('You receive', WPGENS_LOYALTY_TEXT_DOMAIN); ?><span><?php echo wp_kses_post($advocate_percentage); ?></span></div>
			<span></span>
			<div><?php esc_html_e('Friend receives', WPGENS_LOYALTY_TEXT_DOMAIN); ?><span><?php echo wp_kses_post($friend_percentage); ?></span></div>
		</div>

		<?php if ($should_hide_referral): ?>
			<div class="sewpgens-raf-no-orders">
				<p><?php echo esc_html($referral_settings['general']['noOrdersText'] ?: __('The referral code is available only to customers who have at least one order.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?></p>
			</div>
		<?php else: ?>

			<!-- Invitation Link -->
			<div class="sewpgens-raf-field sewpgens-raf-field--input sewpgens-raf-field--input--link">
				<label for="raf_link"><?php esc_html_e('Invitation Link', WPGENS_LOYALTY_TEXT_DOMAIN); ?></label>
				<div class="sewpgens-copy">
					<input type="text" class="sewpgens-raf-field--link" disabled value="<?php echo esc_attr($referral_link); ?>">
					<span class="sewpgens-ctc-modern" data-link="<?php echo esc_attr($referral_link); ?>">
						<svg class="sewpgens-copy-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
							<rect width="14" height="14" x="8" y="8" rx="2" ry="2"></rect>
							<path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>
						</svg>
						<svg class="sewpgens-copied-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#73c050" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
							<path d="M18 6 7 17l-5-5"></path>
							<path d="m22 10-7.5 7.5L13 16"></path>
						</svg>
					</span>
				</div>
			</div>

			<!-- Invitation Code (if enabled) -->
			<?php if (!empty($referral_settings['general']['enableReferralCodes'])): ?>
				<div class="sewpgens-raf-field sewpgens-raf-field--input">
					<label for="raf_code"><?php esc_html_e('Invitation Code', WPGENS_LOYALTY_TEXT_DOMAIN); ?></label>
					<div class="sewpgens-copy">
						<input type="text" class="sewpgens-raf-field--code" disabled value="<?php echo esc_attr($referral_code); ?>">
						<span class="sewpgens-ctc-modern" data-code="<?php echo esc_attr($referral_code); ?>">
							<svg class="sewpgens-copy-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
								<rect width="14" height="14" x="8" y="8" rx="2" ry="2"></rect>
								<path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>
							</svg>
							<svg class="sewpgens-copied-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#73c050" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
								<path d="M18 6 7 17l-5-5"></path>
								<path d="m22 10-7.5 7.5L13 16"></path>
							</svg>
						</span>
					</div>
				</div>
			<?php endif; ?>

			<!-- Email Sharing -->
			<?php if (!empty($referral_settings['social']['emailShare'])): ?>
				<div class="sewpgens-raf-field sewpgens-raf-field--email">
					<label><?php esc_html_e('Share via Email', WPGENS_LOYALTY_TEXT_DOMAIN); ?></label>
					<form id="sewpgens-referral_share__email" action="" method="post" novalidate>
						<div class="sewpgens-referral_share__email__inputs">
							<input type="email" placeholder="<?php echo esc_attr__("Friend's email", WPGENS_LOYALTY_TEXT_DOMAIN); ?>" name="friend_emails[]" required>
							<input type="text" placeholder="<?php echo esc_attr__("Friend's name", WPGENS_LOYALTY_TEXT_DOMAIN); ?>" name="friend_names[]" required>
						</div>
						<a href="#" id="js--sewpgens-email-clone">+</a>
						<a href="#" id="js--sewpgens-email-remove">-</a>
						<input type="submit" class="sewpgens-raf-send-emails" value="<?php echo esc_attr__('Send Emails', WPGENS_LOYALTY_TEXT_DOMAIN); ?>">
						<div class="sewpgens-raf-submit-success" style="display: none;">
							<div>
								<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
									<path d="M18 6 7 17l-5-5"></path>
									<path d="m22 10-7.5 7.5L13 16"></path>
								</svg>
							</div>
						</div>
					</form>
				</div>
			<?php endif; ?>

			<!-- Social Share -->
			<?php
			$social_enabled = !empty($referral_settings['social']['facebookShare']) ||
							  !empty($referral_settings['social']['twitterShare']) ||
							  !empty($referral_settings['social']['linkedinShare']) ||
							  !empty($referral_settings['social']['whatsappShare']);
			?>

			<?php if ($social_enabled): ?>
				<div class="sewpgens-raf-field sewpgens-raf-field--social">
					<label for="raf_link"><?php esc_html_e('Social Share', WPGENS_LOYALTY_TEXT_DOMAIN); ?></label>
					<div class="sewpgens-referral_share">

						<?php if (!empty($referral_settings['social']['facebookShare'])): ?>
							<a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo urlencode($referral_link); ?>"
							   target="_blank"
							   class="sewpgens-referral_share__fb">
								<svg height="24px" version="1.1" viewBox="0 0 512 512" width="100%" xml:space="preserve" xmlns="http://www.w3.org/2000/svg">
									<path d="M374.244,285.825l14.105,-91.961l-88.233,0l0,-59.677c0,-25.159 12.325,-49.682 51.845,-49.682l40.116,0l0,-78.291c0,0 -36.407,-6.214 -71.213,-6.214c-72.67,0 -120.165,44.042 -120.165,123.775l0,70.089l-80.777,0l0,91.961l80.777,0l0,222.31c16.197,2.541 32.798,3.865 49.709,3.865c16.911,0 33.511,-1.324 49.708,-3.865l0,-222.31l74.128,0Z"></path>
								</svg>
							</a>
						<?php endif; ?>

						<?php if (!empty($referral_settings['social']['twitterShare'])): ?>
							<a href="https://twitter.com/intent/tweet?url=<?php echo urlencode($referral_link); ?>&text=<?php echo urlencode($referral_settings['social']['twitterShareText'] ?: 'Check this out!'); ?>"
							   target="_blank"
							   class="sewpgens-referral_share__tw">
								<svg height="100%" version="1.1" viewBox="0 0 512 462.799" width="100%" xmlns="http://www.w3.org/2000/svg" fill-rule="evenodd" clip-rule="evenodd">
									<path fill-rule="nonzero" d="M403.229 0h78.506L310.219 196.04 512 462.799H354.002L230.261 301.007 88.669 462.799h-78.56l183.455-209.683L0 0h161.999l111.856 147.88L403.229 0zm-27.556 415.805h43.505L138.363 44.527h-46.68l283.99 371.278z"></path>
								</svg>
							</a>
						<?php endif; ?>

						<?php if (!empty($referral_settings['social']['linkedinShare'])): ?>
							<a href="https://www.linkedin.com/sharing/share-offsite/?url=<?php echo urlencode($referral_link); ?>"
							   target="_blank"
							   class="sewpgens-referral_share__ln">
								<svg height="100%" version="1.1" viewBox="0 0 512 512" width="100%" xml:space="preserve" xmlns="http://www.w3.org/2000/svg">
									<path d="M473.305,-1.353c20.88,0 37.885,16.533 37.885,36.926l0,438.251c0,20.393 -17.005,36.954 -37.885,36.954l-436.459,0c-20.839,0 -37.773,-16.561 -37.773,-36.954l0,-438.251c0,-20.393 16.934,-36.926 37.773,-36.926l436.459,0Zm-37.829,436.389l0,-134.034c0,-65.822 -14.212,-116.427 -91.12,-116.427c-36.955,0 -61.739,20.263 -71.867,39.476l-1.04,0l0,-33.411l-72.811,0l0,244.396l75.866,0l0,-120.878c0,-31.883 6.031,-62.773 45.554,-62.773c38.981,0 39.468,36.461 39.468,64.802l0,118.849l75.95,0Zm-284.489,-244.396l-76.034,0l0,244.396l76.034,0l0,-244.396Zm-37.997,-121.489c-24.395,0 -44.066,19.735 -44.066,44.047c0,24.318 19.671,44.052 44.066,44.052c24.299,0 44.026,-19.734 44.026,-44.052c0,-24.312 -19.727,-44.047 -44.026,-44.047Z"></path>
								</svg>
							</a>
						<?php endif; ?>

						<?php if (!empty($referral_settings['social']['whatsappShare'])): ?>
							<a href="https://api.whatsapp.com/send?text=<?php echo urlencode(($referral_settings['social']['whatsappShareText'] ?: 'Check this out! ') . $referral_link); ?>"
							   target="_blank"
							   class="sewpgens-referral_share__wa">
								<svg height="100%" version="1.1" viewBox="0 0 512 512" width="100%" xml:space="preserve" xmlns="http://www.w3.org/2000/svg">
									<path d="M373.295,307.064c-6.37,-3.188 -37.687,-18.596 -43.526,-20.724c-5.838,-2.126 -10.084,-3.187 -14.331,3.188c-4.246,6.376 -16.454,20.725 -20.17,24.976c-3.715,4.251 -7.431,4.785 -13.8,1.594c-6.37,-3.187 -26.895,-9.913 -51.225,-31.616c-18.935,-16.89 -31.72,-37.749 -35.435,-44.126c-3.716,-6.377 -0.397,-9.824 2.792,-13c2.867,-2.854 6.371,-7.44 9.555,-11.16c3.186,-3.718 4.247,-6.377 6.37,-10.626c2.123,-4.252 1.062,-7.971 -0.532,-11.159c-1.591,-3.188 -14.33,-34.542 -19.638,-47.298c-5.171,-12.419 -10.422,-10.737 -14.332,-10.934c-3.711,-0.184 -7.963,-0.223 -12.208,-0.223c-4.246,0 -11.148,1.594 -16.987,7.969c-5.838,6.377 -22.293,21.789 -22.293,53.14c0,31.355 22.824,61.642 26.009,65.894c3.185,4.252 44.916,68.59 108.816,96.181c15.196,6.564 27.062,10.483 36.312,13.418c15.259,4.849 29.145,4.165 40.121,2.524c12.238,-1.827 37.686,-15.408 42.995,-30.286c5.307,-14.882 5.307,-27.635 3.715,-30.292c-1.592,-2.657 -5.838,-4.251 -12.208,-7.44m-116.224,158.693l-0.086,0c-38.022,-0.015 -75.313,-10.23 -107.845,-29.535l-7.738,-4.592l-80.194,21.037l21.405,-78.19l-5.037,-8.017c-21.211,-33.735 -32.414,-72.726 -32.397,-112.763c0.047,-116.825 95.1,-211.87 211.976,-211.87c56.595,0.019 109.795,22.088 149.801,62.139c40.005,40.05 62.023,93.286 62.001,149.902c-0.048,116.834 -95.1,211.889 -211.886,211.889m180.332,-392.224c-48.131,-48.186 -112.138,-74.735 -180.335,-74.763c-140.514,0 -254.875,114.354 -254.932,254.911c-0.018,44.932 11.72,88.786 34.03,127.448l-36.166,132.102l135.141,-35.45c37.236,20.31 79.159,31.015 121.826,31.029l0.105,0c140.499,0 254.87,-114.366 254.928,-254.925c0.026,-68.117 -26.467,-132.166 -74.597,-180.352"></path>
								</svg>
							</a>
						<?php endif; ?>

					</div>
				</div>
			<?php endif; ?>

		<?php endif; ?>

	</div>

</div>

<script>
	document.addEventListener('DOMContentLoaded', function () {
		// Copy functionality
	document.addEventListener('click', function (event) {
			const copyBtn = event.target.closest('.sewpgens-ctc-modern');
			if (copyBtn) {
				event.preventDefault();
				const link = copyBtn.getAttribute('data-link');
				const code = copyBtn.getAttribute('data-code');
				const textToCopy = link || code;

				if (textToCopy) {
					navigator.clipboard.writeText(textToCopy).then(() => {
						// Show feedback
						const copyIcon = copyBtn.querySelector('.sewpgens-copy-icon');
						const copiedIcon = copyBtn.querySelector('.sewpgens-copied-icon');

						copyIcon.style.display = 'none';
						copiedIcon.style.display = 'block';

						setTimeout(() => {
							copyIcon.style.display = 'block';
							copiedIcon.style.display = 'none';
						}, 2000);
					}).catch(err => {
						console.error('Failed to copy: ', err);
					});
				}
			}
		});

		// Add/Remove email fields
		let emailFieldCount = 1;
		const maxEmailFields = 10;

		document.getElementById('js--sewpgens-email-clone')?.addEventListener('click', function(e) {
			e.preventDefault();
			if (emailFieldCount < maxEmailFields) {
				emailFieldCount++;
				const emailInputs = document.querySelector('.sewpgens-referral_share__email__inputs');

				const newEmailInput = document.createElement('input');
				newEmailInput.type = 'email';
				newEmailInput.placeholder = "<?php echo esc_js(__("Friend's email", WPGENS_LOYALTY_TEXT_DOMAIN)); ?>";
				newEmailInput.name = 'friend_emails[]';
				newEmailInput.required = true;

				const newNameInput = document.createElement('input');
				newNameInput.type = 'text';
				newNameInput.placeholder = "<?php echo esc_js(__("Friend's name", WPGENS_LOYALTY_TEXT_DOMAIN)); ?>";
				newNameInput.name = 'friend_names[]';
				newNameInput.required = true;

				emailInputs.appendChild(newEmailInput);
				emailInputs.appendChild(newNameInput);
			}
		});

		document.getElementById('js--sewpgens-email-remove')?.addEventListener('click', function(e) {
			e.preventDefault();
			if (emailFieldCount > 1) {
				const emailInputs = document.querySelector('.sewpgens-referral_share__email__inputs');
				const inputs = emailInputs.querySelectorAll('input');
				if (inputs.length >= 2) {
					inputs[inputs.length - 1].remove(); // Remove name input
					inputs[inputs.length - 2].remove(); // Remove email input
					emailFieldCount--;
				}
			}
		});

		// Email form submission
		document.getElementById('sewpgens-referral_share__email')?.addEventListener('submit', async function(e) {
			e.preventDefault();

			const formData = new FormData(this);
			const emails = formData.getAll('friend_emails[]');
			const names = formData.getAll('friend_names[]');

			// Validation
			if (emails.length === 0) {
				alert('<?php echo esc_js(__('Please enter at least one email address.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
				return;
			}

			// Validate email format
			const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
			for (let i = 0; i < emails.length; i++) {
				if (!emails[i].trim()) {
					alert('<?php echo esc_js(__('Please fill in all email fields.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
					return;
				}
				if (!emailRegex.test(emails[i].trim())) {
					alert('<?php echo esc_js(__('Invalid email address.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
					return;
				}
				if (!names[i] || !names[i].trim()) {
					alert('<?php echo esc_js(__('Please fill in all name fields.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
					return;
				}
			}

			const submitBtn = this.querySelector('.sewpgens-raf-send-emails');
			const successDiv = this.querySelector('.sewpgens-raf-submit-success');

			// Show loading state
			submitBtn.value = '<?php echo esc_js(__('Sending...', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
			submitBtn.disabled = true;

			try {
				// Call the same API endpoint as the widget
				const response = await fetch(`<?php echo esc_url(rest_url(WPGENS_LOYALTY_REST_API_ROUTE . '/widget/customer/invite')); ?>`, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': '<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>'
					},
					body: JSON.stringify({
						emails: emails.map(email => email.trim()).filter(email => email)
					})
				});

				const result = await response.json();

				if (response.ok) {
					// Show success message
					submitBtn.style.display = 'none';
					successDiv.style.display = 'block';

					setTimeout(() => {
						submitBtn.style.display = 'block';
						successDiv.style.display = 'none';
						submitBtn.value = '<?php echo esc_js(__('Send Emails', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
						submitBtn.disabled = false;

						// Reset form
						this.reset();
						emailFieldCount = 1;
						// Remove extra email fields
						const emailInputs = this.querySelector('.sewpgens-referral_share__email__inputs');
						const inputs = emailInputs.querySelectorAll('input');
						for (let i = inputs.length - 1; i >= 2; i--) {
							inputs[i].remove();
						}
					}, 3000);
				} else {
					// Show error message
					alert(result.message || '<?php echo esc_js(__('Failed to send invites. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
					submitBtn.value = '<?php echo esc_js(__('Send Emails', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
					submitBtn.disabled = false;
				}
			} catch (error) {
				console.error('Error sending invites:', error);
				alert('<?php echo esc_js(__('Failed to send invites. Please check your connection and try again.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>');
				submitBtn.value = '<?php echo esc_js(__('Send Emails', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
				submitBtn.disabled = false;
			}
		});
	});
</script>