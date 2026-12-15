<?php
/**
 * View for the network settings page of the problem log.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin/Partials
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

$wprc_log         = Problem_Log::get_instance();
$wprc_retention   = $wprc_log->get_retention();
$wprc_frequency   = $wprc_log->get_frequency();
$wprc_field_names = [
	'retention' => 'retention',
	'frequency' => 'frequency',
];
?>
<div class="wrap">
	<h1><?php esc_html_e( 'WP REST Cache log', 'wp-rest-cache' ); ?></h1>
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
	<?php if ( isset( $_GET['updated'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wp-rest-cache' ); ?></p></div>
	<?php endif; ?>
	<p>
		<?php esc_html_e( 'These settings apply to every site of the network. Each site keeps its own log, which its administrators find under Settings > WP REST Cache > Log.', 'wp-rest-cache' ); ?>
	</p>
	<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . Log_Admin::NETWORK_ACTION ) ); ?>">
		<?php wp_nonce_field( Log_Admin::NETWORK_ACTION ); ?>
		<table class="form-table" role="presentation">
			<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'Problem log', 'wp-rest-cache' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="enabled" value="1" <?php checked( $wprc_log->is_enabled() ); ?>>
						<?php esc_html_e( 'Record problems on all sites', 'wp-rest-cache' ); ?>
					</label>
				</td>
			</tr>
			<?php require __DIR__ . '/log-retention-fields.php'; ?>
			</tbody>
		</table>
		<?php submit_button(); ?>
	</form>
</div>
