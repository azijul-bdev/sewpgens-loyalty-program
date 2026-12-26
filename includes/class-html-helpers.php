<?php

/**
 * HTML Helper Functions
 * 
 * Provides safe HTML sanitization and rendering utilities
 * 
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_HTML_Helpers
{
	/**
	 * Safely output SVG icons with proper sanitization
	 * 
	 * @param string $svg_content SVG content to sanitize
	 * @return string Sanitized SVG content
	 */
	public static function kses_svg($svg_content)
	{
		$allowed_html = [
			'svg' => [
				'xmlns' => true,
				'viewbox' => true,
				'viewBox' => true,
				'fill' => true,
				'stroke' => true,
				'stroke-width' => true,
				'stroke-linecap' => true,
				'stroke-linejoin' => true,
				'width' => true,
				'height' => true,
				'class' => true,
				'style' => true,
			],
			'path' => [
				'd' => true,
				'fill' => true,
				'stroke' => true,
				'stroke-width' => true,
				'stroke-linecap' => true,
				'stroke-linejoin' => true,
				'fill-rule' => true,
				'clip-rule' => true,
			],
			'circle' => [
				'cx' => true,
				'cy' => true,
				'r' => true,
				'fill' => true,
				'stroke' => true,
			],
			'rect' => [
				'x' => true,
				'y' => true,
				'width' => true,
				'height' => true,
				'rx' => true,
				'ry' => true,
				'fill' => true,
				'stroke' => true,
			],
			'line' => [
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
				'stroke' => true,
			],
			'polyline' => [
				'points' => true,
				'fill' => true,
				'stroke' => true,
			],
			'img' => [
				'src' => [],
				'alt' => [],
				'style' => []
			],
		];

		return wp_kses($svg_content, $allowed_html);
	}
}