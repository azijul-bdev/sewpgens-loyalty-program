<?php

class WPGL_Container
{
	private static $services = [];
	private static $instances = [];

	public static function register($name, $callback)
	{
		self::$services[$name] = $callback;
	}

	public static function get($name)
	{
		if (!isset(self::$instances[$name])) {
			if (isset(self::$services[$name])) {
				self::$instances[$name] = call_user_func(self::$services[$name]);
			} else {
				return null;
			}
		}
		return self::$instances[$name];
	}

	public static function reset()
	{
		self::$instances = [];
	}
}

// // Usage in Points module
// Loyalty_Container::register('points', function() {
//     return new Points_Core();
// });

// // Access from Ranks module
// $points = Loyalty_Container::get('points')->get_balance($user_id);