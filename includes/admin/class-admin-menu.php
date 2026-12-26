<?php

/**
 * Setup Menu Pages
 *
 * @since     1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_Admin_Menu
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}

		// Add submenu items
		add_action('admin_menu', [__CLASS__, 'register_menu']);
		// Add links under plugin page.
		add_filter('plugin_action_links_sewpgens-loyalty-program/sewpgens-loyalty-program.php', [__CLASS__, 'add_settings_link']);
		add_filter('plugin_action_links_sewpgens-loyalty-program/sewpgens-loyalty-program.php', [__CLASS__, 'docs_link']);
	}

	/**
	 * Define Menu
	 *
	 * @since 1.0.0
	 */
	public static function register_menu()
	{
	add_submenu_page(
		'woocommerce',
		__('Loyalty Program', WPGENS_LOYALTY_TEXT_DOMAIN),
		__('Loyalty Program', WPGENS_LOYALTY_TEXT_DOMAIN),
		'manage_woocommerce',
		WPGENS_LOYALTY_TEXT_DOMAIN,
		[__CLASS__, 'display_admin_page']
	);
	}

	/**
	 * Init the view part.
	 *
	 * @since 1.0.0
	 */
	public static function display_admin_page()
	{
		echo "<div id='root'></div>";
	}

	/**
	 * Plugin Settings Link on plugin page
	 */
	public static function add_settings_link($links)
	{
		$settings = array(
			'<a href="' . admin_url('admin.php?page=sewpgens-loyalty-program') . '">Settings</a>',
		);
		return array_merge($links, $settings);
	}

	/**
	 * Plugin Documentation Link on plugin page
	 */
	public static function docs_link($links)
	{
		$docs = array(
			'<a target="_blank" href="https://woocommerce.com/document/sewpgens-loyalty-program/">Documentation</a>',
		);
		return array_merge($links, $docs);
	}
}