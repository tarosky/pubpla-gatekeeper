<?php
/**
 * Tests for the plugin header.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Plugin header.
 */
class TestPluginHeader extends WP_UnitTestCase {

	/**
	 * The plugin can only be activated network-wide on multisite.
	 *
	 * Users and logins are shared across the network, so per-site activation would leave a bypass.
	 */
	public function test_network_only() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		// is_network_only_plugin() reads the same header, but resolves the file under WP_PLUGIN_DIR,
		// which is not where the plugin lives in CI.
		$data = get_plugin_data( PUBPLA_GATEKEEPER_PATH . 'pubpla-gatekeeper.php', false, false );
		$this->assertTrue( $data['Network'] );
	}
}
