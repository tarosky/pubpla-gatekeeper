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
	 * WP-CLI saves values as strings by default, which must still be read as booleans.
	 *
	 * @dataProvider provider_stored_values
	 * @param mixed $stored   Stored value.
	 * @param bool  $expected Whether the feature is on.
	 */
	public function test_stored_values( $stored, $expected ) {
		update_site_option( PubPla_Gatekeeper_Settings::OPTION, array( 'post_password' => $stored ) );
		$this->assertSame( $expected, PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * Stored values.
	 *
	 * @return array
	 */
	public function provider_stored_values() {
		return array(
			'false'          => array( false, false ),
			'string false'   => array( 'false', false ),
			'string 0'       => array( '0', false ),
			'int 0'          => array( 0, false ),
			'true'           => array( true, true ),
			'string true'    => array( 'true', true ),
			'string 1'       => array( '1', true ),
		);
	}

	/**
	 * The filter has the last word, so a site can differ from the network.
	 */
	public function test_filter_overrides() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * A constant in wp-config.php beats the saved option. Constants cannot be undefined,
	 * so this uses feature names that exist only in this test.
	 */
	public function test_constant_overrides_option() {
		define( 'PUBPLA_GATEKEEPER_FEATURE_PUBPLA_TEST_OFF', 'false' );
		define( 'PUBPLA_GATEKEEPER_FEATURE_PUBPLA_TEST_ON', true );
		update_site_option(
			PubPla_Gatekeeper_Settings::OPTION,
			array(
				'pubpla_test_off' => true,
				'pubpla_test_on'  => false,
			)
		);
		$this->assertSame( 'PUBPLA_GATEKEEPER_FEATURE_POST_PASSWORD', PubPla_Gatekeeper_Settings::constant_name( 'post_password' ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'pubpla_test_off' ) );
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'pubpla_test_on' ) );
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
		$this->assertStringNotContainsString( 'data-pubpla-gatekeeper', $form );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->assertArrayNotHasKey( '/pubpla-gatekeeper/v1/post-password/(?P<post_id>\d+)', $wp_rest_server->get_routes() );
		$wp_rest_server = null;
	}
}
