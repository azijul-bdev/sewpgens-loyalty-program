<?php
defined('ABSPATH') || exit;

$user_id = get_current_user_id();
$points_history = WPGL_Points_Core::get_user_points_history($user_id);
?>

<?php if (!empty($points_history)) : ?>
	<div class="sewpgens-loyalty-history-container">
		<table class="sewpgens-loyalty-history">
			<thead>
				<tr>
					<th><?php esc_html_e('Date', WPGENS_LOYALTY_TEXT_DOMAIN); ?></th>
					<th colspan="2"><?php esc_html_e('Reason', WPGENS_LOYALTY_TEXT_DOMAIN); ?></th>
					<th><?php echo esc_html(WPGL_Points_Core::get_points_label(0)); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($points_history as $entry) : ?>
					<tr>
						<td><?php echo esc_html(date_i18n(get_option('date_format'), strtotime($entry->timestamp))); ?></td>
						<td colspan="2">
							<?php echo wp_kses_post(WPGL_Points_Core::get_source_description($entry->source, $entry->reference_id)); ?>
						</td>
						<td class="sewpgens-loyalty-points-<?php echo esc_attr($entry->type); ?>">
							<?php echo esc_html(($entry->type === WPGL_Points_Activity_Type::EARN ? '+' : '') . WPGL_Points_Core::format_points($entry->points)); ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php else : ?>
	<p class="sewpgens-loyalty-no-history">
		<?php esc_html_e('You haven\'t earned any points yet.', WPGENS_LOYALTY_TEXT_DOMAIN); ?>
	</p>
<?php endif; ?>