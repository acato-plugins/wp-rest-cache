<?php
/**
 * The retention and cleanup frequency fields of the problem log (rows of a form table). Included by
 * Log_Admin::render_retention_fields(), which sets $retention, $frequency and $names.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin/Partials
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

if ( ! isset( $retention, $frequency, $names ) ) {
	return;
}
?>
<tr>
	<th scope="row"><label for="wp-rest-cache-log-retention"><?php esc_html_e( 'Keep entries for', 'wp-rest-cache' ); ?></label></th>
	<td>
		<input type="number" id="wp-rest-cache-log-retention" class="small-text" name="<?php echo esc_attr( $names['retention'] ); ?>"
			min="<?php echo esc_attr( (string) Problem_Log::MIN_RETENTION ); ?>" max="<?php echo esc_attr( (string) Problem_Log::MAX_RETENTION ); ?>"
			value="<?php echo esc_attr( (string) $retention ); ?>" aria-describedby="wp-rest-cache-log-retention-unit">
		<span id="wp-rest-cache-log-retention-unit"><?php echo esc_html( _n( 'day', 'days', (int) $retention, 'wp-rest-cache' ) ); ?></span>
	</td>
</tr>
<tr>
	<th scope="row"><label for="wp-rest-cache-log-frequency"><?php esc_html_e( 'Remove older entries', 'wp-rest-cache' ); ?></label></th>
	<td>
		<select id="wp-rest-cache-log-frequency" name="<?php echo esc_attr( $names['frequency'] ); ?>" aria-describedby="wp-rest-cache-log-frequency-time">
			<?php foreach ( Log_Admin::get_frequency_labels() as $wprc_value => $wprc_label ) : ?>
				<option value="<?php echo esc_attr( $wprc_value ); ?>" <?php selected( $frequency, $wprc_value ); ?>><?php echo esc_html( $wprc_label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description" id="wp-rest-cache-log-frequency-time">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: a time of day. */
					__( 'At %s site time.', 'wp-rest-cache' ),
					Log_Admin::format_time( Problem_Log::get_instance()->get_cleanup_time() )
				)
			);
			?>
		</p>
	</td>
</tr>
