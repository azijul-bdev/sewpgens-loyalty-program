<?php

/**
 * Judge.me Integration for WooCommerce Loyalty Points
 */
class WPGL_JudgeMe
{
    private static $instance = null;

    const API_BASE = 'https://judge.me/api/v1';
    const OAUTH_BASE = 'https://judge.me/oauth';

    public static function init()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        self::register_hooks();
    }

    private static function register_hooks()
    {
        // REST API endpoints
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);
    }

    /**
     * Register REST API routes
     */
    public static function register_rest_routes()
    {
        register_rest_route('sewpgens/v1', '/judgeme-webhook', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'handle_webhook'],
            'permission_callback' => [__CLASS__, 'webhook_permission_callback']
        ]);

        register_rest_route('sewpgens/v1', '/judgeme-oauth-callback', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'handle_oauth_callback'],
            'permission_callback' => [__CLASS__, 'oauth_permission_callback']
        ]);
    }

    /**
     * Permission callback for webhook endpoint
     * Webhooks should be accessible but will be validated by signature
     */
    public static function webhook_permission_callback($request)
    {
        // Allow webhook access - security is handled by signature verification in handle_webhook
        return true;
    }

    /**
     * Permission callback for OAuth callback endpoint
     * OAuth callback needs to be accessible to Judge.me service but validates state parameter
     */
    public static function oauth_permission_callback($request)
    {
        // Allow OAuth callback access - security is handled by state parameter verification
        // The OAuth flow requires this to be accessible from external Judge.me service
        return true;
    }

    /**
     * Handle incoming webhook from Judge.me
     */
    public static function handle_webhook($request)
    {
        $raw_body = $request->get_body();
        $headers = $request->get_headers();

        // Verify webhook signature
        if (!self::verify_webhook_signature($raw_body, $headers)) {
            return new WP_Error('invalid_signature', 'Invalid webhook signature', ['status' => 401]);
        }

        $data = json_decode($raw_body, true);

        if (!$data || !isset($data['event'])) {
            return new WP_Error('invalid_payload', 'Invalid webhook payload', ['status' => 400]);
        }

        WPGL_Logger::debug('Judge.me webhook received', [
            'event' => $data['event'],
            'data' => $data
        ]);

        // Handle different event types
        switch ($data['event']) {
            case 'review/created':
                return self::handle_review_created($data);
            case 'review/updated':
                return self::handle_review_updated($data);
            case 'review/deleted':
                return self::handle_review_deleted($data);
            default:
                WPGL_Logger::debug('Unhandled Judge.me event', ['event' => $data['event']]);
                break;
        }

        return new WP_REST_Response(['status' => 'ok'], 200);
    }

    /**
     * Handle review created event
     */
    private static function handle_review_created($data)
    {
        if (!isset($data['review']['reviewer']['email'])) {
            return new WP_Error('missing_email', 'Missing reviewer email', ['status' => 400]);
        }

        $email = sanitize_email($data['review']['reviewer']['email']);
        $user = get_user_by('email', $email);

        if (!$user) {
            WPGL_Logger::debug('Judge.me review - user not found', ['email' => $email]);
            return new WP_REST_Response(['status' => 'user_not_found'], 200);
        }

        // Check if this review was already processed
        $review_id = isset($data['review']['id']) ? $data['review']['id'] : null;
        if ($review_id && get_user_meta($user->ID, '_judgeme_review_' . $review_id, true)) {
            WPGL_Logger::debug('Judge.me review already processed', ['review_id' => $review_id]);
            return new WP_REST_Response(['status' => 'already_processed'], 200);
        }

        // Check if user already reviewed this product and got points
        $product_id = isset($data['review']['product_external_id']) ? $data['review']['product_external_id'] : null;
        if ($product_id && self::user_already_reviewed_product($user->ID, $product_id)) {
            WPGL_Logger::debug('Judge.me review - user already reviewed this product', [
                'user_id' => $user->ID,
                'product_id' => $product_id,
                'review_id' => $review_id
            ]);
            return new WP_REST_Response(['status' => 'already_reviewed_product'], 200);
        }

        // Get earning actions to check if product review points are enabled
        $earning_actions = WPGL_Points_Core::get_earning_actions();
        $review_action = array_filter($earning_actions, function ($action) {
            return $action['type'] === WPGL_Points_Source_Type::PRODUCT_REVIEW && $action['enabled'];
        });

        if (empty($review_action)) {
            WPGL_Logger::debug('Judge.me review - product review points disabled');
            return new WP_REST_Response(['status' => 'points_disabled'], 200);
        }

        $action = reset($review_action);
        $points = $action['points'];

        if ($points <= 0) {
            return new WP_REST_Response(['status' => 'no_points'], 200);
        }

        // Award points using action hook
        do_action(
            'sewpgens_loyalty_update_points',
            $user->ID,
            $points,
            WPGL_Points_Activity_Type::EARN,
            WPGL_Points_Source_Type::PRODUCT_REVIEW,
            $review_id,
            'Judge.me Product Review'
        );

        // Mark this review as processed
        if ($review_id) {
            update_user_meta($user->ID, '_judgeme_review_' . $review_id, time());
        }

        // Track that user has reviewed this product for points
        if ($product_id) {
            $reviewed_products = get_user_meta($user->ID, '_judgeme_reviewed_products', true);
            if (!is_array($reviewed_products)) {
                $reviewed_products = [];
            }
            $reviewed_products[] = $product_id;
            update_user_meta($user->ID, '_judgeme_reviewed_products', array_unique($reviewed_products));
        }

        WPGL_Logger::debug('Judge.me review points awarded', [
            'user_id' => $user->ID,
            'points' => $points,
            'review_id' => $review_id,
            'product_id' => $product_id
        ]);

        return new WP_REST_Response(['status' => 'points_awarded', 'points' => $points], 200);
    }

    /**
     * Handle review updated event
     */
    private static function handle_review_updated($data)
    {
        // For now, we don't do anything special for updated reviews
        // Could be extended to handle rating changes, etc.
        return new WP_REST_Response(['status' => 'ok'], 200);
    }

    /**
     * Handle review deleted event
     */
    private static function handle_review_deleted($data)
    {
        if (!isset($data['review']['reviewer']['email']) || !isset($data['review']['id'])) {
            return new WP_REST_Response(['status' => 'ok'], 200);
        }

        $email = sanitize_email($data['review']['reviewer']['email']);
        $user = get_user_by('email', $email);
        $review_id = $data['review']['id'];
        $product_id = isset($data['review']['product_external_id']) ? $data['review']['product_external_id'] : null;

        if (!$user) {
            return new WP_REST_Response(['status' => 'user_not_found'], 200);
        }

        // Check if points were awarded for this review
        if (!get_user_meta($user->ID, '_judgeme_review_' . $review_id, true)) {
            return new WP_REST_Response(['status' => 'not_processed'], 200);
        }

        // Get the points that were awarded
        $earning_actions = WPGL_Points_Core::get_earning_actions();
        $review_action = array_filter($earning_actions, function ($action) {
            return $action['type'] === WPGL_Points_Source_Type::PRODUCT_REVIEW && $action['enabled'];
        });

        if (empty($review_action)) {
            return new WP_REST_Response(['status' => 'ok'], 200);
        }

        $action = reset($review_action);
        $points = $action['points'];

        // Deduct points using action hook
        do_action(
            'sewpgens_loyalty_update_points',
            $user->ID,
            -$points,
            WPGL_Points_Activity_Type::DEDUCT,
            WPGL_Points_Source_Type::PRODUCT_REVIEW,
            $review_id,
            'Judge.me Review Deleted'
        );

        // Remove the processed flag
        delete_user_meta($user->ID, '_judgeme_review_' . $review_id);

        // Remove product from reviewed products list to allow points for future reviews
        if ($product_id) {
            $reviewed_products = get_user_meta($user->ID, '_judgeme_reviewed_products', true);
            if (is_array($reviewed_products)) {
                $reviewed_products = array_diff($reviewed_products, [$product_id]);
                update_user_meta($user->ID, '_judgeme_reviewed_products', $reviewed_products);
            }
        }

        WPGL_Logger::debug('Judge.me review points deducted', [
            'user_id' => $user->ID,
            'points' => $points,
            'review_id' => $review_id,
            'product_id' => $product_id
        ]);

        return new WP_REST_Response(['status' => 'ok'], 200);
    }

    /**
     * Verify webhook signature
     */
    private static function verify_webhook_signature($raw_body, $headers)
    {
        $settings = self::get_settings();

        if (empty($settings['client_secret'])) {
            WPGL_Logger::debug('Judge.me webhook verification failed - no client secret');
            return false;
        }

        $signature_header = isset($headers['judgeme_hmac_sha256']) ? $headers['judgeme_hmac_sha256'] : null;
        if (!$signature_header) {
            $signature_header = isset($headers['JUDGEME-HMAC-SHA256']) ? $headers['JUDGEME-HMAC-SHA256'] : null;
        }

        if (!$signature_header) {
            WPGL_Logger::debug('Judge.me webhook verification failed - no signature header');
            return false;
        }

        // If header is an array, get the first element
        if (is_array($signature_header)) {
            $signature_header = $signature_header[0];
        }

        // Judge.me sends signature in hex format, not base64
        $expected_signature = hash_hmac('sha256', $raw_body, $settings['client_secret']);

        if (!hash_equals($expected_signature, $signature_header)) {
            WPGL_Logger::debug('Judge.me webhook verification failed - signature mismatch', [
                'expected' => $expected_signature,
                'received' => $signature_header
            ]);
            return false;
        }

        return true;
    }

    /**
     * Handle OAuth callback
     */
    public static function handle_oauth_callback($request)
    {
        $code = $request->get_param('code');
        $state = $request->get_param('state');
        $error = $request->get_param('error');
        $error_description = $request->get_param('error_description');

        if ($error) {
            $user_error = 'OAuth Error: ' . $error;
            if ($error_description) {
                $user_error .= ' - ' . $error_description;
            }

            WPGL_Logger::debug('Judge.me OAuth error from callback', [
                'error' => $error,
                'error_description' => $error_description
            ]);

            wp_safe_redirect(admin_url('admin.php?page=sewpgens-points-program#Integrations&error=' . urlencode($user_error)));
            exit;
        }

        if (!$code) {
            $user_error = 'No authorization code received from Judge.me';
            WPGL_Logger::debug('Judge.me OAuth callback missing code parameter');

            wp_safe_redirect(admin_url('admin.php?page=sewpgens-points-program#Integrations&error=' . urlencode($user_error)));
            exit;
        }

        // Verify state parameter
        $stored_state = get_transient('judgeme_oauth_state');
        if (!$stored_state || $state !== $stored_state) {
            $user_error = 'Invalid OAuth state parameter. Please try connecting again.';
            WPGL_Logger::debug('Judge.me OAuth invalid state', [
                'received' => $state,
                'expected' => $stored_state
            ]);

            wp_safe_redirect(admin_url('admin.php?page=sewpgens-points-program#Integrations&error=' . urlencode($user_error)));
            exit;
        }

        // Exchange code for access token
        $token_result = self::exchange_code_for_token($code);

        if (is_wp_error($token_result)) {
            $user_error = 'Failed to connect to Judge.me: ' . $token_result->get_error_message();
            WPGL_Logger::debug('Judge.me token exchange failed', [
                'error' => $token_result->get_error_message(),
                'error_data' => $token_result->get_error_data()
            ]);

            wp_safe_redirect(admin_url('admin.php?page=sewpgens-points-program#Integrations&error=' . urlencode($user_error)));
            exit;
        }

        // Save the access token
        $settings = self::get_settings();
        $settings['access_token'] = $token_result['access_token'];
        $settings['connected'] = true;
        update_option('sewpgens_judgeme_settings', $settings);

        // Register webhook
        $webhook_result = self::register_webhook();
        if (is_wp_error($webhook_result)) {
            // Don't fail the connection for webhook registration issues
            // but log the error for debugging
            WPGL_Logger::debug('Judge.me webhook registration failed', [
                'error' => $webhook_result->get_error_message()
            ]);
        }

        delete_transient('judgeme_oauth_state');

        wp_safe_redirect(admin_url('admin.php?page=sewpgens-points-program#Integrations&connected=1'));
        exit;
    }

    /**
     * Exchange authorization code for access token
     */
    private static function exchange_code_for_token($code)
    {
        $settings = self::get_settings();

        if (empty($settings['client_id']) || empty($settings['client_secret'])) {
            return new WP_Error('missing_credentials', 'Client ID and Client Secret are required');
        }

        $request_data = [
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'code' => $code,
            'redirect_uri' => rest_url('sewpgens/v1/judgeme-oauth-callback'),
            'grant_type' => 'authorization_code'
        ];

        $response = wp_remote_post(self::OAUTH_BASE . '/token', [
            'headers' => [
                'Content-Type' => 'application/json'
            ],
            'body' => json_encode($request_data),
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            WPGL_Logger::debug('Judge.me token exchange network error', [
                'error' => $response->get_error_message()
            ]);
            return new WP_Error('network_error', 'Network error connecting to Judge.me: ' . $response->get_error_message());
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        WPGL_Logger::debug('Judge.me token exchange response', [
            'response_code' => $response_code,
            'response_body' => $body,
            'parsed_data' => $data
        ]);

        if ($response_code !== 200) {
            $error_message = 'HTTP ' . $response_code;
            if ($data && isset($data['error'])) {
                $error_message .= ': ' . $data['error'];
                if (isset($data['error_description'])) {
                    $error_message .= ' - ' . $data['error_description'];
                }
            }
            return new WP_Error('http_error', $error_message);
        }

        if (!$data || !isset($data['access_token'])) {
            $error_message = 'Invalid response from Judge.me';
            if ($data && isset($data['error'])) {
                $error_message = $data['error'];
                if (isset($data['error_description'])) {
                    $error_message .= ': ' . $data['error_description'];
                }
            }
            return new WP_Error('invalid_response', $error_message);
        }

        return $data;
    }

    /**
     * Register webhook with Judge.me
     */
    private static function register_webhook()
    {
        $settings = self::get_settings();

        if (empty($settings['access_token'])) {
            return new WP_Error('no_access_token', 'No access token available for webhook registration');
        }

        $webhook_url = rest_url('sewpgens/v1/judgeme-webhook');

        $response = wp_remote_post(self::API_BASE . '/webhooks', [
            'headers' => [
                'Authorization' => 'Bearer ' . $settings['access_token'],
                'Content-Type' => 'application/json'
            ],
            'body' => json_encode([
                'webhook' => [
                    'key' => 'review/created',
                    'url' => $webhook_url
                ]
            ]),
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            WPGL_Logger::debug('Judge.me webhook registration network error', [
                'error' => $response->get_error_message(),
                'webhook_url' => $webhook_url
            ]);
            return new WP_Error('webhook_network_error', 'Network error registering webhook: ' . $response->get_error_message());
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        WPGL_Logger::debug('Judge.me webhook registration response', [
            'response_code' => $response_code,
            'response_body' => $body,
            'parsed_data' => $data,
            'webhook_url' => $webhook_url
        ]);

        if ($response_code !== 200 && $response_code !== 201) {
            $error_message = 'Webhook registration failed (HTTP ' . $response_code . ')';
            if ($data && isset($data['error'])) {
                $error_message .= ': ' . $data['error'];
            } else if ($data && isset($data['message'])) {
                $error_message .= ': ' . $data['message'];
            }
            return new WP_Error('webhook_registration_failed', $error_message);
        }

        return $data;
    }

    /**
     * Get integration settings
     */
    public static function get_settings()
    {
        $settings = get_option('sewpgens_judgeme_settings', [
            'enabled' => '0',
            'client_id' => '',
            'client_secret' => '',
            'access_token' => '',
            'connected' => false
        ]);

        // Convert boolean to string for API compatibility
        $settings['connected'] = $settings['connected'] ? '1' : '0';

        return $settings;
    }

    /**
     * Generate OAuth authorization URL
     */
    public static function get_authorization_url()
    {
        $settings = self::get_settings();

        if (empty($settings['client_id'])) {
            return false;
        }

        $state = wp_generate_password(20, false);
        set_transient('judgeme_oauth_state', $state, 600); // 10 minutes

        $params = [
            'client_id' => $settings['client_id'],
            'redirect_uri' => rest_url('sewpgens/v1/judgeme-oauth-callback'),
            'response_type' => 'code',
            'scope' => 'read_reviews write_reviews read_settings write_settings',
            'state' => $state
        ];

        return self::OAUTH_BASE . '/authorize?' . http_build_query($params);
    }

    /**
     * Check if user has already reviewed a product and received points
     */
    private static function user_already_reviewed_product($user_id, $product_id)
    {
        $reviewed_products = get_user_meta($user_id, '_judgeme_reviewed_products', true);

        if (!is_array($reviewed_products)) {
            return false;
        }

        return in_array($product_id, $reviewed_products);
    }
}
