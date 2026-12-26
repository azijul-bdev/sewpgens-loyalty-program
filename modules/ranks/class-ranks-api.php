<?php

class WPGL_Ranks_API {
    private static $instance = null;

    public static function init() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        self::register_routes();
    }

    public static function register_routes() {
        add_action('rest_api_init', function () {
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_ranks'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/(?P<id>\\d+)', array(
                'methods' => array('POST', 'DELETE'),
                'callback' => array(__CLASS__, 'manage_rank'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/status', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_ranks_status'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/settings', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_ranks_settings'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/statistics', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'get_ranks_statistics'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/activity', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'get_ranks_activity'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/activity/csv', array(
                'methods' => array('GET'),
                'callback' => array(__CLASS__, 'download_ranks_activity_csv'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/(?P<rank_id>\\d+)/rewards', array(
                'methods' => array('GET', 'POST'),
                'callback' => array(__CLASS__, 'manage_rank_rewards'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/(?P<rank_id>\\d+)/rewards/(?P<reward_id>\\d+)', array(
                'methods' => array('POST', 'DELETE'),
                'callback' => array(__CLASS__, 'manage_rank_reward'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
            register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/ranks/assign', array(
                'methods' => 'POST',
                'callback' => array(__CLASS__, 'assign_user_rank'),
                'permission_callback' => array(__CLASS__, 'get_permission')
            ));
        });
    }

    public static function get_permission() {
        return current_user_can('administrator') || current_user_can('manage_woocommerce');
    }

    /**
     * Get ranks statistics (user count per rank)
     * Reads from user meta (_sewpgens_loyalty_rank_id) which is the source of truth.
     */
    public static function get_ranks_statistics($request) {
        global $wpdb;

        // Get all ranks
        $ranks = WPGL_Ranks_Database::get_ranks(true);

        $statistics = [];
        $total_users = 0;

        foreach ($ranks as $rank) {
            // Count users with this rank cached in user meta
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Statistics query for admin dashboard, real-time data required
            $user_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->usermeta}
                 WHERE meta_key = '_sewpgens_loyalty_rank_id' AND meta_value = %s",
                $rank->id
            ));

            $statistics[] = [
                'rank' => self::format_rank_for_frontend($rank),
                'userCount' => intval($user_count)
            ];

            $total_users += intval($user_count);
        }

        return new WP_REST_Response([
            'ranks' => $statistics,
            'totalUsers' => $total_users
        ], 200);
    }

    /**
     * Build WHERE conditions and params from a request's filter parameter.
     *
     * @param WP_REST_Request $request
     * @return array{clause: string, params: array}
     */
    private static function build_activity_filters($request) {
        global $wpdb;

        $filter = $request->get_param('filter');
        $conditions = ['1=1'];
        $params = [];

        if (!$filter) {
            return ['clause' => '1=1', 'params' => []];
        }

        $data = is_string($filter) ? json_decode($filter, true) : $filter;

        $like_map = [
            'member_email' => 'u.user_email',
            'rank_name'    => 'r.name',
            'reward_title' => 'rr.title',
        ];

        foreach ($like_map as $key => $column) {
            if (!empty($data[$key])) {
                $conditions[] = "$column LIKE %s";
                $params[] = '%' . $wpdb->esc_like($data[$key]) . '%';
            }
        }

        if (!empty($data['date_range'])) {
            $range = json_decode($data['date_range'], true);
            if ($range && isset($range['start'], $range['end'])) {
                $conditions[] = 'rrc.claimed_at BETWEEN %s AND %s';
                $params[] = $range['start'];
                $params[] = $range['end'];
            }
        }

        return ['clause' => implode(' AND ', $conditions), 'params' => $params];
    }

    /**
     * Return the FROM + JOIN fragment shared by activity queries.
     */
    private static function get_activity_joins() {
        global $wpdb;
        $tp = $wpdb->prefix . WPGL_Ranks_Database::$table_prefix;

        return "FROM {$tp}loyalty_rank_rewards_claimed rrc
                INNER JOIN {$wpdb->users} u ON rrc.user_id = u.ID
                INNER JOIN {$tp}loyalty_ranks r ON rrc.rank_id = r.id
                INNER JOIN {$tp}loyalty_rank_rewards rr ON rrc.reward_id = rr.id";
    }

    /**
     * Execute a SQL string with optional prepared params.
     *
     * @param string $sql    SQL query (may contain placeholders).
     * @param array  $params Parameters for $wpdb->prepare().
     * @param string $method 'get_results' or 'get_var'.
     * @return mixed
     */
    private static function query($sql, $params, $method = 'get_results') {
        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, QITStandard.DB.DynamicWpdbMethodCall.DynamicMethod -- $method is hardcoded by callers to get_results or get_var
        if (!empty($params)) {
            return $wpdb->$method($wpdb->prepare($sql, $params));
        }
        return $wpdb->$method($sql);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, QITStandard.DB.DynamicWpdbMethodCall.DynamicMethod
    }

    /**
     * Get ranks activity (reward claims)
     */
    public static function get_ranks_activity($request) {
        $page = intval($request->get_param('page') ?: 1);
        $limit = intval($request->get_param('limit') ?: 10);
        $offset = ($page - 1) * $limit;

        $sort_by = $request->get_param('sortBy');
        $order_by = 'rrc.claimed_at';
        $order = 'DESC';

        if ($sort_by) {
            $sort_data = json_decode($sort_by, true);
            if ($sort_data && isset($sort_data['id'])) {
                $allowed = [
                    'claimed_at'   => 'rrc.claimed_at',
                    'member_email' => 'u.user_email',
                    'rank_name'    => 'r.name',
                    'reward_title' => 'rr.title',
                ];
                $order_by = $allowed[$sort_data['id']] ?? 'rrc.claimed_at';
                $order = !empty($sort_data['desc']) ? 'DESC' : 'ASC';
            }
        }

        $filters = self::build_activity_filters($request);
        $joins = self::get_activity_joins();

        $total_items = (int) self::query(
            "SELECT COUNT(*) {$joins} WHERE {$filters['clause']}",
            $filters['params'],
            'get_var'
        );

        $activities = self::query(
            "SELECT rrc.*, u.user_email, r.name as rank_name, rr.title as reward_title, rr.type as reward_type
             {$joins} WHERE {$filters['clause']} ORDER BY {$order_by} {$order} LIMIT {$limit} OFFSET {$offset}",
            $filters['params']
        );

        $formatted = array_map(function($a) {
            return [
                'id' => intval($a->id),
                'userId' => intval($a->user_id),
                'memberEmail' => $a->user_email,
                'rankId' => intval($a->rank_id),
                'rankName' => $a->rank_name,
                'rewardId' => intval($a->reward_id),
                'rewardTitle' => $a->reward_title,
                'rewardType' => $a->reward_type,
                'claimedAt' => $a->claimed_at,
                'rewardData' => $a->reward_data ? json_decode($a->reward_data, true) : null,
            ];
        }, $activities);

        return new WP_REST_Response([
            'data' => $formatted,
            'meta' => [
                'totalItems' => $total_items,
                'totalPages' => (int) ceil($total_items / $limit),
                'currentPage' => $page,
                'perPage' => $limit,
            ]
        ], 200);
    }

    /**
     * Download ranks activity as CSV
     */
    public static function download_ranks_activity_csv($request) {
        $filters = self::build_activity_filters($request);
        $joins = self::get_activity_joins();

        $activities = self::query(
            "SELECT rrc.claimed_at, u.user_email, r.name as rank_name, rr.title as reward_title, rr.type as reward_type
             {$joins} WHERE {$filters['clause']} ORDER BY rrc.claimed_at DESC",
            $filters['params']
        );

        $csv_data = "Date,User Email,Rank,Claimed Reward,Reward Type\n";

        foreach ($activities as $activity) {
            $csv_data .= sprintf(
                "%s,%s,%s,%s,%s\n",
                $activity->claimed_at,
                $activity->user_email,
                str_replace(',', ';', $activity->rank_name),
                str_replace(',', ';', $activity->reward_title),
                $activity->reward_type
            );
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=ranks-activity-' . gmdate('Y-m-d') . '.csv');
        header('Content-Length: ' . strlen($csv_data));

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV data is safe to output directly
        echo $csv_data;
        exit;
    }

    /**
     * Format rank data for frontend
     */
    private static function format_rank_for_frontend($rank) {
        if (!$rank) {
            return null;
        }

        return [
            'id' => intval($rank->id),
            'name' => $rank->name,
            'milestone' => intval($rank->milestone),
            'badgeUrl' => $rank->badge_url,
            'active' => (bool)$rank->active
        ];
    }

    /**
     * Format multiple ranks for frontend
     */
    private static function format_ranks_for_frontend($ranks) {
        if (!$ranks) {
            return [];
        }

        return array_map([__CLASS__, 'format_rank_for_frontend'], $ranks);
    }

    /**
     * Format rank reward data for frontend
     */
    private static function format_rank_reward_for_frontend($reward) {
        if (!$reward) {
            return null;
        }

        // Parse meta JSON
        $meta = null;
        if ($reward->meta) {
            $meta = json_decode($reward->meta, true);
        }

        return [
            'id' => intval($reward->id),
            'rankId' => intval($reward->rank_id),
            'type' => $reward->type,
            'title' => $reward->title,
            'meta' => $meta,
            'active' => (bool)$reward->active
        ];
    }

    /**
     * Format multiple rank rewards for frontend
     */
    private static function format_rank_rewards_for_frontend($rewards) {
        if (!$rewards) {
            return [];
        }

        return array_map([__CLASS__, 'format_rank_reward_for_frontend'], $rewards);
    }

    public static function manage_ranks($request) {
        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (!empty($data)) {
                // Sanitize data
                $rank_data = [
                    'name' => sanitize_text_field($data['name'] ?? ''),
                    'milestone' => intval($data['milestone'] ?? 0),
                    'badge_url' => isset($data['badgeUrl']) ? esc_url_raw($data['badgeUrl']) : null,
                    'active' => isset($data['active']) ? (bool)$data['active'] : true,
                    'order_priority' => intval($data['order_priority'] ?? 0)
                ];

                if (isset($data['slug'])) {
                    $rank_data['slug'] = sanitize_title($data['slug']);
                }

                $rank_id = WPGL_Ranks_Database::create_rank($rank_data);

                if ($rank_id === false) {
                    return new WP_REST_Response(['message' => 'Failed to create rank'], 500);
                }

                // Recalculate all user ranks in background (new rank may affect assignments)
                WPGL_Ranks_Core::schedule_bulk_recalculate();

                $created_rank = WPGL_Ranks_Database::get_rank($rank_id);
                return new WP_REST_Response(self::format_rank_for_frontend($created_rank), 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        // GET request - return all ranks
        $ranks = WPGL_Ranks_Database::get_ranks();
        return new WP_REST_Response(self::format_ranks_for_frontend($ranks), 200);
    }

    public static function manage_rank($request) {
        $id = intval($request['id']);

        if ($request->get_method() === 'DELETE') {
            $result = WPGL_Ranks_Database::delete_rank($id);

            if ($result === false) {
                return new WP_REST_Response(['message' => 'Failed to delete rank'], 500);
            }

            // Recalculate all user ranks in background (deleted rank may affect assignments)
            WPGL_Ranks_Core::schedule_bulk_recalculate();

            return new WP_REST_Response(null, 204);
        }

        // POST request - update rank
        $data = $request->get_params();
        if (!empty($data)) {
            // Sanitize data
            $rank_data = [];

            if (isset($data['name'])) {
                $rank_data['name'] = sanitize_text_field($data['name']);
            }
            if (isset($data['milestone'])) {
                $rank_data['milestone'] = intval($data['milestone']);
            }
            if (isset($data['active'])) {
                $rank_data['active'] = (bool)$data['active'];
            }
            if (isset($data['order_priority'])) {
                $rank_data['order_priority'] = intval($data['order_priority']);
            }
            if (isset($data['badgeUrl'])) {
                $rank_data['badge_url'] = esc_url_raw($data['badgeUrl']);
            }
            if (isset($data['slug'])) {
                $rank_data['slug'] = sanitize_title($data['slug']);
            }

            $result = WPGL_Ranks_Database::update_rank($id, $rank_data);

            if ($result === false) {
                return new WP_REST_Response(['message' => 'Failed to update rank'], 500);
            }

            // Recalculate all user ranks in background if milestone or active status changed
            if (isset($rank_data['milestone']) || isset($rank_data['active'])) {
                WPGL_Ranks_Core::schedule_bulk_recalculate();
            }

            $updated_rank = WPGL_Ranks_Database::get_rank($id);
            return new WP_REST_Response(self::format_rank_for_frontend($updated_rank), 200);
        }
        return new WP_REST_Response(['message' => 'Invalid data'], 400);
    }

    public static function manage_ranks_status($request) {
        $key = WPGL_Ranks_Settings::OPTION_PROGRAM_ACTIVE;

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['active'])) {
                update_option($key, $data['active']);

                // Recalculate ranks when program is activated
                if ($data['active'] === '1') {
                    WPGL_Ranks_Core::schedule_bulk_recalculate();
                }

                return new WP_REST_Response(['active' => $data['active']], 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        return new WP_REST_Response(['active' => get_option($key, '0')], 200);
    }

    public static function manage_ranks_settings($request) {
        $key = 'sewpgens_loyalty_ranks_settings';

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (isset($data['settings'])) {
                $current_settings = get_option($key, '{}');
                if (is_string($current_settings)) {
                    $current_settings = json_decode($current_settings, true) ?: [];
                }

                $new_settings = array_merge($current_settings, $data['settings']);
                update_option($key, wp_json_encode($new_settings));

                // Recalculate all user ranks in background (settings may affect rank calculation)
                WPGL_Ranks_Core::schedule_bulk_recalculate();

                return new WP_REST_Response(['settings' => $new_settings], 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        $settings = get_option($key, '{}');
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        $settings = wp_parse_args($settings, WPGL_Ranks_Settings::get_default_settings());
        return new WP_REST_Response(['settings' => $settings], 200);
    }

    public static function manage_rank_rewards($request) {
        $rank_id = intval($request['rank_id']);

        if ($request->get_method() === 'POST') {
            $data = $request->get_params();
            if (!empty($data)) {
                // Sanitize data
                $reward_data = [
                    'rank_id' => $rank_id,
                    'type' => sanitize_text_field($data['type'] ?? ''),
                    'title' => sanitize_text_field($data['title'] ?? ''),
                    'active' => isset($data['active']) ? (bool)$data['active'] : true
                ];

                // Handle meta data
                if (isset($data['meta']) && is_array($data['meta'])) {
                    $reward_data['meta'] = $data['meta'];
                }

                $reward_id = WPGL_Ranks_Database::create_rank_reward($reward_data);

                if ($reward_id === false) {
                    return new WP_REST_Response(['message' => 'Failed to create rank reward'], 500);
                }

                $created_reward = WPGL_Ranks_Database::get_rank_reward($reward_id);
                return new WP_REST_Response(self::format_rank_reward_for_frontend($created_reward), 200);
            }
            return new WP_REST_Response(['message' => 'Invalid data'], 400);
        }

        // GET request - return all rewards for this rank
        $rewards = WPGL_Ranks_Database::get_rank_rewards($rank_id);
        return new WP_REST_Response(self::format_rank_rewards_for_frontend($rewards), 200);
    }

    public static function manage_rank_reward($request) {
        $rank_id = intval($request['rank_id']);
        $reward_id = intval($request['reward_id']);

        if ($request->get_method() === 'DELETE') {
            $result = WPGL_Ranks_Database::delete_rank_reward($reward_id);

            if ($result === false) {
                return new WP_REST_Response(['message' => 'Failed to delete rank reward'], 500);
            }

            return new WP_REST_Response(null, 204);
        }

        // POST request - update rank reward
        $data = $request->get_params();
        if (!empty($data)) {
            // Sanitize data
            $reward_data = [];

            if (isset($data['type'])) {
                $reward_data['type'] = sanitize_text_field($data['type']);
            }
            if (isset($data['title'])) {
                $reward_data['title'] = sanitize_text_field($data['title']);
            }
            if (isset($data['active'])) {
                $reward_data['active'] = (bool)$data['active'];
            }

            // Handle meta data
            if (isset($data['meta']) && is_array($data['meta'])) {
                $reward_data['meta'] = $data['meta'];
            }

            $result = WPGL_Ranks_Database::update_rank_reward($reward_id, $reward_data);

            if ($result === false) {
                return new WP_REST_Response(['message' => 'Failed to update rank reward'], 500);
            }

            $updated_reward = WPGL_Ranks_Database::get_rank_reward($reward_id);
            return new WP_REST_Response(self::format_rank_reward_for_frontend($updated_reward), 200);
        }
        return new WP_REST_Response(['message' => 'Invalid data'], 400);
    }

    /**
     * Assign a rank to a user (or remove rank)
     */
    public static function assign_user_rank($request)
    {
        $user_id = absint($request->get_param('user_id'));
        $rank_id = $request->get_param('rank_id');

        if (!$user_id || !get_user_by('id', $user_id)) {
            return new WP_REST_Response(['message' => 'Invalid user'], 400);
        }

        if (empty($rank_id) || $rank_id === '0' || $rank_id === 0) {
            // Unlock: clear manual assignment and let the system recalculate
            delete_user_meta($user_id, '_sewpgens_loyalty_rank_id');
            delete_user_meta($user_id, '_sewpgens_loyalty_rank_total');
            delete_user_meta($user_id, '_sewpgens_loyalty_rank_locked');

            // Immediately recalculate so the user gets their natural rank back
            if (class_exists('WPGL_Ranks_Core') && WPGL_Ranks_Core::is_active()) {
                WPGL_Ranks_Core::check_and_process_rank_change($user_id);
            }

            $new_rank = class_exists('WPGL_Ranks_Core') ? WPGL_Ranks_Core::get_user_rank($user_id) : null;

            return new WP_REST_Response([
                'success' => true,
                'rank' => $new_rank ? [
                    'id' => (int) $new_rank->id,
                    'name' => $new_rank->name,
                    'milestone' => (int) $new_rank->milestone,
                ] : null,
                'rankLocked' => false,
            ], 200);
        }

        $rank_id = absint($rank_id);
        $rank = WPGL_Ranks_Database::get_rank($rank_id);

        if (!$rank) {
            return new WP_REST_Response(['message' => 'Rank not found'], 404);
        }

        update_user_meta($user_id, '_sewpgens_loyalty_rank_id', $rank_id);
        update_user_meta($user_id, '_sewpgens_loyalty_rank_locked', '1');

        return new WP_REST_Response([
            'success' => true,
            'rank' => [
                'id' => (int) $rank->id,
                'name' => $rank->name,
                'milestone' => (int) $rank->milestone,
            ],
            'rankLocked' => true,
        ], 200);
    }
}