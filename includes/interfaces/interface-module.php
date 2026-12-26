<?php

interface WPGL_Module
{
	/**
	 * Initialize the module
	 */
	public static function init();

	/**
	 * Check if the module is active
	 * 
	 * @return bool
	 */
	public static function is_active();

	/**
	 * Get module settings
	 * 
	 * @return array
	 */
	public static function get_settings();
}
