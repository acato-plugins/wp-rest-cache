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
$wprc_time      = $wprc_log->get_cleanup_time();
$wprc_next      = $wprc_log->get_next_scheduled_cleanup();
$wprc_counts    = $wprc_log->count_entries_by_source();
$wprc_total     = array_sum( $wprc_counts );
$wprc_recent    = $wprc_total ? $wprc_log->count_entries( Log_Admin::SITE_HEALTH_DAYS ) : 0;
$wprc_sources   = Log_Admin::get_sources();
$wprc_super     = is_multisite() && current_user_can( 'manage_network_options' );
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters and notices.
$wprc_source = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '';
$wprc_page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$wprc_clear  = isset( $_GET['cleared'] );
$wprc_saved  = isset( $_GET['updated'] );
// phpcs:enable WordPress.Security.NonceVerification.Recommended
if ( ! isset( $wprc_sources[ $wprc_source ] ) ) {
	$wprc_source = '';
}
$wprc_shown           = '' === $wprc_source ? $wprc_total : ( $wprc_counts[ $wprc_source ] ?? 0 );
$wprc_pages           = (int) ceil( $wprc_shown / Log_Admin::PER_PAGE );
$wprc_page            = min( $wprc_page, max( 1, $wprc_pages ) );
$wprc_entries         = $wprc_shown ? $wprc_log->get_entries( Log_Admin::PER_PAGE, $wprc_page, $wprc_source ) : [];
$wprc_list            = Log_Admin::get_tab_url( '' === $wprc_source ? [] : [ 'source' => $wprc_source ] );
$wprc_datetime_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
?>
<div class="wrap wprc-log">
	<?php if ( $wprc_clear ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The log was cleared.', 'wp-rest-cache' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $wprc_saved && is_multisite() ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wp-rest-cache' ); ?></p></div>
	<?php endif; ?>

	<p class="wprc-log-intro"><?php echo esc_html( Log_Admin::get_description() ); ?></p>

	<div class="wprc-log-summary">
		<div class="wprc-log-stat">
			<h2><?php esc_html_e( 'Status', 'wp-rest-cache' ); ?></h2>
			<p class="wprc-log-figure">
				<?php if ( $wprc_enabled ) : ?>
					<span class="wprc-log-badge wprc-log-badge--on"><?php esc_html_e( 'On', 'wp-rest-cache' ); ?></span>
				<?php else : ?>
					<span class="wprc-log-badge wprc-log-badge--off"><?php esc_html_e( 'Off', 'wp-rest-cache' ); ?></span>
				<?php endif; ?>
			</p>
			<p>
				<?php
				if ( $wprc_enabled ) {
					esc_html_e( 'New problems are recorded.', 'wp-rest-cache' );
				} elseif ( is_multisite() && ! $wprc_super ) {
					esc_html_e( 'It is turned on for all sites at once: ask your network administrator.', 'wp-rest-cache' );
				} else {
					esc_html_e( 'Nothing is recorded. Turn it on under Settings below.', 'wp-rest-cache' );
				}
				?>
			</p>
		</div>
		<div class="wprc-log-stat">
			<h2><?php esc_html_e( 'Problems', 'wp-rest-cache' ); ?></h2>
			<p class="wprc-log-figure"><?php echo esc_html( number_format_i18n( $wprc_total ) ); ?></p>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of problems, 2: number of days. */
						_n( '%1$s seen in the last %2$d days.', '%1$s seen in the last %2$d days.', $wprc_recent, 'wp-rest-cache' ),
						number_format_i18n( $wprc_recent ),
						Log_Admin::SITE_HEALTH_DAYS
					)
				);
				?>
			</p>
		</div>
		<div class="wprc-log-stat">
			<h2><?php esc_html_e( 'Cleanup', 'wp-rest-cache' ); ?></h2>
			<p class="wprc-log-figure">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of days. */
						_n( '%d day', '%d days', $wprc_retention, 'wp-rest-cache' ),
						$wprc_retention
					)
				);
				?>
			</p>
			<p>
				<?php echo esc_html( Log_Admin::get_cleanup_text( $wprc_retention, $wprc_frequency, $wprc_time ) ); ?>
				<?php if ( $wprc_next ) : ?>
					<br>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: date and time. */
							__( 'Next cleanup: %s', 'wp-rest-cache' ),
							wp_date( $wprc_datetime_format, $wprc_next )
						)
					);
					?>
				<?php endif; ?>
			</p>
		</div>
	</div>

	<?php if ( ! is_multisite() ) : ?>
		<details class="wprc-log-settings" <?php echo $wprc_enabled ? '' : 'open'; ?>>
			<summary><?php esc_html_e( 'Settings', 'wp-rest-cache' ); ?></summary>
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
					<?php
					Log_Admin::render_retention_fields(
						$wprc_retention,
						$wprc_frequency,
						[
							'retention' => Problem_Log::RETENTION_OPTION,
							'frequency' => Problem_Log::FREQUENCY_OPTION,
						]
					);
					?>
					</tbody>
				</table>
				<?php submit_button( null, 'primary', 'submit', false ); ?>
			</form>
		</details>
	<?php elseif ( $wprc_super ) : ?>
		<details class="wprc-log-settings" <?php echo $wprc_enabled ? '' : 'open'; ?>>
			<summary><?php esc_html_e( 'Settings for all sites of the network', 'wp-rest-cache' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Log_Admin::NETWORK_ACTION ); ?>">
				<?php require __DIR__ . '/network-log-fields.php'; ?>
				<?php submit_button( null, 'primary', 'submit', false ); ?>
			</form>
		</details>
	<?php endif; ?>

	<?php if ( 0 === $wprc_total ) : ?>
		<div class="wprc-log-empty">
			<span class="dashicons <?php echo $wprc_enabled ? 'dashicons-yes-alt' : 'dashicons-visibility'; ?>" aria-hidden="true"></span>
			<?php if ( $wprc_enabled ) : ?>
				<h2><?php esc_html_e( 'No problems logged', 'wp-rest-cache' ); ?></h2>
				<p><?php esc_html_e( 'Every value the plugin checked was correct. New problems show up here as soon as they happen.', 'wp-rest-cache' ); ?></p>
			<?php else : ?>
				<h2><?php esc_html_e( 'The log is off', 'wp-rest-cache' ); ?></h2>
				<p><?php esc_html_e( 'Turn it on to see which filters, settings or queries give the plugin wrong values.', 'wp-rest-cache' ); ?></p>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<ul class="subsubsub">
			<li>
				<a href="<?php echo esc_url( Log_Admin::get_tab_url() ); ?>" <?php echo '' === $wprc_source ? 'class="current" aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'All', 'wp-rest-cache' ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( $wprc_total ) ); ?>)</span>
				</a>
			</li>
			<?php foreach ( $wprc_sources as $wprc_key => $wprc_view ) : ?>
				<?php
				if ( empty( $wprc_counts[ $wprc_key ] ) ) {
					continue;
				}
				?>
				<li>
					| <a href="<?php echo esc_url( Log_Admin::get_tab_url( [ 'source' => $wprc_key ] ) ); ?>" <?php echo $wprc_key === $wprc_source ? 'class="current" aria-current="page"' : ''; ?>>
						<?php echo esc_html( $wprc_view['label'] ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( $wprc_counts[ $wprc_key ] ) ); ?>)</span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="tablenav top">
			<div class="alignleft actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Log_Admin::CLEAR_ACTION ); ?>">
					<?php wp_nonce_field( Log_Admin::CLEAR_ACTION ); ?>
					<?php submit_button( __( 'Clear log', 'wp-rest-cache' ), 'secondary', 'clear', false ); ?>
				</form>
			</div>
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of problems. */
							_n( '%s problem', '%s problems', $wprc_shown, 'wp-rest-cache' ),
							number_format_i18n( $wprc_shown )
						)
					);
					?>
				</span>
				<?php
				if ( $wprc_pages > 1 ) {
					echo wp_kses_post(
						(string) paginate_links(
							[
								'base'    => add_query_arg( 'paged', '%#%', $wprc_list ),
								'format'  => '',
								'current' => $wprc_page,
								'total'   => $wprc_pages,
							]
						)
					);
				}
				?>
			</div>
			<br class="clear">
		</div>

		<table class="wp-list-table widefat fixed striped wprc-log-table">
			<thead>
			<tr>
				<th scope="col" class="column-source"><span class="screen-reader-text"><?php esc_html_e( 'Source', 'wp-rest-cache' ); ?></span></th>
				<th scope="col" class="column-primary"><?php esc_html_e( 'Problem', 'wp-rest-cache' ); ?></th>
				<th scope="col" class="column-caller"><?php esc_html_e( 'Supplied by', 'wp-rest-cache' ); ?></th>
				<th scope="col" class="column-count num"><?php esc_html_e( 'Count', 'wp-rest-cache' ); ?></th>
				<th scope="col" class="column-seen"><?php esc_html_e( 'Last seen', 'wp-rest-cache' ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ( $wprc_entries as $wprc_entry ) : ?>
				<?php
				$wprc_entry_source = $wprc_sources[ $wprc_entry->source ] ?? null;
				$wprc_last         = (int) strtotime( $wprc_entry->last_seen . ' UTC' );
				$wprc_first        = (int) strtotime( $wprc_entry->first_seen . ' UTC' );
				?>
				<tr>
					<td class="column-source">
						<?php if ( $wprc_entry_source ) : ?>
							<span class="dashicons <?php echo esc_attr( $wprc_entry_source['icon'] ); ?>" aria-hidden="true" title="<?php echo esc_attr( $wprc_entry_source['label'] ); ?>"></span>
							<span class="screen-reader-text"><?php echo esc_html( $wprc_entry_source['label'] ); ?></span>
						<?php else : ?>
							<?php echo esc_html( $wprc_entry->source ); ?>
						<?php endif; ?>
					</td>
					<td class="column-primary">
						<strong class="wprc-log-location"><?php echo esc_html( $wprc_entry->location ); ?></strong>
						<?php if ( Problem_Log::SOURCE_DATABASE === $wprc_entry->source ) : ?>
							<p class="wprc-log-detail"><?php echo esc_html( $wprc_entry->message ); ?></p>
							<?php if ( '' !== $wprc_entry->sample ) : ?>
								<p class="wprc-log-detail"><code class="wprc-log-sample"><?php echo esc_html( $wprc_entry->sample ); ?></code></p>
							<?php endif; ?>
						<?php else : ?>
						<p class="wprc-log-detail">
							<?php
							printf(
								/* translators: 1: expected type (a PHP type name, don't translate it), 2: received type. */
								esc_html__( 'Expected %1$s, received %2$s', 'wp-rest-cache' ),
								'<span class="wprc-log-type">' . esc_html( $wprc_entry->expected ) . '</span>',
								'<span class="wprc-log-type">' . esc_html( $wprc_entry->received ) . '</span>'
							);
							?>
							<?php if ( '' !== $wprc_entry->sample ) : ?>
								<code class="wprc-log-sample"><?php echo esc_html( $wprc_entry->sample ); ?></code>
							<?php endif; ?>
						</p>
							<?php if ( '' !== $wprc_entry->message ) : ?>
							<p class="description"><?php echo esc_html( Log_Admin::describe_message( $wprc_entry->message ) ); ?></p>
						<?php endif; ?>
						<?php endif; ?>
					</td>
					<td class="column-caller">
						<?php if ( '' !== $wprc_entry->caller ) : ?>
							<span class="wprc-log-caller"><?php echo esc_html( $wprc_entry->caller ); ?></span>
						<?php else : ?>
							<span aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Unknown', 'wp-rest-cache' ); ?></span>
						<?php endif; ?>
					</td>
					<td class="column-count num"><?php echo esc_html( number_format_i18n( (int) $wprc_entry->count ) ); ?></td>
					<td class="column-seen">
						<time datetime="<?php echo esc_attr( gmdate( 'c', $wprc_last ) ); ?>" title="<?php echo esc_attr( wp_date( $wprc_datetime_format, $wprc_last ) ); ?>">
							<?php
							/* translators: %s: a time span, e.g. "3 hours". */
							echo esc_html( sprintf( __( '%s ago', 'wp-rest-cache' ), human_time_diff( $wprc_last ) ) );
							?>
						</time>
						<br>
						<span class="description">
							<?php
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'First: %s', 'wp-rest-cache' ), wp_date( $wprc_datetime_format, $wprc_first ) ) );
							?>
						</span>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2 class="wprc-log-legend-title"><?php esc_html_e( 'Sources', 'wp-rest-cache' ); ?></h2>
	<ul class="wprc-log-legend">
		<?php foreach ( $wprc_sources as $wprc_legend ) : ?>
			<li>
				<span class="dashicons <?php echo esc_attr( $wprc_legend['icon'] ); ?>" aria-hidden="true"></span>
				<strong><?php echo esc_html( $wprc_legend['label'] ); ?></strong>
				<span class="wprc-log-legend-help"><?php echo esc_html( $wprc_legend['help'] ); ?></span>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
