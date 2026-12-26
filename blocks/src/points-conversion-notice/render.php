<?php

/**
 * Server-side rendering of the `sewpgens-loyalty/points-conversion-notice` block.
 */

/**
 * Renders the `sewpgens-loyalty/points-conversion-notice` block on the server.
 *
 * @param array $attributes Block attributes.
 * @return string Returns the rendered block.
 */
function render_block_sewpgens_loyalty_points_conversion_notice($attributes)
{
	// Start output buffering
	ob_start();

	// Check if WooCommerce is active
	if (!function_exists('WC')) {
		return ob_get_clean();
	}

	// Get the current page
	$is_cart = false;
	$is_checkout = false;
	$is_order_received = false;

	if (function_exists('is_cart')) {
		$is_cart = is_cart();
	}

	if (function_exists('is_checkout')) {
		$is_checkout = is_checkout();
	}

	if (function_exists('is_order_received_page')) {
		$is_order_received = is_order_received_page();
	}

	// Only display on cart or checkout pages, not on thank you page
	if ($is_cart || ($is_checkout && !$is_order_received)) {
		// Call the static method to display the points conversion notice
		WPGL_Points_Checkout::display_points_conversion_notice();
	}

	// Return the buffered content
	return ob_get_clean();
}
