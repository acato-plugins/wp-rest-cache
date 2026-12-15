<?php
/**
 * Tests for the admin side of the problem log: the Log tab, its settings, "Clear log" and the Site Health test.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * Tests for the Log_Admin class.
 */
class Test_Log_Admin extends Caching_Test_Case {

	/**
	 * The class under test.
	 *
	 * @var Log_Admin
	 */
	private $log_admin;

	/**
	 * Start with an empty log that is off.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;

		$this->log_admin = new Log_Admin();
		$wpdb->query( 'DELETE FROM `' . Problem_Log::get_table_name() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Problem_Log::ENABLED_OPTION );
		$this->set_private_property( Problem_Log::get_instance(), 'written', [] );
	}

	/**
	 * Clean up the request.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_GET['cleared'] );
		parent::tear_down();
	}

	/**
	 * Insert an entry seen a number of days ago.
	 *
	 * @param int $days_ago Days since it was last seen.
	 */
	private function insert_entry( $days_ago = 0 ) {
		global $wpdb;

		$seen = gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS );
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Problem_Log::get_table_name(),
			[
				'signature'  => md5( (string) $days_ago ),
				'source'     => Problem_Log::SOURCE_FILTER,
				'location'   => 'wp_rest_cache/timeout',
				'expected'   => 'int',
				'received'   => 'string',
				'sample'     => '<b>3600</b>',
				'message'    => 'Cast to int.',
				'caller'     => 'my_timeout()',
				'first_seen' => $seen,
				'last_seen'  => $seen,
			]
		);
	}

	/**
	 * Render the Log tab.
	 *
	 * @return string The HTML.
	 */
	private function render_tab() {
		ob_start();
		include dirname( __DIR__ ) . '/admin/partials/sub-log.php';

		return (string) ob_get_clean();
	}

	/**
	 * Make wp_safe_redirect() throw instead of exiting afterwards.
	 */
	private function throw_on_redirect() {
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( 'redirect:' . $location );
			}
		);
	}

	public function test_the_log_tab_is_added_with_its_template() {
		$panels = $this->log_admin->add_settings_panel( [] );

		$this->assertSame( 'Log', $panels['log']['label'] );
		$this->assertFileExists( $panels['log']['template'] );
	}

	public function test_the_settings_are_registered_with_the_settings_capability() {
		$this->log_admin->register_settings();
		$this->log_admin->register_hooks();

		$registered = get_registered_settings();
		$this->assertArrayHasKey( Problem_Log::ENABLED_OPTION, $registered );
		$this->assertArrayHasKey( Problem_Log::RETENTION_OPTION, $registered );
		$this->assertArrayHasKey( Problem_Log::FREQUENCY_OPTION, $registered );
		$this->assertSame( Log_Admin::SETTINGS_GROUP, $registered[ Problem_Log::ENABLED_OPTION ]['group'] );

		add_filter(
			'wp_rest_cache/settings_capability',
			function () {
				return 'edit_others_posts';
			}
		);
		$this->assertSame( 'edit_others_posts', apply_filters( 'option_page_capability_' . Log_Admin::SETTINGS_GROUP, 'manage_options' ) );
	}

	public function test_saving_the_switch_is_sanitized() {
		$this->assertSame( '1', Log_Admin::sanitize_enabled( '1' ) );
		$this->assertSame( '0', Log_Admin::sanitize_enabled( 'on' ) );
		$this->assertSame( '0', Log_Admin::sanitize_enabled( null ) );
	}

	public function test_the_tab_says_the_log_is_off_and_offers_the_switch() {
		$html = $this->render_tab();

		$this->assertStringContainsString( 'The log is off.', $html );
		$this->assertStringContainsString( 'name="' . Problem_Log::ENABLED_OPTION . '"', $html );
		$this->assertStringContainsString( 'Entries are kept for 30 days; older entries are removed every day around 03:00.', $html );
		$this->assertStringContainsString( 'No problems were logged.', $html );
	}

	public function test_the_tab_shows_entries_with_the_legend_and_clear_button() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		$this->insert_entry();

		$html = $this->render_tab();

		$this->assertStringNotContainsString( 'The log is off.', $html );
		$this->assertStringContainsString( 'wp_rest_cache/timeout', $html );
		$this->assertStringContainsString( 'my_timeout()', $html );
		$this->assertStringContainsString( '&lt;b&gt;3600&lt;/b&gt;', $html, 'Samples are escaped' );
		$this->assertStringContainsString( 'dashicons-filter', $html );
		$this->assertStringContainsString( '<span class="screen-reader-text">Filter</span>', $html );
		$this->assertStringContainsString( 'dashicons-database', $html, 'The legend lists every source' );
		$this->assertStringContainsString( 'value="' . Log_Admin::CLEAR_ACTION . '"', $html );
	}

	public function test_the_tab_states_the_chosen_retention_and_frequency() {
		update_option( Problem_Log::RETENTION_OPTION, 7 );
		update_option( Problem_Log::FREQUENCY_OPTION, 'monthly' );

		$this->assertStringContainsString( 'Entries are kept for 7 days; older entries are removed on the 1st of every month around 03:00.', $this->render_tab() );
	}

	public function test_clear_log_removes_the_entries_and_redirects() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->insert_entry();
		$_REQUEST['_wpnonce'] = wp_create_nonce( Log_Admin::CLEAR_ACTION );
		$this->throw_on_redirect();

		try {
			$this->log_admin->clear_log();
			$this->fail( 'Expected a redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'sub=log', $e->getMessage() );
			$this->assertStringContainsString( 'cleared=1', $e->getMessage() );
		}

		$this->assertSame( 0, Problem_Log::get_instance()->count_entries() );
	}

	public function test_clear_log_needs_the_settings_capability() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->insert_entry();
		$_REQUEST['_wpnonce'] = wp_create_nonce( Log_Admin::CLEAR_ACTION );

		$this->expectException( WPDieException::class );
		try {
			$this->log_admin->clear_log();
		} finally {
			$this->assertSame( 1, Problem_Log::get_instance()->count_entries() );
		}
	}

	public function test_clear_log_needs_a_nonce() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->insert_entry();

		$this->expectException( WPDieException::class );
		try {
			$this->log_admin->clear_log();
		} finally {
			$this->assertSame( 1, Problem_Log::get_instance()->count_entries() );
		}
	}

	public function test_site_health_says_the_log_is_off() {
		$result = $this->log_admin->site_health_test();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'The WP REST Cache problem log is off', $result['label'] );
	}

	public function test_site_health_is_good_without_recent_entries() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		$this->insert_entry( 8 );

		$result = $this->log_admin->site_health_test();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'WP REST Cache logged no problems in the last 7 days', $result['label'] );
	}

	public function test_site_health_warns_about_entries_of_the_last_7_days() {
		$this->insert_entry( 1 );

		$result = $this->log_admin->site_health_test();

		$this->assertSame( 'recommended', $result['status'], 'Also when the log was turned off since' );
		$this->assertSame( 'WP REST Cache logged 1 problem in the last 7 days', $result['label'] );
		$this->assertStringContainsString( 'sub=log', $result['actions'] );
	}

	public function test_the_site_health_test_is_registered() {
		$tests = $this->log_admin->add_site_health_test( [ 'direct' => [] ] );

		$this->assertSame( [ $this->log_admin, 'site_health_test' ], $tests['direct']['wp_rest_cache_log']['test'] );
	}
}
