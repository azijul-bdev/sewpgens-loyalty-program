<?php

class WPGL_Referrals_API {
    private static $instance = null;

    public static function init() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        self::register_routes();
    }

    public static function register_routes() {
        add_action('rest_api_init', function () {
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/status', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_referral_status'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/advocate-reward', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_advocate_reward'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/friend-reward', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_friend_reward'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/settings', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_referral_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/activity', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'get_referral_activity'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/activity/csv', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'download_referral_activity_csv'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/referral/analytics', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'get_referral_analytics'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
        });
    }

    public static function get_permission() {
        return current_user_can('administrator') || current_user_can('manage_woocommerce');
    }

    /**
     * Manage referral program status
     */
    public static function manage_referral_status($request) {
        $key = WPGL_Referrals_Settings::OPTION_PROGRAM_ACTIVE;

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['active'])) {
                update_option($key, $data['active']);
                return new WP_REST_Response(['active' => $data['active']], 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        return new WP_REST_Response(['active' => get_option($key, '0')], 200);
    }

    /**
     * Manage advocate reward settings
     */
    public static function manage_advocate_reward($request) {
        $key = WPGL_Referrals_Settings::OPTION_ADVOCATE_REWARD;

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['active']) || isset($data['type']) || isset($data['settings'])) {
                $current_settings = get_option($key, '{}');
                if (is_string($current_settings)) {
                    $current_settings = json_decode($current_settings, true) ?: [];
                }

                $new_settings = $current_settings;

                if (isset($data['active'])) {
                    $new_settings['active'] = $data['active'];
                }
                if (isset($data['type'])) {
                    $new_settings['type'] = sanitize_text_field($data['type']);
                }
                if (isset($data['settings'])) {
                    $new_settings['settings'] = $data['settings'];
                }

                update_option($key, wp_json_encode($new_settings));
                return new WP_REST_Response($new_settings, 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        $settings = get_option($key, '{}');
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        $settings = wp_parse_args($settings, WPGL_Referrals_Settings::get_default_advocate_reward());
        return new WP_REST_Response($settings, 200);
    }

    /**
     * Manage friend reward settings
     */
    public static function manage_friend_reward($request) {
        $key = WPGL_Referrals_Settings::OPTION_FRIEND_REWARD;

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['active']) || isset($data['type']) || isset($data['settings'])) {
                $current_settings = get_option($key, '{}');
                if (is_string($current_settings)) {
                    $current_settings = json_decode($current_settings, true) ?: [];
                }

                $new_settings = $current_settings;

                if (isset($data['active'])) {
                    $new_settings['active'] = $data['active'];
                }
                if (isset($data['type'])) {
                    $new_settings['type'] = sanitize_text_field($data['type']);
                }
                if (isset($data['settings'])) {
                    $new_settings['settings'] = $data['settings'];
                }

                update_option($key, wp_json_encode($new_settings));
                return new WP_REST_Response($new_settings, 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        $settings = get_option($key, '{}');
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        $settings = wp_parse_args($settings, WPGL_Referrals_Settings::get_default_friend_reward());
        return new WP_REST_Response($settings, 200);
    }

    /**
     * Manage referral settings
     */
    public static function manage_referral_settings($request) {
        $key = WPGL_Referrals_Settings::OPTION_REFERRALS_SETTINGS;

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['settings'])) {
                $current_settings = get_option($key, '{}');
                if (is_string($current_settings)) {
                    $current_settings = json_decode($current_settings, true) ?: [];
                }

                $new_settings = array_merge($current_settings, $data['settings']);
                update_option($key, wp_json_encode($new_settings));
                return new WP_REST_Response(['settings' => $new_settings], 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        $settings = get_option($key, '{}');
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        $settings = wp_parse_args($settings, WPGL_Referrals_Settings::get_default_settings());
        return new WP_REST_Response(['settings' => $settings], 200);
    }

    /**
     * Get referral activity
     */
    public static function get_referral_activity($request) {
        $page = intval($request->get_param('page') ?: 1);
        $limit = intval($request->get_param('limit') ?: 10);

        // Get sort parameters
        $sort_by = $request->get_param('sortBy');
        $order_by = 'date';
        $order = 'DESC';

        if ($sort_by) {
            $sort_data = json_decode($sort_by, true);
            if ($sort_data && isset($sort_data['id'])) {
                switch ($sort_data['id']) {
                    case 'dateCreated':
                        $order_by = 'date';
                        break;
                    case 'referrerEmail':
                        $order_by = 'referrer_email';
                        break;
                    case 'customerEmail':
                        $order_by = 'customer_email';
                        break;
                    case 'orderTotal':
                        $order_by = 'total';
                        break;
                    case 'orderId':
                        $order_by = 'id';
                        break;
                }
                $order = isset($sort_data['desc']) && $sort_data['desc'] ? 'DESC' : 'ASC';
            }
        }

        // Get filter parameters
        $filter = $request->get_param('filter');

        // Get referral orders using HPOS-compatible approach
        $order_query = new WC_Order_Query([
            'limit' => -1,
            'meta_key' => '_sewpgens_referrer_id',
            'meta_compare' => 'EXISTS',
            'status' => ['wc-completed', 'wc-processing'],
            'return' => 'ids'
        ]);

        $order_ids = $order_query->get_orders();
        $activities = [];

        if (!empty($order_ids)) {
            foreach ($order_ids as $order_id) {
                $order = wc_get_order($order_id);
                if (!$order) continue;

                $referrer_id = $order->get_meta('_sewpgens_referrer_id');
                $referrer = get_user_by('id', $referrer_id);
                $customer_id = $order->get_user_id();
                $customer = $customer_id ? get_user_by('id', $customer_id) : null;

                $activity = [
                    'id' => $order_id,
                    'orderId' => $order_id,
                    'referrerId' => intval($referrer_id),
                    'referrerEmail' => $referrer ? $referrer->user_email : '',
                    'customerId' => intval($customer_id),
                    'customerEmail' => $customer ? $customer->user_email : 'Guest',
                    'orderTotal' => floatval($order->get_total()),
                    'orderStatus' => 'wc-' . $order->get_status(),
                    'dateCreated' => $order->get_date_created()->format('Y-m-d H:i:s'),
                    // Helper fields for sorting
                    'date' => $order->get_date_created()->format('Y-m-d H:i:s'),
                    'referrer_email' => $referrer ? $referrer->user_email : '',
                    'customer_email' => $customer ? $customer->user_email : 'Guest',
                    'total' => floatval($order->get_total())
                ];

                // Apply filters
                $include = true;
                if ($filter) {
                    $filter_data = is_string($filter) ? json_decode($filter, true) : $filter;

                    if (isset($filter_data['referrer_email']) && !empty($filter_data['referrer_email'])) {
                        $include = $include && (stripos($activity['referrerEmail'], $filter_data['referrer_email']) !== false);
                    }

                    if (isset($filter_data['customer_email']) && !empty($filter_data['customer_email'])) {
                        $include = $include && (stripos($activity['customerEmail'], $filter_data['customer_email']) !== false);
                    }

                    if (isset($filter_data['date_range']) && !empty($filter_data['date_range'])) {
                        $date_range = json_decode($filter_data['date_range'], true);
                        if ($date_range && isset($date_range['start']) && isset($date_range['end'])) {
                            $order_date = $order->get_date_created()->format('Y-m-d H:i:s');
                            $include = $include && ($order_date >= $date_range['start'] && $order_date <= $date_range['end']);
                        }
                    }
                }

                if ($include) {
                    $activities[] = $activity;
                }
            }
        }

        // Sort activities
        usort($activities, function($a, $b) use ($order_by, $order) {
            $val_a = $a[$order_by];
            $val_b = $b[$order_by];

            if ($val_a == $val_b) return 0;

            $result = ($val_a < $val_b) ? -1 : 1;
            return $order === 'DESC' ? -$result : $result;
        });

        $total_items = count($activities);
        $total_pages = ceil($total_items / $limit);

                 // Apply pagination
         $offset = ($page - 1) * $limit;
         $formatted_activities = array_slice($activities, $offset, $limit);

        return new WP_REST_Response([
            'data' => $formatted_activities,
            'meta' => [
                'totalItems' => intval($total_items),
                'totalPages' => intval($total_pages),
                'currentPage' => $page,
                'perPage' => $limit
            ]
        ], 200);
    }

    /**
     * Download referral activity as CSV
     */
    public static function download_referral_activity_csv($request) {
        global $wpdb;

        // Get filter parameters (same as get_referral_activity)
        $filter = $request->get_param('filter');
        $where_conditions = ['o.status IN ("wc-completed", "wc-processing")'];
        $where_params = [];

        if ($filter) {
            $filter_data = is_string($filter) ? json_decode($filter, true) : $filter;

            if (isset($filter_data['referrer_email']) && !empty($filter_data['referrer_email'])) {
                $where_conditions[] = 'referrer.user_email LIKE %s';
                $where_params[] = '%' . $wpdb->esc_like($filter_data['referrer_email']) . '%';
            }

            if (isset($filter_data['customer_email']) && !empty($filter_data['customer_email'])) {
                $where_conditions[] = 'customer.user_email LIKE %s';
                $where_params[] = '%' . $wpdb->esc_like($filter_data['customer_email']) . '%';
            }

            if (isset($filter_data['date_range']) && !empty($filter_data['date_range'])) {
                $date_range = json_decode($filter_data['date_range'], true);
                if ($date_range && isset($date_range['start']) && isset($date_range['end'])) {
                    $where_conditions[] = 'o.date_created BETWEEN %s AND %s';
                    $where_params[] = $date_range['start'];
                    $where_params[] = $date_range['end'];
                }
            }
        }

        // Add condition for referral orders only
        $where_conditions[] = 'pm.meta_key = "_sewpgens_referrer_id"';

        $where_clause = implode(' AND ', $where_conditions);

        // Get all data for CSV
        $data_sql = "SELECT o.date_created, referrer.user_email as referrer_email,
                            customer.user_email as customer_email, o.total, o.status
                    FROM {$wpdb->prefix}wc_orders o
                    INNER JOIN {$wpdb->postmeta} pm ON o.ID = pm.post_id
                    INNER JOIN {$wpdb->users} referrer ON pm.meta_value = referrer.ID
                    LEFT JOIN {$wpdb->users} customer ON o.customer_id = customer.ID
                    WHERE $where_clause
                    ORDER BY o.date_created DESC";
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $data_sql is built with safe table names and properly prepared parameters
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time export operation, caching not applicable
        if (!empty($where_params)) {
            $activities = $wpdb->get_results($wpdb->prepare($data_sql, $where_params));
        } else {
            $activities = $wpdb->get_results($data_sql);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // Generate CSV content
        $csv_data = "Date,Referrer Email,Customer Email,Order Total,Order Status\n";

        foreach ($activities as $activity) {
            $csv_data .= sprintf(
                "%s,%s,%s,%s,%s\n",
                $activity->date_created,
                $activity->referrer_email,
                $activity->customer_email ?: 'Guest',
                $activity->total,
                $activity->status
            );
        }

        // Set headers for download
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=referral-activity-' . gmdate('Y-m-d') . '.csv');
        header('Content-Length: ' . strlen($csv_data));

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV data is safe to output directly
        echo $csv_data;
        exit;
    }

    /**
     * Get referral analytics
     */
    public static function get_referral_analytics($request) {
        // Get referral orders using HPOS-compatible approach
        $order_query = new WC_Order_Query([
            'limit' => -1,
            'meta_key' => '_sewpgens_referrer_id',
            'meta_compare' => 'EXISTS',
            'status' => ['wc-completed', 'wc-processing'],
            'return' => 'ids'
        ]);

        $order_ids = $order_query->get_orders();

        $total_referrals = count($order_ids);
        $total_revenue = 0;
        $referrer_stats = [];

        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order) continue;

            $referrer_id = $order->get_meta('_sewpgens_referrer_id');
            $order_total = floatval($order->get_total());

            $total_revenue += $order_total;

            if (!isset($referrer_stats[$referrer_id])) {
                $referrer_stats[$referrer_id] = [
                    'count' => 0,
                    'revenue' => 0
                ];
            }

            $referrer_stats[$referrer_id]['count']++;
            $referrer_stats[$referrer_id]['revenue'] += $order_total;
        }

        $active_referrers = count($referrer_stats);

        // Get top referrers
        $top_referrers = [];
        arsort($referrer_stats);
        $count = 0;

        foreach ($referrer_stats as $referrer_id => $stats) {
            if ($count >= 5) break;

            $referrer = get_user_by('id', $referrer_id);
            if ($referrer) {
                $top_referrers[] = [
                    'email' => $referrer->user_email,
                    'referralCount' => intval($stats['count']),
                    'totalRevenue' => floatval($stats['revenue'])
                ];
            }
            $count++;
        }

        return new WP_REST_Response([
            'totalReferrals' => intval($total_referrals),
            'totalRevenue' => floatval($total_revenue),
            'activeReferrers' => intval($active_referrers),
            'topReferrers' => $top_referrers
        ], 200);
    }
}