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
 *   the Log tab; on a multisite only a super admin (`manage_network_options`), for all sites at once, on a network
 *   admin settings page.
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
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'wp_rest_cache/settings_panels', [ $this, 'add_settings_panel' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ Problem_Log::get_instance(), 'schedule_cleanup' ] );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, [ __CLASS__, 'get_capability' ] );
		add_action( 'update_option_' . Problem_Log::FREQUENCY_OPTION, [ $this, 'frequency_updated' ] );
		add_action( 'add_option_' . Problem_Log::FREQUENCY_OPTION, [ $this, 'frequency_updated' ] );
		add_action( 'network_admin_menu', [ $this, 'add_network_page' ] );
		add_action( 'network_admin_edit_' . self::NETWORK_ACTION, [ $this, 'save_network_settings' ] );
		add_action( 'admin_post_' . self::CLEAR_ACTION, [ $this, 'clear_log' ] );
		add_filter( 'site_status_tests', [ $this, 'add_site_health_test' ] );
	}

	/**
	 * The capability needed to view and clear the log, and on a single site to change its settings.
	 *
	 * @return string The capability.
	 */
	public static function get_capability() {
		/** This filter is documented in admin/class-admin.php */
		return apply_filters( 'wp_rest_cache/settings_capability', 'administrator' );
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
	 * Reschedule the cleanup when its frequency changed.
	 *
	 * @return void
	 */
	public function frequency_updated() {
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
			__( 'WP REST Cache log', 'wp-rest-cache' ),
			__( 'WP REST Cache log', 'wp-rest-cache' ),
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
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-rest-cache' ) );
		}

		include __DIR__ . '/partials/network-log-settings.php';
	}

	/**
	 * Save the network settings of the log.
	 *
	 * @return void
	 */
	public function save_network_settings() {
		check_admin_referer( self::NETWORK_ACTION );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wp-rest-cache' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$enabled   = isset( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) : '0';
		$retention = isset( $_POST['retention'] ) ? sanitize_text_field( wp_unslash( $_POST['retention'] ) ) : '';
		$frequency = isset( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		Problem_Log::update_setting( Problem_Log::ENABLED_OPTION, self::sanitize_enabled( $enabled ) );
		Problem_Log::update_setting( Problem_Log::RETENTION_OPTION, Problem_Log::sanitize_retention( $retention ) );
		Problem_Log::update_setting( Problem_Log::FREQUENCY_OPTION, Problem_Log::sanitize_frequency( $frequency ) );

		// This site now; every other site on its next cleanup run or admin page load.
		Problem_Log::get_instance()->schedule_cleanup( true );

		wp_safe_redirect( add_query_arg( 'updated', 'true', self::get_network_page_url() ) );
		exit;
	}

	/**
	 * Clear the log of the current site ("Clear log" button).
	 *
	 * @return void
	 */
	public function clear_log() {
		check_admin_referer( self::CLEAR_ACTION );
		if ( ! current_user_can( self::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to clear the log.', 'wp-rest-cache' ), 403 );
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
	 * The Site Health test: a recommendation when problems were logged in the last 7 days.
	 *
	 * @return array<string,mixed> The test result.
	 */
	public function site_health_test() {
		$log    = Problem_Log::get_instance();
		$recent = $log->count_entries( 7 );
		$result = [
			'label'       => __( 'WP REST Cache logged no problems in the last 7 days', 'wp-rest-cache' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'WP REST Cache', 'wp-rest-cache' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'The problem log records wrong values from filters, settings and constants, wrong arguments to the plugin\'s methods and failing database queries.', 'wp-rest-cache' ) . '</p>',
			'actions'     => '',
			'test'        => 'wp_rest_cache_log',
		];

		if ( ! $log->is_enabled() && 0 === $recent ) {
			$result['label'] = __( 'The WP REST Cache problem log is off', 'wp-rest-cache' );

			return $result;
		}

		if ( $recent > 0 ) {
			$result['status'] = 'recommended';
			$result['label']  = sprintf(
				/* translators: %d: the number of distinct problems. */
				_n( 'WP REST Cache logged %d problem in the last 7 days', 'WP REST Cache logged %d problems in the last 7 days', $recent, 'wp-rest-cache' ),
				$recent
			);
			$result['description'] .= '<p>' . esc_html__( 'The plugin keeps working with a corrected or default value, but the code or setting that caused the problem should be fixed.', 'wp-rest-cache' ) . '</p>';
			$result['actions']      = sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( self::get_tab_url() ),
				esc_html__( 'View the log', 'wp-rest-cache' )
			);
		}

		return $result;
	}
}
