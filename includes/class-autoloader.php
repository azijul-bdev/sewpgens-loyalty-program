<?php

class WPGL_Autoloader
{
	public static function init()
	{
		spl_autoload_register([__CLASS__, 'autoload']);
	}

	public static function autoload($class_name)
	{
		// Only handle our plugin classes
		if (strpos($class_name, 'WPGL_') !== 0) {
			return;
		}

		// Convert class name to file path (remove WPGL_ prefix)
		$base_name = strtolower(substr($class_name, 5)); // Remove WPGL_
		$file_name = 'class-' . str_replace('_', '-', $base_name) . '.php';
		$interface_name = 'interface-' . str_replace(['wpgl_', '_'], ['', '-'], $base_name) . '.php';

		// Check in includes/interfaces directory first
		$file = WPGENS_LOYALTY_PLUGIN_PATH . 'includes/interfaces/' . $interface_name;

		if (file_exists($file)) {
			// The following require is safe because we are checking if the file exists and it is not a user input.
			// nosemgrep audit.php.lang.security.file.inclusion-arg.
			require_once $file;
			return;
		}

		// Check in includes directory
		$file = WPGENS_LOYALTY_PLUGIN_PATH . 'includes/' . $file_name;
		if (file_exists($file)) {
			// The following require is safe because we are checking if the file exists and it is not a user input.
			// nosemgrep audit.php.lang.security.file.inclusion-arg.
			require_once $file;
			return;
		}

		// Check in integrations directory
		$file = WPGENS_LOYALTY_PLUGIN_PATH . 'includes/integrations/' . $file_name;
		if (file_exists($file)) {
			// The following require is safe because we are checking if the file exists and it is not a user input.
			// nosemgrep audit.php.lang.security.file.inclusion-arg.
			require_once $file;
			return;
		}

		// Check in blocks directory
		$file = WPGENS_LOYALTY_PLUGIN_PATH . 'blocks/' . $file_name;
		if (file_exists($file)) {
			// The following require is safe because we are checking if the file exists and it is not a user input.
			// nosemgrep audit.php.lang.security.file.inclusion-arg.
			require_once $file;
			return;
		}

	// Check in modules directories
	$modules = ['points', 'referrals', 'ranks', 'widget'];
	foreach ($modules as $module) {
		$file = WPGENS_LOYALTY_PLUGIN_PATH . 'modules/' . $module . '/' . $file_name;
		if (file_exists($file)) {
			// The following require is safe because we are checking if the file exists and it is not a user input.
			// nosemgrep audit.php.lang.security.file.inclusion-arg.
			require_once $file;
			return;
		}
	}

	// Check in admin directory
	$file = WPGENS_LOYALTY_PLUGIN_PATH . 'includes/admin/' . $file_name;
	if (file_exists($file)) {
		// The following require is safe because we are checking if the file exists and it is not a user input.
		// nosemgrep audit.php.lang.security.file.inclusion-arg.
		require_once $file;
		return;
	}
	}
}

WPGL_Autoloader::init();
