<?php

/**
 * Admin API
 *
 * @since     1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_Admin_General_API
{
    private static $instance = null;

    public static function init()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        self::register_routes();
    }

    public static function register_routes()
    {
        add_action('rest_api_init', function () {
            // Settings Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/settings', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // Members Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/members', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_members'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/members/download', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'download_members_csv'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // WooCommerce Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/woocommerce/product', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_woo_products'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/woocommerce/product_cat', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_woo_categories'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/settings/user_roles', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_user_roles'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // Points Page Preview Route
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points-page-preview', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'get_points_page_preview'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // Branding Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/branding', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_branding'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/branding', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_branding'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // Integration Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/klaviyo', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_klaviyo_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/klaviyo', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_klaviyo_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/omnisend', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_omnisend_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/omnisend', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_omnisend_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/mailchimp', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_mailchimp_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/mailchimp', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_mailchimp_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/brevo', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_brevo_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/brevo', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_brevo_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/judgeme', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_judgeme_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/judgeme', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_judgeme_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/judgeme/connect', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'connect_judgeme'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/integrations/judgeme/disconnect', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'disconnect_judgeme'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            // Email Settings Routes
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/emails', array(
                'methods' => 'GET',
                'callback' => array(__CLASS__, 'get_email_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/emails', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'save_email_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/emails/preview/(?P<type>[a-zA-Z0-9-]+)', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'get_email_preview'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/emails/test/(?P<type>[a-zA-Z0-9-]+)', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'send_test_email'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));

        });
    }

    /**
     * Manage settings - GET and POST handler
     */
    public static function manage_settings($request)
    {
        $prefix = 'sewpgens_loyalty_';
        $settings = array(
            $prefix . 'test_mode',
        );

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            foreach ($settings as $key) {
                if (isset($data[$key])) {
                    $value = sanitize_text_field($data[$key]);
                    if (false === get_option($key)) {
                        add_option($key, $value);
                    } else {
                        update_option($key, $value);
                    }
                }
            }
            return new WP_REST_Response($data, 200);
        }

        // GET request
        $result = array();
        foreach ($settings as $key) {
            $result[$key] = get_option($key, '0');
        }
        return new WP_REST_Response($result, 200);
    }

    public static function get_members($request)
    {
        // Sanitize and validate inputs
        $per_page = min(50, absint($request->get_param('limit')) ?: 10);
        $page = max(1, absint($request->get_param('page')) ?: 1);
        $filter = $request->get_param('filter');
        $sort_by = $request->get_param('sort_by');

        // Get members data
        $members = WPGL_Database::get_members([
            'page' => $page,
            'limit' => $per_page,
            'filter' => $filter,
            'sort_by' => $sort_by
        ]);

        // Format response
        $response = [
            'data' => $members['items'],
            'meta' => [
                'currentPage' => (int)$members['current_page'],
                'itemsPerPage' => (int)$members['per_page'],
                'totalItems' => (int)$members['total_items'],
                'totalPages' => (int)$members['total_pages']
            ]
        ];

        return new WP_REST_Response($response, 200);
    }

    public static function download_members_csv($request)
    {
        $filter = $request->get_param('filter');

        $members = WPGL_Database::get_members([
            'filter' => $filter,
            'for_export' => true // Set to true to get all data
        ]);

        // Create CSV content
        $csv_content = '';

        // Add headers
        $headers = ['First Name', 'Last Name', 'Email', 'Points Balance', 'Points Collected', 'Points Redeemed', 'Rank'];
        $csv_content .= implode(',', array_map(function ($value) {
            return strpos($value, ',') !== false ? '"' . str_replace('"', '""', $value) . '"' : $value;
        }, $headers)) . "\n";

        // Add data rows
        foreach ($members['items'] as $member) {
            $rank_name = isset($member->rank) && $member->rank ? $member->rank['name'] : 'No rank';
            $row = [
                esc_html($member->first_name),
                esc_html($member->last_name),
                esc_html($member->email),
                absint($member->points_balance),
                absint($member->points_collected),
                absint($member->points_redeemed),
                esc_html($rank_name)
            ];
            $csv_content .= implode(',', array_map(function ($value) {
                return strpos($value, ',') !== false ? '"' . str_replace('"', '""', $value) . '"' : $value;
            }, $row)) . "\n";
        }

        // Send headers
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="members-' . sanitize_file_name(gmdate('Y-m-d')) . '.csv"');

        // Output the CSV content
        echo esc_html($csv_content);
        exit;
    }

    /**
     * Permission Callback
     **/
    public static function get_permission()
    {
        return current_user_can('administrator') || current_user_can('manage_woocommerce');
    }

    /**
     * Get branding settings
     */
    public static function get_branding()
    {
        return new WP_REST_Response(WPGL_Points_Core::get_branding(), 200);
    }

    /**
     * Save branding settings
     */
    public static function save_branding($request)
    {
        $data = $request->get_params();
        $existing_settings = WPGL_Points_Core::get_branding();

        // Define allowed fields with their sanitization functions
        $fields = [
            'title' => 'sanitize_text_field',
            'subtitle' => 'sanitize_text_field',
            'primary_color' => 'sanitize_text_field',
            'showPointsEarningAboveProductPrice' => 'boolval',
            'pointsEarningTemplate' => 'wp_kses_post',
            'showPointsEarningAboveReviewForm' => 'boolval',
            'pointsReviewsEarningTemplate' => 'wp_kses_post',
            'showPointsEarningOnArchivePage' => 'boolval',
            'pointsArchiveEarningTemplate' => 'wp_kses_post',
            'showPointsEarningInCart' => 'boolval',
            'hidePointsBoxZeroBalance' => 'boolval',
            'autoOpenPointsRedemption' => 'boolval',
            'showPointsRedemptionOnCart' => 'boolval',
        ];

        // Process each field
        $updated_settings = $existing_settings;
        foreach ($fields as $field => $sanitize_fn) {
            if (isset($data[$field])) {
                $updated_settings[$field] = $sanitize_fn($data[$field]);
            }
        }

        update_option(WPGL_Points_Settings::OPTION_BRANDING, wp_json_encode($updated_settings));

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Branding settings updated successfully'
        ], 200);
    }

    /**
     * Get points page preview
     */
    public static function get_points_page_preview($request)
    {
        try {
            $data = $request->get_params();
            $default_branding = WPGL_Points_Settings::get_default_branding();
            $colors = isset($data['colors']) ? $data['colors'] : array(
                'primaryColor' => $default_branding['primary_color']
            );
            $texts = isset($data['texts']) ? $data['texts'] : array(
                'title' => $default_branding['title'],
                'subtitle' => $default_branding['subtitle']
            );

            // Get base CSS
            $css_file = WPGENS_LOYALTY_PLUGIN_PATH . 'assets/css/frontend.css';
            if (!file_exists($css_file)) {
                throw new Exception('Frontend CSS file not found');
            }
            $base_css = file_get_contents($css_file);

            // Create dynamic CSS for preview
            $dynamic_css = "
                .sewpgens-loyalty-button,
                .sewpgens-loyalty-tabs span.tab-active,
                .sewpgens-loyalty-tabs span:hover,
                .sewpgens-loyalty-section-hero svg {
                    color: {$colors['primaryColor']} !important;
                }

                .sewpgens-loyalty-button {
                    background-color: {$colors['primaryColor']} !important;
                    color: #fff !important;
                }
            ";

            // Get current branding settings
            $branding = WPGL_Points_Core::get_branding();

            // Buffer the output
            ob_start();
            include(WPGENS_LOYALTY_PLUGIN_PATH . 'templates/points-page.php');
            $html = ob_get_clean();

            // Replace the rendered title and subtitle with new ones
            // We need to use esc_html here because that's how they're rendered in the template
            // Parse placeholders in the preview texts (use admin user for preview)
            $parsed_title = WPGL_Points_Core::parse_branding_placeholders($texts['title'], get_current_user_id());
            $parsed_subtitle = WPGL_Points_Core::parse_branding_placeholders($texts['subtitle'], get_current_user_id());

            $html = str_replace(
                '>' . esc_html(WPGL_Points_Core::parse_branding_placeholders($branding['title'])) . '<',
                '>' . esc_html($parsed_title) . '<',
                $html
            );
            $html = str_replace(
                '>' . esc_html($branding['subtitle']) . '<',
                '>' . esc_html($parsed_subtitle) . '<',
                $html
            );

            // Combine base CSS with dynamic CSS and wrap in style tags
            $style_tag = "<style>\n{$base_css}\n{$dynamic_css}\n</style>";

            // Inject styles at the beginning of the HTML
            $html_with_styles = $style_tag . $html;

            return new WP_REST_Response(array(
                'html' => $html_with_styles
            ), 200);
        } catch (Exception $e) {
            return new WP_Error(
                'preview_error',
                $e->getMessage(),
                array('status' => 500)
            );
        }
    }

    /**
     * Cloning is forbidden.
     *
     * @since 1.0.0
     */
    public function __clone()
    {
        _doing_it_wrong(__FUNCTION__, 'Cheatin&#8217; huh?', esc_html(WPGENS_LOYALTY_VERSION));
    }

    public static function get_woo_products($request)
    {
        if (!class_exists('WooCommerce')) {
            return new WP_Error('woocommerce_not_active', 'WooCommerce is not active', array('status' => 500));
        }

        $search = sanitize_text_field($request->get_param('search'));

        $args = array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => 10,
            'orderby' => 'title',
            'order' => 'ASC'
        );

        if (!empty($search)) {
            $args['s'] = $search;
        }

        $query = new WP_Query($args);
        $products = $query->get_posts();

        $response = array_map(function ($post) {
            return array(
                'id' => $post->ID,
                'title' => array(
                    'rendered' => get_the_title($post->ID)
                )
            );
        }, $products);

        return new WP_REST_Response($response, 200);
    }

    public static function get_woo_categories($request)
    {
        if (!class_exists('WooCommerce')) {
            return new WP_Error('woocommerce_not_active', 'WooCommerce is not active', array('status' => 500));
        }

        $args = array(
            'taxonomy' => 'product_cat',
            'orderby' => 'name',
            'order' => 'ASC',
            'hide_empty' => false
        );

        $categories = get_terms($args);

        if (is_wp_error($categories)) {
            return new WP_Error('invalid_categories', 'Could not retrieve categories', array('status' => 500));
        }

        $response = array_map(function ($category) {
            return array(
                'id' => $category->term_id,
                'title' => array(
                    'rendered' => $category->name
                )
            );
        }, $categories);

        return new WP_REST_Response($response, 200);
    }

    /**
     * Get WordPress user roles
     */
    public static function get_user_roles()
    {
        global $wp_roles;

        if (!isset($wp_roles)) {
            $wp_roles = new WP_Roles();
        }

        $roles = array();
        foreach ($wp_roles->get_names() as $role_key => $role_name) {
            $roles[] = array(
                'value' => $role_key,
                'label' => translate_user_role($role_name)
            );
        }

        return new WP_REST_Response($roles, 200);
    }

    /**
     * Get Judge.me integration settings
     */
    public static function get_judgeme_settings()
    {
        return new WP_REST_Response(WPGL_JudgeMe::get_settings(), 200);
    }

    /**
     * Save Judge.me integration settings
     */
    public static function save_judgeme_settings($request)
    {
        $data = $request->get_params();
        $settings = [
            'enabled' => sanitize_text_field($data['enabled'] ?? '0'),
            'client_id' => sanitize_text_field($data['client_id'] ?? ''),
            'client_secret' => sanitize_text_field($data['client_secret'] ?? ''),
        ];

        // Get current settings to preserve connection status
        $current_settings = WPGL_JudgeMe::get_settings();
        $settings['connected'] = $current_settings['connected'] ?? false;

        update_option('sewpgens_judgeme_settings', $settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Judge.me settings updated successfully'
        ], 200);
    }

    /**
     * Get Klaviyo integration settings
     */
    public static function get_klaviyo_settings()
    {
        return new WP_REST_Response(WPGL_Klaviyo::get_settings(), 200);
    }

    /**
     * Save Klaviyo integration settings
     */
    public static function save_klaviyo_settings($request)
    {
        $data = $request->get_params();
        $settings = [
            'enabled' => sanitize_text_field($data['enabled'] ?? '0'),
            'api_key' => sanitize_text_field($data['api_key'] ?? ''),
        ];

        WPGL_Klaviyo::save_settings($settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Klaviyo settings updated successfully'
        ], 200);
    }

    /**
     * Get email settings
     */
    public static function get_email_settings()
    {
        return new WP_REST_Response(WPGL_Emails::get_settings(), 200);
    }

    /**
     * Save email settings
     */
    public static function save_email_settings($request)
    {
        $data = $request->get_params();

        if (WPGL_Emails::save_settings($data)) {
            return new WP_REST_Response([
                'success' => true,
                'message' => 'Email settings updated successfully'
            ], 200);
        }

        return new WP_Error(
            'save_error',
            'Failed to save email settings',
            array('status' => 500)
        );
    }

    /**
     * Get email preview
     */
    public static function get_email_preview($request)
    {
        $type = $request->get_param('type');
        $settings = $request->get_params();

        // Remove type from settings
        unset($settings['type']);

        try {
            // Pass the email type to generate the appropriate preview
            $html = WPGL_HTML_Email::generate_preview($settings, $type);

            return new WP_REST_Response([
                'html' => $html
            ], 200);
        } catch (Exception $e) {
            return new WP_Error(
                'preview_error',
                $e->getMessage(),
                array('status' => 500)
            );
        }
    }

    public static function send_test_email($request)
    {
        $type = $request['type'];
        $data = $request->get_json_params();

        if (empty($data['recipient'])) {
            return new WP_Error(
                'missing_recipient',
                'Email recipient is required',
                array('status' => 400)
            );
        }

        $recipient = sanitize_email($data['recipient']);

        // If settings are provided, use them, otherwise get from database
        if (!empty($data['settings'])) {
            $settings = $data['settings'];
        } else {
            // Get settings from database based on email type
            $email_settings = WPGL_Emails::get_settings();

            if ($type === 'points-expiry-warning' && isset($email_settings['pointsExpiryWarning'])) {
                $settings = $email_settings['pointsExpiryWarning'];
            } elseif ($type === 'reward-redeemed' && isset($email_settings['rewardRedeemed'])) {
                $settings = $email_settings['rewardRedeemed'];
            } elseif ($type === 'referral-invite' && isset($email_settings['referralInvite'])) {
                $settings = $email_settings['referralInvite'];
            } elseif ($type === 'rank-achieved' && isset($email_settings['rankAchieved'])) {
                $settings = $email_settings['rankAchieved'];
            } else {
                return new WP_Error(
                    'invalid_email_type',
                    'Invalid email type or no settings found for this email type',
                    array('status' => 400)
                );
            }
        }

        try {
            // Generate the email preview
            $html = WPGL_HTML_Email::generate_preview($settings, $type);

            // Set up email headers
            $headers = array(
                'Content-Type: text/html; charset=UTF-8',
            );

            // Send the test email
            $subject = 'Test Email: ' . $settings['subject'];
            $sent = wp_mail($recipient, $subject, $html, $headers);

            if (!$sent) {
                return new WP_Error(
                    'email_not_sent',
                    'Failed to send the test email',
                    array('status' => 500)
                );
            }

            return new WP_REST_Response([
                'success' => true,
                'message' => 'Test email sent successfully to ' . $recipient
            ], 200);
        } catch (Exception $e) {
            return new WP_Error(
                'send_error',
                $e->getMessage(),
                array('status' => 500)
            );
        }
    }

    /**
     * Get OmniSend integration settings
     */
    public static function get_omnisend_settings()
    {
        return new WP_REST_Response(WPGL_OmniSend::get_settings(), 200);
    }

    /**
     * Save OmniSend integration settings
     */
    public static function save_omnisend_settings($request)
    {
        $data = $request->get_params();
        $settings = [
            'enabled' => sanitize_text_field($data['enabled'] ?? '0'),
            'api_key' => sanitize_text_field($data['api_key'] ?? ''),
        ];

        WPGL_OmniSend::save_settings($settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'OmniSend settings updated successfully'
        ], 200);
    }

    /**
     * Get Mailchimp integration settings
     */
    public static function get_mailchimp_settings()
    {
        return new WP_REST_Response(WPGL_Mailchimp::get_settings(), 200);
    }

    /**
     * Save Mailchimp integration settings
     */
    public static function save_mailchimp_settings($request)
    {
        $data = $request->get_params();
        $settings = [
            'enabled' => sanitize_text_field($data['enabled'] ?? '0'),
            'api_key' => sanitize_text_field($data['api_key'] ?? ''),
            'list_id' => sanitize_text_field($data['list_id'] ?? ''),
        ];

        WPGL_Mailchimp::save_settings($settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Mailchimp settings updated successfully'
        ], 200);
    }

    /**
     * Get Brevo integration settings
     */
    public static function get_brevo_settings()
    {
        return new WP_REST_Response(WPGL_Brevo::get_settings(), 200);
    }

    /**
     * Save Brevo integration settings
     */
    public static function save_brevo_settings($request)
    {
        $data = $request->get_params();
        $settings = [
            'enabled' => sanitize_text_field($data['enabled'] ?? '0'),
            'api_key' => sanitize_text_field($data['api_key'] ?? ''),
        ];

        WPGL_Brevo::save_settings($settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Brevo settings updated successfully'
        ], 200);
    }

    /**
     * Connect to Judge.me
     */
    public static function connect_judgeme()
    {
        $auth_url = WPGL_JudgeMe::get_authorization_url();

        if (!$auth_url) {
            return new WP_Error(
                'missing_credentials',
                'Please save your Client ID and Client Secret first',
                array('status' => 400)
            );
        }

        return new WP_REST_Response([
            'auth_url' => $auth_url
        ], 200);
    }

    /**
     * Disconnect from Judge.me
     */
    public static function disconnect_judgeme()
    {
        $settings = WPGL_JudgeMe::get_settings();
        $settings['access_token'] = '';
        $settings['connected'] = false;

        update_option('sewpgens_judgeme_settings', $settings);

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Successfully disconnected from Judge.me'
        ], 200);
    }

}
