<?php

defined('ABSPATH') || exit;

class WPGL_Frontend_Assets
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
	}

	/**
	 * Enqueue Frontend Scripts and Styles
	 */
	public static function enqueue_scripts()
	{
		// Ensure WooCommerce is active
		if (!function_exists('WC')) {
			return;
		}

		wp_enqueue_style(
			'sewpgens-loyalty-frontend',
			WPGENS_LOYALTY_PLUGIN_URL . 'assets/css/frontend.css',
			[],
			WPGENS_LOYALTY_VERSION
		);

		wp_enqueue_script(
			'sewpgens-loyalty-frontend',
			WPGENS_LOYALTY_PLUGIN_URL . 'assets/js/frontend.js',
			array('jquery'),
			WPGENS_LOYALTY_VERSION,
			true
		);

		wp_localize_script(
			'sewpgens-loyalty-frontend',
			'loyalty_points',
			array(
				'ajax_url' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('loyalty_points_nonce'),
				'i18n' => array(
					'completed' => __('Completed', WPGENS_LOYALTY_TEXT_DOMAIN),
					'error' => __('Error occurred. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN),
					'claiming' => __('Claiming...', WPGENS_LOYALTY_TEXT_DOMAIN),
					'claimed' => __('Claimed', WPGENS_LOYALTY_TEXT_DOMAIN),
					'claim_error' => __('An error occurred while claiming rewards. Please try again.', WPGENS_LOYALTY_TEXT_DOMAIN),
					'claim_failed' => __('Failed to claim rewards.', WPGENS_LOYALTY_TEXT_DOMAIN),
					'some_rewards_issues' => __('Some rewards had issues:', WPGENS_LOYALTY_TEXT_DOMAIN),
				)
			)
		);
	}
}
