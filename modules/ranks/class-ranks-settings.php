<?php
/**
 * Central settings definitions for the ranks system
 */
class WPGL_Ranks_Settings
{
	const OPTION_RANKS_SETTINGS = 'sewpgens_loyalty_ranks_settings';
	const OPTION_RANKS_DB_VERSION = 'sewpgens_loyalty_ranks_db_version';
	const OPTION_PROGRAM_ACTIVE = 'sewpgens_loyalty_ranks_program_active';

	public static function get_default_ranks()
	{
		return [
			[
				'name' => 'Bronze',
				'points_required' => 0,
				'icon' => '',
				'benefits' => '',
				'active' => 1
			],
			[
				'name' => 'Silver',
				'points_required' => 650,
				'icon' => '',
				'benefits' => '',
				'active' => 1
			],
			[
				'name' => 'Gold',
				'points_required' => 1200,
				'icon' => '',
				'benefits' => '',
				'active' => 1
			],
		];
	}

	public static function get_default_settings()
	{
		return [
			'rankResetPeriod' => 'lifetime', // 'lifetime', 'calendar_year', or 'rolling_year'
			'rankingSystem' => 'points',
			'startDate' => gmdate('Y-m-d'),
			'autoIssueRewards' => false,
			'branding' => [
				'title' => 'Your current rank: {{rank}}',
				'subtitle' => 'Earn points to reach higher ranks and unlock more rewards.',
				'primary_color' => '#be8b3b',
			],
		];
	}

	/**
	 * Initialize default settings on plugin activation
	 */
	public static function init_default_settings()
	{
		$settings = get_option('sewpgens_loyalty_ranks_settings', false);
		if ($settings === false) {
			$default_settings = self::get_default_settings();
			update_option('sewpgens_loyalty_ranks_settings', wp_json_encode($default_settings));
		}
	}
}