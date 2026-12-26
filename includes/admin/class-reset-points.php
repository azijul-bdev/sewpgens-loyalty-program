<?php

/**
 * Reset Points & Rewards Data
 *
 * @package Seative_Loyalty
 */

if (!defined('ABSPATH')) {
	exit;
}

class WPGL_Reset_Points
{
	/**
	 * Register WooCommerce status tools
	 */
	public static function register_status_tools()
	{
		add_filter('woocommerce_debug_tools', function ($tools) {
			$tools['sewpgens_reset_points'] = array(
				'name' => __('Reset Points & Rewards Data', WPGENS_LOYALTY_TEXT_DOMAIN),
				'button' => __('Reset All Points Data', WPGENS_LOYALTY_TEXT_DOMAIN),
				'desc' => __('This tool will clear all points balances, activity logs, and related meta data. Use this when you want to start fresh with points and rewards.', WPGENS_LOYALTY_TEXT_DOMAIN),
				'callback' => array(__CLASS__, 'reset_points_tool')
			);
			return $tools;
		});
	}

	/**
	 * Reset points tool callback
	 */
	public static function reset_points_tool()
	{
		if (!current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('You do not have permission to use this tool.', WPGENS_LOYALTY_TEXT_DOMAIN));
		}

		$result = WPGL_Database::reset_points_data();

		if ($result) {
			echo '<div class="updated inline">
                <p>' . esc_html__('All points data has been reset successfully.', WPGENS_LOYALTY_TEXT_DOMAIN) . '</p>
            </div>';
		} else {
			echo '<div class="error inline">
                <p>' . esc_html__('Failed to reset points data. Please check the error logs.', WPGENS_LOYALTY_TEXT_DOMAIN) . '</p>
            </div>';
		}
	}
}
