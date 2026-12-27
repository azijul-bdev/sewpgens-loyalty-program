<?php

/**
 * Plugin Name: Seative Loyalty Program for WooCommerce
 * Plugin URI: #
 * Description: Complete loyalty and rewards program for WooCommerce
 * Version: 1.3.16
 * Author: Seative
 * Author URI: #
 * Text Domain: sewpgens-loyalty-program
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 11.2.2
 * Tested up to: 7.1.4
 * License: GNU General Public License v2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

// Register activation and deactivation hooks
register_activation_hook(__FILE__, [Loyalty_Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Loyalty_Plugin::class, 'deactivate']);

final class Loyalty_Plugin
{
	private static $instance = null;

	/** @var bool $hooks_initialized Whether init_hooks() has already bootstrapped the plugin. */
	private $hooks_initialized = false;

	private function __construct()
	{
		$this->define_constants();

		// The plugin folder ("sewpgens-...") sorts before "woocommerce" alphabetically, so
		// WooCommerce is not loaded yet when this file runs. Defer the dependency check and
		// bootstrap until every plugin has loaded (priority 1 runs before init_components at 10).
		add_action('plugins_loaded', [$this, 'init_hooks'], 1);
	}

	public static function instance()
	{
		if (is_null(self::$instance)) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function define_constants()
	{
		// Text Domain
		if (!defined('WPGENS_LOYALTY_TEXT_DOMAIN')) {
			define('WPGENS_LOYALTY_TEXT_DOMAIN', 'sewpgens-loyalty-program');
		}

		// Plugin version
		if (!defined('WPGENS_LOYALTY_VERSION')) {
			define('WPGENS_LOYALTY_VERSION', '1.3.16');
		}

		// Database version
		if (!defined('WPGENS_LOYALTY_DB_VERSION')) {
			define('WPGENS_LOYALTY_DB_VERSION', '1.0.6');
		}

		// Plugin Path
		if (!defined('WPGENS_LOYALTY_PLUGIN_PATH')) {
			define('WPGENS_LOYALTY_PLUGIN_PATH', plugin_dir_path(__FILE__));
		}

		// Plugin URL
		if (!defined('WPGENS_LOYALTY_PLUGIN_URL')) {
			define('WPGENS_LOYALTY_PLUGIN_URL', plugin_dir_url(__FILE__));
		}

		// Plugin Basename
		if (!defined('WPGENS_LOYALTY_PLUGIN_BASENAME')) {
			define('WPGENS_LOYALTY_PLUGIN_BASENAME', plugin_basename(__FILE__));
		}

		// REST API Route
		if (!defined('WPGENS_LOYALTY_REST_API_ROUTE')) {
			define('WPGENS_LOYALTY_REST_API_ROUTE', 'sewpgens-loyalty/v1');
		}

	}

	/**
	 * Load plugin classes and register hooks once WooCommerce is available.
	 *
	 * Runs on plugins_loaded (priority 1) and from activate(). Safe to call more than once.
	 *
	 * @internal
	 * @return void
	 */
	public function init_hooks()
	{
		if ($this->hooks_initialized) {
			return;
		}

		// Check WooCommerce dependency
		if (!class_exists('WooCommerce')) {
			add_action('admin_notices', [$this, 'woocommerce_missing_notice']);
			return;
		}

		$this->hooks_initialized = true;

		require_once WPGENS_LOYALTY_PLUGIN_PATH . 'modules/points/class-database.php';
		require_once WPGENS_LOYALTY_PLUGIN_PATH . 'modules/ranks/class-ranks-database.php';
		require_once WPGENS_LOYALTY_PLUGIN_PATH . 'includes/class-enums.php';
		require_once WPGENS_LOYALTY_PLUGIN_PATH . 'includes/class-autoloader.php';

		// Initialize API routes and cron before init
		WPGL_Cron::init();
		WPGL_Points_API::init();
		WPGL_Ranks_API::init();
		WPGL_Referrals_API::init();
		WPGL_Admin_General_API::init();
		WPGL_Widget_API::init();

		// Prevent caching plugins (LiteSpeed, etc.) from caching REST API responses
		add_filter('rest_post_dispatch', [$this, 'add_no_cache_headers'], 10, 3);

		// Initialize Widget

		// Initialize admin components after plugins loaded
		add_action('plugins_loaded', [$this, 'init_components']);

		// Load text domain on init (WordPress 6.7+ requirement)
		add_action('init', [$this, 'load_textdomain']);
	}

	public function woocommerce_missing_notice()
	{
		echo '<div class="error"><p>' . esc_html('Seative Loyalty Program requires WooCommerce to be installed and active.') . '</p></div>';
	}

	public static function activate()
	{
		// plugins_loaded has already fired during activation, so bootstrap (autoloader etc.) here.
		self::instance()->init_hooks();
		if (!class_exists('WPGL_Database')) {
			return; // WooCommerce missing: the admin notice explains why.
		}

		// Ensure database is created first
		WPGL_Database::install();
		WPGL_Ranks_Database::install();

		// Initialize default settings for all modules
		WPGL_Referrals_Settings::init_default_settings();
		WPGL_Points_Settings::init_default_settings();
		WPGL_Ranks_Settings::init_default_settings();
		WPGL_Widget_Settings::init_default_settings();

		// Register loyalty points endpoint before flushing
		add_rewrite_endpoint('loyalty-program', EP_PAGES);

		flush_rewrite_rules();
		// Schedule cron events
		do_action('sewpgens_loyalty_activate');
	}

	public function init_components()
	{
		// Initialize admin components
		if (is_admin()) {
			WPGL_Admin_Menu::init();
			WPGL_Admin_Assets::init();
			WPGL_Reset_Points::register_status_tools();
		} else {
			// Initialize frontend components
			WPGL_Frontend_Assets::init();
			WPGL_Widget_Frontend::init();
		}

		// Initialize refund/cancellation points handling (must run on both frontend and admin)
		WPGL_Refund_Points::init();

		// Initialize points backfill tool (batch runner must be registered on both
		// frontend and admin so the Action Scheduler runner can execute it)
		WPGL_Points_Backfill::init();

		// Initialize central loyalty hooks (independent of individual modules)
		WPGL_Loyalty_Hooks::init();

		// Initialize enrollment/opt-in gate (must be before module init so filters are in place)
		WPGL_Enrollment::init();

		// Initialize core modules
		WPGL_Points_Settings::maybe_add_telegram_action();
		WPGL_Points_Core::init();
		WPGL_Ranks_Core::init();
		WPGL_Referrals_Core::init();

		// Initialize Integrations
		WPGL_Klaviyo::init();
		WPGL_OmniSend::init();
		WPGL_Mailchimp::init();
		WPGL_Brevo::init();
		WPGL_JudgeMe::init();
		WPGL_Cusrev::init();
		WPGL_WooCommerce_Subscription::init();
		WPGL_Wpc_Composite_Products::init();
		WPGL_Product_Addons::init();
		WPGL_Woo_Discount_Rules::init();
		// WPGL_Refer_A_Friend::init(); // Disabled for Loyalty
		WPGL_Paid_Memberships_Pro::init();
		WPGL_Migration::init();
		WPGL_Multicurrency::init();
		WPGL_WPML::init();
		WPGL_TranslatePress::init();

		// Initialize shortcodes
		WPGL_Shortcodes::init();

		// Initialize blocks
		add_action('init', array('WPGL_Blocks', 'init'));
	}

	public static function deactivate()
	{
		// Cleanup tasks
		do_action('sewpgens_loyalty_deactivate');

		// Flush rewrite rules to clean up custom endpoints
		flush_rewrite_rules();
	}

	public function load_textdomain()
	{
		load_plugin_textdomain(WPGENS_LOYALTY_TEXT_DOMAIN, false, dirname(WPGENS_LOYALTY_PLUGIN_BASENAME) . '/languages');
	}

	public function add_no_cache_headers($response, $server, $request)
	{
		if (strpos($request->get_route(), '/' . WPGENS_LOYALTY_REST_API_ROUTE . '/') === 0) {
			$response->header('Cache-Control', 'no-cache, no-store, must-revalidate');
			$response->header('Pragma', 'no-cache');
			$response->header('Expires', '0');
		}

		return $response;
	}
}

add_action('before_woocommerce_init', function () {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
	}
});

// Initialize plugin
Loyalty_Plugin::instance();
