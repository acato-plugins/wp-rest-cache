<?php
/**
 * The admin side of the problem log: the Log tab, its settings, the network settings page and the Site Health test.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Admin
 */

namespace WP_Rest_Cache_Plugin\Admin;

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * The admin side of the problem log.
 *
 * Who may do what:
 * - Viewing and clearing the log of a site: the settings capability (`wp_rest_cache/settings_capability`).
 * - Turning the log on and off, the retention and the cleanup frequency: on a single site the settings capability, in
 *   the Log tab; on a multisite only a super admin (`manage_network_options`), for all sites at once, on the network
 *   settings page or in the Log tab of any site (the network page only exists when the plugin is network-activated).
 */
class Log_Admin {

	/**
	 * The settings group of the log settings on a single site.
	 *
	 * @var string
	 */
	const SETTINGS_GROUP = 'wp-rest-cache-log';

	/**
	 * The slug of the network admin settings page.
	 *
	 * @var string
	 */
	const NETWORK_PAGE = 'wp-rest-cache-log';

	/**
	 * The action of the network settings form and its nonce.
	 *
	 * @var string
	 */
	const NETWORK_ACTION = 'wp_rest_cache_log_settings';

	/**
	 * The admin-post action of the "Clear log" button and its nonce.
	 *
	 * @var string
	 */
	const CLEAR_ACTION = 'wp_rest_cache_clear_log';

	/**
	 * The number of entries per page in the Log tab.
	 *
	 * @var int
	 */
	const PER_PAGE = 50;

	/**
	 * The number of days Site Health looks back.
	 *
	 * @var int
	 */
	const SITE_HEALTH_DAYS = 7;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'wp_rest_cache/settings_panels', [ $this, 'add_settings_panel' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'maybe_schedule_cleanup' ] );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, [ __CLASS__, 'get_capability' ] );
		add_action( 'update_option_' . Problem_Log::FREQUENCY_OPTION, [ $this, 'reschedule_cleanup' ] );
		add_action( 'add_option_' . Problem_Log::FREQUENCY_OPTION, [ $this, 'reschedule_cleanup' ] );
		add_action( 'network_admin_menu', [ $this, 'add_network_page' ] );
		add_action( 'network_admin_edit_' . self::NETWORK_ACTION, [ $this, 'save_network_settings' ] );
		add_action( 'admin_post_' . self::NETWORK_ACTION, [ $this, 'save_network_settings' ] );
		add_action( 'admin_post_' . self::CLEAR_ACTION, [ $this, 'clear_log' ] );
		add_filter( 'site_status_tests', [ $this, 'add_site_health_test' ] );
	}

	/**
	 * The capability needed to view and clear the log, and on a single site to change its settings.
	 *
	 * @return string The capability.
	 */
	public static function get_capability() {
		return Admin::get_settings_capability();
	}

	/**
	 * Get the URL of the Log tab.
	 *
	 * @param array<string,string|int> $args Extra query arguments.
	 *
	 * @return string The URL.
	 */
	public static function get_tab_url( $args = [] ) {
		return add_query_arg(
			array_merge(
				[
					'page' => 'wp-rest-cache',
					'sub'  => 'log',
				],
				$args
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Get the URL of the network settings page.
	 *
	 * @return string The URL.
	 */
	public static function get_network_page_url() {
		return network_admin_url( 'settings.php?page=' . self::NETWORK_PAGE );
	}

	/**
	 * What the log records, shared by the Log tab and Site Health.
	 *
	 * @return string The description.
	 */
	public static function get_description() {
		return __( 'The problem log records wrong values the plugin receives: from filters, from settings and constants, and as arguments to its methods, plus failing database queries. The plugin keeps working with a corrected or default value; the log shows what should be fixed.', 'wp-rest-cache' );
	}

	/**
	 * The sources of problems, with their icon, label and explanation, for the legend and the filters of the Log tab.
	 *
	 * @return array<string,array<string,string>> The sources, keyed by the SOURCE_* constants of Problem_Log.
	 */
	public static function get_sources() {
		return [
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
	}

	/**
	 * The labels of the cleanup frequencies, for the settings field.
	 *
	 * @return array<string,string> The labels, keyed by frequency.
	 */
	public static function get_frequency_labels() {
		return [
			'daily'   => __( 'Daily', 'wp-rest-cache' ),
			'weekly'  => __( 'Weekly (Sunday)', 'wp-rest-cache' ),
			'monthly' => __( 'Monthly (the 1st)', 'wp-rest-cache' ),
		];
	}

	/**
	 * Format the cleanup time (HH:MM, site time) in the site's time format.
	 *
	 * @param string $time The time, HH:MM.
	 *
	 * @return string The formatted time.
	 */
	public static function format_time( $time ) {
		$moment = \DateTimeImmutable::createFromFormat( '!H:i', $time, wp_timezone() );

		return $moment ? wp_date( (string) get_option( 'time_format' ), $moment->getTimestamp() ) : $time;
	}

	/**
	 * The sentence that says how long entries are kept and when they are removed.
	 *
	 * @param int    $retention The number of days.
	 * @param string $frequency The cleanup frequency.
	 * @param string $time      The cleanup time, HH:MM.
	 *
	 * @return string The sentence.
	 */
	public static function get_cleanup_text( $retention, $frequency, $time ) {
		switch ( $frequency ) {
			case 'weekly':
				/* translators: 1: number of days, 2: a time of day. */
				$text = _n( 'Entries are kept for %1$d day; older entries are removed every Sunday at %2$s.', 'Entries are kept for %1$d days; older entries are removed every Sunday at %2$s.', $retention, 'wp-rest-cache' );
				break;
			case 'monthly':
				/* translators: 1: number of days, 2: a time of day. */
				$text = _n( 'Entries are kept for %1$d day; older entries are removed on the 1st of every month at %2$s.', 'Entries are kept for %1$d days; older entries are removed on the 1st of every month at %2$s.', $retention, 'wp-rest-cache' );
				break;
			default:
				/* translators: 1: number of days, 2: a time of day. */
				$text = _n( 'Entries are kept for %1$d day; older entries are removed every day at %2$s.', 'Entries are kept for %1$d days; older entries are removed every day at %2$s.', $retention, 'wp-rest-cache' );
		}

		return sprintf( $text, $retention, self::format_time( $time ) );
	}

	/**
	 * The text of an entry's message: a RESULT_* code translated, any other text (e.g. a database error) as is.
	 *
	 * @param string $message The stored message.
	 *
	 * @return string The text to show.
	 */
	public static function describe_message( $message ) {
		$texts = [
			Problem_Log::RESULT_CAST    => __( 'Converted to the expected type.', 'wp-rest-cache' ),
			Problem_Log::RESULT_DEFAULT => __( 'The default value was used.', 'wp-rest-cache' ),
			Problem_Log::RESULT_SKIPPED => __( 'The call was skipped.', 'wp-rest-cache' ),
		];

		return $texts[ $message ] ?? $message;
	}

	/**
	 * Display the retention and cleanup frequency fields (rows of a form table).
	 *
	 * @param int                  $retention The number of days.
	 * @param string               $frequency The cleanup frequency.
	 * @param array<string,string> $names     The field names: `retention` and `frequency`.
	 *
	 * @return void
	 */
	public static function render_retention_fields( $retention, $frequency, $names ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Used by the included template.
		include __DIR__ . '/partials/log-retention-fields.php';
	}

	/**
	 * Add the Log tab to the settings page.
	 *
	 * @param array<string,array<string,mixed>> $panels The settings panels.
	 *
	 * @return array<string,array<string,mixed>> The settings panels.
	 */
	public function add_settings_panel( $panels ) {
		$panels['log'] = [
			'label'    => __( 'Log', 'wp-rest-cache' ),
			'position' => 40,
			'template' => __DIR__ . '/partials/sub-log.php',
		];

		return $panels;
	}

	/**
	 * Register the log settings of a single site. On a multisite they are network settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		if ( is_multisite() ) {
			return;
		}

		register_setting(
			self::SETTINGS_GROUP,
			Problem_Log::ENABLED_OPTION,
			[
				'type'              => 'string',
				'sanitize_callback' => [ __CLASS__, 'sanitize_enabled' ],
			]
		);
		register_setting(
			self::SETTINGS_GROUP,
			Problem_Log::RETENTION_OPTION,
			[
				'type'              => 'integer',
				'sanitize_callback' => [ Problem_Log::class, 'sanitize_retention' ],
			]
		);
		register_setting(
			self::SETTINGS_GROUP,
			Problem_Log::FREQUENCY_OPTION,
			[
				'type'              => 'string',
				'sanitize_callback' => [ Problem_Log::class, 'sanitize_frequency' ],
			]
		);
	}

	/**
	 * Sanitize the on/off switch.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string '1' when on, '0' when off.
	 */
	public static function sanitize_enabled( $value ) {
		return '1' === (string) $value ? '1' : '0';
	}

	/**
	 * Make sure the cleanup is scheduled while the log is on. When it is off, a remaining event keeps itself going
	 * until no entries are left.
	 *
	 * @return void
	 */
	public function maybe_schedule_cleanup() {
		$log = Problem_Log::get_instance();
		if ( $log->is_enabled() ) {
			$log->schedule_cleanup();
		}
	}

	/**
	 * Reschedule the cleanup after its frequency changed.
	 *
	 * @return void
	 */
	public function reschedule_cleanup() {
		Problem_Log::get_instance()->schedule_cleanup( true );
	}

	/**
	 * Add the network settings page of the log.
	 *
	 * @return void
	 */
	public function add_network_page() {
		add_submenu_page(
			'settings.php',
			__( 'WP REST Cache problem log', 'wp-rest-cache' ),
			__( 'WP REST Cache problem log', 'wp-rest-cache' ),
			'manage_network_options',
			self::NETWORK_PAGE,
			[ $this, 'render_network_page' ]
		);
	}

	/**
	 * Display the network settings page of the log.
	 *
	 * @return void
	 */
	public function render_network_page() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-rest-cache' ), 403 );
		}

		include __DIR__ . '/partials/network-log-settings.php';
	}

	/**
	 * Save the network settings of the log, from the network settings page or from the Log tab of a site.
	 *
	 * @return void
	 */
	public function save_network_settings() {
		check_admin_referer( self::NETWORK_ACTION );
		if ( ! is_multisite() || ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-rest-cache' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$enabled   = isset( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) : '0';
		$retention = isset( $_POST['retention'] ) ? sanitize_text_field( wp_unslash( $_POST['retention'] ) ) : '';
		$frequency = isset( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		Problem_Log::update_setting( Problem_Log::ENABLED_OPTION, self::sanitize_enabled( $enabled ) );
		Problem_Log::update_setting( Problem_Log::RETENTION_OPTION, Problem_Log::sanitize_retention( $retention ) );
		Problem_Log::update_setting( Problem_Log::FREQUENCY_OPTION, Problem_Log::sanitize_frequency( $frequency ) );

		// The site the form was sent from now; every other site on its next cleanup run or admin page load.
		$this->reschedule_cleanup();

		$fallback = is_network_admin() ? self::get_network_page_url() : self::get_tab_url();
		wp_safe_redirect( add_query_arg( 'updated', 'true', wp_get_referer() ? wp_get_referer() : $fallback ) );
		exit;
	}

	/**
	 * Clear the log of the current site ("Clear log" button).
	 *
	 * @return void
	 */
	public function clear_log() {
		check_admin_referer( self::CLEAR_ACTION );
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- The settings capability (wp_rest_cache/settings_capability), 'administrator' by default.
		if ( ! current_user_can( self::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-rest-cache' ), 403 );
		}

		Problem_Log::get_instance()->clear();

		wp_safe_redirect( self::get_tab_url( [ 'cleared' => 1 ] ) );
		exit;
	}

	/**
	 * Add the Site Health test.
	 *
	 * @param array<string,array<string,mixed>> $tests The Site Health tests.
	 *
	 * @return array<string,array<string,mixed>> The Site Health tests.
	 */
	public function add_site_health_test( $tests ) {
		$tests['direct']['wp_rest_cache_log'] = [
			'label' => __( 'WP REST Cache problem log', 'wp-rest-cache' ),
			'test'  => [ $this, 'site_health_test' ],
		];

		return $tests;
	}

	/**
	 * The Site Health test: a recommendation when problems were logged in the last SITE_HEALTH_DAYS days.
	 *
	 * @return array<string,mixed> The test result.
	 */
	public function site_health_test() {
		$log     = Problem_Log::get_instance();
		$enabled = $log->is_enabled();
		$recent  = $log->count_entries( self::SITE_HEALTH_DAYS );
		$result  = [
			'label'       => sprintf(
				/* translators: %d: number of days. */
				_n( 'WP REST Cache logged no problems in the last %d day', 'WP REST Cache logged no problems in the last %d days', self::SITE_HEALTH_DAYS, 'wp-rest-cache' ),
				self::SITE_HEALTH_DAYS
			),
			'status'      => 'good',
			'badge'       => [
				'label' => 'WP REST Cache',
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html( self::get_description() ) . '</p>',
			'actions'     => '',
			'test'        => 'wp_rest_cache_log',
		];

		if ( ! $enabled && 0 === $recent ) {
			$result['label'] = __( 'The WP REST Cache problem log is off', 'wp-rest-cache' );

			return $result;
		}

		if ( $recent > 0 ) {
			$result['status'] = 'recommended';
			$result['label']  = sprintf(
				/* translators: 1: number of distinct problems, 2: number of days. */
				_n( 'WP REST Cache logged %1$d problem in the last %2$d days', 'WP REST Cache logged %1$d problems in the last %2$d days', $recent, 'wp-rest-cache' ),
				$recent,
				self::SITE_HEALTH_DAYS
			);
			$result['description'] .= '<p>' . esc_html__( 'The plugin keeps working with a corrected or default value, but the code or setting that caused the problem should be fixed.', 'wp-rest-cache' ) . '</p>';
			if ( ! $enabled ) {
				$result['description'] .= '<p>' . esc_html__( 'The log has been turned off since, so new problems are not recorded.', 'wp-rest-cache' ) . '</p>';
			}
			$result['actions'] = sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( self::get_tab_url() ),
				esc_html__( 'View the log', 'wp-rest-cache' )
			);
		}

		return $result;
	}
}
