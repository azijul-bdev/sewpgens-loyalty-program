<?php

/**
 * Handles product-level points customization
 */
class WPGL_Points_Products
{
	private static $instance = null;

	/**
	 * Guards against rendering the review points notice twice in one request.
	 * The native WooCommerce form (comment_form_top) and third-party review
	 * forms (e.g. CusRev's cr_review_form_header) are mutually exclusive per
	 * page, but this flag makes "at most one notice" robust regardless.
	 *
	 * @var bool
	 */
	public static $review_notice_rendered = false;

	/**
	 * Initialize the class and set up hooks
	 */
	public static function init()
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		self::register_hooks();
	}

	/**
	 * Register hooks for product points customization
	 */
	private static function register_hooks()
	{
		// Product data tabs and fields
		add_filter('woocommerce_product_data_tabs', [__CLASS__, 'add_points_product_tab']);
		add_action('woocommerce_product_data_panels', [__CLASS__, 'add_points_product_fields']);
		add_action('woocommerce_process_product_meta', [__CLASS__, 'save_points_product_fields']);

		// Variation fields
		add_action('woocommerce_product_after_variable_attributes', [__CLASS__, 'add_variation_points_fields'], 10, 3);
		add_action('woocommerce_save_product_variation', [__CLASS__, 'save_variation_points_fields'], 10, 2);

		// Quick edit and bulk edit
		add_action('woocommerce_product_quick_edit_end', [__CLASS__, 'add_quick_edit_fields']);
		add_action('woocommerce_product_bulk_edit_end', [__CLASS__, 'add_bulk_edit_fields']);
		add_action('woocommerce_product_quick_edit_save', [__CLASS__, 'save_quick_edit_fields']);
		add_action('woocommerce_product_bulk_edit_save', [__CLASS__, 'save_bulk_edit_fields']);

		// Review points display
		add_action('comment_form_top', [__CLASS__, 'display_review_points_earning']);

		// Product points display
		add_action('woocommerce_before_add_to_cart_form', [__CLASS__, 'display_points_earning_above_price'], 10);

		// Archive page points display
		add_action('woocommerce_after_shop_loop_item_title', [__CLASS__, 'display_points_earning_on_archive'], 15);

		// Points-only purchase functionality
		add_filter('woocommerce_product_single_add_to_cart_text', [__CLASS__, 'modify_add_to_cart_text'], 10, 2);
		add_filter('woocommerce_product_add_to_cart_text', [__CLASS__, 'modify_add_to_cart_text'], 10, 2);
		add_action('woocommerce_add_to_cart', [__CLASS__, 'handle_points_only_add_to_cart'], 10, 6);
		add_filter('woocommerce_get_price_html', [__CLASS__, 'modify_price_display'], 10, 2);

		// Display points cost in cart and checkout for points-only products
		add_filter('woocommerce_cart_item_price', [__CLASS__, 'modify_cart_item_price'], 10, 3);
		add_filter('woocommerce_cart_item_subtotal', [__CLASS__, 'modify_cart_item_subtotal'], 10, 3);

		// Validate cart quantities for points-only products
		add_filter('woocommerce_update_cart_validation', [__CLASS__, 'validate_cart_quantities'], 10, 4);
		add_filter('woocommerce_add_to_cart_validation', [__CLASS__, 'validate_add_to_cart'], 10, 3);

		// Final checkout validation - safety net to prevent any bypass
		add_action('woocommerce_checkout_process', [__CLASS__, 'validate_checkout_points']);
		add_action('woocommerce_before_cart', [__CLASS__, 'validate_cart_points']);

		// Integrate product-level multipliers with checkout points system
		add_filter('sewpgens_loyalty_calculate_points_discount', [__CLASS__, 'calculate_discount_with_product_multipliers'], 10, 3);

		// Remove points-only products when points coupon is removed
		add_action('woocommerce_removed_coupon', [__CLASS__, 'remove_points_only_products_on_coupon_removal']);

		// Update points coupon when cart quantities change
		add_action('woocommerce_after_cart_item_quantity_update', [__CLASS__, 'update_points_coupon_on_cart_change'], 10, 4);
		add_action('woocommerce_cart_item_removed', [__CLASS__, 'update_points_coupon_on_cart_change']);
	}

	/**
	 * Add loyalty points tab to product data tabs
	 */
	public static function add_points_product_tab($tabs)
	{
		$tabs['loyalty_points'] = [
			'label' => __('Loyalty Points', WPGENS_LOYALTY_TEXT_DOMAIN),
			'target' => 'loyalty_points_product_data',
			'class' => ['show_if_simple', 'show_if_variable', 'show_if_external', 'show_if_booking', 'show_if_subscription', 'show_if_variable-subscription'],
			'priority' => 85,
		];

		return $tabs;
	}

	/**
	 * Add fields to loyalty points product tab
	 */
	public static function add_points_product_fields()
	{
		global $post;

		echo '<div id="loyalty_points_product_data" class="panel woocommerce_options_panel show_if_simple show_if_variable show_if_external show_if_booking show_if_subscription show_if_variable-subscription">';

		// Add nonce field for security
		wp_nonce_field('sewpgens_loyalty_points_save', 'sewpgens_loyalty_points_nonce');

		// Disable points for this product
		woocommerce_wp_checkbox([
			'id' => '_sewpgens_loyalty_points_disabled',
			'label' => __('Disable Points', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Check this to disable points earning for this product.', WPGENS_LOYALTY_TEXT_DOMAIN),
		]);

		// Determine current points type from saved meta
		$product = wc_get_product($post->ID);
		$saved_fixed = $product ? $product->get_meta('_sewpgens_loyalty_points_fixed') : '';
		$saved_rate = $product ? $product->get_meta('_sewpgens_loyalty_points_per_currency') : '';
		$current_type = 'default';
		if ($saved_fixed !== '' && $saved_fixed !== false) {
			$current_type = 'fixed';
		} elseif ($saved_rate !== '' && $saved_rate !== false) {
			$current_type = 'rate';
		}

		// Points type selector
		woocommerce_wp_select([
			'id' => '_sewpgens_loyalty_points_type',
			'label' => __('Points Earning', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('How points are calculated for this product.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'options' => [
				'default' => __('Default (global settings)', WPGENS_LOYALTY_TEXT_DOMAIN),
				'fixed' => __('Fixed points', WPGENS_LOYALTY_TEXT_DOMAIN),
				'rate' => __('Custom rate (per currency unit)', WPGENS_LOYALTY_TEXT_DOMAIN),
			],
			'value' => $current_type,
		]);

		// Fixed points field (shown when type is "fixed")
		woocommerce_wp_text_input([
			'id' => '_sewpgens_loyalty_points_fixed',
			'label' => __('Points Amount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Exact number of points earned when purchasing this product.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'type' => 'number',
			'custom_attributes' => [
				'step' => '1',
				'min' => '0',
			],
		]);

		// Points per currency unit field (shown when type is "rate")
		woocommerce_wp_text_input([
			'id' => '_sewpgens_loyalty_points_per_currency',
			'label' => __('Points per Currency Unit', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Points per currency unit (e.g., 2 = 2 points per $1). Product price will be multiplied by this value.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'type' => 'number',
			'custom_attributes' => [
				'step' => '0.01',
				'min' => '0',
			],
		]);

		// Points-only purchase
		woocommerce_wp_checkbox([
			'id' => '_sewpgens_loyalty_points_only',
			'label' => __('Points-Only Purchase', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Check this to make this product purchasable ONLY with points (cannot be bought with money).', WPGENS_LOYALTY_TEXT_DOMAIN),
		]);

		echo '</div>';

		// Inline JS to toggle fields based on dropdown (simple + variations)
		?>
		<script>
		jQuery(function($) {
			// Simple product tab
			function togglePointsFields() {
				var type = $('#_sewpgens_loyalty_points_type').val();
				$('#_sewpgens_loyalty_points_fixed').closest('.form-field').toggle(type === 'fixed');
				$('#_sewpgens_loyalty_points_per_currency').closest('.form-field').toggle(type === 'rate');
			}
			$('#_sewpgens_loyalty_points_type').on('change', togglePointsFields);
			togglePointsFields();

			// Variations (delegated since they load dynamically)
			$('#woocommerce-product-data').on('change', 'select[name^="_sewpgens_loyalty_points_type"]', function() {
				var $select = $(this);
				var type = $select.val();
				$select.closest('.woocommerce_variation').find('.wpgl-variation-points-fixed').toggle(type === 'fixed');
				$select.closest('.woocommerce_variation').find('.wpgl-variation-points-rate').toggle(type === 'rate');
			});
			$('#woocommerce-product-data').on('woocommerce_variations_loaded', function() {
				$('select[name^="_sewpgens_loyalty_points_type"]').each(function() {
					var type = $(this).val();
					$(this).closest('.woocommerce_variation').find('.wpgl-variation-points-fixed').toggle(type === 'fixed');
					$(this).closest('.woocommerce_variation').find('.wpgl-variation-points-rate').toggle(type === 'rate');
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * Save product tab fields
	 */
	public static function save_points_product_fields($post_id)
	{
		// Check if our nonce is set and verify it
		if (!isset($_POST['sewpgens_loyalty_points_nonce']) || !wp_verify_nonce(sanitize_key($_POST['sewpgens_loyalty_points_nonce']), 'sewpgens_loyalty_points_save')) {
			return;
		}

		// Check user permissions
		if (!current_user_can('edit_product', $post_id)) {
			return;
		}

		$product = wc_get_product($post_id);

		// Save points disabled status
		$points_disabled = isset($_POST['_sewpgens_loyalty_points_disabled']) ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_disabled', $points_disabled);

		// Save points based on selected type — clear the unused field
		$points_type = isset($_POST['_sewpgens_loyalty_points_type']) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_type'])) : 'default';

		if ($points_type === 'fixed') {
			$points_fixed = isset($_POST['_sewpgens_loyalty_points_fixed']) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_fixed'])) : '';
			if ($points_fixed !== '') {
				$product->update_meta_data('_sewpgens_loyalty_points_fixed', intval($points_fixed));
			} else {
				$product->delete_meta_data('_sewpgens_loyalty_points_fixed');
			}
			$product->delete_meta_data('_sewpgens_loyalty_points_per_currency');
		} elseif ($points_type === 'rate') {
			$points_per_currency = isset($_POST['_sewpgens_loyalty_points_per_currency']) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_per_currency'])) : '';
			if ($points_per_currency !== '') {
				$product->update_meta_data('_sewpgens_loyalty_points_per_currency', floatval($points_per_currency));
			} else {
				$product->delete_meta_data('_sewpgens_loyalty_points_per_currency');
			}
			$product->delete_meta_data('_sewpgens_loyalty_points_fixed');
		} else {
			// Default — clear both custom overrides
			$product->delete_meta_data('_sewpgens_loyalty_points_fixed');
			$product->delete_meta_data('_sewpgens_loyalty_points_per_currency');
		}

		// Save points-only status
		$points_only = isset($_POST['_sewpgens_loyalty_points_only']) ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_only', $points_only);

		$product->save();
	}

	/**
	 * Add points fields to variation
	 */
	public static function add_variation_points_fields($loop, $variation_data, $variation)
	{
		woocommerce_wp_checkbox([
			'id' => "_sewpgens_loyalty_points_disabled{$loop}",
			'name' => "_sewpgens_loyalty_points_disabled[{$loop}]",
			'label' => __('Disable Points for this variation', WPGENS_LOYALTY_TEXT_DOMAIN),
			'value' => get_post_meta($variation->ID, '_sewpgens_loyalty_points_disabled', true),
			'wrapper_class' => 'form-row form-row-full',
		]);

		// Determine current type for this variation
		$saved_fixed = get_post_meta($variation->ID, '_sewpgens_loyalty_points_fixed', true);
		$saved_rate = get_post_meta($variation->ID, '_sewpgens_loyalty_points_per_currency', true);
		$current_type = 'default';
		if ($saved_fixed !== '' && $saved_fixed !== false) {
			$current_type = 'fixed';
		} elseif ($saved_rate !== '' && $saved_rate !== false) {
			$current_type = 'rate';
		}

		woocommerce_wp_select([
			'id' => "_sewpgens_loyalty_points_type{$loop}",
			'name' => "_sewpgens_loyalty_points_type[{$loop}]",
			'label' => __('Points Earning', WPGENS_LOYALTY_TEXT_DOMAIN),
			'options' => [
				'default' => __('Default (global settings)', WPGENS_LOYALTY_TEXT_DOMAIN),
				'fixed' => __('Fixed points', WPGENS_LOYALTY_TEXT_DOMAIN),
				'rate' => __('Custom rate (per currency unit)', WPGENS_LOYALTY_TEXT_DOMAIN),
			],
			'value' => $current_type,
			'wrapper_class' => 'form-row form-row-full wpgl-variation-points-type',
		]);

		woocommerce_wp_text_input([
			'id' => "_sewpgens_loyalty_points_fixed{$loop}",
			'name' => "_sewpgens_loyalty_points_fixed[{$loop}]",
			'label' => __('Points Amount', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Exact number of points earned for this variation.', WPGENS_LOYALTY_TEXT_DOMAIN),
			'type' => 'number',
			'value' => $saved_fixed,
			'custom_attributes' => [
				'step' => '1',
				'min' => '0',
			],
			'wrapper_class' => 'form-row form-row-full wpgl-variation-points-fixed',
		]);

		woocommerce_wp_text_input([
			'id' => "_sewpgens_loyalty_points_per_currency{$loop}",
			'name' => "_sewpgens_loyalty_points_per_currency[{$loop}]",
			'label' => __('Points per Currency Unit', WPGENS_LOYALTY_TEXT_DOMAIN),
			'description' => __('Points per currency unit (e.g., 2 = 2 points per $1).', WPGENS_LOYALTY_TEXT_DOMAIN),
			'type' => 'number',
			'value' => $saved_rate,
			'custom_attributes' => [
				'step' => '0.01',
				'min' => '0',
			],
			'wrapper_class' => 'form-row form-row-full wpgl-variation-points-rate',
		]);

		woocommerce_wp_checkbox([
			'id' => "_sewpgens_loyalty_points_only{$loop}",
			'name' => "_sewpgens_loyalty_points_only[{$loop}]",
			'label' => __('Points-Only Purchase for this variation', WPGENS_LOYALTY_TEXT_DOMAIN),
			'value' => get_post_meta($variation->ID, '_sewpgens_loyalty_points_only', true),
			'wrapper_class' => 'form-row form-row-full',
		]);
	}

/**
 * Save variation points fields
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce handles nonce verification for woocommerce_save_product_variation hook
public static function save_variation_points_fields($variation_id, $loop)
{
	// Check user permissions
	if (!current_user_can('edit_product', wp_get_post_parent_id($variation_id))) {
		return;
	}

	$variation = wc_get_product($variation_id);
	if (!$variation) return;

	// Save points disabled status
	$points_disabled = isset($_POST['_sewpgens_loyalty_points_disabled'][$loop]) ? 'yes' : 'no';
	$variation->update_meta_data('_sewpgens_loyalty_points_disabled', $points_disabled);

	// Save points based on selected type
	$points_type = isset($_POST['_sewpgens_loyalty_points_type'][$loop]) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_type'][$loop])) : 'default';

	if ($points_type === 'fixed') {
		$points_fixed = isset($_POST['_sewpgens_loyalty_points_fixed'][$loop]) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_fixed'][$loop])) : '';
		if ($points_fixed !== '') {
			$variation->update_meta_data('_sewpgens_loyalty_points_fixed', intval($points_fixed));
		} else {
			$variation->delete_meta_data('_sewpgens_loyalty_points_fixed');
		}
		$variation->delete_meta_data('_sewpgens_loyalty_points_per_currency');
	} elseif ($points_type === 'rate') {
		$points_per_currency = isset($_POST['_sewpgens_loyalty_points_per_currency'][$loop]) ? sanitize_text_field(wp_unslash($_POST['_sewpgens_loyalty_points_per_currency'][$loop])) : '';
		if ($points_per_currency !== '') {
			$variation->update_meta_data('_sewpgens_loyalty_points_per_currency', floatval($points_per_currency));
		} else {
			$variation->delete_meta_data('_sewpgens_loyalty_points_per_currency');
		}
		$variation->delete_meta_data('_sewpgens_loyalty_points_fixed');
	} else {
		$variation->delete_meta_data('_sewpgens_loyalty_points_fixed');
		$variation->delete_meta_data('_sewpgens_loyalty_points_per_currency');
	}

	// Save points-only status
	$points_only = isset($_POST['_sewpgens_loyalty_points_only'][$loop]) ? 'yes' : 'no';
	$variation->update_meta_data('_sewpgens_loyalty_points_only', $points_only);

	$variation->save();
}
// phpcs:enable WordPress.Security.NonceVerification.Missing

	/**
	 * Add quick edit fields
	 */
	public static function add_quick_edit_fields()
	{
?>
<div class="inline-edit-group">
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Loyalty Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<input type="checkbox" name="_sewpgens_loyalty_points_disabled" class="checkbox" value="yes">
			<?php esc_html_e('Disable Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
		</span>
	</label>
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Fixed Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<input type="number" name="_sewpgens_loyalty_points_fixed" class="text" min="0" step="1">
		</span>
	</label>
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Points per Currency', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<input type="number" name="_sewpgens_loyalty_points_per_currency" class="text" min="0" step="0.01">
		</span>
	</label>
	<label class="alignleft">
		<span class="title">&nbsp;</span>
		<span class="input-text-wrap">
			<input type="checkbox" name="_sewpgens_loyalty_points_only" class="checkbox" value="yes">
			<?php esc_html_e('Points-Only', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
		</span>
	</label>
</div>
<?php
	}

	/**
	 * Add bulk edit fields
	 */
	public static function add_bulk_edit_fields()
	{
	?>
<div class="inline-edit-group">
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Loyalty Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<select name="_sewpgens_loyalty_points_disabled">
				<option value=""><?php esc_html_e('— No Change —', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
				<option value="yes"><?php esc_html_e('Disable Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
				<option value="no"><?php esc_html_e('Enable Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
			</select>
		</span>
	</label>
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Fixed Points', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<input type="number" name="_sewpgens_loyalty_points_fixed" class="text" min="0" step="1"
				placeholder="<?php esc_attr_e('No change', WPGENS_LOYALTY_TEXT_DOMAIN); ?>">
		</span>
	</label>
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Points per Currency', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<input type="number" name="_sewpgens_loyalty_points_per_currency" class="text" min="0" step="0.01"
				placeholder="<?php esc_attr_e('No change', WPGENS_LOYALTY_TEXT_DOMAIN); ?>">
		</span>
	</label>
	<label class="alignleft">
		<span class="title"><?php esc_html_e('Points-Only', WPGENS_LOYALTY_TEXT_DOMAIN); ?></span>
		<span class="input-text-wrap">
			<select name="_sewpgens_loyalty_points_only">
				<option value=""><?php esc_html_e('— No Change —', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
				<option value="yes"><?php esc_html_e('Yes', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
				<option value="no"><?php esc_html_e('No', WPGENS_LOYALTY_TEXT_DOMAIN); ?></option>
			</select>
		</span>
	</label>
</div>
<?php
	}

	/**
	 * Save quick edit fields
	 */
	// WooCommerce Quick Edit and Bulk Edit dont need nonce verification as Woo does it
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	public static function save_quick_edit_fields($product)
	{
	if (isset($_REQUEST['_sewpgens_loyalty_points_disabled'])) {
		$points_disabled = $_REQUEST['_sewpgens_loyalty_points_disabled'] === 'yes' ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_disabled', $points_disabled);
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_fixed'])) {
		$points_fixed = sanitize_text_field(wp_unslash($_REQUEST['_sewpgens_loyalty_points_fixed']));
		if ($points_fixed === '') {
			$product->delete_meta_data('_sewpgens_loyalty_points_fixed');
		} else {
			$product->update_meta_data('_sewpgens_loyalty_points_fixed', intval($points_fixed));
		}
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_per_currency'])) {
		$points_per_currency = sanitize_text_field(wp_unslash($_REQUEST['_sewpgens_loyalty_points_per_currency']));
		if ($points_per_currency === '') {
			$product->delete_meta_data('_sewpgens_loyalty_points_per_currency');
		} else {
			$product->update_meta_data('_sewpgens_loyalty_points_per_currency', floatval($points_per_currency));
		}
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_only'])) {
		$points_only = $_REQUEST['_sewpgens_loyalty_points_only'] === 'yes' ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_only', $points_only);
	}

	$product->save();
}

/**
 * Save bulk edit fields
 */
public static function save_bulk_edit_fields($product)
{
	if (isset($_REQUEST['_sewpgens_loyalty_points_disabled']) && $_REQUEST['_sewpgens_loyalty_points_disabled'] !== '') {
		$points_disabled = $_REQUEST['_sewpgens_loyalty_points_disabled'] === 'yes' ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_disabled', $points_disabled);
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_fixed']) && $_REQUEST['_sewpgens_loyalty_points_fixed'] !== '') {
		$points_fixed = sanitize_text_field(wp_unslash($_REQUEST['_sewpgens_loyalty_points_fixed']));
		if ($points_fixed === '') {
			$product->delete_meta_data('_sewpgens_loyalty_points_fixed');
		} else {
			$product->update_meta_data('_sewpgens_loyalty_points_fixed', intval($points_fixed));
		}
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_per_currency']) && $_REQUEST['_sewpgens_loyalty_points_per_currency'] !== '') {
		$points_per_currency = sanitize_text_field(wp_unslash($_REQUEST['_sewpgens_loyalty_points_per_currency']));
		if ($points_per_currency === '') {
			$product->delete_meta_data('_sewpgens_loyalty_points_per_currency');
		} else {
			$product->update_meta_data('_sewpgens_loyalty_points_per_currency', floatval($points_per_currency));
		}
	}

	if (isset($_REQUEST['_sewpgens_loyalty_points_only']) && $_REQUEST['_sewpgens_loyalty_points_only'] !== '') {
		$points_only = $_REQUEST['_sewpgens_loyalty_points_only'] === 'yes' ? 'yes' : 'no';
		$product->update_meta_data('_sewpgens_loyalty_points_only', $points_only);
	}

		$product->save();
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	/**
	 * Get product points
	 * Calculates points based on product price and points-per-currency rate
	 * Handles both simple products and variations
	 *
	 * @param WC_Product $product
	 * @return int|false Points to award, or false if points disabled
	 */
	public static function get_product_points($product, $unit_price = null, $unrounded = false)
	{
		WPGL_Logger::product("Calculating points", [
			'product_id' => $product->get_id(),
			'product_name' => $product->get_name()
		]);

		// Allow filtering whether points should be disabled for this product
		// Legacy filter - maintained for backward compatibility
		// Note: Use sewpgens_loyalty_should_calculate_item_points in calculate_item_points() for new integrations
		$should_disable_points = apply_filters('sewpgens_loyalty_disable_product_points', false, $product);
		if ($should_disable_points) {
			WPGL_Logger::product("Points disabled via filter", [
				'product_id' => $product->get_id()
			]);
			return false;
		}

		// Check if points are disabled
		if ($product->is_type('variation')) {
			WPGL_Logger::product("Product is a variation, checking variation settings first");

			// Check if points are disabled for this variation
			if ($product->get_meta('_sewpgens_loyalty_points_disabled') === 'yes') {
				WPGL_Logger::product("Points disabled for variation", [
					'variation_id' => $product->get_id()
				]);
				return false;
			}

			// Check parent product
			/* @disregard */
			$parent = wc_get_product($product->get_parent_id());
			if ($parent && $parent->get_meta('_sewpgens_loyalty_points_disabled') === 'yes') {
				WPGL_Logger::product("Points disabled for parent product", [
					'parent_id' => $parent->get_id()
				]);
				return false;
			}
		} else {
			// For simple products, check product-level settings
			if ($product->get_meta('_sewpgens_loyalty_points_disabled') === 'yes') {
				WPGL_Logger::product("Points disabled for product", [
					'product_id' => $product->get_id()
				]);
				return false;
			}
		}

		// Check for fixed points first (exact amount, ignores price calculation)
		$fixed_points = null;
		if ($product->is_type('variation')) {
			$variation_fixed = $product->get_meta('_sewpgens_loyalty_points_fixed');
			if ($variation_fixed !== '' && $variation_fixed !== false) {
				$fixed_points = intval($variation_fixed);
			} else {
				/* @disregard */
				$parent = wc_get_product($product->get_parent_id());
				if ($parent) {
					$parent_fixed = $parent->get_meta('_sewpgens_loyalty_points_fixed');
					if ($parent_fixed !== '' && $parent_fixed !== false) {
						$fixed_points = intval($parent_fixed);
					}
				}
			}
		} else {
			$product_fixed = $product->get_meta('_sewpgens_loyalty_points_fixed');
			if ($product_fixed !== '' && $product_fixed !== false) {
				$fixed_points = intval($product_fixed);
			}
		}

		if ($fixed_points !== null) {
			WPGL_Logger::points("Using fixed points for product", [
				'product_id' => $product->get_id(),
				'fixed_points' => $fixed_points
			]);
			return self::filter_product_points($fixed_points, $product, $unrounded);
		}

		// Get product price, normalised to the store's base currency so that
		// multi-currency plugins (YayCurrency, Aelia, WOOCS, CURCY, …) don't
		// skew the points calculation.
		// $unit_price, when given, is the price actually charged per unit on a cart or order line
		// (see the sewpgens_loyalty_item_unit_price filter); otherwise the catalog price is used.
		if ($unit_price === null) {
			/**
			 * Price of one unit used for product pages and archives (when there's no cart or
			 * order line price). Discount plugins that don't change the product's own price,
			 * such as Woo Discount Rules, return their discounted price here.
			 *
			 * @param float      $price   wc_get_price_to_display($product)
			 * @param WC_Product $product
			 */
			$unit_price = (float) apply_filters('sewpgens_loyalty_product_price', (float) wc_get_price_to_display($product), $product);
		}
		$price = (float) apply_filters('sewpgens_loyalty_base_currency_price', (float) $unit_price, $product);

		// Get points per currency rate
		$points_per_currency = null;

		// For variations, check variation-specific rate first
		if ($product->is_type('variation')) {
			$variation_rate = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			if ($variation_rate !== '' && $variation_rate !== false) {
				$points_per_currency = floatval($variation_rate);
				WPGL_Logger::product("Using variation-specific points per currency", [
					'rate' => $points_per_currency
				]);
			} else {
				// Fall back to parent product rate
				/* @disregard */
				$parent = wc_get_product($product->get_parent_id());
				if ($parent) {
					$parent_rate = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					if ($parent_rate !== '' && $parent_rate !== false) {
						$points_per_currency = floatval($parent_rate);
						WPGL_Logger::product("Using parent product points per currency", [
							'rate' => $points_per_currency
						]);
					}
				}
			}
		} else {
			// For simple products, check product-level rate
			$product_rate = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			if ($product_rate !== '' && $product_rate !== false) {
				$points_per_currency = floatval($product_rate);
				WPGL_Logger::product("Using product-specific points per currency", [
					'rate' => $points_per_currency
				]);
			}
		}

		// If no custom rate, use default from earning actions
		$order_value = 1; // Default divisor (legacy: points field is rate per 1 currency)
		if ($points_per_currency === null) {
			$earning_actions = WPGL_Points_Core::get_earning_actions();
			$order_action = array_filter($earning_actions, function ($action) {
				return $action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && $action['enabled'];
			});

			if (empty($order_action)) {
				WPGL_Logger::points("No enabled PLACE_ORDER action found");
				return false;
			}

			$action = reset($order_action);
			$points_per_currency = $action['points'];
			// Use orderValue if available (new format: e.g. 200 EUR = 1 point → points=1, orderValue=200)
			// Falls back to 1 for legacy data where points was already the per-$1 rate
			$order_value = isset($action['orderValue']) ? floatval($action['orderValue']) : 1;
			if ($order_value <= 0) {
				$order_value = 1;
			}
			WPGL_Logger::product("Using default points per currency from earning actions", [
				'rate' => $points_per_currency,
				'order_value' => $order_value
			]);
		}

		// Check if product is on sale and should be excluded
		$settings = WPGL_Points_Core::get_settings();
		if ($settings['excludeSaleProducts'] && $product->is_on_sale()) {
			WPGL_Logger::product("Product is on sale and excludeSaleProducts is enabled");
			return false;
		}

		// Calculate points: price × points_per_currency / order_value
		$raw_points = $price * $points_per_currency / $order_value;

		// Cart and order totals add up unrounded item points and round once for the whole
		// order (see round_points_total()), so many small items don't each round separately.
		if ($unrounded) {
			return self::filter_product_points($raw_points, $product, true);
		}

		// Apply rounding based on settings (default: ceil)
		$rounding = $settings['pointsRounding'] ?? 'ceil';
		if ($order_value > 1) {
			// Threshold-based: always use floor regardless of setting
			$points = (int) floor($raw_points);
		} elseif ($rounding === 'floor') {
			$points = (int) floor($raw_points);
		} else {
			$points = (int) ceil($raw_points);
		}

		WPGL_Logger::points("Final points calculation", [
			'price' => $price,
			'rate' => $points_per_currency,
			'order_value' => $order_value,
			'points' => $points
		]);

		return self::filter_product_points($points, $product);
	}

	/**
	 * Apply the product-page points filter to a calculated value.
	 *
	 * Single hook point for the product-level "earn X points" display so custom
	 * code (e.g. role-based multipliers) can adjust the number shown in the
	 * {{points}} template tag on single product pages, shop/archive listings and
	 * the per-variation JS. This mirrors the checkout-side filters
	 * sewpgens_loyalty_cart_points_after_discount / _order_points_after_discount so
	 * the product page can be kept in sync with what is actually awarded.
	 *
	 * Runs for logged-in users and guests alike; the current user id is passed so
	 * callers can no-op for guests (who have no role). Note that with full-page
	 * caching, guest-facing product pages may serve a cached number, so any
	 * per-user variation is only reliable for logged-in visitors.
	 *
	 * @param int        $points  Calculated points (already rounded).
	 * @param WC_Product $product Product the points were calculated for.
	 * @return int
	 */
	private static function filter_product_points($points, $product, $unrounded = false)
	{
		/**
		 * Filter the points shown for a product on the product/archive pages.
		 *
		 * @param int        $points  Calculated points to display.
		 * @param WC_Product $product Product object.
		 * @param int        $user_id Current user ID (0 if not logged in).
		 *
		 * @since 1.3.11
		 *
		 * @example
		 * // Match a role-based earning multiplier so {{points}} on the product
		 * // page reflects what the customer will actually earn.
		 * add_filter('sewpgens_loyalty_product_points', function ($points, $product, $user_id) {
		 *     $mult = my_loyalty_role_multiplier_for_user($user_id);
		 *     return $mult !== 1.0 ? (int) round($points * $mult) : $points;
		 * }, 10, 3);
		 */
		$points = apply_filters('sewpgens_loyalty_product_points', $points, $product, get_current_user_id());
		return $unrounded ? (float) $points : (int) $points;
	}

	/**
	 * Apply the configured points-rounding mode (ceil/floor) to a raw value.
	 * Single source of truth so per-product display and order-level summation
	 * always agree on rounding behaviour.
	 *
	 * @param float      $raw      Raw points before rounding.
	 * @param array|null $settings Pre-loaded points settings, or null to fetch.
	 * @return int
	 */
	/**
	 * Round the unrounded points of a whole cart or order, once.
	 *
	 * Threshold rates (e.g. 1 point per 20) always round down, like per-product points:
	 * a point is earned for every full threshold amount. Other rates follow the
	 * Points Rounding setting.
	 *
	 * @param float      $raw      Unrounded points
	 * @param array|null $settings Points settings (optional)
	 * @return int
	 */
	public static function round_points_total($raw, $settings = null)
	{
		// Drop float noise first so e.g. 95.00000000001 does not round up to 96.
		$raw = round((float) $raw, 6);

		foreach (WPGL_Points_Core::get_earning_actions() as $action) {
			if ($action['type'] === WPGL_Points_Source_Type::PLACE_ORDER && !empty($action['enabled'])) {
				if (isset($action['orderValue']) && floatval($action['orderValue']) > 1) {
					return (int) floor($raw);
				}
				break;
			}
		}

		return self::apply_points_rounding($raw, $settings);
	}

	public static function apply_points_rounding($raw, $settings = null)
	{
		if ($settings === null) {
			$settings = WPGL_Points_Core::get_settings();
		}
		$mode = $settings['pointsRounding'] ?? 'ceil';
		return $mode === 'floor' ? (int) floor($raw) : (int) ceil($raw);
	}

	/**
	 * Build the "earn points for reviewing" notice HTML.
	 *
	 * Returns an empty string when the notice should not show (disabled in
	 * branding, review earning action off, or zero points). Contains no
	 * page-context gating (is_product) so it can be reused by third-party
	 * review-form integrations that render via AJAX (e.g. CusRev), where the
	 * product-page conditionals are not available.
	 *
	 * @return string Notice HTML, or '' when it should not be shown.
	 */
	public static function get_review_points_earning_html()
	{
		$branding = WPGL_Points_Core::get_branding();
		if (empty($branding['showPointsEarningAboveReviewForm'])) {
			return '';
		}

		// Get review action from earning actions
		$earning_actions = WPGL_Points_Core::get_earning_actions();
		$review_action = array_filter($earning_actions, function ($action) {
			return $action['type'] === WPGL_Points_Source_Type::PRODUCT_REVIEW && $action['enabled'];
		});

		if (empty($review_action)) {
			return '';
		}

		$action = reset($review_action);
		$points = $action['points'];

		if ($points <= 0) {
			return '';
		}

		$template = isset($branding['pointsReviewsEarningTemplate']) ? $branding['pointsReviewsEarningTemplate'] : 'Earn {{points}} {{points_label}} when you review this product!';

		// Replace dynamic tags
		$points_label = WPGL_Points_Core::get_points_label($points);
		$replacements = [
			'{{points}}' => esc_html($points),
			'{{points_label}}' => esc_html($points_label)
		];

		$message = str_replace(array_keys($replacements), array_values($replacements), $template);

		return '<div class="sewpgens-product-single-earning-notice">'
			. WPGL_HTML_Helpers::kses_svg(WPGL_Points_Core::get_points_icon())
			. wp_kses_post($message)
			. '</div>';
	}

	/**
	 * Display points earning notice above the native WooCommerce review form.
	 */
	public static function display_review_points_earning()
	{
		// Only show on product pages
		if (!is_product()) {
			return;
		}

		if (self::$review_notice_rendered) {
			return;
		}

		$html = self::get_review_points_earning_html();
		if ($html === '') {
			return;
		}

		self::$review_notice_rendered = true;
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Display points earning notice above product price
	 */
	public static function display_points_earning_above_price()
	{
		// Only show on single product pages
		if (!is_product()) {
			return;
		}

		// Role restriction check - always check so custom filters can run
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		$branding = WPGL_Points_Core::get_branding();
		if (!$branding['showPointsEarningAboveProductPrice']) {
			return;
		}

		global $product;
		if (!$product) return;

		echo self::get_product_earning_html($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Points earned per 1 of currency for a composite, before rounding.
	 *
	 * Null when points are disabled, fixed, or not a rate, so the notice stays
	 * on the normal product-price message instead of following component changes.
	 *
	 * @param WC_Product $product
	 * @return float|null
	 */
	private static function get_composite_price_points_rate($product)
	{
		$one = self::get_product_points($product, 1.0, true);
		$two = self::get_product_points($product, 2.0, true);
		if ($one === false || $two === false) {
			return null;
		}
		if (abs((float) $one - (float) $two) < 0.000001) {
			return null;
		}
		return (float) $one;
	}

	/**
	 * Ceil or floor for the single-product notice. A rate such as 1 point per 20
	 * always rounds down, matching get_product_points().
	 *
	 * @return string 'ceil' or 'floor'
	 */
	private static function product_points_rounding_mode()
	{
		foreach (WPGL_Points_Core::get_earning_actions() as $action) {
			if (($action['type'] ?? '') === WPGL_Points_Source_Type::PLACE_ORDER && !empty($action['enabled'])) {
				if (isset($action['orderValue']) && (float) $action['orderValue'] > 1) {
					return 'floor';
				}
				break;
			}
		}

		$settings = WPGL_Points_Core::get_settings();
		return (($settings['pointsRounding'] ?? 'ceil') === 'floor') ? 'floor' : 'ceil';
	}

	/**
	 * Product-page notice for a WPC composite. The message is filled in for the
	 * stored product price, then replaced in the browser from the price WPC
	 * calculates for the selected components.
	 *
	 * @param WC_Product $product
	 * @param string     $icon_html
	 * @param string     $template
	 * @param float      $per_unit Points per 1 of currency, before rounding.
	 * @return string
	 */
	private static function get_composite_product_earning_html($product, $icon_html, $template, $per_unit)
	{
		$points = self::get_product_points($product);
		$display_points = (is_numeric($points) && $points > 0) ? (int) $points : 0;
		$settings = WPGL_Points_Core::get_settings();
		$replacements = [
			'{{points}}' => esc_html($display_points),
			'{{points_label}}' => esc_html(WPGL_Points_Core::get_points_label($display_points)),
			'{{product_price}}' => wc_price(wc_get_price_to_display($product)),
		];
		$message = str_replace(array_keys($replacements), array_values($replacements), $template);
		$config = [
			'perUnit' => $per_unit,
			'rounding' => self::product_points_rounding_mode(),
			'template' => $template,
			'pointsLabelSingular' => $settings['pointsNameSingular'] ?? 'point',
			'pointsLabelPlural' => $settings['pointsNamePlural'] ?? 'points',
		];

		ob_start();
		echo '<div class="sewpgens-product-single-earning-notice" data-product-id="' . esc_attr($product->get_id()) . '" data-points="' . esc_attr($display_points) . '"' . ($display_points > 0 ? '' : ' style="display:none"') . '>';
		echo $icon_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<span class="sewpgens-product-single-earning-text">' . wp_kses_post($message) . '</span>';
		echo '</div>';
		echo '<script>window.sewpgensCompositePoints=window.sewpgensCompositePoints||{};window.sewpgensCompositePoints[' . (int) $product->get_id() . ']=' . wp_json_encode($config) . ';</script>';
		return ob_get_clean();
	}

	/**
	 * Get the points earning notice HTML for a product.
	 * Used by both the hook-based display and the [WPGENS_PRODUCT_EARNING] shortcode.
	 *
	 * @param WC_Product $product
	 * @return string HTML or empty string
	 */
	public static function get_product_earning_html($product)
	{
		if (!$product) return '';

		$branding = WPGL_Points_Core::get_branding();
		$icon_html = WPGL_HTML_Helpers::kses_svg(WPGL_Points_Core::get_points_icon());
		$template = isset($branding['pointsEarningTemplate']) ? $branding['pointsEarningTemplate'] : 'Earn {{points}} {{points_label}} when you buy this product!';

		ob_start();

		// Variable products: calculate points per variation
		if ($product->is_type('variable')) {
			$variations = $product->get_available_variations();
			$variation_points = [];

			foreach ($variations as $variation) {
				$variation_product = wc_get_product($variation['variation_id']);
				if (!$variation_product) continue;

				$var_points = self::get_product_points($variation_product);
				if ($var_points === false || $var_points <= 0) continue;

				$var_replacements = [
					'{{points}}' => esc_html($var_points),
					'{{points_label}}' => esc_html(WPGL_Points_Core::get_points_label($var_points)),
					'{{product_price}}' => wc_price(wc_get_price_to_display($variation_product)),
				];
				$variation_points[$variation['variation_id']] = [
					'points' => $var_points,
					'message' => str_replace(array_keys($var_replacements), array_values($var_replacements), $template),
				];
			}

			if (empty($variation_points)) {
				ob_end_clean();
				return '';
			}

			$min_variation = null;
			foreach ($variation_points as $vp) {
				if ($min_variation === null || $vp['points'] < $min_variation['points']) {
					$min_variation = $vp;
				}
			}

			$settings = WPGL_Points_Core::get_settings();
			echo '<div class="sewpgens-product-single-earning-notice">';
			echo $icon_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<span class="sewpgens-product-single-earning-text">' . wp_kses_post($min_variation['message']) . '</span>';
			echo '</div>';
			echo '<script type="text/javascript">var sewpgensVariationPoints = ' . wp_json_encode([
				'variationPoints' => $variation_points,
				'defaultMessage' => $min_variation['message'],
				'defaultPoints' => $min_variation['points'],
				'pointsLabelSingular' => $settings['pointsNameSingular'] ?? 'point',
				'pointsLabelPlural' => $settings['pointsNamePlural'] ?? 'points',
			]) . ';</script>';

			return ob_get_clean();
		}

		// WPC Composite Products: the price on the page is the selected components,
		// not the composite product's stored price. The notice follows that price.
		if ($product->is_type('composite') && ($composite_rate = self::get_composite_price_points_rate($product)) !== null) {
			return self::get_composite_product_earning_html($product, $icon_html, $template, $composite_rate);
		}

		// Simple / other product types
		$points = self::get_product_points($product);
		if ($points === false || $points <= 0) {
			ob_end_clean();
			return '';
		}

		$replacements = [
			'{{points}}' => esc_html($points),
			'{{points_label}}' => esc_html(WPGL_Points_Core::get_points_label($points)),
			'{{product_price}}' => wc_price(wc_get_price_to_display($product)),
		];
		$message = str_replace(array_keys($replacements), array_values($replacements), $template);

		echo '<div class="sewpgens-product-single-earning-notice">';
		echo $icon_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<span class="sewpgens-product-single-earning-text">' . wp_kses_post($message) . '</span>';
		echo '</div>';

		return ob_get_clean();
	}

	/**
	 * Display points earning notice on archive/shop/category pages
	 */
	public static function display_points_earning_on_archive()
	{
		// Only show on archive pages (shop, category, tag, etc.)
		if (is_product()) {
			return;
		}

		// Role restriction check
		if (is_user_logged_in() && !WPGL_Points_Roles::user_is_allowed(get_current_user_id())) {
			return;
		}

		$branding = WPGL_Points_Core::get_branding();
		if (empty($branding['showPointsEarningOnArchivePage'])) {
			return;
		}

		global $product;
		if (!$product) return;

		echo self::get_archive_earning_html($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in get_archive_earning_html()
	}

	/**
	 * Get the short points earning notice used on archive/shop/category pages.
	 *
	 * Shared by the built-in archive hook and [WPGENS_PRODUCT_EARNING layout="archive"]
	 * for builders that render their own product loop.
	 *
	 * @param WC_Product $product
	 * @return string HTML, or an empty string when the product earns no points
	 */
	public static function get_archive_earning_html($product)
	{
		if (!$product) return '';

		$branding = WPGL_Points_Core::get_branding();

		// For variable products, calculate min points across variations
		if ($product->is_type('variable')) {
			$min_points = null;
			$children = $product->get_children();
			foreach ($children as $child_id) {
				$variation = wc_get_product($child_id);
				if (!$variation) continue;

				$var_points = self::get_product_points($variation);
				if ($var_points === false || $var_points <= 0) continue;

				if ($min_points === null || $var_points < $min_points) {
					$min_points = $var_points;
				}
			}

			if ($min_points === null) {
				return '';
			}
			$points = $min_points;
		} else {
			$points = self::get_product_points($product);
			if ($points === false || $points <= 0) {
				return '';
			}
		}

		$template = isset($branding['pointsArchiveEarningTemplate']) ? $branding['pointsArchiveEarningTemplate'] : 'Earn {{points}} {{points_label}}';
		$points_label = WPGL_Points_Core::get_points_label($points);

		$replacements = [
			'{{points}}' => esc_html($points),
			'{{points_label}}' => esc_html($points_label),
		];

		$message = str_replace(array_keys($replacements), array_values($replacements), $template);

		$icon_html = WPGL_HTML_Helpers::kses_svg(WPGL_Points_Core::get_points_icon());

		return '<div class="sewpgens-product-archive-earning-wrapper">'
			. '<div class="sewpgens-product-archive-earning-notice">'
			. $icon_html // sanitized above with wp_kses()
			. '<span class="sewpgens-product-archive-earning-text">' . wp_kses_post($message) . '</span>'
			. '</div>'
			. '</div>';
	}

	/**
	 * Get product points cost for redemption
	 * Uses points per currency multiplier: price × multiplier = points cost
	 *
	 * @param WC_Product $product
	 * @return int Points cost (always returns a value, calculated if not custom set)
	 */
	public static function get_product_points_cost($product)
	{
		$points_per_currency = null;

		// Check for custom points per currency multiplier
		// For variations, check variation-specific settings first
		if ($product->is_type('variation')) {
			$variation_multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			if ($variation_multiplier !== '' && $variation_multiplier !== false) {
				$points_per_currency = floatval($variation_multiplier);
			} else {
				// Fall back to parent product settings
				$parent = wc_get_product($product->get_parent_id());
				if ($parent) {
					$parent_multiplier = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					if ($parent_multiplier !== '' && $parent_multiplier !== false) {
						$points_per_currency = floatval($parent_multiplier);
					}
				}
			}
		} else {
			$product_multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			if ($product_multiplier !== '' && $product_multiplier !== false) {
				$points_per_currency = floatval($product_multiplier);
			}
		}

		// Get product price, normalised to base currency.
		$price = (float) apply_filters('sewpgens_loyalty_base_currency_price', wc_get_price_to_display($product), $product);

		// If no custom multiplier, use default conversion rate
		if ($points_per_currency === null) {
			$settings = WPGL_Points_Core::get_settings();
			if (isset($settings['conversionRate']['points']) && isset($settings['conversionRate']['value']) && $settings['conversionRate']['value'] > 0) {
				$conversion_rate = $settings['conversionRate'];
				// Calculate points per currency: points / value
				$points_per_currency = $conversion_rate['points'] / $conversion_rate['value'];
			} else {
				// Fallback if conversion rate not configured
				$points_per_currency = 0;
			}
		}

		// Calculate final points cost: price × points_per_currency
		$points_cost = round($price * $points_per_currency);

		/**
		 * Filter the points cost for a product
		 *
		 * @param int $points_cost Points cost (calculated or custom)
		 * @param WC_Product $product Product object
		 * @param int $user_id Current user ID (0 if not logged in)
		 * @param float|null $custom_multiplier Custom points per currency if set, null if using default
		 * @param float $price Product display price
		 *
		 * @since 1.0.0
		 *
		 * @example
		 * // Apply discount based on user role
		 * add_filter('sewpgens_loyalty_product_points_cost', function($points_cost, $product, $user_id, $multiplier, $price) {
		 *     if ($user_id && user_can($user_id, 'subscriber')) {
		 *         return round($points_cost * 0.9); // 10% discount for subscribers
		 *     }
		 *     return $points_cost;
		 * }, 10, 5);
		 */
		return apply_filters('sewpgens_loyalty_product_points_cost', $points_cost, $product, get_current_user_id(), $points_per_currency, $price);
	}

	/**
	 * Check if product is points-only purchase
	 *
	 * @param WC_Product $product
	 * @return bool
	 */
	public static function is_points_only_product($product)
	{
		$is_points_only = false;

		// For variations, check variation-specific settings first
		if ($product->is_type('variation')) {
			if ($product->get_meta('_sewpgens_loyalty_points_only') === 'yes') {
				$is_points_only = true;
			} else {
				// Fall back to parent product settings
				$parent = wc_get_product($product->get_parent_id());
				if ($parent && $parent->get_meta('_sewpgens_loyalty_points_only') === 'yes') {
					$is_points_only = true;
				}
			}
		} else {
			if ($product->get_meta('_sewpgens_loyalty_points_only') === 'yes') {
				$is_points_only = true;
			}
		}

		/**
		 * Filter whether a product should be points-only purchase
		 *
		 * @param bool $is_points_only Whether product is points-only
		 * @param WC_Product $product Product object
		 * @param int $user_id Current user ID (0 if not logged in)
		 *
		 * @since 1.0.0
		 *
		 * @example
		 * // Make all products in 'rewards' category points-only for subscribers
		 * add_filter('sewpgens_loyalty_is_points_only_product', function($is_points_only, $product, $user_id) {
		 *     if ($user_id && user_can($user_id, 'subscriber')) {
		 *         if (has_term('rewards', 'product_cat', $product->get_id())) {
		 *             return true;
		 *         }
		 *     }
		 *     return $is_points_only;
		 * }, 10, 3);
		 *
		 * @example
		 * // Restrict points-only products to specific user roles
		 * add_filter('sewpgens_loyalty_is_points_only_product', function($is_points_only, $product, $user_id) {
		 *     if ($is_points_only && $user_id) {
		 *         $user = get_userdata($user_id);
		 *         if (!in_array('premium_member', $user->roles)) {
		 *             return false; // Don't show as points-only for non-premium members
		 *         }
		 *     }
		 *     return $is_points_only;
		 * }, 10, 3);
		 */
		return apply_filters('sewpgens_loyalty_is_points_only_product', $is_points_only, $product, get_current_user_id());
	}

	/**
	 * Modify add to cart button text for points-only products
	 *
	 * @param string $text
	 * @param WC_Product $product
	 * @return string
	 */
	public static function modify_add_to_cart_text($text, $product)
	{
		if (!self::is_points_only_product($product)) {
			return $text;
		}

		$points_cost = self::get_product_points_cost($product);
		if ($points_cost <= 0) {
			return $text;
		}

		$points_label = WPGL_Points_Core::get_points_label($points_cost);
		/* translators: 1: points cost amount, 2: points label (singular or plural) */
		$modified_text = sprintf(__('Add to Cart for %1$d %2$s', WPGENS_LOYALTY_TEXT_DOMAIN), $points_cost, $points_label);

		/**
		 * Filter the add to cart button text for points-only products
		 *
		 * @param string $modified_text Modified button text
		 * @param string $original_text Original button text
		 * @param int $points_cost Points cost
		 * @param WC_Product $product Product object
		 *
		 * @since 1.0.0
		 *
		 * @example
		 * // Customize button text
		 * add_filter('sewpgens_loyalty_points_only_add_to_cart_text', function($text, $original, $points, $product) {
		 *     return sprintf('Redeem %d Points', $points);
		 * }, 10, 4);
		 */
		return apply_filters('sewpgens_loyalty_points_only_add_to_cart_text', $modified_text, $text, $points_cost, $product);
	}

	/**
	 * Modify price display for points-only products
	 *
	 * @param string $price
	 * @param WC_Product $product
	 * @return string
	 */
	public static function modify_price_display($price, $product)
	{
		if (!self::is_points_only_product($product)) {
			return $price;
		}

		$points_cost = self::get_product_points_cost($product);
		if ($points_cost <= 0) {
			return $price;
		}

		$points_label = WPGL_Points_Core::get_points_label($points_cost);
		return sprintf(
			'<span class="sewpgens-points-only-price">%s %s</span>',
			esc_html($points_cost),
			esc_html($points_label)
		);
	}

	/**
	 * Handle points-only product add to cart
	 * Automatically applies points discount when points-only product is added to cart
	 *
	 * @param string $cart_item_key
	 * @param int $product_id
	 * @param int $quantity
	 * @param int $variation_id
	 * @param array $variation
	 * @param array $cart_item_data
	 */
	public static function handle_points_only_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data)
	{
		// Get the actual product (variation or simple)
		$actual_product_id = $variation_id ? $variation_id : $product_id;
		$product = wc_get_product($actual_product_id);

		if (!$product || !self::is_points_only_product($product)) {
			return;
		}

		$points_cost = self::get_product_points_cost($product);
		if ($points_cost <= 0) {
			return;
		}

		// If this cart item already existed and was just quantity-updated,
		// skip this hook as update_points_coupon_on_cart_change already handled it
		$cart = WC()->cart;
		if ($cart) {
			$cart_item = $cart->get_cart_item($cart_item_key);
			if ($cart_item && $cart_item['quantity'] > $quantity) {
				// Quantity in cart is higher than what we're "adding", means it was merged
				return;
			}
		}

		// Check if user is logged in
		if (!is_user_logged_in()) {
			wc_add_notice(__('You must be logged in to purchase points-only products.', WPGENS_LOYALTY_TEXT_DOMAIN), 'error');
			WC()->cart->remove_cart_item($cart_item_key);
			return;
		}

		$user_id = get_current_user_id();
		$user_points = WPGL_Database::get_user_points($user_id);

		// Calculate points already committed in cart (excluding this item we just added)
		$points_in_cart = self::calculate_total_points_in_cart([$cart_item_key]);
		$points_needed_for_this = $points_cost * $quantity;
		$total_points_needed = $points_in_cart + $points_needed_for_this;

		// Check if user has enough points for total cart
		if ($user_points < $total_points_needed) {
			$points_label = WPGL_Points_Core::get_points_label($total_points_needed);

			WPGL_Logger::points("Insufficient points - removed from cart", [
				'user_id' => $user_id,
				'product_id' => $product_id,
				'quantity' => $quantity,
				'points_needed' => $total_points_needed,
				'user_points' => $user_points
			]);

			wc_add_notice(
				sprintf(
					/* translators: 1: required points amount, 2: points label, 3: available points amount */
					__('You do not have enough points. You need %1$d %2$s total but only have %3$d.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$total_points_needed,
					$points_label,
					$user_points
				),
				'error'
			);
			WC()->cart->remove_cart_item($cart_item_key);
			return;
		}

		// Store points cost in cart item data for later use
		WC()->cart->cart_contents[$cart_item_key]['sewpgens_points_cost'] = $points_cost;
		WC()->cart->cart_contents[$cart_item_key]['sewpgens_points_only'] = true;

		// Auto-apply points via the checkout system
		$product_price = wc_get_price_to_display($product);
		$discount_amount = $product_price * $quantity;

		// Get existing coupon data if any
		$existing_coupon = self::get_existing_points_coupon_data();
		$existing_points = $existing_coupon ? $existing_coupon['points'] : 0;
		$existing_discount = $existing_coupon ? $existing_coupon['amount'] : 0;

		// Calculate new totals (add only the new item's points, not the total)
		$new_points_total = $existing_points + $points_needed_for_this;
		$new_discount_total = $existing_discount + $discount_amount;

		// Apply the points using the existing system
		self::apply_points_for_product($new_points_total, $new_discount_total);

		WPGL_Logger::points("Points applied for product", [
			'user_id' => $user_id,
			'product_id' => $product_id,
			'quantity' => $quantity,
			'points_for_this_item' => $points_needed_for_this,
			'total_points_applied' => $new_points_total,
			'total_discount' => $new_discount_total
		]);

		$points_label = WPGL_Points_Core::get_points_label($points_needed_for_this);
		wc_add_notice(
			sprintf(
				/* translators: 1: points amount, 2: points label */
				__('%1$d %2$s will be applied to your order for this product.', WPGENS_LOYALTY_TEXT_DOMAIN),
				$points_needed_for_this,
				$points_label
			),
			'success'
		);
	}

	/**
	 * Get existing points coupon data
	 *
	 * @return array|false Coupon data or false
	 */
	private static function get_existing_points_coupon_data()
	{
		if (!function_exists('WC')) {
			return false;
		}

		$cart = WC()->cart;
		if (!$cart) {
			return false;
		}

		$applied_coupons = $cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, 'loyalty_points_') === 0) {
				$coupon_data = WPGL_Points_Checkout::read_coupon_session_data($coupon_code);
				if ($coupon_data) {
					$coupon_data['code'] = $coupon_code;
					return $coupon_data;
				}
			}
		}

		return false;
	}

	/**
	 * Apply points for product purchase
	 *
	 * @param int $points Points to apply
	 * @param float $discount_amount Discount amount
	 * @return bool Success status
	 */
	private static function apply_points_for_product($points, $discount_amount)
	{
		if (!function_exists('WC')) {
			return false;
		}

		$cart = WC()->cart;
		if (!$cart) {
			return false;
		}

		$user_id = get_current_user_id();
		if (!$user_id) {
			return false;
		}

		// Temporarily unhook the removal function while we swap coupons
		remove_action('woocommerce_removed_coupon', [__CLASS__, 'remove_points_only_products_on_coupon_removal']);

		// Remove existing points coupon if any
		self::remove_existing_points_coupon();

		// Re-hook the removal function
		add_action('woocommerce_removed_coupon', [__CLASS__, 'remove_points_only_products_on_coupon_removal']);

		// Create new virtual coupon (using same prefix as Points_Checkout)
		$coupon_code = 'loyalty_points_' . $user_id . '_' . time();
		$settings = WPGL_Points_Core::get_settings();

		// Store coupon data in the transient and the WC session, with the same lifetime as
		// regular points coupons. A transient alone could expire (or be evicted by an object
		// cache) while the product was still in the cart, after which the orphaned coupon was
		// removed together with the points-only product.
		WPGL_Points_Checkout::write_coupon_session_data($coupon_code, [
			'amount' => $discount_amount,
			'points' => $points,
			'user_id' => $user_id,
			'created' => time(),
			'include_shipping' => isset($settings['conversionRate']['includeShipping']) ? $settings['conversionRate']['includeShipping'] : false
		]);

		// Apply the coupon
		$result = $cart->apply_coupon($coupon_code);

		if ($result) {
			$cart->calculate_totals();
		}

		return $result;
	}

	/**
	 * Remove existing points coupon
	 */
	private static function remove_existing_points_coupon()
	{
		if (!function_exists('WC')) {
			return;
		}

		$cart = WC()->cart;
		if (!$cart) {
			return;
		}

		$applied_coupons = $cart->get_applied_coupons();
		foreach ($applied_coupons as $coupon_code) {
			if (strpos($coupon_code, 'loyalty_points_') === 0) {
				$cart->remove_coupon($coupon_code);
				WPGL_Points_Checkout::delete_coupon_session_data($coupon_code);
			}
		}
	}

	/**
	 * Modify cart item price display for points-only products
	 *
	 * @param string $price Price HTML
	 * @param array $cart_item Cart item data
	 * @param string $cart_item_key Cart item key
	 * @return string Modified price HTML
	 */
	public static function modify_cart_item_price($price, $cart_item, $cart_item_key)
	{
		$product = $cart_item['data'];

		if (!$product || !self::is_points_only_product($product)) {
			return $price;
		}

		$points_cost = self::get_product_points_cost($product);
		if ($points_cost <= 0) {
			return $price;
		}

		$points_label = WPGL_Points_Core::get_points_label($points_cost);
		return sprintf(
			'<span class="sewpgens-cart-points-price">%s %s</span>',
			esc_html($points_cost),
			esc_html($points_label)
		);
	}

	/**
	 * Modify cart item subtotal display for points-only products
	 *
	 * @param string $subtotal Subtotal HTML
	 * @param array $cart_item Cart item data
	 * @param string $cart_item_key Cart item key
	 * @return string Modified subtotal HTML
	 */
	public static function modify_cart_item_subtotal($subtotal, $cart_item, $cart_item_key)
	{
		$product = $cart_item['data'];

		if (!$product || !self::is_points_only_product($product)) {
			return $subtotal;
		}

		$points_cost = self::get_product_points_cost($product);
		if ($points_cost <= 0) {
			return $subtotal;
		}

		$quantity = $cart_item['quantity'];
		$total_points = $points_cost * $quantity;
		$points_label = WPGL_Points_Core::get_points_label($total_points);

		return sprintf(
			'<span class="sewpgens-cart-points-price">%s %s</span>',
			esc_html($total_points),
			esc_html($points_label)
		);
	}

	/**
	 * Calculate total points needed for all points-only products in cart
	 *
	 * @param array $exclude_keys Cart item keys to exclude from calculation
	 * @return int Total points needed
	 */
	private static function calculate_total_points_in_cart($exclude_keys = [])
	{
		if (!function_exists('WC') || !WC()->cart) {
			return 0;
		}

		$total_points = 0;
		foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
			// Skip excluded items
			if (in_array($cart_item_key, $exclude_keys)) {
				continue;
			}

			$product = $cart_item['data'];
			if (!$product || !self::is_points_only_product($product)) {
				continue;
			}

			$points_cost = self::get_product_points_cost($product);
			if ($points_cost > 0) {
				$total_points += $points_cost * $cart_item['quantity'];
			}
		}

		return $total_points;
	}

	/**
	 * Validate add to cart for points-only products
	 *
	 * @param bool $passed Validation status
	 * @param int $product_id Product ID
	 * @param int $quantity Quantity being added
	 * @return bool
	 */
	public static function validate_add_to_cart($passed, $product_id, $quantity)
	{
		if (!$passed) {
			return $passed;
		}

		$product = wc_get_product($product_id);
		if (!$product || !self::is_points_only_product($product)) {
			return $passed;
		}

		if (!is_user_logged_in()) {
			return $passed; // Will be handled in handle_points_only_add_to_cart
		}

		$user_id = get_current_user_id();
		$user_points = WPGL_Database::get_user_points($user_id);

		// Calculate points already in cart
		$points_in_cart = self::calculate_total_points_in_cart();

		// Calculate points needed for this addition
		$points_cost = self::get_product_points_cost($product);
		$points_needed_for_this = $points_cost * $quantity;

		// Check if same product already in cart
		$cart = WC()->cart;
		if ($cart) {
			foreach ($cart->get_cart() as $cart_item) {
				if ($cart_item['product_id'] === $product_id) {
					// Product already in cart, will be adding to existing quantity
					$points_needed_for_this = $points_cost * ($cart_item['quantity'] + $quantity);
					// Subtract current quantity from cart total since we'll recalculate
					$points_in_cart -= $points_cost * $cart_item['quantity'];
					break;
				}
			}
		}

		$total_points_needed = $points_in_cart + $points_needed_for_this;

		if ($user_points < $total_points_needed) {
			$points_label = WPGL_Points_Core::get_points_label($total_points_needed);
			wc_add_notice(
				sprintf(
					/* translators: 1: required points amount, 2: points label, 3: available points amount */
					__('You do not have enough points. You need %1$d %2$s total but only have %3$d.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$total_points_needed,
					$points_label,
					$user_points
				),
				'error'
			);
			return false;
		}

		return $passed;
	}

	/**
	 * Validate cart quantity updates
	 *
	 * @param bool $passed Validation status
	 * @param string $cart_item_key Cart item key
	 * @param array $values Cart item data
	 * @param int $quantity New quantity
	 * @return bool
	 */
	public static function validate_cart_quantities($passed, $cart_item_key, $values, $quantity)
	{
		if (!$passed) {
			return $passed;
		}

		$product = $values['data'];
		if (!$product || !self::is_points_only_product($product)) {
			return $passed;
		}

		if (!is_user_logged_in()) {
			wc_add_notice(__('You must be logged in to update points-only products.', WPGENS_LOYALTY_TEXT_DOMAIN), 'error');
			return false;
		}

		$user_id = get_current_user_id();
		$user_points = WPGL_Database::get_user_points($user_id);

		// Calculate points in cart excluding this item
		$points_in_cart = self::calculate_total_points_in_cart([$cart_item_key]);

		// Calculate points needed for this item with new quantity
		$points_cost = self::get_product_points_cost($product);
		$points_needed_for_this = $points_cost * $quantity;

		$total_points_needed = $points_in_cart + $points_needed_for_this;

		if ($user_points < $total_points_needed) {
			$points_label = WPGL_Points_Core::get_points_label($total_points_needed);
			wc_add_notice(
				sprintf(
					/* translators: 1: required points amount, 2: points label, 3: available points amount */
					__('You do not have enough points. You need %1$d %2$s total but only have %3$d.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$total_points_needed,
					$points_label,
					$user_points
				),
				'error'
			);
			return false;
		}

		return $passed;
	}

	/**
	 * Validate checkout to ensure user has enough points for all points-only products
	 * This is a final safety net to prevent any bypass of add-to-cart validations
	 */
	public static function validate_checkout_points()
	{
		WPGL_Logger::points("Checkout validation started");

		if (!is_user_logged_in()) {
			// Check if cart has points-only products
			if (self::cart_has_points_only_products()) {
				WPGL_Logger::points("Guest user trying to checkout with points-only products");
				wc_add_notice(__('You must be logged in to purchase points-only products.', WPGENS_LOYALTY_TEXT_DOMAIN), 'error');
			}
			return;
		}

		$user_id = get_current_user_id();
		$user_points = WPGL_Database::get_user_points($user_id);
		$total_points_needed = self::calculate_total_points_in_cart();

		WPGL_Logger::points("Checkout points validation", [
			'user_id' => $user_id,
			'user_points' => $user_points,
			'points_needed' => $total_points_needed
		]);

		if ($total_points_needed > 0 && $user_points < $total_points_needed) {
			$points_label = WPGL_Points_Core::get_points_label($total_points_needed);
			$error_message = sprintf(
				/* translators: 1: required points amount, 2: points label, 3: available points amount */
				__('You do not have enough points to complete this order. You need %1$d %2$s but only have %3$d. Please update your cart.', WPGENS_LOYALTY_TEXT_DOMAIN),
				$total_points_needed,
				$points_label,
				$user_points
			);

			WPGL_Logger::points("Checkout blocked - insufficient points", [
				'error' => $error_message
			]);

			// Add error notice to stop checkout
			wc_add_notice($error_message, 'error');
		}
	}

	/**
	 * Validate cart page to ensure user has enough points
	 * Shows notice on cart page if user doesn't have enough points
	 */
	public static function validate_cart_points()
	{
		if (!is_user_logged_in()) {
			// Check if cart has points-only products
			if (self::cart_has_points_only_products()) {
				wc_print_notice(__('You must be logged in to purchase points-only products in your cart.', WPGENS_LOYALTY_TEXT_DOMAIN), 'error');
			}
			return;
		}

		$user_id = get_current_user_id();
		$user_points = WPGL_Database::get_user_points($user_id);
		$total_points_needed = self::calculate_total_points_in_cart();

		if ($total_points_needed > 0 && $user_points < $total_points_needed) {
			$points_label = WPGL_Points_Core::get_points_label($total_points_needed);
			wc_print_notice(
				sprintf(
					/* translators: 1: required points amount, 2: points label, 3: available points amount */
					__('You do not have enough points. You need %1$d %2$s but only have %3$d. Please update quantities or remove items.', WPGENS_LOYALTY_TEXT_DOMAIN),
					$total_points_needed,
					$points_label,
					$user_points
				),
				'error'
			);
		}
	}

	/**
	 * Check if cart has any points-only products
	 *
	 * @return bool
	 */
	private static function cart_has_points_only_products()
	{
		if (!function_exists('WC') || !WC()->cart) {
			return false;
		}

		foreach (WC()->cart->get_cart() as $cart_item) {
			$product = $cart_item['data'];
			if ($product && self::is_points_only_product($product)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Update points coupon when cart quantities change
	 */
	public static function update_points_coupon_on_cart_change()
	{
		if (!function_exists('WC') || !WC()->cart) {
			return;
		}

		// Check if there are points-only products in cart
		if (!self::cart_has_points_only_products()) {
			return;
		}

		$user_id = get_current_user_id();
		if (!$user_id) {
			return;
		}

		// Get existing coupon data
		$existing_coupon = self::get_existing_points_coupon_data();
		if (!$existing_coupon) {
			return; // No points coupon applied
		}

		// Calculate new total points needed
		$total_points = self::calculate_total_points_in_cart();

		// The discount must cover the points-only items' price, as when they were added to the
		// cart. Deriving it from the global conversion rate instead under- or over-discounted
		// products with their own points-per-currency multiplier.
		$discount_amount = 0;
		foreach (WC()->cart->get_cart() as $cart_item) {
			$product = $cart_item['data'];
			if ($product && self::is_points_only_product($product) && self::get_product_points_cost($product) > 0) {
				$discount_amount += wc_get_price_to_display($product) * $cart_item['quantity'];
			}
		}

		WPGL_Logger::points("Cart quantity changed - updating points coupon", [
			'user_id' => $user_id,
			'new_total_points' => $total_points,
			'new_discount' => $discount_amount
		]);

		// Update the coupon with new values
		self::apply_points_for_product($total_points, $discount_amount);
	}

	/**
	 * Remove points-only products when loyalty points coupon is removed
	 *
	 * @param string $coupon_code The coupon code that was removed
	 */
	public static function remove_points_only_products_on_coupon_removal($coupon_code)
	{
		// Check if the removed coupon is a loyalty points coupon
		if (strpos($coupon_code, 'loyalty_points_') !== 0) {
			return;
		}

		if (!function_exists('WC') || !WC()->cart) {
			return;
		}

		$cart = WC()->cart;
		$removed_products = [];

		// Find and remove points-only products
		foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
			$product = $cart_item['data'];

			if (!$product) {
				continue;
			}

			// Check if this is a points-only product
			if (self::is_points_only_product($product)) {
				$product_name = $product->get_name();
				$removed_products[] = $product_name;
				$cart->remove_cart_item($cart_item_key);

				WPGL_Logger::points("Removed points-only product after coupon removal", [
					'product_name' => $product_name,
					'product_id' => $product->get_id(),
					'cart_item_key' => $cart_item_key
				]);
			}
		}

		// Show notice to user if any products were removed
		if (!empty($removed_products)) {
			$products_list = implode(', ', $removed_products);
			wc_add_notice(
				sprintf(
					/* translators: %s: comma-separated list of product names */
					_n(
						'%s has been removed from your cart as it can only be purchased with points.',
						'The following products have been removed from your cart as they can only be purchased with points: %s',
						count($removed_products),
						WPGENS_LOYALTY_TEXT_DOMAIN
					),
					$products_list
				),
				'notice'
			);
		}
	}

	/**
	 * Calculate discount amount considering product-level multipliers
	 * Integrates with existing checkout points system
	 *
	 * @param float $default_discount Default discount calculated by checkout system
	 * @param int $points Points being redeemed
	 * @param array $conversion_rate Global conversion rate settings
	 * @return float Adjusted discount amount
	 */
	public static function calculate_discount_with_product_multipliers($default_discount, $points, $conversion_rate)
	{
		if (!function_exists('WC') || !WC()->cart) {
			return $default_discount;
		}

		$cart = WC()->cart;
		$cart_items = $cart->get_cart();

		if (empty($cart_items)) {
			return $default_discount;
		}

		// Check if any products have custom multipliers
		$has_custom_multipliers = false;
		foreach ($cart_items as $cart_item) {
			$product = $cart_item['data'];
			if (!$product) continue;

			// Skip points-only products (handled separately)
			if (self::is_points_only_product($product)) {
				continue;
			}

			// Check for custom multiplier
			if ($product->is_type('variation')) {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
				if ($multiplier === '' || $multiplier === false) {
					$parent = wc_get_product($product->get_parent_id());
					if ($parent) {
						$multiplier = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					}
				}
			} else {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			}

			if ($multiplier !== '' && $multiplier !== false) {
				$has_custom_multipliers = true;
				break;
			}
		}

		// If no custom multipliers, use default calculation
		if (!$has_custom_multipliers) {
			return $default_discount;
		}

		WPGL_Logger::points("Calculating discount with product multipliers", [
			'points' => $points,
			'default_discount' => $default_discount
		]);

		// Calculate weighted discount based on product multipliers
		$total_discount = 0;
		$remaining_points = $points;

		// Build list of products with their multipliers and prices
		$product_data = [];
		foreach ($cart_items as $cart_item) {
			$product = $cart_item['data'];
			if (!$product) continue;

			// Skip points-only products
			if (self::is_points_only_product($product)) {
				continue;
			}

			// Get multiplier (custom or default)
			$multiplier = null;
			if ($product->is_type('variation')) {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
				if ($multiplier === '' || $multiplier === false) {
					$parent = wc_get_product($product->get_parent_id());
					if ($parent) {
						$multiplier = $parent->get_meta('_sewpgens_loyalty_points_per_currency');
					}
				}
			} else {
				$multiplier = $product->get_meta('_sewpgens_loyalty_points_per_currency');
			}

			// If no custom multiplier, use default from conversion rate
			if ($multiplier === '' || $multiplier === false) {
				$multiplier = $conversion_rate['points'] / $conversion_rate['value'];
			} else {
				$multiplier = floatval($multiplier);
			}

			$price = (float) apply_filters('sewpgens_loyalty_base_currency_price', wc_get_price_to_display($product), $product) * $cart_item['quantity'];

			$product_data[] = [
				'price' => $price,
				'multiplier' => $multiplier,
				'points_needed' => $price * $multiplier
			];
		}

		// Calculate total points needed for all products
		$total_points_needed = array_sum(array_column($product_data, 'points_needed'));

		if ($total_points_needed <= 0) {
			return $default_discount;
		}

		// Distribute points proportionally and calculate discount
		foreach ($product_data as $item) {
			if ($remaining_points <= 0) break;

			// Calculate this product's share of points
			$product_point_share = ($item['points_needed'] / $total_points_needed) * $points;
			$product_point_share = min($product_point_share, $remaining_points);

			// Calculate discount for this product: points / multiplier = currency discount
			$product_discount = $product_point_share / $item['multiplier'];

			// Cap at product price
			$product_discount = min($product_discount, $item['price']);

			$total_discount += $product_discount;
			$remaining_points -= $product_point_share;
		}

		WPGL_Logger::points("Discount calculated with product multipliers", [
			'default_discount' => $default_discount,
			'adjusted_discount' => $total_discount,
			'points_used' => $points - $remaining_points
		]);

		return $total_discount;
	}
}