<?php

/**
 * Logger class for handling debug messages
 */
class WPGL_Logger
{
	/**
	 * Get WooCommerce logger instance
	 * 
	 * @return WC_Logger|null
	 */
	private static function get_wc_logger()
	{
		if (function_exists('wc_get_logger')) {
			return wc_get_logger();
		}
		return null;
	}

	/**
	 * Log a debug message
	 * 
	 * @param string $message Message to log
	 * @param array $context Optional context data
	 */
	public static function debug($message, $context = [])
	{
		if (!empty($context)) {
			$message = sprintf(
				"%s | Context: %s",
				$message,
				wp_json_encode($context, JSON_UNESCAPED_SLASHES)
			);
		}

		$formatted_message = "WPGENS POINTS AND REWARDS DEBUG: " . $message;

		// Log to error_log only if WP_DEBUG is enabled
		if (defined('WP_DEBUG') && WP_DEBUG) {
			// @codingStandardsIgnoreLine WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log($formatted_message);
		}

		// Always log to WooCommerce logger if available
		$wc_logger = self::get_wc_logger();
		if ($wc_logger) {
			$wc_logger->debug($formatted_message, array('source' => 'wp-gens-points-and-rewards'));
		}
	}

	/**
	 * Log points calculation
	 * 
	 * @param string $message Message to log
	 * @param array $context Optional context data
	 */
	public static function points($message, $context = [])
	{
		self::debug("Points Calculation: " . $message, $context);
	}

	/**
	 * Log order related events
	 * 
	 * @param string $message Message to log
	 * @param array $context Optional context data
	 */
	public static function order($message, $context = [])
	{
		self::debug("Order: " . $message, $context);
	}

	/**
	 * Log database operations
	 * 
	 * @param string $message Message to log
	 * @param array $context Optional context data
	 */
	public static function db($message, $context = [])
	{
		self::debug("Database: " . $message, $context);
	}

	/**
	 * Log product related events
	 * 
	 * @param string $message Message to log
	 * @param array $context Optional context data
	 */
	public static function product($message, $context = [])
	{
		self::debug("Product: " . $message, $context);
	}
}