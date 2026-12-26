=== Loyalty Program for WooCommerce ===
Contributors: sewpgens
Tags: woocommerce, loyalty, points, rewards, customer retention
Requires at least: 5.8
Tested up to: 7.1.4
Requires PHP: 7.4
Stable tag: 1.3.15
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 4.0
WC tested up to: 11.2.2

A comprehensive Points & Ranks Loyalty Program for WooCommerce stores with VIP tiers, automatic rewards, and advanced customer retention features.

== Description ==

Seative Loyalty Program is a powerful, enterprise-grade solution for WooCommerce stores looking to implement a complete customer loyalty ecosystem. Combine points-based rewards with VIP rank systems to maximize customer retention and lifetime value.

**🌟 Complete Loyalty Ecosystem:**

* **Points System** - Flexible points earning and redemption
* **VIP Ranks System** - Automated customer tiers with exclusive rewards
* **Reward Claiming** - Manual and automatic reward distribution
* **Advanced Tracking** - Comprehensive analytics and customer insights
* **Developer Friendly** - Extensive hooks and customization options

== Key Features ==

**🎯 Points System**

* **Flexible Earning Rules**
  * Points for purchases with customizable conversion rates
  * Product reviews and social media engagement
  * Birthday rewards and registration bonuses
  * Referral program integration
  * Custom earning rules and actions

* **Smart Redemption Options**
  * Points-to-currency conversion with flexible rates
  * Minimum/maximum limits and tax handling
  * Automatic coupon generation with custom prefixes
  * Cart, product, and percentage discounts
  * Free shipping rewards

* **Advanced Points Management**
  * Configurable expiration periods (3, 6, 12 months)
  * Detailed activity tracking and history
  * CSV import/export functionality
  * Guest user points assignment
  * Sale product exclusion options

**👑 VIP Ranks System**

* **Automated Tier Progression**
  * Points-based or revenue-based ranking systems
  * Customizable rank names, badges, and milestones
  * Automatic tier upgrades and reward processing
  * Rank progression tracking and history

* **Exclusive Rank Rewards**
  * **Points Rewards** - Bonus points for reaching new tiers
  * **Discount Coupons** - Exclusive discounts with custom settings
  * **Free Shipping** - Complimentary shipping benefits
  * **Points Multipliers** - Enhanced earning rates for VIP customers
  * **Manual Rewards** - Custom offline rewards and services

* **Reward Claiming System**
  * Manual claim buttons for customer-controlled rewards
  * Automatic reward distribution upon rank achievement
  * Comprehensive claim tracking and prevention of duplicates
  * Frontend claim interface with real-time feedback

**🎨 Branding & Customization**

* **Complete Brand Control**
  * Custom points and rank naming (singular/plural)
  * Branded display colors and styling
  * Social media integration
  * Custom registration and sign-in URLs

* **Email Notifications**
  * Points earned/redeemed notifications
  * Rank achievement announcements
  * Reward claim confirmations
  * Points expiration warnings
  * Fully customizable email templates

**⚙️ Admin Features**

* **Modern React-Based Interface**
  * Intuitive rank and reward management
  * Real-time analytics and reporting
  * Program status controls and test mode
  * Bulk operations and CSV tools

* **Enterprise Integrations**
  * Klaviyo, Mailchimp, OmniSend, Brevo
  * JudgeMe reviews integration
  * WooCommerce Subscriptions support
  * Zapier webhook compatibility

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/sewpgens-loyalty-program/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Navigate to WooCommerce > Loyalty Program to configure settings
4. Set up your points system in the Points & Rewards tab
5. Configure VIP ranks and rewards in the Ranks Setup tab
6. Customize branding and email templates to match your store

== Frequently Asked Questions ==

= How does the ranks system work? =

The ranks system automatically promotes customers to higher tiers based on their total points earned or revenue spent. Each rank can have exclusive rewards that are either automatically distributed or manually claimed by customers.

= Can customers claim rewards from previous ranks? =

Yes! If a customer achieves a higher rank, they can claim unclaimed rewards from all lower ranks they've passed through.

= What's the difference between automatic and manual rewards? =

Automatic rewards (like points multipliers) work passively in the background. Manual rewards (like bonus points, discounts, and free shipping) require customers to actively claim them via the frontend interface.

= Can I customize rank progression criteria? =

Absolutely! You can choose between points-based ranking (total points earned) or revenue-based ranking (total amount spent). Each rank has customizable milestone requirements.

= How do points expiration work with ranks? =

Points expiration is separate from rank progression. Ranks are typically based on total lifetime points/revenue, so expired points don't affect rank status. However, you can configure this behavior to suit your business model.

= Is there a test mode? =

Yes! The plugin includes a comprehensive test mode that allows you to test both points and ranks systems without affecting real customer accounts.

= Can I import existing customer data? =

Yes, the plugin includes CSV import/export functionality for both points balances and rank data.

== Developer Documentation ==

**🔧 Template Overrides**

Override templates by copying to your theme directory:

1. `your-theme/sewpgens-loyalty/template-name.php`
2. `your-theme/template-name.php`
3. `plugin/templates/template-name.php`

Available templates:
- `points-page.php` - Main loyalty program page
- `points-earn.php` - Points earning section
- `points-redeem.php` - Points redemption section
- `points-rewards.php` - Rewards history section
- `points-ranks.php` - VIP ranks display with claim buttons
- `points-stats.php` - Points and rank statistics

**🎯 Static Functions**

```php
// Check if user has achieved a specific rank
$has_rank = WPGL_Ranks_Core::check_user_rank($user_id, $rank_id_or_slug, $or_higher = true);

// Get user's current rank
$current_rank = WPGL_Ranks_Core::get_user_rank($user_id);

// Get user's points balance
$points = WPGL_Database::get_user_points($user_id);

// Get user's rank progress to next tier
$progress = WPGL_Ranks_Core::get_rank_progress($user_id);
```

**🪝 Available Filters**

* `sewpgens_loyalty_locate_template` - Filter template path before loading
* `sewpgens_loyalty_get_template` - Filter template file before including
* `sewpgens_loyalty_template_args` - Filter template arguments
* `sewpgens_loyalty_is_using_cart_checkout_block` - Control cart/checkout block detection
* `sewpgens_loyalty_expiry_warning_days` - Days before expiry to send warning
* `sewpgens_loyalty_disable_earning_when_points_used` - Control earning during redemption (works with both direct points discount and reward coupons)
* `sewpgens_loyalty_product_points_calculated` - Modify calculated product points
* `sewpgens_loyalty_should_award_review_points` - Control review points awarding
* `sewpgens_loyalty_disable_product_points` - Disable points for specific products
* `sewpgens_loyalty_rank_multiplier_applied` - Modify applied rank multipliers
* `sewpgens_loyalty_rank_period` - Adjust the date window used for rank totals
* `sewpgens_loyalty_user_rank_calculated` - Filter user rank calculation

**🎬 Available Actions**

* `sewpgens_loyalty_activate` - Plugin activation
* `sewpgens_loyalty_deactivate` - Plugin deactivation
* `sewpgens_loyalty_update_points` - Points added/deducted
  - Parameters: `$user_id`, `$points`, `$type`, `$source`, `$reference_id`, `$description`
* `sewpgens_loyalty_points_updated` - After points balance updated
  - Parameters: `$user_id`, `$new_balance`, `$points_delta`, `$type`, `$source`
* `sewpgens_loyalty_points_expired` - When points expire
  - Parameters: `$user_id`, `$expired_points`, `$expiration_period`
* `sewpgens_loyalty_daily_cron` - Daily scheduled tasks
* `sewpgens_loyalty_twice_daily_cron` - Twice-daily scheduled tasks
* `sewpgens_loyalty_user_rank_changed` - User rank changed
  - Parameters: `$user_id`, `$current_rank`, `$previous_rank`
* `sewpgens_loyalty_rank_reward_issued` - Rank reward distributed
  - Parameters: `$user_id`, `$reward`, `$rank`, `$message`
* `sewpgens_loyalty_rank_reward_notification` - Reward notification sent
  - Parameters: `$user_id`, `$reward`, `$rank`, `$data`

**💡 Example Usage**

**Custom Points Earning:**
```php
// Award points for custom action
function award_custom_points($user_id, $points, $description) {
    do_action(
        'sewpgens_loyalty_update_points',
        $user_id,
        $points,
        WPGL_Points_Activity_Type::EARN,
        'custom_action',
        null,
        $description
    );
}

// Hook into points updates
add_action('sewpgens_loyalty_points_updated', function($user_id, $new_balance, $points_delta, $type, $source) {
    if ($source === 'custom_action') {
        // Custom logic after points awarded
        wp_mail(get_user_by('id', $user_id)->user_email, 'Points Earned!', "You earned {$points_delta} points!");
    }
});
```

**Rank-Based Content Display:**
```php
// Show VIP content only to Gold rank and above
function display_vip_content() {
    $user_id = get_current_user_id();

    if (WPGL_Ranks_Core::check_user_rank($user_id, 'gold', true)) {
        echo '<div class="vip-content">Exclusive VIP content here!</div>';
    }
}

// Hook into rank changes for custom notifications
add_action('sewpgens_loyalty_user_rank_changed', function($user_id, $current_rank, $previous_rank) {
    // Send custom notification
    $user = get_user_by('id', $user_id);
    wp_mail($user->user_email, 'Rank Upgraded!', "Congratulations! You've reached {$current_rank->name} rank!");

    // Trigger third-party integrations
    do_action('my_custom_rank_change_notification', $user_id, $current_rank);
});
```

**Reward Claim Customizations:**
```php
// Custom reward processing
add_action('sewpgens_loyalty_rank_reward_issued', function($user_id, $reward, $rank, $message) {
    if ($reward->type === WPGL_Rank_Reward_Type::MANUAL) {
        // Handle manual rewards (e.g., notify admin, create tasks)
        wp_mail('admin@store.com', 'Manual Reward Required',
            "User #{$user_id} needs manual reward: {$reward->title}");
    }
});

// Modify reward notification data
add_filter('sewpgens_loyalty_rank_reward_notification', function($user_id, $reward, $rank, $data) {
    if ($reward->type === WPGL_Rank_Reward_Type::DISCOUNT) {
        // Add custom data to discount notifications
        $data['store_credit_equivalent'] = calculate_store_credit($data['coupon_code']);
    }
    return $data;
}, 10, 4);
```

**Points System Customizations:**
```php
// Control review points awarding
add_filter('sewpgens_loyalty_should_award_review_points', function($should_award, $data) {
    // Only award points for the first review
    return $data['total_reviews'] === 0;
}, 10, 2);

// Disable points for specific products
add_filter('sewpgens_loyalty_disable_product_points', function($disabled, $product_id) {
    // Disable points for products in "no-points" category
    if (has_term('no-points', 'product_cat', $product_id)) {
        return true;
    }
    return $disabled;
}, 10, 2);

// Disable earning when any points discount or reward coupon is used
// Works with both direct points discount (slider) and reward redemption coupons
// $applied_coupon['type'] will be 'reward' for reward coupons
add_filter('sewpgens_loyalty_disable_earning_when_points_used', '__return_true');

// Or conditionally control earning based on coupon type
add_filter('sewpgens_loyalty_disable_earning_when_points_used', function($disable_earning, $applied_coupon) {
    // Disable earning only when a reward coupon is used
    if (isset($applied_coupon['type']) && $applied_coupon['type'] === 'reward') {
        return true;
    }
    // Disable earning if more than 100 points are used via slider
    if (isset($applied_coupon['points']) && $applied_coupon['points'] > 100) {
        return true;
    }
    return false;
}, 10, 2);

// Override expiry warning period
add_filter('sewpgens_loyalty_expiry_warning_days', function($days) {
    return 14; // Send warning 14 days before expiry
});
```

**Advanced Rank Logic:**
```php
// Custom rank progression logic
add_filter('sewpgens_loyalty_user_rank_calculated', function($rank, $user_id) {
    // Custom business logic for VIP customers
    if (is_vip_customer($user_id)) {
        return get_minimum_vip_rank();
    }
    return $rank;
}, 10, 2);

// Recalculate ranks using the previous month's purchases
add_filter('sewpgens_loyalty_rank_period', function($period, $user_id, $ranking_by, $settings) {
    $timestamp = current_time('timestamp');

    $period['use_date_filter'] = true;
    $period['start_date'] = gmdate('Y-m-01', strtotime('first day of previous month', $timestamp));
    $period['end_date'] = gmdate('Y-m-t', strtotime('first day of previous month', $timestamp));

    return $period;
}, 10, 4);

// Modify rank multipliers
add_filter('sewpgens_loyalty_rank_multiplier_applied', function($points, $product, $price, $points_rate, $user_id) {
    $current_rank = WPGL_Ranks_Core::get_user_rank($user_id);

    // Double multiplier for premium products
    if ($product->get_meta('_is_premium') && $current_rank && $current_rank->slug === 'platinum') {
        return $points * 2;
    }

    return $points;
}, 10, 5);
```

**Restrict Loyalty Program to Enrolled Users:**

The plugin includes a built-in participation filter that controls all loyalty program access. Use this to require user enrollment before they can earn or redeem points:

```php
// Restrict to enrolled users only
add_filter('sewpgens_loyalty_user_can_participate', function($is_allowed, $user_id) {
    // Check if user is enrolled in rewards program
    $is_enrolled = get_user_meta($user_id, 'enrolled_in_rewards_program', true);

    if ($is_enrolled !== '1') {
        return false; // Block all loyalty program features
    }

    return $is_allowed;
}, 10, 2);

// Helper functions for enrollment management
function enroll_user_in_rewards_program($user_id) {
    return update_user_meta($user_id, 'enrolled_in_rewards_program', '1');
}

function is_user_enrolled_in_rewards($user_id) {
    $is_enrolled = get_user_meta($user_id, 'enrolled_in_rewards_program', true);
    return ($is_enrolled === '1');
}
```

This single filter controls:
- Points earning from all sources
- Points redemption at checkout
- Coupon redemption from points
- All loyalty program UI visibility

You can also restrict based on other criteria:
```php
// Restrict to users with 3+ orders
add_filter('sewpgens_loyalty_user_can_participate', function($is_allowed, $user_id) {
    return wc_get_customer_order_count($user_id) >= 3;
}, 10, 2);

// Restrict to specific membership levels
add_filter('sewpgens_loyalty_user_can_participate', function($is_allowed, $user_id) {
    return function_exists('wc_memberships_is_user_active_member')
        && wc_memberships_is_user_active_member($user_id, 'premium');
}, 10, 2);
```

= Adjust Final Cart Points =

You can modify the final cart points after all discount calculations using the `sewpgens_loyalty_cart_points_after_discount` filter:

```php
add_filter('sewpgens_loyalty_cart_points_after_discount', function($total_points, $cart, $discount_ratio) {
    // Calculate points based on actual paid amount excluding shipping
    $cart_total = $cart->get_total('edit');
    $cart_total_without_shipping = $cart_total - $cart->get_shipping_total() - $cart->get_shipping_tax();

    // Award 10 points for every euro spent (excluding shipping)
    $points_per_euro = 10;
    return floor($cart_total_without_shipping * $points_per_euro);

    // Alternative: Cap maximum points per order
    $max_points = 1000;
    if ($total_points > $max_points) {
        return $max_points;
    }

    // Alternative: Bonus points for large orders
    if ($cart_total_without_shipping > 500) {
        return $total_points + 100; // Bonus 100 points for orders over $500
    }

    return $total_points;
}, 10, 3);
```

This filter allows you to:
- Calculate points based on actual paid amount (perfect for quantity discount plugins)
- Implement cart-level points logic after all discounts are applied
- Add order value-based bonuses
- Cap maximum points per order

The filter receives three parameters:
- `$total_points` (int): The calculated total points after discount ratio
- `$cart` (WC_Cart): The cart object
- `$discount_ratio` (float): The discount ratio that was applied

Return the modified total points amount.

= Adjust Final Order Points =

You can modify the final order points after all discount calculations using the `sewpgens_loyalty_order_points_after_discount` filter:

```php
add_filter('sewpgens_loyalty_order_points_after_discount', function($total_points, $order, $discount_ratio) {
    // Calculate points based on actual paid amount excluding shipping
    $order_total = $order->get_total();
    $order_total_without_shipping = $order_total - $order->get_shipping_total() - $order->get_shipping_tax();

    // Award 10 points for every euro spent (excluding shipping)
    $points_per_euro = 10;
    return floor($order_total_without_shipping * $points_per_euro);

    // Alternative: Apply custom logic for order-level points
    if ($order->get_payment_method() === 'cod') {
        return $total_points + 25; // Bonus points for cash on delivery
    }

    // Alternative: Handle subscription renewals differently
    if ($order->get_meta('_subscription_renewal')) {
        return $total_points * 0.5; // Half points for renewals
    }

    return $total_points;
}, 10, 3);
```

This filter allows you to:
- Calculate points based on actual paid amount (perfect for quantity discount plugins)
- Handle payment method-specific bonuses
- Apply different logic for subscription renewals
- Integrate with third-party discount plugins

The filter receives three parameters:
- `$total_points` (int): The calculated total points after discount ratio
- `$order` (WC_Order): The order object
- `$discount_ratio` (float): The discount ratio that was applied

Return the modified total points amount.

= Legacy Filters (Deprecated) =

**Note:** The following filters are deprecated and should not be used for new implementations. Use the `after_discount` filters above instead.

- `sewpgens_loyalty_cart_points_before_discount` - Use `sewpgens_loyalty_cart_points_after_discount` instead
- `sewpgens_loyalty_order_points_before_discount` - Use `sewpgens_loyalty_order_points_after_discount` instead

The legacy filters require complex calculations to account for discount ratios that are applied after the filter runs, making them difficult to use correctly.


== Database Schema ==

The plugin creates the following custom tables:

**Points System:**
* `{prefix}sewpgens_loyalty_points_balance` - User points balances
* `{prefix}sewpgens_loyalty_points_log` - Points transaction history

**Ranks System:**
* `{prefix}sewpgens_loyalty_ranks` - Rank definitions and settings
* `{prefix}sewpgens_loyalty_rank_rewards` - Rewards associated with ranks
* `{prefix}sewpgens_loyalty_ranks_log` - User rank progression history
* `{prefix}sewpgens_loyalty_rank_rewards_claimed` - Claimed rewards tracking

== Changelog ==

= 1.3.15 =
* Fix - Orders earn points on the price charged on each line, so pricing plugins that lower the line price (Dynamic Pricing, quantity discounts) no longer earn points on the full price
* Fix - WooCommerce Product Add-ons integration works when Product Add-ons loads after the loyalty plugin
* Fix - WPML: the My Account Loyalty Program tab uses the translated endpoint slug
* Fix - Guest orders no longer store points (shown in e.g. Klaviyo) when "Assign points to guests" is off
* Fix - Woo Discount Rules: product and shop pages show points for the discounted price
* Fix - Floating widget: no PHP warnings for settings saved by an older version

= 1.3.14 =
* Fix - WPC Composite Products: the product-page points notice follows the price of the selected components, including the composite discount, instead of the composite product's stored price.

= 1.3.13 =
* Fix - WPC Composite Products and WPC Product Bundles: the cart and checkout points estimate now uses the amount charged on each line. It was still reading the catalog price, so a composite or bundle could count the container and its components at full price.
* Fix - The block checkout points notice now follows the "show points in the cart" setting, same as the classic cart and checkout notice.

= 1.3.12 =
* Fix - WPC Composite Products and WPC Product Bundles: points are calculated from the amount charged on each order line, so containers and their components are no longer counted at full catalog price (roughly double points)
* Dev - Added the sewpgens_loyalty_item_unit_price filter
* Fix - Ranks with the "One calendar year" period now apply immediately in every year, not only in the program's first year
* Fix - Revenue-based ranks count orders in other currencies in the store's base currency (FOX / WOOCS and Aelia), and deduct partial refunds
* Fix - Earned points are rounded once for the whole order instead of per product unit, so the total matches the amount paid
* Dev - Added the sewpgens_loyalty_calculated_rank filter and the WPGL_Ranks_Core::get_user_total_between() helper

= 1.3.11 =
* Feature - New layout="archive" option for the [WPGENS_PRODUCT_EARNING] shortcode, for page builders that render their own product loop
* Fix - Redeemed points are deducted again when a cancelled or failed order is paid later
* Fix - Points-only products no longer disappear from the cart when the points discount data expires or is evicted by an object cache
* Fix - Changing the quantity of a points-only product keeps its discount equal to the product price
* Fix - Brevo: LOYALTY_POINTS_LAST_UPDATED is sent as a plain date, and LOYALTY_BIRTHDAY is included in every points sync
* Fix - WPML: the "Place Order" earning link follows the visitor's language
* Fix - Email preview and test emails use the site's date format and language
* Tweak - Updated German, Spanish, French, Italian and Dutch translations

= 1.3.10 =
* Fix - Earning and reward action titles now display in the visitor's language on the landing page and widget when translated via WPML String Translation
* Fix - Points label no longer shows the plural form for a single point (e.g. "1 Punkte" instead of "1 Punkt")
* Tweak - Added a sewpgens_loyalty_action_title filter for TranslatePress and custom translation setups

= 1.2.6 =
* Feature - Edit member modal now supports changing user rank directly from the members table
* Feature - Points import "Replace" mode now has a "Clear points history" toggle to delete previous log entries instead of creating misleading deduction records
* Fix - Points import with "Replace" mode no longer inflates "Points Redeemed" stats with reset entries

= 1.2.5 =
* Improvement - Revamped ranks system
* Fix - Referral system security: implemented fraud detection system rules that were previously only shown in UI but not enforced
* Fix - Referral cookie no longer causes duplicate advocate rewards on subsequent purchases by referred friends

= 1.2.1 =
* Fix - Guest referral coupon reward not being applied correctly

= 1.1.1 =
* Fix - Widget now uses store currency instead of hardcoded USD
* Fix - Admin ranks dashboard shows currency instead of "points" when ranking by amount spent
* Fix - Ranks activity statistics now sorted from lowest to highest milestone

= 1.1.0 =
* Feature - Added comprehensive VIP Ranks system
* Feature - Implemented reward claiming functionality
* Feature - Added support for automatic and manual reward distribution
* Feature - Enhanced database schema with ranks tables
* Feature - Added extensive developer hooks and filters
* Feature - Improved admin interface with React-based rank management
* Fix - Added rank progression tracking and analytics
* Fix - Enhanced email notification system for rank achievements
* Fix - Added support for points multipliers based on rank
* Fix - Improved frontend templates with rank display and claim buttons
* Fix - Ranks frontend now displays store currency symbol instead of hardcoded $

= 1.0.8 =
* Feature - Added optional date column to points import CSV for historical point dates
* Feature - ThemeHigh Subscriptions integration
* Fix - Test mode now properly hides checkout points redemption forms from non-admins
* Fix - "Hide Points Redemption Form on checkout if zero points balance" now applies to guests

= 1.0.7 =
* Feature - Added referral box on single order screen

= 1.0.4 =
* Feature - Added ability to automatically issue rank rewards
* Feature - Added "Rank achieved" email that gets sent each time a user rank changes
* Feature - Added a `sewpgens_loyalty_rank_period` filter to allow for dynamic start/end date modifications

= 1.0.3 =
* Fix - Calendar year rank mode now correctly locks ranks through the following year based on previous year's activity
* Fix - Program start date now properly applies when set within the current calendar year

= 1.0.2 =
* Feature - Added role-based restrictions for points earning and redemption

= 1.0.0 =
* Initial release with points system
* Basic earning and redemption functionality
* Email notifications and branding options
* Admin interface and reporting features