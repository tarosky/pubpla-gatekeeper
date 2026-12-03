<?php
/**
 * Tests for feature toggles.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Feature toggles.
 */
class TestSettings extends WP_UnitTestCase {

	/**
	 * Remove the saved option.
	 */
	public function tear_down() {
		delete_site_option( PubPla_Gatekeeper_Settings::OPTION );
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		parent::tear_down();
	}

	/**
	 * Post password handling is on by default.
	 */
	public function test_post_password_on_by_default() {
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * Unknown features are off.
	 */
	public function test_unknown_feature_off() {
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'no_such_feature' ) );
	}

	/**
	 * The saved option overrides the default.
	 */
	public function test_saved_option_overrides_default() {
		update_site_option( PubPla_Gatekeeper_Settings::OPTION, array( 'post_password' => false ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * WP-CLI saves "0" as a string, which must still mean off.
	 */
	public function test_string_zero_is_off() {
		update_site_option( PubPla_Gatekeeper_Settings::OPTION, array( 'post_password' => '0' ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * The filter has the last word, so a site can differ from the network.
	 */
	public function test_filter_overrides() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * When disabled, the form keeps core's action and the route is not registered.
	 */
	public function test_post_password_disabled() {
		update_site_option( PubPla_Gatekeeper_Settings::OPTION, array( 'post_password' => false ) );

		$post_id = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		$form    = get_the_password_form( $post_id );
		$this->assertStringContainsString( 'wp-login.php?action=postpass', $form );
		$this->assertStringNotContainsString( 'pubpla-gatekeeper/v1', $form );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->assertArrayNotHasKey( '/pubpla-gatekeeper/v1/post-password/(?P<post_id>\d+)', $wp_rest_server->get_routes() );
		$wp_rest_server = null;
	}
}
