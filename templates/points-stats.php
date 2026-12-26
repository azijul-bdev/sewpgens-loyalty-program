<?php

/**
 * Points Stats Template
 */

if (!defined('ABSPATH')) {
	exit;
}

$user_id = get_current_user_id();
$user_points = WPGL_Database::get_user_points($user_id);
$points_history = WPGL_Points_Core::get_user_points_history($user_id);

// Calculate totals
$total_earned = 0;
$total_redeemed = 0;
foreach ($points_history as $entry) {
	if ($entry->type === WPGL_Points_Activity_Type::EARN) {
		$total_earned += $entry->points;
	} else {
		$total_redeemed += $entry->points;
	}
}
?>

<div class="sewpgens-loyalty-points-stats" data-tab-content="stats">

	<?php include 'points-history.php'; ?>
</div>