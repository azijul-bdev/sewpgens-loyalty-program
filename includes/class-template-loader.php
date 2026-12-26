<?php

defined('ABSPATH') || exit;

/**
 * Template Loader
 *
 * @since 1.0.0
 */
class WPGL_Template_Loader
{

	/**
	 * Get template path
	 *
	 * @param string $template_name Template name.
	 * @return string
	 */
	public static function locate_template($template_name)
	{
		$template = '';

		// Look in yourtheme/sewpgens-loyalty/ and yourtheme/
		$template = locate_template([
			'sewpgens-loyalty/' . $template_name,
			$template_name,
		]);

		// Get default template from plugin
		if (!$template) {
			$template = WPGENS_LOYALTY_PLUGIN_PATH . 'templates/' . $template_name;
		}

		return apply_filters('sewpgens_loyalty_locate_template', $template, $template_name);
	}

	/**
	 * Get and include template file
	 *
	 * @param string $template_name Template name.
	 * @param array  $args          Arguments passed to template.
	 */
	public static function get_template($template_name, $args = [])
	{
		$template_path = self::locate_template($template_name);

		if (!file_exists($template_path)) {
			/* translators: %s: Template path that does not exist */
			_doing_it_wrong(__FUNCTION__, sprintf(esc_html__('%s does not exist.', WPGENS_LOYALTY_TEXT_DOMAIN), '<code>' . esc_html($template_path) . '</code>'), '1.0.0');
			return;
		}

		// Allow 3rd party plugin filter template file from their plugin.
		$filter_template = apply_filters('sewpgens_loyalty_get_template', $template_path, $template_name, $args);

		if ($filter_template !== $template_path) {
			if (!file_exists($filter_template)) {
				/* translators: %s: Template path that does not exist */
				_doing_it_wrong(__FUNCTION__, sprintf(esc_html__('%s does not exist.', WPGENS_LOYALTY_TEXT_DOMAIN), '<code>' . esc_html($filter_template) . '</code>'), '1.0.0');
				return;
			}
			$template_path = $filter_template;
		}

		$args = apply_filters('sewpgens_loyalty_template_args', $args, $template_name);

		if (!empty($args) && is_array($args)) {
			extract($args); // @codingStandardsIgnoreLine
		}


		// Exclusion reason: The template path is determined through WordPress's locate_template() function which is secure and only looks in specific directories
		// nosemgrep audit.php.lang.security.file.inclusion-arg
		include $template_path;
	}
}
