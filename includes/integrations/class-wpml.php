<?php

/**
 * WPML Integration
 *
 * Translates loyalty email fields via WPML String Translation and switches
 * the WPML language to the recipient's during each email send, so templates
 * and placeholder URLs resolve against the right locale.
 *
 * Listens to generic hooks fired by WPGL_Emails and WPGL_Points_Expiry:
 *   - filter: sewpgens_loyalty_email_settings
 *   - action: sewpgens_loyalty_emails_saved
 *   - action: sewpgens_loyalty_before_send_email / after_send_email
 */
class WPGL_WPML
{
	const STRING_CONTEXT = 'sewpgens-loyalty-emails';

	/** Email fields exposed to translators. */
	private static $translatable_fields = ['subject', 'template', 'title', 'buttonLabel'];

	/** Stack of languages captured by before_send_email, popped by after_send_email. */
	private static $language_stack = [];

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		add_filter('sewpgens_loyalty_email_settings', [__CLASS__, 'translate_email_settings']);
		add_action('sewpgens_loyalty_emails_saved', [__CLASS__, 'register_strings']);
		add_action('sewpgens_loyalty_before_send_email', [__CLASS__, 'switch_language'], 10, 2);
		add_action('sewpgens_loyalty_after_send_email', [__CLASS__, 'restore_language'], 10, 2);
	}

	private static function is_active()
	{
		// WPML exposes both hooks when ST is available; either check is enough.
		return has_filter('wpml_translate_single_string') || has_action('wpml_switch_language');
	}

	/**
	 * Translate email field strings using WPML String Translation.
	 * Current WPML language is used — callers that want a recipient's
	 * language should switch first via sewpgens_loyalty_before_send_email.
	 */
	public static function translate_email_settings($settings)
	{
		if (!is_array($settings)) {
			return $settings;
		}

		foreach ($settings as $email_key => &$fields) {
			if (!is_array($fields)) {
				continue;
			}
			foreach (self::$translatable_fields as $field) {
				if (!isset($fields[$field]) || $fields[$field] === '') {
					continue;
				}
				$fields[$field] = apply_filters(
					'wpml_translate_single_string',
					$fields[$field],
					self::STRING_CONTEXT,
					$email_key . '_' . $field
				);
			}
		}
		unset($fields);

		return $settings;
	}

	/**
	 * Register admin-saved email fields as source strings for translators.
	 */
	public static function register_strings($settings)
	{
		if (!is_array($settings)) {
			return;
		}

		foreach ($settings as $email_key => $fields) {
			if (!is_array($fields)) {
				continue;
			}
			foreach (self::$translatable_fields as $field) {
				if (!isset($fields[$field]) || $fields[$field] === '') {
					continue;
				}
				do_action(
					'wpml_register_single_string',
					self::STRING_CONTEXT,
					$email_key . '_' . $field,
					(string) $fields[$field]
				);
			}
		}
	}

	/**
	 * Switch WPML language to the recipient's, resolved from their latest
	 * WooCommerce order's `wpml_language` meta (set by WCML at checkout).
	 */
	public static function switch_language($email_type, $user_id)
	{
		$user_id = (int) $user_id;
		$lang = self::resolve_user_language($user_id);

		if (!$lang) {
			self::$language_stack[] = null;
			return;
		}

		$previous = apply_filters('wpml_current_language', null);
		do_action('wpml_switch_language', $lang);
		self::$language_stack[] = $previous;
	}

	/**
	 * Restore language captured by switch_language().
	 */
	public static function restore_language($email_type, $user_id)
	{
		if (empty(self::$language_stack)) {
			return;
		}

		$previous = array_pop(self::$language_stack);
		if ($previous) {
			do_action('wpml_switch_language', $previous);
		}
	}

	/**
	 * Resolve a user's preferred language via their most recent order
	 * (option B: piggyback on WCML's order meta, no new capture logic).
	 *
	 * @return string|null Language code, or null when unavailable.
	 */
	private static function resolve_user_language($user_id)
	{
		if (!$user_id || !function_exists('wc_get_orders')) {
			return null;
		}

		$order_ids = wc_get_orders([
			'customer_id' => $user_id,
			'limit'       => 1,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'return'      => 'ids',
		]);

		if (empty($order_ids)) {
			return null;
		}

		$order = wc_get_order($order_ids[0]);
		$lang = $order ? $order->get_meta('wpml_language') : '';

		return $lang ?: null;
	}
}
