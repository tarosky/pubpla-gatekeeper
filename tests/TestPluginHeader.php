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
		$this->assertTrue( is_network_only_plugin( plugin_basename( PUBPLA_GATEKEEPER_PATH . 'pubpla-gatekeeper.php' ) ) );
	}
}
