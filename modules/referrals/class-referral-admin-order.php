<?php

/**
 * Add Referral Meta box to Order Screen
 * Supports both HPOS and non-HPOS
 */

if (!defined('ABSPATH')) {
	exit;
}

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

class WPGL_Referral_Admin_Order
{
	/**
	 * Hook in order meta boxes and save order meta
	 */
	public static function init()
	{
		add_action('add_meta_boxes', [__CLASS__, 'add_meta_box']);
		add_action('save_post_shop_order', [__CLASS__, 'save_meta_box_data']);
		add_action('save_post_shop_subscription', [__CLASS__, 'save_meta_box_data']);
		add_action('woocommerce_process_shop_order_meta', [__CLASS__, 'save_meta_box_data']);
	}

	/**
	 * Add meta Box to order screen (HPOS compatible)
	 */
	public static function add_meta_box()
	{
		if (class_exists('Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController')) {
			$screen = wc_get_container()->get(CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
				? wc_get_page_screen_id('shop-order')
				: 'shop_order';
		} else {
			$screen = 'shop_order';
		}

		add_meta_box(
			'wpgl-referral-data',
			__('Referral Data', WPGENS_LOYALTY_TEXT_DOMAIN),
			[__CLASS__, 'render_meta_box'],
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Render the referral meta box
	 */
	public static function render_meta_box($post_or_order_object)
	{
		$order = wc_get_order($post_or_order_object);
		if (!$order) {
			return;
		}

		$referral_code = $order->get_meta('_sewpgens_referral_code');
		$referrer_id = $order->get_meta('_sewpgens_referrer_id');

		// Check for legacy meta keys for backwards compatibility
		if (!$referral_code) {
			$referral_code = $order->get_meta('_sewpgens_raf_id');
		}
		if (!$referrer_id) {
			$referrer_id = $order->get_meta('_raf_id');
		}

		wp_nonce_field('wpgl_referral_order_meta', 'wpgl_referral_order_meta_nonce');

		if ($referral_code && $referrer_id) {
			self::render_referral_info($order, $referral_code, $referrer_id);
		} else {
			self::render_no_referral_form($order);
		}
	}

	/**
	 * Render referral information when order has referral data
	 */
	private static function render_referral_info($order, $referral_code, $referrer_id)
	{
		$referrer = get_userdata($referrer_id);
		$processed = $order->get_meta('_sewpgens_referral_processed');
		?>
		<div class="wpgl-referral-info">
			<h4 style="margin-bottom:5px;">
				<?php esc_html_e('Referred by:', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
			</h4>

			<?php if ($referrer) : ?>
				<p style="margin-top:3px;">
					<a href="<?php echo esc_url(get_edit_user_link($referrer_id)); ?>">
						<?php echo esc_html($referrer->first_name . ' ' . $referrer->last_name); ?>
					</a>
					<br>
					<small><?php echo esc_html($referrer->user_email); ?></small>
				</p>
			<?php else : ?>
				<p style="margin-top:3px; color: #b32d2e;">
					<?php
					/* translators: %s: referrer user ID */
					echo esc_html(sprintf(__('User ID %s not found', WPGENS_LOYALTY_TEXT_DOMAIN), $referrer_id));
					?>
				</p>
			<?php endif; ?>

			<h4 style="margin-bottom:5px; margin-top:15px;">
				<?php esc_html_e('Referral Code:', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
			</h4>
			<p style="margin-top:3px;">
				<code><?php echo esc_html($referral_code); ?></code>
			</p>

			<h4 style="margin-bottom:5px; margin-top:15px;">
				<?php esc_html_e('Generate reward on order complete:', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
			</h4>
			<p style="margin-top:5px;">
				<label style="margin-right:15px;">
					<input type="radio" name="wpgl_generate_reward" value="1" <?php checked(!$processed || $processed !== 'skip'); ?> />
					<?php esc_html_e('Yes', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</label>
				<label>
					<input type="radio" name="wpgl_generate_reward" value="0" <?php checked($processed, 'skip'); ?> />
					<?php esc_html_e('No', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</label>
			</p>

			<?php if ($processed && $processed === '1') : ?>
				<p style="margin-top:10px; padding:8px; background:#d4edda; border-radius:3px; color:#155724;">
					<span class="dashicons dashicons-yes-alt" style="color:#155724;"></span>
					<?php esc_html_e('Referral reward has been processed.', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render form when order has no referral data
	 */
	private static function render_no_referral_form($order)
	{
		// Check eligibility and get reasons why it might not be eligible
		$eligibility = self::check_order_eligibility($order);
		?>
		<div class="wpgl-referral-no-data">
			<h4 style="margin-bottom:5px;">
				<?php esc_html_e('No referral data.', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
			</h4>

			<?php if (!empty($eligibility['issues'])) : ?>
				<div style="margin:10px 0; padding:10px; background:#fff3cd; border-left:4px solid #ffc107; border-radius:3px;">
					<strong style="display:block; margin-bottom:5px;">
						<?php esc_html_e('Eligibility Notes:', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
					</strong>
					<ul style="margin:0; padding-left:18px;">
						<?php foreach ($eligibility['issues'] as $issue) : ?>
							<li style="margin:3px 0;"><?php echo esc_html($issue); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<div style="margin-top:15px;">
				<label for="wpgl_referral_code_input" style="display:block; margin-bottom:5px; font-weight:600;">
					<?php esc_html_e('Add Referral Manually:', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</label>
				<input
					type="text"
					id="wpgl_referral_code_input"
					name="wpgl_referral_code"
					value=""
					style="width:100%;"
					placeholder="<?php esc_attr_e('Code or email...', WPGENS_LOYALTY_TEXT_DOMAIN); ?>"
				/>
				<p class="wpgl-description" style="margin-top:5px; color:#646970; font-size:13px;">
					<?php esc_html_e('Enter the advocate\'s referral code or email address to mark this as a referral order.', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Check order eligibility for referrals
	 */
	private static function check_order_eligibility($order)
	{
		$issues = [];
		$customer_id = $order->get_user_id();
		$billing_email = $order->get_billing_email();

		// Check if referral module is active
		if (!WPGL_Referrals_Core::is_active()) {
			$issues[] = __('Referral program is not active.', WPGENS_LOYALTY_TEXT_DOMAIN);
			return ['eligible' => false, 'issues' => $issues];
		}

		// Check if customer already used a referral before
		if ($customer_id) {
			$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
			if ($existing_referrer) {
				$referrer = get_userdata($existing_referrer);
				$referrer_name = $referrer ? $referrer->display_name : __('Unknown', WPGENS_LOYALTY_TEXT_DOMAIN);
				/* translators: %s: referrer user name */
				$issues[] = sprintf(__('Customer was already referred by: %s', WPGENS_LOYALTY_TEXT_DOMAIN), $referrer_name);
			}
		}

		// Check minimum order amount
		$settings = WPGL_Referrals_Core::get_settings();
		$min_amount = isset($settings['general']['minimumReferralOrder']) ? floatval($settings['general']['minimumReferralOrder']) : 0;
		if ($min_amount > 0 && $order->get_total() < $min_amount) {
			/* translators: %s: minimum order amount with currency */
			$issues[] = sprintf(__('Order total is below minimum (%s).', WPGENS_LOYALTY_TEXT_DOMAIN), wc_price($min_amount));
		}

		// Check if guest order
		if (!$customer_id) {
			$issues[] = __('Guest order - no user account linked.', WPGENS_LOYALTY_TEXT_DOMAIN);
		}

		return [
			'eligible' => empty($issues),
			'issues' => $issues
		];
	}

	/**
	 * Save meta box data
	 */
	public static function save_meta_box_data($post_id)
	{
		// Verify nonce
		$nonce = isset($_POST['wpgl_referral_order_meta_nonce']) ? sanitize_text_field(wp_unslash($_POST['wpgl_referral_order_meta_nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'wpgl_referral_order_meta')) {
			return $post_id;
		}

		// Check autosave
		if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
			return $post_id;
		}

		// Prevent double processing
		if (did_action('save_post_shop_order') > 1) {
			return;
		}
		if (did_action('save_post_shop_subscription') > 1) {
			return;
		}

		$order = wc_get_order($post_id);
		if (!$order) {
			return $post_id;
		}

		// Handle manual referral code addition
		if (isset($_POST['wpgl_referral_code']) && !empty($_POST['wpgl_referral_code'])) {
			self::process_manual_referral_code($order, sanitize_text_field(wp_unslash($_POST['wpgl_referral_code'])));
		}

		// Handle reward generation toggle
		if (isset($_POST['wpgl_generate_reward'])) {
			$generate = sanitize_text_field(wp_unslash($_POST['wpgl_generate_reward']));
			$current_processed = $order->get_meta('_sewpgens_referral_processed');

			// If admin sets to "No" and it hasn't been processed yet, mark as skip
			if ($generate === '0' && $current_processed !== '1') {
				$order->update_meta_data('_sewpgens_referral_processed', 'skip');
				$order->save();
			}
			// If admin sets to "Yes" and it was previously skipped, clear the skip
			elseif ($generate === '1' && $current_processed === 'skip') {
				$order->delete_meta_data('_sewpgens_referral_processed');
				$order->save();
			}
		}

		return $post_id;
	}

	/**
	 * Process manually added referral code or email
	 */
	private static function process_manual_referral_code($order, $referral_input)
	{
		// Check if order already has referral data
		$existing_code = $order->get_meta('_sewpgens_referral_code');
		if ($existing_code) {
			return; // Don't overwrite existing referral data
		}

		$referrer_id = null;
		$referral_code = $referral_input;

		// Check if input is an email address
		if (is_email($referral_input)) {
			$user = get_user_by('email', $referral_input);
			if ($user) {
				$referrer_id = $user->ID;
				// Get their referral code (or generate if doesn't exist)
				$referral_code = WPGL_Referral_Codes::get_user_referral_code($referrer_id);
			}
		} else {
			// Find user by referral code
			$referrer_id = WPGL_Referral_Codes::get_user_by_referral_code($referral_input);
		}

		if (!$referrer_id) {
			// Add admin notice about invalid code
			add_filter('redirect_post_location', function($location) {
				return add_query_arg('wpgl_referral_error', 'invalid_code', $location);
			});
			return;
		}

		// Check for self-referral
		$customer_id = $order->get_user_id();
		if ($customer_id && $customer_id === $referrer_id) {
			add_filter('redirect_post_location', function($location) {
				return add_query_arg('wpgl_referral_error', 'self_referral', $location);
			});
			return;
		}

		// Check fraud detection
		if (class_exists('WPGL_Referral_Fraud') && WPGL_Referral_Fraud::is_referral_fraudulent($referrer_id, $referral_code)) {
			add_filter('redirect_post_location', function($location) {
				return add_query_arg('wpgl_referral_error', 'fraud_detected', $location);
			});
			return;
		}

		// Save referral data to order
		$order->update_meta_data('_sewpgens_referral_code', $referral_code);
		$order->update_meta_data('_sewpgens_referrer_id', $referrer_id);
		$order->update_meta_data('_sewpgens_raf_id', $referral_code); // Backwards compatibility
		$order->save();

		// Save referral info to user meta for future orders
		if ($customer_id) {
			$existing_referrer = get_user_meta($customer_id, '_sewpgens_referred_by_user_id', true);
			if (!$existing_referrer) {
				update_user_meta($customer_id, '_sewpgens_referred_by_user_id', $referrer_id);
				update_user_meta($customer_id, '_sewpgens_referred_by_code', $referral_code);
				update_user_meta($customer_id, '_sewpgens_referral_date', current_time('timestamp'));
			}
		}

		WPGL_Logger::debug('Manual referral code added to order', [
			'order_id' => $order->get_id(),
			'referral_code' => $referral_code,
			'referrer_id' => $referrer_id,
			'customer_id' => $customer_id
		]);

		// Add success notice
		add_filter('redirect_post_location', function($location) {
			return add_query_arg('wpgl_referral_success', '1', $location);
		});
	}

	/**
	 * Display admin notices for referral operations
	 */
	public static function display_admin_notices()
	{
		if (!isset($_GET['wpgl_referral_error']) && !isset($_GET['wpgl_referral_success'])) {
			return;
		}

		if (isset($_GET['wpgl_referral_success'])) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e('Referral code added successfully. Reward will be processed when order is completed.', WPGENS_LOYALTY_TEXT_DOMAIN);
			echo '</p></div>';
		}

		if (isset($_GET['wpgl_referral_error'])) {
			$error = sanitize_text_field(wp_unslash($_GET['wpgl_referral_error']));
			echo '<div class="notice notice-error is-dismissible"><p>';

			switch ($error) {
				case 'invalid_code':
					esc_html_e('Invalid referral code or email. No user found.', WPGENS_LOYALTY_TEXT_DOMAIN);
					break;
				case 'self_referral':
					esc_html_e('Self-referral detected. Customer cannot use their own referral code.', WPGENS_LOYALTY_TEXT_DOMAIN);
					break;
				case 'fraud_detected':
					esc_html_e('Referral blocked by fraud detection rules.', WPGENS_LOYALTY_TEXT_DOMAIN);
					break;
				default:
					esc_html_e('An error occurred while processing the referral code.', WPGENS_LOYALTY_TEXT_DOMAIN);
			}

			echo '</p></div>';
		}
	}
}

