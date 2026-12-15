<?php
/**
 * Tests for the problem log on a multisite: the network switch, who may change it, and a log per site.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Admin\Log_Admin;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * Tests for the problem log on a multisite.
 */
class Test_Problem_Log_Multisite extends WP_UnitTestCase {

	/**
	 * Start with the log off.
	 */
	public function set_up() {
		parent::set_up();
		delete_site_option( Problem_Log::ENABLED_OPTION );
		delete_site_option( Problem_Log::RETENTION_OPTION );
		delete_site_option( Problem_Log::FREQUENCY_OPTION );
	}

	/**
	 * Clean up the request.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_POST['enabled'], $_POST['retention'], $_POST['frequency'] );
		parent::tear_down();
	}

	/**
	 * Post the network settings form.
	 *
	 * @return void
	 */
	private function post_network_settings() {
		$_REQUEST['_wpnonce'] = wp_create_nonce( Log_Admin::NETWORK_ACTION );
		$_POST['enabled']     = '1';
		$_POST['retention']   = '14';
		$_POST['frequency']   = 'weekly';
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( 'redirect:' . $location );
			}
		);

		( new Log_Admin() )->save_network_settings();
	}

	public function test_a_super_admin_turns_the_log_on_for_the_network() {
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		try {
			$this->post_network_settings();
			$this->fail( 'Expected a redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'updated=true', $e->getMessage() );
		}

		$this->assertSame( '1', get_site_option( Problem_Log::ENABLED_OPTION ) );
		$this->assertSame( 14, get_site_option( Problem_Log::RETENTION_OPTION ) );
		$this->assertSame( 'weekly', get_site_option( Problem_Log::FREQUENCY_OPTION ) );
		$this->assertTrue( Problem_Log::get_instance()->is_enabled() );
	}

	public function test_a_site_admin_cannot_change_the_network_settings() {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );

		$this->expectException( WPDieException::class );
		try {
			$this->post_network_settings();
		} finally {
			$this->assertFalse( get_site_option( Problem_Log::ENABLED_OPTION ) );
		}
	}

	public function test_site_settings_are_not_registered_on_a_multisite() {
		( new Log_Admin() )->register_settings();

		$this->assertArrayNotHasKey( Problem_Log::ENABLED_OPTION, get_registered_settings() );
	}

	public function test_a_site_option_does_not_turn_the_log_on() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->assertFalse( Problem_Log::get_instance()->is_enabled() );
	}

	public function test_another_site_logs_in_its_own_table_once_the_log_is_on() {
		global $wpdb;
		update_site_option( Problem_Log::ENABLED_OPTION, '1' );
		$site_id = self::factory()->blog->create();
		$log     = Problem_Log::get_instance();
		$main    = Problem_Log::get_table_name();

		switch_to_blog( $site_id );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Problem_Log::get_table_sql( Problem_Log::get_table_name() ) );
		$log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'x' );
		$site_count = $log->count_entries();
		$site_table = Problem_Log::get_table_name();
		restore_current_blog();

		$this->assertNotSame( $main, $site_table );
		$this->assertSame( 1, $site_count );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . $main . '` WHERE `location` = %s', 'wp_rest_cache/timeout' ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_a_super_admin_can_change_the_network_settings_from_the_log_tab() {
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		ob_start();
		include dirname( __DIR__, 2 ) . '/admin/partials/sub-log.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'value="' . Log_Admin::NETWORK_ACTION . '"', $html );
		$this->assertStringContainsString( 'name="enabled"', $html );
		$this->assertStringNotContainsString( 'ask your network administrator', $html );
		$this->assertNotFalse( has_action( 'admin_post_' . Log_Admin::NETWORK_ACTION ), 'Saved through admin-post.php when the plugin is not network-activated' );
	}

	public function test_a_problem_is_logged_once_per_request_on_each_site() {
		update_site_option( Problem_Log::ENABLED_OPTION, '1' );
		$site_id = self::factory()->blog->create();
		$log     = Problem_Log::get_instance();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/per_site', 'int', 'x' );
		switch_to_blog( $site_id );
		dbDelta( Problem_Log::get_table_sql( Problem_Log::get_table_name() ) );
		$log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/per_site', 'int', 'x' );
		$site_count = $log->count_entries();
		restore_current_blog();

		$this->assertSame( 1, $site_count, 'The same problem in the same request is logged on the other site too' );
	}

	/**
	 * The plugin boots on every request, also for cached responses: watching the plugin's queries must not read the
	 * network option of the switch, which costs a query without a persistent object cache.
	 */
	public function test_watching_the_database_reads_no_network_option() {
		global $wpdb;

		$log = Problem_Log::get_instance();
		$this->set_private_property_of( $log, 'watching', false );
		update_site_option( Problem_Log::ENABLED_OPTION, '0' );
		wp_cache_delete( get_current_network_id() . ':' . Problem_Log::ENABLED_OPTION, 'site-options' );
		wp_cache_delete( get_current_network_id() . ':notoptions', 'site-options' );
		$before = $wpdb->num_queries;

		$log->watch_database();

		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * Set a private property.
	 *
	 * @param object $instance The object.
	 * @param string $property The property.
	 * @param mixed  $value    The value.
	 */
	private function set_private_property_of( $instance, $property, $value ) {
		$reflection = new ReflectionProperty( $instance, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( $instance, $value );
	}

	public function test_the_tab_points_site_admins_to_the_network_administrator() {
		ob_start();
		include dirname( __DIR__, 2 ) . '/admin/partials/sub-log.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'ask your network administrator', $html );
		$this->assertStringNotContainsString( 'name="' . Problem_Log::ENABLED_OPTION . '"', $html, 'No switch for site admins' );
	}
}
