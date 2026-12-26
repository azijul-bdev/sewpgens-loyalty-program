<?php

/**
 * Server-side rendering of the `sewpgens-loyalty/landing-page` block.
 */

/**
 * Renders the `sewpgens-loyalty/landing-page` block on the server.
 *
 * @param array $attributes Block attributes.
 * @return string Returns the rendered block.
 */
function render_block_sewpgens_loyalty_landing_page($attributes)
{
	// Set default attributes if not provided
	$attributes = wp_parse_args($attributes, array(
		'showPointsHistory' => true,
		'showEarningActions' => true,
		'showRedemption' => true
	));

	// Start output buffering
	ob_start();

	// Include appropriate template based on login status
	if (!is_user_logged_in()) {
		// Check if guest mode is enabled
		$settings = WPGL_Points_Core::get_settings();
		$show_for_guests = isset($settings['assignToGuests']) && $settings['assignToGuests'];

		if ($show_for_guests) {
			// Use the guest template
			WPGL_Template_Loader::get_template('points-page-guest.php', array('block_attributes' => $attributes));
		} else {
			// Show login message
			echo '<div class="sewpgens-loyalty-landing-page-login-required">';
			echo esc_html__('Please log in to view your loyalty program details.', WPGENS_LOYALTY_TEXT_DOMAIN);
			echo '</div>';
		}
	} else {
		// Check enrollment requirement for logged-in users
		if (class_exists('WPGL_Enrollment') && WPGL_Enrollment::should_show_enrollment_screen(get_current_user_id())) {
			WPGL_Enrollment::render_enrollment_screen();
		} else {
			// Use the logged-in user template
			WPGL_Template_Loader::get_template('points-page.php', array('block_attributes' => $attributes));
		}
	}

	// Return the buffered content
	return ob_get_clean();
}
