<?php
/**
 * The fields of the network settings of the problem log, used on the network settings page and, for super admins, in
 * the Log tab of a site.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin/Partials
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

$wprc_network_log = Problem_Log::get_instance();
wp_nonce_field( Log_Admin::NETWORK_ACTION );
?>
<table class="form-table" role="presentation">
	<tbody>
	<tr>
		<th scope="row"><?php esc_html_e( 'Problem log', 'wp-rest-cache' ); ?></th>
		<td>
			<label>
				<input type="checkbox" name="enabled" value="1" <?php checked( $wprc_network_log->is_enabled() ); ?>>
				<?php esc_html_e( 'Record problems on all sites', 'wp-rest-cache' ); ?>
			</label>
		</td>
	</tr>
	<?php
	Log_Admin::render_retention_fields(
		$wprc_network_log->get_retention(),
		$wprc_network_log->get_frequency(),
		[
			'retention' => 'retention',
			'frequency' => 'frequency',
		]
	);
	?>
	</tbody>
</table>
