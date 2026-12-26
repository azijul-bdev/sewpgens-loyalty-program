<?php

class WPGL_Points_API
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
			// Points Program Routes
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/status', array(
				'methods' => array('GET', 'POST'),
				'callback' => array(__CLASS__, 'manage_points_status'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/settings', array(
				'methods' => array('GET', 'POST'),
				'callback' => array(__CLASS__, 'manage_points_settings'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/earning-actions', array(
				'methods' => array('GET', 'POST'),
				'callback' => array(__CLASS__, 'manage_points_earning_actions'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/earning-actions/(?P<id>\\d+)', array(
				'methods' => array('POST', 'DELETE'),
				'callback' => array(__CLASS__, 'manage_points_earning_action'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/redeem-actions', array(
				'methods' => array('GET', 'POST'),
				'callback' => array(__CLASS__, 'manage_points_redeem_actions'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/redeem-actions/(?P<id>\\d+)', array(
				'methods' => array('POST', 'DELETE'),
				'callback' => array(__CLASS__, 'manage_points_redeem_action'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/activity', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'get_points_activity'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/activity/download', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'download_points_activity'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			// Member points management routes
			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/import', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'import_points'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/import/cancel', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'cancel_import'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/adjust', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'adjust_points'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/clear-history', array(
				'methods' => 'POST',
				'callback' => array(__CLASS__, 'clear_points_history'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));

			register_rest_route(WPGENS_LOYALTY_REST_API_ROUTE, '/points/pmpro-levels', array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'get_pmpro_levels'),
				'permission_callback' => array(__CLASS__, 'get_permission')
			));
		});

		// Register Store Checkout Block API endpoints
		// Note: The namespace must be a fixed string matching the JS-side extensionCartUpdate calls
		// in points-checkout.js. Do NOT use WPGENS_LOYALTY_TEXT_DOMAIN here as it changes
		// between plugin variants (loyalty vs points-only).
		add_action('woocommerce_blocks_loaded', function () {
			woocommerce_store_api_register_update_callback(
				[
					'namespace' => 'sewpgens-loyalty-program',
					'callback'  => function ($data) {
						if (!function_exists('WC')) {
							return;
						}

						$points = $data['points'] ?? 0;
						if ($points > 0) {
							WPGL_Points_Checkout::handle_apply_points_discount($points);
						} else {
							WPGL_Points_Checkout::handle_remove_points_discount();
						}
					},
				]
			);
		});
	}

	public static function get_permission()
	{
		return current_user_can('administrator') || current_user_can('manage_woocommerce');
	}

	public static function manage_points_status($request)
	{
		$prefix = 'sewpgens_loyalty_';
		$key = $prefix . 'points_program_active';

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

	public static function manage_points_settings($request)
	{
		$settings_key = WPGL_Points_Settings::OPTION_POINTS_SETTINGS;

		if ($request->get_method() === 'POST') {
			$data = $request->get_params();
			if (isset($data['settings'])) {
				$existing_settings = get_option($settings_key, '{}');
				$existing_settings = json_decode($existing_settings, true);
				$new_settings = wp_parse_args($data['settings'], $existing_settings);
				update_option($settings_key, wp_json_encode($new_settings));
			}
			return new WP_REST_Response($data, 200);
		}

		$settings = get_option($settings_key, '{}');
		$settings = wp_parse_args(json_decode($settings, true), WPGL_Points_Settings::get_default_settings());

		return new WP_REST_Response(['settings' => $settings], 200);
	}

	public static function manage_points_earning_actions($request)
	{
		$prefix = 'sewpgens_loyalty_';
		$key = $prefix . 'points_earning_actions';
		$actions = get_option($key, array());

		if ($request->get_method() === 'POST') {
			$data = $request->get_params();
			if (!empty($data)) {
				// Only set referFriendIsPercent for REFER_FRIEND
				if (isset($data['type']) && $data['type'] === 'REFER_FRIEND') {
					$data['referFriendIsPercent'] = !empty($data['referFriendIsPercent']);
				}
				// Sanitize membershipLevels for MEMBERSHIP actions
				if (isset($data['type']) && $data['type'] === 'MEMBERSHIP' && isset($data['membershipLevels'])) {
					$data['membershipLevels'] = self::sanitize_membership_levels($data['membershipLevels']);
				}
				// Find the highest existing ID and add 1 to ensure uniqueness
				$highest_id = 0;
				foreach ($actions as $action) {
					if (isset($action['id']) && $action['id'] > $highest_id) {
						$highest_id = $action['id'];
					}
				}
				$data['id'] = $highest_id + 1;
				if (!isset($data['referFriendIsPercent']) && $data['type'] === 'REFER_FRIEND') {
					$data['referFriendIsPercent'] = false;
				}
				$actions[] = $data;
				update_option($key, $actions);
				return new WP_REST_Response($data, 200);
			}
			return new WP_REST_Response(['message' => 'Invalid data'], 400);
		}

		return new WP_REST_Response($actions, 200);
	}

	public static function manage_points_earning_action($request)
	{
		$id = $request['id'];
		$key = 'sewpgens_loyalty_points_earning_actions';
		$actions = get_option($key, array());

		if ($request->get_method() === 'DELETE') {
			foreach ($actions as $index => $action) {
				if ($action['id'] == $id) {
					array_splice($actions, $index, 1);
					break;
				}
			}
			update_option($key, $actions);
			return new WP_REST_Response(null, 204);
		}

		$data = $request->get_params();
		if (!empty($data)) {
			foreach ($actions as $index => $action) {
				if ($action['id'] == $id) {
					// Only set referFriendIsPercent for REFER_FRIEND
					if (isset($data['type']) && $data['type'] === 'REFER_FRIEND') {
						$data['referFriendIsPercent'] = !empty($data['referFriendIsPercent']);
					}
					// Sanitize membershipLevels for MEMBERSHIP actions
					if (isset($data['type']) && $data['type'] === 'MEMBERSHIP' && isset($data['membershipLevels'])) {
						$data['membershipLevels'] = self::sanitize_membership_levels($data['membershipLevels']);
					}
					$actions[$index] = array_merge($action, $data);
					break;
				}
			}
			update_option($key, $actions);
			return new WP_REST_Response($data, 200);
		}

		return new WP_REST_Response(['message' => 'Invalid data'], 400);
	}

	public static function manage_points_redeem_actions($request)
	{
		$prefix = 'sewpgens_loyalty_';
		$key = $prefix . 'points_redeem_actions';
		$actions = get_option($key, array());

		if ($request->get_method() === 'POST') {
			$data = $request->get_params();
			if (!empty($data)) {
				// Find the maximum existing ID to prevent duplicates after deletions
				$max_id = 0;
				foreach ($actions as $action) {
					$current_id = intval($action['id']);
					if ($current_id > $max_id) {
						$max_id = $current_id;
					}
				}
				$data['id'] = (string)($max_id + 1);
				$actions[] = $data;
				update_option($key, $actions);
				return new WP_REST_Response($data, 200);
			}
			return new WP_REST_Response(['message' => 'Invalid data'], 400);
		}

		return new WP_REST_Response($actions, 200);
	}

	public static function manage_points_redeem_action($request)
	{
		$id = (string)$request['id'];
		$key = 'sewpgens_loyalty_points_redeem_actions';
		$actions = get_option($key, array());

		if ($request->get_method() === 'DELETE') {
			foreach ($actions as $index => $action) {
				if ((string)$action['id'] === $id) {
					array_splice($actions, $index, 1);
					break;
				}
			}
			update_option($key, $actions);
			return new WP_REST_Response(null, 204);
		}

		$data = $request->get_params();
		if (!empty($data)) {
			foreach ($actions as $index => $action) {
				if ((string)$action['id'] === $id) {
					$actions[$index] = array_merge($action, $data);
					break;
				}
			}
			update_option($key, $actions);
			return new WP_REST_Response($data, 200);
		}

		return new WP_REST_Response(['message' => 'Invalid data'], 400);
	}

	public static function get_points_activity($request)
	{
		// Sanitize and validate inputs
		$per_page = min(50, absint($request->get_param('limit')) ?: 10);
		$page = max(1, absint($request->get_param('page')) ?: 1);
		$filter = $request->get_param('filter');
		$sort_by = $request->get_param('sort_by');

		// Get activity data
		$activity = WPGL_Database::get_points_activity([
			'page' => $page,
			'limit' => $per_page,
			'filter' => $filter,
			'sort_by' => $sort_by
		]);

		// Get stats with filters
		$stats = WPGL_Database::get_points_stats($filter);

		// Format response
		$response = [
			'data' => $activity['items'],
			'meta' => [
				'currentPage' => (int)$activity['current_page'],
				'itemsPerPage' => (int)$activity['per_page'],
				'totalItems' => (int)$activity['total_items'],
				'totalPages' => (int)$activity['total_pages']
			],
			'stats' => [
				'totalEarned' => $stats->total_earned,
				'totalSpent' => $stats->total_spent,
				'redemptionRate' => $stats->redemption_rate
			]
		];

		return new WP_REST_Response($response, 200);
	}

	public static function download_points_activity($request)
	{
		$filter = $request->get_param('filter');
		$items = WPGL_Database::get_points_activity_for_export(['filter' => $filter]);

		$filename = 'points-activity-' . gmdate('Y-m-d') . '.csv';

		// Create CSV content
		$csv_content = '';

		// Add headers
		$headers = ['Date', 'User Email', 'Points', 'Type', 'Source', 'Reference ID', 'Description'];
		$csv_content .= implode(',', array_map(function ($value) {
			return strpos($value, ',') !== false ? '"' . str_replace('"', '""', esc_html($value)) . '"' : esc_html($value);
		}, $headers)) . "\n";

		// Add data rows
		foreach ($items as $item) {
			$row = [
				esc_html($item->timestamp),
				esc_html($item->user_email),
				absint($item->points),
				esc_html($item->type),
				esc_html($item->source),
				esc_html($item->reference_id),
				esc_html($item->description)
			];
			$csv_content .= implode(',', array_map(function ($value) {
				return strpos($value, ',') !== false ? '"' . str_replace('"', '""', $value) . '"' : $value;
			}, $row)) . "\n";
		}

		// Send headers
		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');

		// Output the CSV content
		echo esc_html($csv_content);
		exit;
	}

	public static function import_points($request)
	{
		// Check if this is a batch processing request
		$batch = $request->get_param('batch');

		if ($batch !== null) {
			return self::process_import_batch($request);
		}

		// This is the initial request - prepare the import
		return self::prepare_import($request);
	}

	/**
	 * Prepare import by validating file and storing data in transient
	 */
	private static function prepare_import($request)
	{
		// Verify nonce
		$nonce = $request->get_param('nonce');
		if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
			return new WP_Error('invalid_nonce', 'Invalid security token', array('status' => 403));
		}

		// Validate file upload
		if (
			!isset($_FILES['file']) ||
			!isset($_FILES['file']['tmp_name']) ||
			!isset($_FILES['file']['name']) ||
			!isset($_FILES['file']['type']) ||
			!isset($_FILES['file']['error']) ||
			!isset($_FILES['file']['size'])
		) {
			return new WP_Error('missing_file', 'Invalid file upload', array('status' => 400));
		}

		// Sanitize and validate the uploaded file
		$file = array(
			'name'     => sanitize_file_name($_FILES['file']['name']),
			'type'     => sanitize_mime_type($_FILES['file']['type']),
			'tmp_name' => sanitize_text_field($_FILES['file']['tmp_name']),
			'error'    => absint($_FILES['file']['error']),
			'size'     => absint($_FILES['file']['size'])
		);

		// Accept any file type if it has a .csv extension
		$file_extension = pathinfo($file['name'], PATHINFO_EXTENSION);
		if (strtolower($file_extension) !== 'csv') {
			return new WP_Error('invalid_type', 'Invalid file type. Please upload a CSV file.', array('status' => 400));
		}

		// Validate file size (max 10MB for batch processing)
		if ($file['size'] > 10 * 1024 * 1024) {
			return new WP_Error('file_too_large', 'File is too large. Maximum size is 10MB.', array('status' => 400));
		}

		$mode = sanitize_text_field($request->get_param('mode'));
		$clear_history = rest_sanitize_boolean($request->get_param('clear_history'));

		if ($file['error'] !== UPLOAD_ERR_OK) {
			return new WP_Error('upload_error', 'File upload failed', array('status' => 400));
		}

		// Read file contents directly
		$file_contents = file_get_contents($file['tmp_name']);
		if (false === $file_contents) {
			return new WP_Error('file_read_error', 'Could not read file', array('status' => 400));
		}

		// Check if file is empty
		if (empty($file_contents)) {
			return new WP_Error('empty_file', 'The uploaded file is empty', array('status' => 400));
		}

		// Strip UTF-8 BOM if present (common when CSV is exported from Excel)
		$file_contents = preg_replace('/^\xEF\xBB\xBF/', '', $file_contents);

		// Parse CSV contents - handle different line endings
		$file_contents = str_replace(["\r\n", "\r"], "\n", $file_contents);
		$rows = explode("\n", $file_contents);

		// Remove header row
		$header = str_getcsv(array_shift($rows), ',', '"', '\\');

		// Validate header row - accept 2, 3, or 4 columns
		$header_count = count($header);
		$has_description = $header_count >= 3 && strtolower($header[2]) === 'description';
		$has_date = ($header_count === 3 && strtolower($header[2]) === 'date') ||
					($header_count === 4 && strtolower($header[3]) === 'date');

		// Validate basic structure
		if (
			$header_count < 2 || $header_count > 4 ||
			strtolower($header[0]) !== 'email' ||
			strtolower($header[1]) !== 'points'
		) {
			return new WP_Error('invalid_format', 'Invalid CSV format. The first row should contain "email,points" with optional "description" and "date" columns', array('status' => 400));
		}

		// Validate 3rd column if present (must be either 'description' or 'date')
		if ($header_count >= 3) {
			$third_col = strtolower($header[2]);
			if ($third_col !== 'description' && $third_col !== 'date') {
				return new WP_Error('invalid_format', 'Invalid CSV format. Third column must be either "description" or "date"', array('status' => 400));
			}
		}

		// Validate 4th column if present (must be 'date')
		if ($header_count === 4 && strtolower($header[3]) !== 'date') {
			return new WP_Error('invalid_format', 'Invalid CSV format. Fourth column must be "date"', array('status' => 400));
		}

		// Parse and validate all rows first
		$parsed_rows = array();
		$validation_errors = array();

		foreach ($rows as $index => $row) {
			// Skip empty rows
			if (empty(trim($row))) {
				continue;
			}

			// Parse the CSV row
			$data = str_getcsv($row, ',', '"', '\\');

			if (!is_array($data) || count($data) < 2 || count($data) > 4) {
				$validation_errors[] = "Row " . ($index + 2) . ": Invalid format. Expected 2-4 columns (email,points,description,date).";
				continue;
			}

			$email = sanitize_email($data[0]);
			$points = absint($data[1]);

			// Parse description and date based on header structure
			$description = 'Points imported';
			$custom_date = null;

			if ($header_count === 2) {
				// Only email,points - use defaults
			} elseif ($header_count === 3) {
				if ($has_description) {
					// email,points,description
					$description = isset($data[2]) && !empty(trim($data[2])) ? sanitize_text_field(trim($data[2])) : 'Points imported';
				} else {
					// email,points,date
					$custom_date = isset($data[2]) && !empty(trim($data[2])) ? trim($data[2]) : null;
				}
			} elseif ($header_count === 4) {
				// email,points,description,date
				$description = isset($data[2]) && !empty(trim($data[2])) ? sanitize_text_field(trim($data[2])) : 'Points imported';
				$custom_date = isset($data[3]) && !empty(trim($data[3])) ? trim($data[3]) : null;
			}

			// Validate and sanitize the custom date if provided
			$timestamp = null;
			if ($custom_date !== null) {
				// Try to parse the date (supports YYYY-MM-DD and YYYY-MM-DD HH:MM:SS formats)
				$parsed_date = strtotime($custom_date);
				if ($parsed_date === false) {
					$validation_errors[] = "Row " . ($index + 2) . ": Invalid date format: " . esc_html($custom_date) . ". Use YYYY-MM-DD or YYYY-MM-DD HH:MM:SS format.";
					continue;
				}
				$timestamp = gmdate('Y-m-d H:i:s', $parsed_date);
			}

			if (!is_email($email)) {
				$validation_errors[] = "Row " . ($index + 2) . ": Invalid email format: " . esc_html($email);
				continue;
			}

			$user = get_user_by('email', $email);
			if (!$user) {
				$validation_errors[] = "Row " . ($index + 2) . ": User not found: " . esc_html($email);
				continue;
			}

			$parsed_rows[] = array(
				'user_id' => $user->ID,
				'email' => $email,
				'points' => $points,
				'description' => $description,
				'timestamp' => $timestamp,
				'row_number' => $index + 2
			);
		}

		// Check if we have any valid rows
		if (empty($parsed_rows)) {
			$error_msg = 'No valid rows found in CSV file. Errors: ' . implode('; ', array_slice($validation_errors, 0, 5));
			return new WP_Error('no_valid_rows', $error_msg, array('status' => 400));
		}

		// For small imports (≤ 100 records), process immediately
		if (count($parsed_rows) <= 100) {
			return self::process_small_import($parsed_rows, $mode, $validation_errors, $clear_history);
		}

		// For large imports, store data in transient for batch processing
		$import_id = 'import_' . wp_generate_uuid4();
		$import_data = array(
			'rows' => $parsed_rows,
			'mode' => $mode,
			'clear_history' => $clear_history,
			'total_rows' => count($parsed_rows),
			'validation_errors' => $validation_errors,
			'processed' => 0,
			'success_count' => 0,
			'error_count' => 0,
			'errors' => array(),
			'created_at' => time()
		);

		// Store for 1 hour
		set_transient('sewpgens_points_import_' . $import_id, $import_data, HOUR_IN_SECONDS);

		return new WP_REST_Response(array(
			'success' => true,
			'import_id' => $import_id,
			'total_rows' => count($parsed_rows),
			'validation_errors' => $validation_errors,
			'requires_batching' => true
		));
	}

	/**
	 * Process a batch of import data
	 */
	private static function process_import_batch($request)
	{
		$import_id = sanitize_text_field($request->get_param('import_id'));
		$batch_size = min(absint($request->get_param('batch_size') ?: 50), 100); // Max 100 per batch, default 50

		if (empty($import_id)) {
			return new WP_Error('missing_import_id', 'Import ID is required', array('status' => 400));
		}

		// Get import data from transient
		$import_data = get_transient('sewpgens_points_import_' . $import_id);
		if (!$import_data) {
			return new WP_Error('import_expired', 'Import session expired or not found', array('status' => 400));
		}

		$start_index = $import_data['processed'];
		$end_index = min($start_index + $batch_size, $import_data['total_rows']);
		$batch_rows = array_slice($import_data['rows'], $start_index, $batch_size);

		// Process this batch
		$clear_history = !empty($import_data['clear_history']);
		$batch_result = self::process_batch_optimized($batch_rows, $import_data['mode'], $clear_history);

		// Update import data with batch results
		$import_data['success_count'] += $batch_result['success_count'];
		$import_data['error_count'] += $batch_result['error_count'];
		$import_data['errors'] = array_merge($import_data['errors'], $batch_result['errors']);
		$import_data['processed'] = $end_index;

		$is_complete = $end_index >= $import_data['total_rows'];

		// Store updated data (or clean up if complete)
		if ($is_complete) {
			delete_transient('sewpgens_points_import_' . $import_id);
		} else {
			set_transient('sewpgens_points_import_' . $import_id, $import_data, HOUR_IN_SECONDS);
		}

		return new WP_REST_Response(array(
			'success' => true,
			'complete' => $is_complete,
			'processed' => $import_data['processed'],
			'total_rows' => $import_data['total_rows'],
			'success_count' => $import_data['success_count'],
			'error_count' => $import_data['error_count'],
			'errors' => $import_data['errors'],
			'validation_errors' => $import_data['validation_errors'] ?? array(),
			'progress_percent' => round(($import_data['processed'] / $import_data['total_rows']) * 100, 1)
		));
	}

	/**
	 * Process a batch with optimized database operations using bulk operations
	 */
	private static function process_batch_optimized($batch_rows, $mode, $clear_history = false)
	{
		global $wpdb;

		$success_count = 0;
		$error_count = 0;
		$errors = array();

		// Extract user IDs for bulk operations
		$user_ids = array_map(function ($row) {
			return $row['user_id'];
		}, $batch_rows);

	// Start a single transaction for the entire batch
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statements don't need caching
	$wpdb->query('START TRANSACTION');

		try {
	// Get current balances for all users in one query
	// Note: Use %%d so sprintf doesn't consume them - they become %d for $wpdb->prepare()
	$placeholders = implode(',', array_fill(0, count($user_ids), '%%d'));
	$query = sprintf(
		"SELECT user_id, points_balance
	FROM %s
	WHERE user_id IN ($placeholders)",
		esc_sql($wpdb->prefix . 'sewpgens_loyalty_points_balance')
	);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bulk operation within transaction, caching would cause data inconsistency
		$current_balances = $wpdb->get_results(
			$wpdb->prepare($query, ...$user_ids)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

			// Create a map of current balances
			$balance_map = array();
			foreach ($current_balances as $balance) {
				$balance_map[$balance->user_id] = (int)$balance->points_balance;
			}

			// When replacing with clear history, delete all existing log entries for these users
			if ($mode === 'replace' && $clear_history) {
				$delete_placeholders = implode(',', array_fill(0, count($user_ids), '%d'));
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic IN clause with safe %d placeholders
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->prefix}sewpgens_loyalty_points_log WHERE user_id IN ({$delete_placeholders})",
						...$user_ids
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			}

			// Prepare bulk data arrays
			$balance_updates = array();
			$balance_inserts = array();
			$log_inserts = array();
			$current_time = current_time('mysql');
			// Store balance info for hook triggers
			$balance_info = array();

			foreach ($batch_rows as $row_data) {
				$user_id = $row_data['user_id'];
				$current_balance = isset($balance_map[$user_id]) ? $balance_map[$user_id] : 0;
				$new_balance = $current_balance;

				// Use custom timestamp if provided, otherwise use current time
				$row_timestamp = !empty($row_data['timestamp']) ? $row_data['timestamp'] : $current_time;

				// Handle replace mode - reset points first
				if ($mode === 'replace') {
					if (!$clear_history && $current_balance > 0) {
						$log_inserts[] = array(
							'user_id' => $user_id,
							'points' => -$current_balance,
							'type' => WPGL_Points_Activity_Type::DEDUCT,
							'source' => WPGL_Points_Source_Type::IMPORT,
							'reference_id' => null,
							'description' => 'Points reset during import',
							'timestamp' => $row_timestamp
						);
					}
					$new_balance = 0;
				}

				// Add new points
				$new_balance += $row_data['points'];

				// Store balance info for hook triggers
				$balance_info[$user_id] = array(
					'new_balance' => $new_balance,
					'points_delta' => $row_data['points']
				);

				// Add points log entry
				$log_inserts[] = array(
					'user_id' => $user_id,
					'points' => $row_data['points'],
					'type' => WPGL_Points_Activity_Type::EARN,
					'source' => WPGL_Points_Source_Type::IMPORT,
					'reference_id' => null,
					'description' => $row_data['description'],
					'timestamp' => $row_timestamp
				);

				// Prepare balance update/insert
				if (isset($balance_map[$user_id])) {
					$balance_updates[] = array(
						'user_id' => $user_id,
						'points_balance' => $new_balance,
						'last_updated' => $current_time
					);
				} else {
					$balance_inserts[] = array(
						'user_id' => $user_id,
						'points_balance' => $new_balance,
						'last_updated' => $current_time
					);
				}

				$success_count++;
			}

		// Bulk insert new balance records
		if (!empty($balance_inserts)) {
			foreach ($balance_inserts as $insert) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bulk insert operation within transaction
				$wpdb->insert(
					$wpdb->prefix . 'sewpgens_loyalty_points_balance',
					array(
						'user_id' => $insert['user_id'],
						'points_balance' => $insert['points_balance'],
						'last_updated' => $insert['last_updated']
					),
					array('%d', '%d', '%s')
				);
			}
		}

		// Bulk update existing balance records
		if (!empty($balance_updates)) {
			foreach ($balance_updates as $update) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk update operation within transaction
				$wpdb->update(
					$wpdb->prefix . 'sewpgens_loyalty_points_balance',
					array(
						'points_balance' => $update['points_balance'],
						'last_updated' => $update['last_updated']
					),
					array('user_id' => $update['user_id']),
					array('%d', '%s'),
					array('%d')
				);
			}
		}

		// Bulk insert log entries
		if (!empty($log_inserts)) {
			foreach ($log_inserts as $log_entry) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bulk insert operation within transaction
				$wpdb->insert(
					$wpdb->prefix . 'sewpgens_loyalty_points_log',
					array(
						'user_id' => $log_entry['user_id'],
						'points' => $log_entry['points'],
						'type' => $log_entry['type'],
						'source' => $log_entry['source'],
						'reference_id' => $log_entry['reference_id'],
						'description' => $log_entry['description'],
						'timestamp' => $log_entry['timestamp']
					),
					array('%d', '%d', '%s', '%s', '%d', '%s', '%s')
				);
			}
		}

		// Commit the transaction
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statements don't need caching
		$wpdb->query('COMMIT');

			// Trigger points updated actions for other modules
			foreach ($batch_rows as $row_data) {
				$user_id = $row_data['user_id'];
				if (isset($balance_info[$user_id])) {
					do_action('sewpgens_loyalty_points_updated', $user_id, $balance_info[$user_id]['new_balance'], $balance_info[$user_id]['points_delta'], WPGL_Points_Activity_Type::EARN, WPGL_Points_Source_Type::IMPORT);
				}
			}
		} catch (Exception $e) {
		// Rollback on failure
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statements don't need caching
		$wpdb->query('ROLLBACK');

			// Log the error and mark all rows as failed
			$error_count = count($batch_rows);
			$success_count = 0;
			$errors = array("Batch processing failed: " . $e->getMessage());
		}

		// Force garbage collection to free memory
		if (function_exists('gc_collect_cycles')) {
			gc_collect_cycles();
		}

		return array(
			'success_count' => $success_count,
			'error_count' => $error_count,
			'errors' => $errors
		);
	}

	/**
	 * Process small imports (≤ 100 records) immediately
	 */
	private static function process_small_import($parsed_rows, $mode, $validation_errors = array(), $clear_history = false)
	{
		$batch_result = self::process_batch_optimized($parsed_rows, $mode, $clear_history);

		// If no rows were processed successfully, return an error
		if ($batch_result['success_count'] === 0) {
			if (count($batch_result['errors']) > 0) {
				$error_msg = 'Import failed: ' . implode('; ', array_slice($batch_result['errors'], 0, 3));
				return new WP_Error('import_failed', $error_msg, array('status' => 400));
			} else {
				return new WP_Error('import_failed', 'Import failed: No valid rows could be processed', array('status' => 400));
			}
		}

		return new WP_REST_Response(array(
			'success' => true,
			'complete' => true,
			'success_count' => $batch_result['success_count'],
			'error_count' => $batch_result['error_count'],
			'errors' => $batch_result['errors'],
			'validation_errors' => $validation_errors,
			'requires_batching' => false
		));
	}

	/**
	 * Cancel an ongoing import
	 */
	public static function cancel_import($request)
	{
		$import_id = sanitize_text_field($request->get_param('import_id'));

		if (empty($import_id)) {
			return new WP_Error('missing_import_id', 'Import ID is required', array('status' => 400));
		}

		// Delete the transient to cancel the import
		$deleted = delete_transient('sewpgens_points_import_' . $import_id);

		return new WP_REST_Response(array(
			'success' => true,
			'cancelled' => $deleted
		));
	}

	public static function adjust_points($request)
	{
		$data = $request->get_params();

		if (!isset($data['user_id']) || !isset($data['points'])) {
			return new WP_REST_Response(['message' => 'Missing required fields'], 400);
		}

		$user_id = intval($data['user_id']);
		$points = intval($data['points']);
		$description = isset($data['description']) ? sanitize_text_field($data['description']) : null;

		// Determine type based on points value
		$type = $points >= 0 ? WPGL_Points_Activity_Type::EARN : WPGL_Points_Activity_Type::DEDUCT;

		try {
			// Use the action hook to trigger all registered callbacks
			do_action('sewpgens_loyalty_update_points', $user_id, $points, $type, WPGL_Points_Source_Type::MANUAL, null, $description);

			// Get the new balance after the action has been processed
			$new_balance = WPGL_Database::get_user_points($user_id);

			// Check if points were actually updated
			if ($new_balance === 0 && $points > 0) {
				// This might indicate an error in the update process
				return new WP_REST_Response([
					'success' => false,
					'message' => 'Points update may have failed. Please check the logs.'
				], 400);
			}

			return new WP_REST_Response([
				'success' => true,
				'new_balance' => $new_balance
			]);
		} catch (Exception $e) {
			return new WP_REST_Response([
				'success' => false,
				'message' => $e->getMessage()
			], 500);
		}
	}

	/**
	 * Clear all points history logs for a user (does not affect balance)
	 */
	public static function clear_points_history($request)
	{
		$user_id = absint($request->get_param('user_id'));

		if (!$user_id || !get_user_by('id', $user_id)) {
			return new WP_REST_Response(['success' => false, 'message' => 'Invalid user'], 400);
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'sewpgens_loyalty_points_log',
			array('user_id' => $user_id),
			array('%d')
		);

		if ($deleted === false) {
			return new WP_REST_Response(['success' => false, 'message' => 'Failed to clear history'], 500);
		}

		return new WP_REST_Response([
			'success' => true,
			'deleted' => $deleted,
		]);
	}

	/**
	 * Get available Paid Memberships Pro levels
	 */
	public static function get_pmpro_levels()
	{
		$installed = function_exists('pmpro_hasMembershipLevel');

		return new WP_REST_Response([
			'installed' => $installed,
			'levels' => $installed && class_exists('WPGL_Paid_Memberships_Pro') ? WPGL_Paid_Memberships_Pro::get_levels() : [],
		], 200);
	}

	/**
	 * Sanitize membershipLevels map: { "level_id": points, ... }
	 */
	private static function sanitize_membership_levels($levels)
	{
		if (!is_array($levels)) {
			return [];
		}

		$sanitized = [];
		foreach ($levels as $level_id => $points) {
			$sanitized[(string) absint($level_id)] = absint($points);
		}
		return $sanitized;
	}
}
