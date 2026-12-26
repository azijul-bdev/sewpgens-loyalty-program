<?php

/**
 * Integration with "Customer Reviews for WooCommerce" (CusRev).
 *
 * CusRev does not replace WooCommerce reviews — it stores them as native WC
 * reviews (WordPress comments with comment_type = 'review') and fires the
 * standard `comment_post` action (natively via wp_new_comment on its on-site
 * form, and manually after wp_insert_comment on its order/reminder forms). It
 * also integrates with WordPress comment moderation, so `transition_comment_status`
 * fires when a pending review is approved.
 *
 * Because of that, our existing review-points hooks in WPGL_Points_Hooks
 * (comment_post + transition_comment_status) already award points for CusRev
 * reviews — no extra points code is required here.
 *
 * What IS required: the "earn points for reviewing" notice. Our native notice
 * hangs off `comment_form_top`, which never fires when CusRev renders its own
 * on-site review form (that form uses CusRev's `cr-review-form.php` template,
 * not WordPress's comment_form()). This integration renders the same notice on
 * CusRev's own hook, `cr_review_form_header`, which fires at the top of the
 * CusRev form.
 *
 * The two form renderers are mutually exclusive on any given page (CusRev shows
 * either its own form OR an enhanced native form), so the notice never doubles.
 * WPGL_Points_Products::$review_notice_rendered guards against a double render
 * regardless, satisfying the "replace, don't duplicate" behavior.
 */
class WPGL_Cusrev
{
	/**
	 * Initialize the integration.
	 */
	public static function init()
	{
		if (!self::is_active()) {
			return;
		}

		// Render the review points notice above CusRev's own on-site review form.
		add_action('cr_review_form_header', [__CLASS__, 'render_review_notice'], 10, 1);
	}

	/**
	 * Detect whether CusRev is active.
	 *
	 * @return bool
	 */
	public static function is_active()
	{
		return class_exists('Ivole')
			|| class_exists('CR_Reviews')
			|| defined('IVOLE_CONTENT_DIR');
	}

	/**
	 * Render the "earn points for reviewing" notice at the top of CusRev's form.
	 *
	 * @param int $product_id Product being reviewed (unused; the notice text is
	 *                        product-agnostic, driven by the review earning action).
	 */
	public static function render_review_notice($product_id = 0)
	{
		if (!class_exists('WPGL_Points_Products') || !class_exists('WPGL_Points_Core')) {
			return;
		}

		if (WPGL_Points_Products::$review_notice_rendered) {
			return;
		}

		$html = WPGL_Points_Products::get_review_points_earning_html();
		if ($html === '') {
			return;
		}

		WPGL_Points_Products::$review_notice_rendered = true;
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
