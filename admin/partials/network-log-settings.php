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

$wprc_log = Problem_Log::get_instance();
?>
<div class="wrap">
	<h1><?php esc_html_e( 'WP REST Cache problem log', 'wp-rest-cache' ); ?></h1>
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only. ?>
	<?php if ( isset( $_GET['updated'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wp-rest-cache' ); ?></p></div>
	<?php endif; ?>
	<p><?php echo esc_html( Log_Admin::get_description() ); ?></p>
	<p><?php esc_html_e( 'These settings apply to every site of the network. Each site keeps its own log, which its administrators find in the Log tab of the WP REST Cache settings.', 'wp-rest-cache' ); ?></p>
	<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . Log_Admin::NETWORK_ACTION ) ); ?>">
		<?php require __DIR__ . '/network-log-fields.php'; ?>
		<?php submit_button(); ?>
	</form>
</div>
