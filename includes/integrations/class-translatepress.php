<?php

/**
 * TranslatePress Integration
 *
 * The widget renders inside an iframe, which puts its content out of reach of
 * TranslatePress's visual editor (TP can't traverse iframe boundaries to pick
 * strings). This integration server-side translates the admin-entered widget
 * strings before they reach the iframe, and registers unknown strings with TP
 * so they appear in TranslatePress -> Translate Site -> String Translation.
 *
 * Hooks the generic widget config filter exposed by the widget module:
 *   - filter: sewpgens_loyalty_widget_config
 */
class WPGL_TranslatePress
{
	/**
	 * Camel-case config keys whose values are admin-entered text.
	 * Only strings that TP cannot reach (iframe content) are listed —
	 * gettext-wrapped strings under config.i18n are picked up by TP's
	 * gettext scanner automatically.
	 */
	private static $translatable_keys = [
		'launcherText',
		'headerTitle',
		'headerSubtitle',
		'pointsTitle',
		'pointsDescription',
		'pointsEarnTitle',
		'pointsRedeemTitle',
		'pointsRedeemButtonText',
		'pointsRewardSuccessText',
		'referralTitle',
		'referralDescription',
		'refLinkTopTitle',
		'refLinkTopText',
		'ranksTitle',
		'ranksDescription',
		'couponsTitle',
		'couponsDescription',
		'earnTitle',
		'earnBackBtn',
		'redeemTitle',
		'redeemDescription',
		'redeemClaimBtn',
		'guestTitle',
		'guestDescription',
		'guestButtonText',
	];

	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		add_filter('sewpgens_loyalty_widget_config', [__CLASS__, 'translate_widget_config']);
	}

	private static function is_active()
	{
		return class_exists('TRP_Translate_Press');
	}

	/**
	 * Translate admin-entered widget strings into the current TP language.
	 * Unknown strings are auto-registered by TP for translation in its UI.
	 */
	public static function translate_widget_config($config)
	{
		if (!is_array($config)) {
			return $config;
		}

		$language = self::resolve_language();
		$default = self::default_language();

		// Skip when no language resolved or already on the default language.
		if (!$language || ($default && $language === $default)) {
			return $config;
		}

		$sources = [];
		foreach (self::$translatable_keys as $key) {
			if (isset($config[$key]) && is_string($config[$key]) && $config[$key] !== '') {
				$sources[$key] = $config[$key];
			}
		}
		if (empty($sources)) {
			return $config;
		}

		$translated = self::process_strings(array_values($sources), $language);
		if (!is_array($translated)) {
			return $config;
		}

		$i = 0;
		foreach ($sources as $key => $_) {
			if (isset($translated[$i]) && is_string($translated[$i]) && $translated[$i] !== '') {
				$config[$key] = $translated[$i];
			}
			$i++;
		}

		return $config;
	}

	/**
	 * Resolve the active TP language. On translated front-end pages TP sets
	 * $TRP_LANGUAGE early. REST calls from those pages don't carry the prefix,
	 * so fall back to parsing the Referer URL through TP's url_converter.
	 */
	private static function resolve_language()
	{
		global $TRP_LANGUAGE;
		if (!empty($TRP_LANGUAGE)) {
			return $TRP_LANGUAGE;
		}

		if (defined('REST_REQUEST') && REST_REQUEST && !empty($_SERVER['HTTP_REFERER'])) {
			$referer = sanitize_text_field(wp_unslash($_SERVER['HTTP_REFERER']));
			$lang = self::language_from_url($referer);
			if ($lang) {
				return $lang;
			}
		}

		return self::default_language();
	}

	private static function language_from_url($url)
	{
		$trp = self::trp_instance();
		if (!$trp) {
			return null;
		}
		$url_converter = $trp->get_component('url_converter');
		if (is_object($url_converter) && method_exists($url_converter, 'get_lang_from_url_string')) {
			return $url_converter->get_lang_from_url_string($url);
		}
		return null;
	}

	private static function default_language()
	{
		$settings = get_option('trp_settings', []);
		return is_array($settings) && !empty($settings['default-language']) ? $settings['default-language'] : null;
	}

	/**
	 * Pass strings through TP's translation render. Returns a sparse array
	 * keyed by input index — only present for strings that have a translation.
	 * Untranslated strings get inserted into TP's DB so the admin can fill
	 * them in via String Translation. Returns null when TP's API isn't
	 * available.
	 */
	private static function process_strings($strings, $language)
	{
		$trp = self::trp_instance();
		if (!$trp) {
			return null;
		}
		$translation_render = $trp->get_component('translation_render');
		if (!is_object($translation_render) || !method_exists($translation_render, 'process_strings')) {
			return null;
		}
		$result = $translation_render->process_strings($strings, $language);
		return is_array($result) ? $result : null;
	}

	private static function trp_instance()
	{
		if (!class_exists('TRP_Translate_Press') || !method_exists('TRP_Translate_Press', 'get_trp_instance')) {
			return null;
		}
		$trp = TRP_Translate_Press::get_trp_instance();
		return (is_object($trp) && method_exists($trp, 'get_component')) ? $trp : null;
	}
}
