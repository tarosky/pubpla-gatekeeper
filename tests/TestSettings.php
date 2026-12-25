<?php
/**
 * Tests for settings.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Feature toggles and numbers.
 */
class TestSettings extends WP_UnitTestCase {

	/**
	 * Remove saved options and filters.
	 */
	public function tear_down() {
		foreach ( array_keys( PubPla_Gatekeeper_Settings::defaults() ) as $feature ) {
			delete_site_option( PubPla_Gatekeeper_Settings::option_name( $feature ) );
		}
		foreach ( array_keys( PubPla_Gatekeeper_Settings::numbers() ) as $key ) {
			delete_site_option( PubPla_Gatekeeper_Settings::number_option_name( $key ) );
		}
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_dormant_days' );
		parent::tear_down();
	}

	/**
	 * Post password handling is on by default.
	 */
	public function test_post_password_on_by_default() {
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
		$this->assertSame( 'default', PubPla_Gatekeeper_Settings::feature_source( 'post_password' ) );
	}

	/**
	 * Unknown features are off.
	 */
	public function test_unknown_feature_off() {
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'no_such_feature' ) );
	}

	/**
	 * Each feature has its own option.
	 */
	public function test_option_name() {
		$this->assertSame( 'pubpla_gatekeeper_feature_two_factor', PubPla_Gatekeeper_Settings::option_name( 'two_factor' ) );
		$this->assertSame( 'pubpla_gatekeeper_dormant_days', PubPla_Gatekeeper_Settings::number_option_name( 'dormant_days' ) );
	}

	/**
	 * The saved option overrides the default.
	 */
	public function test_saved_option_overrides_default() {
		update_site_option( 'pubpla_gatekeeper_feature_post_password', 0 );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
		$this->assertSame( 'saved', PubPla_Gatekeeper_Settings::feature_source( 'post_password' ) );

		update_site_option( 'pubpla_gatekeeper_feature_two_factor', 1 );
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'two_factor' ) );
	}

	/**
	 * WP-CLI saves values as strings, which are stored as 1 or 0.
	 *
	 * @dataProvider provider_stored_values
	 * @param mixed $stored   Value given to update_site_option().
	 * @param bool  $expected Whether the feature is on.
	 */
	public function test_stored_values( $stored, $expected ) {
		update_site_option( 'pubpla_gatekeeper_feature_post_password', $stored );
		$this->assertSame( $expected ? '1' : '0', (string) get_site_option( 'pubpla_gatekeeper_feature_post_password' ) );
		$this->assertSame( $expected, PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
	}

	/**
	 * Stored values.
	 *
	 * @return array
	 */
	public function provider_stored_values() {
		return array(
			'false'        => array( false, false ),
			'null'         => array( null, false ),
			'string false' => array( 'false', false ),
			'string 0'     => array( '0', false ),
			'int 0'        => array( 0, false ),
			'true'         => array( true, true ),
			'string true'  => array( 'true', true ),
			'string 1'     => array( '1', true ),
		);
	}

	/**
	 * The filter has the last word, so a site can differ from the network.
	 */
	public function test_filter_overrides() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
		$this->assertTrue( PubPla_Gatekeeper_Settings::feature_value( 'post_password' ) );
	}

	/**
	 * A constant in wp-config.php beats the saved option. Constants cannot be undefined,
	 * so this uses feature names that exist only in this test.
	 */
	public function test_constant_overrides_option() {
		define( 'PUBPLA_GATEKEEPER_FEATURE_PUBPLA_TEST_OFF', 'false' );
		define( 'PUBPLA_GATEKEEPER_FEATURE_PUBPLA_TEST_ON', true );
		update_site_option( 'pubpla_gatekeeper_feature_pubpla_test_off', 1 );
		update_site_option( 'pubpla_gatekeeper_feature_pubpla_test_on', 0 );
		$this->assertSame( 'PUBPLA_GATEKEEPER_FEATURE_POST_PASSWORD', PubPla_Gatekeeper_Settings::constant_name( 'post_password' ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'pubpla_test_off' ) );
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'pubpla_test_on' ) );
		$this->assertSame( 'constant', PubPla_Gatekeeper_Settings::feature_source( 'pubpla_test_on' ) );
		delete_site_option( 'pubpla_gatekeeper_feature_pubpla_test_off' );
		delete_site_option( 'pubpla_gatekeeper_feature_pubpla_test_on' );
	}

	/**
	 * Numbers use the default until saved, and the feature's filter still has the last word.
	 */
	public function test_number_saved_and_filtered() {
		$this->assertSame( 90, PubPla_Gatekeeper_Settings::number( 'dormant_days' ) );
		$this->assertSame( 90, PubPla_Gatekeeper_Dormant_Users::dormant_days() );

		update_site_option( 'pubpla_gatekeeper_dormant_days', '120' );
		$this->assertSame( 120, PubPla_Gatekeeper_Settings::number( 'dormant_days' ) );
		$this->assertSame( 120, PubPla_Gatekeeper_Dormant_Users::dormant_days() );

		add_filter(
			'pubpla_gatekeeper_dormant_days',
			function ( $days ) {
				$this->assertSame( 120, $days );
				return 30;
			}
		);
		$this->assertSame( 30, PubPla_Gatekeeper_Dormant_Users::dormant_days() );
	}

	/**
	 * Every number reaches the feature that uses it.
	 */
	public function test_numbers_reach_features() {
		$values = array(
			'two_factor_min_tier'              => array( 3, array( 'PubPla_Gatekeeper_Two_Factor', 'min_tier' ) ),
			'application_passwords_max_tier'   => array( -1, array( 'PubPla_Gatekeeper_Application_Passwords', 'max_tier' ) ),
			'application_password_expire_days' => array( 0, array( 'PubPla_Gatekeeper_Application_Password_Notices', 'expire_days' ) ),
			'dormant_min_tier'                 => array( 3, array( 'PubPla_Gatekeeper_Dormant_Users', 'min_tier' ) ),
			'dormant_days'                     => array( 60, array( 'PubPla_Gatekeeper_Dormant_Users', 'dormant_days' ) ),
			'dormant_warning_days'             => array( 7, array( 'PubPla_Gatekeeper_Dormant_Users', 'warning_days' ) ),
			'dormant_demote_days'              => array( 0, array( 'PubPla_Gatekeeper_Dormant_Users', 'demote_days' ) ),
		);
		$this->assertSameSets( array_keys( PubPla_Gatekeeper_Settings::numbers() ), array_keys( $values ) );
		foreach ( $values as $key => list( $value, $getter ) ) {
			update_site_option( PubPla_Gatekeeper_Settings::number_option_name( $key ), $value );
			$this->assertSame( $value, call_user_func( $getter ), $key );
		}
	}

	/**
	 * Saved numbers are clamped to the range, and invalid ones fall back to the default.
	 *
	 * @dataProvider provider_number_values
	 * @param string $key      Number.
	 * @param mixed  $value    Value given to update_site_option().
	 * @param int    $expected Stored value.
	 */
	public function test_sanitize_number( $key, $value, $expected ) {
		update_site_option( PubPla_Gatekeeper_Settings::number_option_name( $key ), $value );
		$this->assertSame( $expected, (int) get_site_option( PubPla_Gatekeeper_Settings::number_option_name( $key ) ) );
		$this->assertSame( $expected, PubPla_Gatekeeper_Settings::number( $key ) );
	}

	/**
	 * Number values.
	 *
	 * @return array
	 */
	public function provider_number_values() {
		return array(
			'below min'      => array( 'dormant_days', 1, 2 ),
			'string'         => array( 'dormant_days', ' 45 ', 45 ),
			'not a number'   => array( 'dormant_days', 'abc', 90 ),
			'empty'          => array( 'dormant_days', '', 90 ),
			'tier above max' => array( 'two_factor_min_tier', 9, 4 ),
			'tier below min' => array( 'application_passwords_max_tier', -5, -1 ),
			'zero allowed'   => array( 'dormant_demote_days', 0, 0 ),
		);
	}

	/**
	 * The settings screen saves every option: missing checkboxes are off.
	 */
	public function test_screen_save() {
		$input = array(
			'pubpla_gatekeeper_feature_dormant_users' => '1',
			'pubpla_gatekeeper_dormant_days'          => '120',
		);
		foreach ( array_keys( PubPla_Gatekeeper_Settings::numbers() ) as $key ) {
			$input += array( PubPla_Gatekeeper_Settings::number_option_name( $key ) => (string) PubPla_Gatekeeper_Settings::number( $key ) );
		}
		PubPla_Gatekeeper_Settings_Screen::save( $input );

		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'dormant_users' ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
		$this->assertSame( 'saved', PubPla_Gatekeeper_Settings::feature_source( 'post_password' ) );
		$this->assertSame( 120, PubPla_Gatekeeper_Settings::number( 'dormant_days' ) );
		$this->assertSame( 14, PubPla_Gatekeeper_Settings::number( 'dormant_warning_days' ) );
	}

	/**
	 * The network admin form saves the posted settings, and nothing else.
	 *
	 * @group ms-required
	 */
	public function test_save_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$saved   = array( $_POST, $_REQUEST );
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		$_POST    = wp_slash(
			array(
				'_wpnonce'                                => wp_create_nonce( PubPla_Gatekeeper_Settings::GROUP . '-options' ),
				'pubpla_gatekeeper_feature_dormant_users' => '1',
				'pubpla_gatekeeper_dormant_days'          => '120',
				'pubpla_gatekeeper_application_passwords_max_tier' => '-1',
				'pubpla_gatekeeper_two_factor_min_tier'   => array( '4' ),
				'pubpla_gatekeeper_other'                 => 'x',
			)
		);
		$_REQUEST = $_POST;
		$redirect = function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			PubPla_Gatekeeper_Settings_Screen::save_network();
			$this->fail( 'It did not redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'updated=true', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			list( $_POST, $_REQUEST ) = $saved;
		}
		$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'dormant_users' ) );
		$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) );
		$this->assertSame( 120, PubPla_Gatekeeper_Settings::number( 'dormant_days' ) );
		$this->assertSame( -1, PubPla_Gatekeeper_Settings::number( 'application_passwords_max_tier' ) );
		$this->assertSame( 2, PubPla_Gatekeeper_Settings::number( 'two_factor_min_tier' ) );
		$this->assertNull( get_site_option( 'pubpla_gatekeeper_other', null ) );
	}

	/**
	 * Features fixed by a constant are not saved, so the disabled checkbox (never sent)
	 * does not turn them off. Constants cannot be undefined; tests turn features on with
	 * the filter, which still wins, and the constant matches the default.
	 */
	public function test_screen_skips_fixed_features() {
		if ( ! defined( 'PUBPLA_GATEKEEPER_FEATURE_DISABLE_APPLICATION_PASSWORDS' ) ) {
			define( 'PUBPLA_GATEKEEPER_FEATURE_DISABLE_APPLICATION_PASSWORDS', false );
		}
		$option = 'pubpla_gatekeeper_feature_disable_application_passwords';
		$this->assertContains( $option, PubPla_Gatekeeper_Settings_Screen::fixed_options() );
		$this->assertNotContains( $option, PubPla_Gatekeeper_Settings_Screen::options() );

		PubPla_Gatekeeper_Settings_Screen::save( array() );
		$this->assertNull( get_site_option( $option, null ) );

		$allowed = PubPla_Gatekeeper_Settings_Screen::allowed_options(
			array(
				PubPla_Gatekeeper_Settings::GROUP => array( $option, 'pubpla_gatekeeper_feature_lockout' ),
				'general'                         => array( 'blogname' ),
			)
		);
		$this->assertSame( array( 'pubpla_gatekeeper_feature_lockout' ), $allowed[ PubPla_Gatekeeper_Settings::GROUP ] );
		$this->assertSame( array( 'blogname' ), $allowed['general'] );

		if ( ! is_multisite() ) {
			// As options.php builds the list: core adds the registered settings on the same filter
			// (admin-filters.php, loaded after plugins), and the fixed one must still be removed.
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			add_filter( 'allowed_options', 'option_update_filter' );
			$allowed = apply_filters( 'allowed_options', array() );
			remove_filter( 'allowed_options', 'option_update_filter' );
			$this->assertContains( 'pubpla_gatekeeper_feature_lockout', $allowed[ PubPla_Gatekeeper_Settings::GROUP ] );
			$this->assertNotContains( $option, $allowed[ PubPla_Gatekeeper_Settings::GROUP ] );
		}
	}

	/**
	 * The screen counts application password holders per tier, without integration accounts.
	 */
	public function test_holder_tiers() {
		$author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$integration = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( $author, $editor, $integration ) as $user_id ) {
			WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'test' ) );
		}
		PubPla_Gatekeeper_Application_Passwords::add_integration( $integration );
		$this->assertSame(
			array(
				PubPla_Gatekeeper_Tier::T1 => 1,
				PubPla_Gatekeeper_Tier::T2 => 1,
			),
			PubPla_Gatekeeper_Application_Password_Notices::holder_tiers()
		);

		ob_start();
		PubPla_Gatekeeper_Settings_Screen::render_status( 'application_passwords' );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'T1: 1, T2: 1', $html );
	}

	/**
	 * Every option the screen saves is registered with options.php's group, so single sites save them.
	 */
	public function test_registered_settings() {
		$registered = get_registered_settings();
		foreach ( PubPla_Gatekeeper_Settings_Screen::options() as $option ) {
			$this->assertArrayHasKey( $option, $registered );
			$this->assertSame( PubPla_Gatekeeper_Settings::GROUP, $registered[ $option ]['group'] );
		}
	}

	/**
	 * The screen renders every field with its current value.
	 */
	public function test_screen_renders() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		update_site_option( 'pubpla_gatekeeper_dormant_days', 120 );
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		PubPla_Gatekeeper_Settings_Screen::add_fields();
		ob_start();
		PubPla_Gatekeeper_Settings_Screen::render();
		$html = ob_get_clean();

		foreach ( PubPla_Gatekeeper_Settings_Screen::options() as $option ) {
			$this->assertStringContainsString( 'name="' . $option . '"', $html );
		}
		$this->assertMatchesRegularExpression( '/name="pubpla_gatekeeper_dormant_days" value="120"/', $html );
		$this->assertMatchesRegularExpression( '/name="pubpla_gatekeeper_feature_post_password" value="1"\s+checked/', $html );
		$this->assertStringContainsString( is_multisite() ? 'edit.php?action=' . PubPla_Gatekeeper_Settings_Screen::NETWORK_ACTION : 'options.php', $html );
	}

	/**
	 * The network admin form saves through its own handler: it checks the nonce and the capability,
	 * saves network-wide, and goes back to the screen.
	 *
	 * @group ms-required
	 */
	public function test_network_save() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$saved_post    = $_POST;
		$saved_request = $_REQUEST;
		$user_id       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$redirect = function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			$_POST    = array(
				'_wpnonce'                                => wp_create_nonce( PubPla_Gatekeeper_Settings::GROUP . '-options' ),
				'pubpla_gatekeeper_feature_dormant_users' => '1',
				'pubpla_gatekeeper_dormant_days'          => '45',
			);
			$_REQUEST = $_POST;

			// A site administrator who is not a super admin cannot save.
			try {
				do_action( 'network_admin_edit_' . PubPla_Gatekeeper_Settings_Screen::NETWORK_ACTION );
				$this->fail( 'Saved without the capability.' );
			} catch ( WPDieException $e ) {
				$this->assertNull( get_site_option( 'pubpla_gatekeeper_feature_dormant_users', null ) );
			}

			grant_super_admin( $user_id );
			try {
				do_action( 'network_admin_edit_' . PubPla_Gatekeeper_Settings_Screen::NETWORK_ACTION );
				$this->fail( 'No redirect.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( network_admin_url( 'settings.php?page=pubpla-gatekeeper&updated=true' ), $e->getMessage() );
			}
			$this->assertTrue( PubPla_Gatekeeper_Settings::is_enabled( 'dormant_users' ) );
			$this->assertFalse( PubPla_Gatekeeper_Settings::is_enabled( 'lockout' ) );
			$this->assertSame( 45, PubPla_Gatekeeper_Settings::number( 'dormant_days' ) );

			// A wrong nonce is refused.
			$_POST['_wpnonce']    = 'wrong';
			$_REQUEST['_wpnonce'] = 'wrong';
			$this->expectException( WPDieException::class );
			do_action( 'network_admin_edit_' . PubPla_Gatekeeper_Settings_Screen::NETWORK_ACTION );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			$_POST    = $saved_post;
			$_REQUEST = $saved_request;
			revoke_super_admin( $user_id );
		}
	}

	/**
	 * When disabled, the form keeps core's action and the route is not registered.
	 */
	public function test_post_password_disabled() {
		update_site_option( 'pubpla_gatekeeper_feature_post_password', 0 );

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
