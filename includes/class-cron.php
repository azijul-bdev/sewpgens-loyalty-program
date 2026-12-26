<?php

/**
 * Handles cron jobs for the loyalty program
 */

defined('ABSPATH') || exit;

/**
 * WPGL_Cron class
 */
class WPGL_Cron
{
	/**
	 * Initialize the cron jobs
	 */
	public static function init()
	{
		// Register activation and deactivation hooks
		add_action('sewpgens_loyalty_activate', [__CLASS__, 'schedule_events']);
		add_action('sewpgens_loyalty_deactivate', [__CLASS__, 'unschedule_events']);
	}

	/**
	 * Schedule cron events
	 */
	public static function schedule_events()
	{
		// Schedule daily cron if not already scheduled
		if (!wp_next_scheduled('sewpgens_loyalty_daily_cron')) {
			wp_schedule_event(time(), 'daily', 'sewpgens_loyalty_daily_cron');
		}
	}

	/**
	 * Unschedule cron events
	 */
	public static function unschedule_events()
	{
		// Clear scheduled hooks
		$timestamp = wp_next_scheduled('sewpgens_loyalty_daily_cron');
		if ($timestamp) {
			wp_unschedule_event($timestamp, 'sewpgens_loyalty_daily_cron');
		}
	}

}
