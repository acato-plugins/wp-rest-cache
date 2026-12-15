<?php
/**
 * Multisite-only tests for Admin::add_network_plugin_settings_link — the link must go to the settings of the
 * main site, not to the settings of the site that happens to be current.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Admin\Admin;

/**
 * @covers \WP_Rest_Cache_Plugin\Admin\Admin::add_network_plugin_settings_link
 * @group multisite
 */
class Test_Admin_Network_Plugin_Settings_Link_Multisite extends Caching_Test_Case {

	/** @var Admin */
	private $admin;

	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite-only test — run via `composer test-multisite`.' );
		}
		parent::set_up();
		$this->admin = new Admin( 'wp-rest-cache', '2026.2.0' );
	}

	public function test_links_to_the_main_site_settings_when_another_site_is_current() {
		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );
		$result       = $this->admin->add_network_plugin_settings_link( [] );
		$sub_site_url = get_admin_url( $blog_id, 'options-general.php?page=wp-rest-cache' );
		restore_current_blog();

		$main_site_url = get_admin_url( get_main_site_id(), 'options-general.php?page=wp-rest-cache' );

		$this->assertNotSame( $main_site_url, $sub_site_url );
		$this->assertStringContainsString( esc_url( $main_site_url ), $result[0] );
		$this->assertStringNotContainsString( esc_url( $sub_site_url ), $result[0] );
	}
}
