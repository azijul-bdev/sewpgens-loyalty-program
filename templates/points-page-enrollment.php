<?php

/**
 * Points Page Enrollment Template
 *
 * Shown when enrollment is required and the user has not yet joined the loyalty program.
 *
 * This template can be overridden by copying it to yourtheme/sewpgens-loyalty/points-page-enrollment.php.
 *
 * @package Seative_Loyalty
 * @version 1.3.0
 */

if (!defined('ABSPATH')) {
	exit;
}

$enrollment_settings = WPGL_Enrollment::get_enrollment_settings();

// Get branding settings for consistent styling
$branding = class_exists('WPGL_Points_Core')
	? WPGL_Points_Core::get_branding()
	: WPGL_Points_Settings::get_default_branding();

$heading = $enrollment_settings['enrollmentHeading'];
$description = $enrollment_settings['enrollmentDescription'];
$button_text = $enrollment_settings['enrollmentButtonText'];
$privacy_url = $enrollment_settings['enrollmentPrivacyUrl'];
$has_privacy = !empty($privacy_url);
?>

<style>
	:root {
		--branding-color: <?php echo esc_attr($branding['primary_color']); ?>;
	}

	.sewpgens-loyalty-enrollment {
		text-align: center;
		padding: 40px 20px;
		max-width: 520px;
		margin: 0 auto;
	}

	.sewpgens-loyalty-enrollment-icon {
		margin-bottom: 16px;
	}

	.sewpgens-loyalty-enrollment-icon svg {
		width: 48px;
		height: 48px;
		color: var(--branding-color);
	}

	.sewpgens-loyalty-enrollment h2 {
		font-size: 24px;
		font-weight: 700;
		margin-bottom: 12px;
		color: #1a1a1a;
	}

	.sewpgens-loyalty-enrollment-description {
		font-size: 15px;
		color: #555;
		line-height: 1.6;
		margin-bottom: 28px;
	}

	.sewpgens-loyalty-enrollment-privacy {
		display: flex;
		align-items: flex-start;
		justify-content: center;
		gap: 8px;
		margin-bottom: 20px;
		font-size: 13px;
		color: #666;
	}

	.sewpgens-loyalty-enrollment-privacy input[type="checkbox"] {
		margin-top: 2px;
		accent-color: var(--branding-color);
	}

	.sewpgens-loyalty-enrollment-privacy a {
		color: var(--branding-color);
		text-decoration: underline;
	}

	.sewpgens-loyalty-enrollment-btn {
		display: inline-block;
		padding: 12px 36px;
		background-color: var(--branding-color);
		color: #fff !important;
		border: none;
		border-radius: 6px;
		font-size: 15px;
		font-weight: 600;
		cursor: pointer;
		transition: opacity 0.2s ease;
		text-decoration: none;
	}

	.sewpgens-loyalty-enrollment-btn:hover {
		opacity: 0.9;
	}

	.sewpgens-loyalty-enrollment-btn:disabled {
		opacity: 0.6;
		cursor: not-allowed;
	}

	.sewpgens-loyalty-enrollment-error {
		color: #dc3545;
		font-size: 13px;
		margin-top: 12px;
		display: none;
	}

	.sewpgens-loyalty-enrollment-success {
		color: #28a745;
		font-size: 13px;
		margin-top: 12px;
		display: none;
	}
</style>

<div class="sewpgens-loyalty-enrollment">
	<div class="sewpgens-loyalty-enrollment-icon">
		<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
			<path stroke-linecap="round" stroke-linejoin="round" d="M21 11.25v8.25a1.5 1.5 0 0 1-1.5 1.5H5.25a1.5 1.5 0 0 1-1.5-1.5v-8.25M12 4.875A2.625 2.625 0 1 0 9.375 7.5H12m0-2.625V7.5m0-2.625A2.625 2.625 0 1 1 14.625 7.5H12m0 0V21m-8.625-9.75h18c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125h-18c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z" />
		</svg>
	</div>

	<h2><?php echo esc_html($heading); ?></h2>

	<div class="sewpgens-loyalty-enrollment-description">
		<p><?php echo esc_html($description); ?></p>
	</div>

	<?php if ($has_privacy): ?>
		<div class="sewpgens-loyalty-enrollment-privacy">
			<input type="checkbox" id="sewpgens-loyalty-privacy-consent" />
			<label for="sewpgens-loyalty-privacy-consent">
				<?php
				printf(
					/* translators: %s: opening and closing <a> tag for privacy policy link */
					esc_html__('I agree to the %1$sprivacy policy%2$s and consent to my data being processed for the loyalty program.', WPGENS_LOYALTY_TEXT_DOMAIN),
					'<a href="' . esc_url($privacy_url) . '" target="_blank" rel="noopener noreferrer">',
					'</a>'
				);
				?>
			</label>
		</div>
	<?php endif; ?>

	<button type="button" class="sewpgens-loyalty-enrollment-btn" id="sewpgens-loyalty-enroll-btn">
		<?php echo esc_html($button_text); ?>
	</button>

	<div class="sewpgens-loyalty-enrollment-error" id="sewpgens-loyalty-enroll-error"></div>
	<div class="sewpgens-loyalty-enrollment-success" id="sewpgens-loyalty-enroll-success"></div>
</div>

<script>
(function() {
	var btn = document.getElementById('sewpgens-loyalty-enroll-btn');
	var errorEl = document.getElementById('sewpgens-loyalty-enroll-error');
	var successEl = document.getElementById('sewpgens-loyalty-enroll-success');
	var privacyCheckbox = document.getElementById('sewpgens-loyalty-privacy-consent');

	if (!btn) return;

	btn.addEventListener('click', function() {
		// Reset messages
		errorEl.style.display = 'none';
		successEl.style.display = 'none';

		// Check privacy consent if required
		<?php if ($has_privacy): ?>
		if (!privacyCheckbox || !privacyCheckbox.checked) {
			errorEl.textContent = '<?php echo esc_js(__('Please accept the privacy policy to join the loyalty program.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
			errorEl.style.display = 'block';
			return;
		}
		<?php endif; ?>

		// Disable button
		btn.disabled = true;
		btn.textContent = '<?php echo esc_js(__('Joining...', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';

		// Build form data
		var formData = new FormData();
		formData.append('action', 'sewpgens_loyalty_enroll');
		formData.append('nonce', '<?php echo esc_js(wp_create_nonce('sewpgens_loyalty_enroll')); ?>');
		<?php if ($has_privacy): ?>
		formData.append('privacy_consent', privacyCheckbox.checked ? '1' : '0');
		<?php endif; ?>

		// Send AJAX request
		fetch('<?php echo esc_js(admin_url('admin-ajax.php')); ?>', {
			method: 'POST',
			credentials: 'same-origin',
			body: formData
		})
		.then(function(response) { return response.json(); })
		.then(function(data) {
			if (data.success) {
				successEl.textContent = data.data.message;
				successEl.style.display = 'block';
				// Reload after short delay so user sees the success message
				setTimeout(function() {
					window.location.reload();
				}, 1000);
			} else {
				errorEl.textContent = data.data.message || '<?php echo esc_js(__('Something went wrong. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
				errorEl.style.display = 'block';
				btn.disabled = false;
				btn.textContent = '<?php echo esc_js($button_text); ?>';
			}
		})
		.catch(function() {
			errorEl.textContent = '<?php echo esc_js(__('Something went wrong. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN)); ?>';
			errorEl.style.display = 'block';
			btn.disabled = false;
			btn.textContent = '<?php echo esc_js($button_text); ?>';
		});
	});
})();
</script>
