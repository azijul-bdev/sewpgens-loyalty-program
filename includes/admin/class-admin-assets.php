<?php

/**
 * Handle backend scripts
 *
 * @since     1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_Admin_Assets
{
	private static $instance = null;

	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		add_action('admin_enqueue_scripts', [__CLASS__, 'admin_enqueue_scripts'], 10, 1);
	}

	/**
	 * Enqueue Backend Scripts
	 *
	 * @since 1.0.0
	 */
	public static function admin_enqueue_scripts()
	{
		$currentScreen = get_current_screen();
		$screenID = $currentScreen->id;
		if ($screenID === "woocommerce_page_sewpgens-loyalty-program") {
			$apiNonce = wp_create_nonce('wp_rest');
			$root = rest_url(WPGENS_LOYALTY_REST_API_ROUTE . '/');
			$baseUrl = WPGENS_LOYALTY_PLUGIN_URL; // can be used for assets

			/** @disregard */
			if (defined('WPGENS_LOYALTY_DEV') && WPGENS_LOYALTY_DEV) {
?>
				<script>
					var sewpgens_loyalty = {
						apiNonce: '<?php echo esc_js($apiNonce); ?>',
						root: '<?php echo esc_js($root); ?>',
						baseUrl: '<?php echo esc_js($baseUrl); ?>',
						currency: '<?php echo esc_js(function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD'); ?>',
					}
				</script>
				<script type="module">
					import RefreshRuntime from "http://localhost:5178/@react-refresh"
					RefreshRuntime.injectIntoGlobalHook(window)
					window.$RefreshReg$ = () => {}
					window.$RefreshSig$ = () => (type) => type
					window.__vite_plugin_react_preamble_installed__ = true
				</script>
				<script type="module" src="http://localhost:5178/@vite/client"></script>
				<script type="module" src="http://localhost:5178/src/main.tsx"></script>
<?php
			} else {
				// Version by file time so edits to the built bundle are not served from browser cache.
				$script_file    = WPGENS_LOYALTY_PLUGIN_PATH . 'includes/admin/assets/js/index.js';
				$script_version = file_exists($script_file) ? WPGENS_LOYALTY_VERSION . '.' . filemtime($script_file) : WPGENS_LOYALTY_VERSION;

				wp_enqueue_script('sewpgens-loyalty-backend', WPGENS_LOYALTY_PLUGIN_URL . 'includes/admin/assets/js/index.js', array('wp-i18n'), $script_version, true);
				wp_localize_script(
					'sewpgens-loyalty-backend',
					'sewpgens_loyalty',
					array(
						'apiNonce'     => $apiNonce,
						'root'          => $root,
						'baseUrl'   => $baseUrl,
						'currency'   => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
						/**
						 * Filter the logo shown at the top of the admin sidebar.
						 *
						 * @param string $logo_url Logo image URL.
						 */
						'logoUrl'    => apply_filters('sewpgens_loyalty_admin_logo_url', WPGENS_LOYALTY_PLUGIN_URL . 'assets/images/units-logo.png'),
					)
				);
			}
		}
	}
}

WPGL_Admin_Assets::init();
