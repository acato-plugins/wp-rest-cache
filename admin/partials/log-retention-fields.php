<?php
/**
 * The retention and cleanup frequency fields of the problem log, used by the Log tab (single site) and the network
 * settings page (multisite). Expects $wprc_retention and $wprc_frequency. The field names are the option names on a
 * single site, and `retention` and `frequency` on the network page ($wprc_field_names).
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin/Partials
 */

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

if ( ! isset( $wprc_retention, $wprc_frequency ) ) {
	return;
}

$wprc_field_names = $wprc_field_names ?? [
	'retention' => Problem_Log::RETENTION_OPTION,
	'frequency' => Problem_Log::FREQUENCY_OPTION,
];
?>
<tr>
	<th scope="row"><label for="wp-rest-cache-log-retention"><?php esc_html_e( 'Keep entries for', 'wp-rest-cache' ); ?></label></th>
	<td>
		<input type="number" id="wp-rest-cache-log-retention" class="small-text" name="<?php echo esc_attr( $wprc_field_names['retention'] ); ?>"
			min="<?php echo esc_attr( (string) Problem_Log::MIN_RETENTION ); ?>" max="<?php echo esc_attr( (string) Problem_Log::MAX_RETENTION ); ?>"
			value="<?php echo esc_attr( (string) $wprc_retention ); ?>">
		<?php esc_html_e( 'days', 'wp-rest-cache' ); ?>
	</td>
</tr>
<tr>
	<th scope="row"><label for="wp-rest-cache-log-frequency"><?php esc_html_e( 'Remove older entries', 'wp-rest-cache' ); ?></label></th>
	<td>
		<select id="wp-rest-cache-log-frequency" name="<?php echo esc_attr( $wprc_field_names['frequency'] ); ?>">
			<option value="daily" <?php selected( $wprc_frequency, 'daily' ); ?>><?php esc_html_e( 'Daily', 'wp-rest-cache' ); ?></option>
			<option value="weekly" <?php selected( $wprc_frequency, 'weekly' ); ?>><?php esc_html_e( 'Weekly (Sunday)', 'wp-rest-cache' ); ?></option>
			<option value="monthly" <?php selected( $wprc_frequency, 'monthly' ); ?>><?php esc_html_e( 'Monthly (the 1st)', 'wp-rest-cache' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Around 03:00 site time.', 'wp-rest-cache' ); ?></p>
	</td>
</tr>
