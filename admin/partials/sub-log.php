<?php
/**
 * View for the Log tab.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin/Partials
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

$wprc_log       = Problem_Log::get_instance();
$wprc_enabled   = $wprc_log->is_enabled();
$wprc_retention = $wprc_log->get_retention();
$wprc_frequency = $wprc_log->get_frequency();
$wprc_total     = $wprc_log->count_entries();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
$wprc_page            = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$wprc_entries         = $wprc_log->get_entries( Log_Admin::PER_PAGE, $wprc_page );
$wprc_sources         = [
	Problem_Log::SOURCE_FILTER   => [
		'icon'  => 'dashicons-filter',
		'label' => __( 'Filter', 'wp-rest-cache' ),
		'help'  => __( 'A callback on one of the plugin\'s filters returned a value of the wrong type.', 'wp-rest-cache' ),
	],
	Problem_Log::SOURCE_SETTING  => [
		'icon'  => 'dashicons-admin-settings',
		'label' => __( 'Setting', 'wp-rest-cache' ),
		'help'  => __( 'A stored setting or a WP_REST_CACHE_* constant has a value of the wrong type.', 'wp-rest-cache' ),
	],
	Problem_Log::SOURCE_ARGUMENT => [
		'icon'  => 'dashicons-editor-code',
		'label' => __( 'Argument', 'wp-rest-cache' ),
		'help'  => __( 'Other code called one of the plugin\'s methods with an argument of the wrong type.', 'wp-rest-cache' ),
	],
	Problem_Log::SOURCE_DATABASE => [
		'icon'  => 'dashicons-database',
		'label' => __( 'Database', 'wp-rest-cache' ),
		'help'  => __( 'A query of the plugin failed.', 'wp-rest-cache' ),
	],
];
$wprc_frequency_text  = [
	'daily'   => __( 'every day', 'wp-rest-cache' ),
	'weekly'  => __( 'every Sunday', 'wp-rest-cache' ),
	'monthly' => __( 'on the 1st of every month', 'wp-rest-cache' ),
];
$wprc_datetime_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
?>
<div class="wrap wp-rest-cache-log">
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
	<?php if ( isset( $_GET['cleared'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The log was cleared.', 'wp-rest-cache' ); ?></p></div>
	<?php endif; ?>

	<p>
		<?php esc_html_e( 'The log records problems with the values the plugin receives: wrong types from filters, settings and constants, wrong arguments to its methods, and failing database queries. The plugin keeps working with a corrected or a default value; the log shows what should be fixed.', 'wp-rest-cache' ); ?>
	</p>

	<?php if ( ! $wprc_enabled ) : ?>
		<div class="notice notice-info inline">
			<p>
				<strong><?php esc_html_e( 'The log is off.', 'wp-rest-cache' ); ?></strong>
				<?php if ( is_multisite() ) : ?>
					<?php esc_html_e( 'It is turned on for all sites of the network at once: ask your network administrator.', 'wp-rest-cache' ); ?>
					<?php if ( current_user_can( 'manage_network_options' ) ) : ?>
						<a href="<?php echo esc_url( Log_Admin::get_network_page_url() ); ?>"><?php esc_html_e( 'Network log settings', 'wp-rest-cache' ); ?></a>
					<?php endif; ?>
				<?php else : ?>
					<?php esc_html_e( 'Turn it on below to record problems.', 'wp-rest-cache' ); ?>
				<?php endif; ?>
			</p>
		</div>
	<?php endif; ?>

	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: number of days, 2: "every day", "every Sunday" or "on the 1st of every month". */
				_n(
					'Entries are kept for %1$d day; older entries are removed %2$s around 03:00.',
					'Entries are kept for %1$d days; older entries are removed %2$s around 03:00.',
					$wprc_retention,
					'wp-rest-cache'
				),
				$wprc_retention,
				$wprc_frequency_text[ $wprc_frequency ]
			)
		);
		?>
	</p>

	<?php if ( ! is_multisite() ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( Log_Admin::SETTINGS_GROUP ); ?>
			<table class="form-table" role="presentation">
				<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Problem log', 'wp-rest-cache' ); ?></th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( Problem_Log::ENABLED_OPTION ); ?>" value="0">
						<label>
							<input type="checkbox" name="<?php echo esc_attr( Problem_Log::ENABLED_OPTION ); ?>" value="1" <?php checked( $wprc_enabled ); ?>>
							<?php esc_html_e( 'Record problems', 'wp-rest-cache' ); ?>
						</label>
					</td>
				</tr>
				<?php require __DIR__ . '/log-retention-fields.php'; ?>
				</tbody>
			</table>
			<?php submit_button(); ?>
		</form>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Legend', 'wp-rest-cache' ); ?></h2>
	<ul class="wp-rest-cache-log-legend">
		<?php foreach ( $wprc_sources as $wprc_source ) : ?>
			<li>
				<span class="dashicons <?php echo esc_attr( $wprc_source['icon'] ); ?>" aria-hidden="true" title="<?php echo esc_attr( $wprc_source['help'] ); ?>"></span>
				<strong><?php echo esc_html( $wprc_source['label'] ); ?></strong>: <?php echo esc_html( $wprc_source['help'] ); ?>
			</li>
		<?php endforeach; ?>
	</ul>

	<h2><?php esc_html_e( 'Entries', 'wp-rest-cache' ); ?></h2>
	<?php if ( empty( $wprc_entries ) ) : ?>
		<p><?php esc_html_e( 'No problems were logged.', 'wp-rest-cache' ); ?></p>
	<?php else : ?>
		<table class="widefat striped">
			<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Source', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Where', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Expected', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Received', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Count', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'First seen', 'wp-rest-cache' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last seen', 'wp-rest-cache' ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ( $wprc_entries as $wprc_entry ) : ?>
				<?php $wprc_source = $wprc_sources[ $wprc_entry->source ] ?? null; ?>
				<tr>
					<td>
						<?php if ( $wprc_source ) : ?>
							<span class="dashicons <?php echo esc_attr( $wprc_source['icon'] ); ?>" aria-hidden="true" title="<?php echo esc_attr( $wprc_source['label'] ); ?>"></span>
							<span class="screen-reader-text"><?php echo esc_html( $wprc_source['label'] ); ?></span>
						<?php else : ?>
							<?php echo esc_html( $wprc_entry->source ); ?>
						<?php endif; ?>
					</td>
					<td>
						<code><?php echo esc_html( $wprc_entry->location ); ?></code>
						<?php if ( '' !== $wprc_entry->caller ) : ?>
							<br><small><?php echo esc_html( $wprc_entry->caller ); ?></small>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $wprc_entry->expected ); ?></td>
					<td>
						<?php echo esc_html( $wprc_entry->received ); ?>
						<?php if ( '' !== $wprc_entry->sample ) : ?>
							<br><code><?php echo esc_html( $wprc_entry->sample ); ?></code>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $wprc_entry->message ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $wprc_entry->count ) ); ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $wprc_entry->first_seen, $wprc_datetime_format ) ); ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $wprc_entry->last_seen, $wprc_datetime_format ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$wprc_pages = paginate_links(
			[
				'base'    => add_query_arg( 'paged', '%#%', Log_Admin::get_tab_url() ),
				'format'  => '',
				'current' => $wprc_page,
				'total'   => (int) ceil( $wprc_total / Log_Admin::PER_PAGE ),
			]
		);
		if ( $wprc_pages ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $wprc_pages ) . '</div></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Log_Admin::CLEAR_ACTION ); ?>">
			<?php wp_nonce_field( Log_Admin::CLEAR_ACTION ); ?>
			<?php submit_button( __( 'Clear log', 'wp-rest-cache' ), 'secondary' ); ?>
		</form>
	<?php endif; ?>
</div>
