<?php
/**
 * Tests for requiring two-factor authentication.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Privileged users must use two-factor authentication (Two Factor plugin).
 */
class TestTwoFactor extends WP_UnitTestCase {

	/**
	 * Saved superglobals.
	 *
	 * @var array
	 */
	private $saved;

	/**
	 * Skip without Two Factor.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! PubPla_Gatekeeper_Two_Factor::available() ) {
			$this->markTestSkipped( 'The Two Factor plugin is not loaded (it does not support this WordPress version).' );
		}
		$this->saved = array( $_COOKIE, $_SERVER );
		// The feature is off by default; turn it on for these tests.
		add_filter( 'pubpla_gatekeeper_feature_enabled', array( $this, 'enable_feature' ), 5, 2 );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( $location );
			}
		);
	}

	/**
	 * Restore state.
	 */
	public function tear_down() {
		if ( $this->saved ) {
			list( $_COOKIE, $_SERVER ) = $this->saved;
		}
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_two_factor_min_tier' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Turn the two_factor feature on.
	 *
	 * @param bool   $enabled Enabled.
	 * @param string $feature Feature.
	 * @return bool
	 */
	public function enable_feature( $enabled, $feature ) {
		return 'two_factor' === $feature ? true : $enabled;
	}

	/**
	 * Create a user with a role.
	 *
	 * @param string $role Role.
	 * @return WP_User
	 */
	private function user( $role ) {
		return self::factory()->user->create_and_get( array( 'role' => $role ) );
	}

	/**
	 * Log in as the user with a session, as the browser would.
	 *
	 * @param WP_User $user           User.
	 * @param bool    $two_factor_ok  Whether the session passed two-factor authentication.
	 */
	private function log_in( $user, $two_factor_ok ) {
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = $manager->create( time() + HOUR_IN_SECONDS );
		if ( $two_factor_ok ) {
			$session                     = $manager->get( $token );
			$session['two-factor-login'] = time();
			$manager->update( $token, $session );
		}
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		wp_set_current_user( $user->ID );
	}

	/**
	 * Where require_session() redirects, or '' if it does not.
	 *
	 * @return string
	 */
	private function redirect_of_admin() {
		try {
			PubPla_Gatekeeper_Two_Factor::require_session();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * Editors and above without two-factor get emailed codes.
	 */
	public function test_email_for_editor() {
		$editor = $this->user( 'editor' );
		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $editor ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $editor->ID ) );

		$admin = $this->user( 'administrator' );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $admin->ID ) );
	}

	/**
	 * Authors and below keep it optional.
	 */
	public function test_optional_for_author() {
		foreach ( array( 'author', 'contributor', 'subscriber' ) as $role ) {
			$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $this->user( $role )->ID ), $role );
		}
	}

	/**
	 * The minimum tier can be changed.
	 */
	public function test_min_tier() {
		add_filter( 'pubpla_gatekeeper_two_factor_min_tier', fn() => PubPla_Gatekeeper_Tier::T3 );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $this->user( 'editor' )->ID ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $this->user( 'administrator' )->ID ) );
	}

	/**
	 * Users who set up another method keep it.
	 */
	public function test_configured_method_kept() {
		$editor = $this->user( 'editor' );
		update_user_meta( $editor->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Totp' ) );
		update_user_meta( $editor->ID, Two_Factor_Totp::SECRET_META_KEY, Two_Factor_Totp::generate_key() );
		$this->assertSame( array( 'Two_Factor_Totp' ), array_values( Two_Factor_Core::get_enabled_providers_for_user( $editor ) ) );
	}

	/**
	 * Demoted users are no longer required (nothing is saved).
	 */
	public function test_role_change() {
		$editor = $this->user( 'editor' );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $editor->ID ) );
		$editor->set_role( 'author' );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $editor->ID ) );
		$this->assertSame( '', get_user_meta( $editor->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );
	}

	/**
	 * Nothing is required while the feature is off.
	 */
	public function test_disabled() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', fn( $enabled, $feature ) => 'two_factor' === $feature ? false : $enabled, 10, 2 );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $this->user( 'administrator' )->ID ) );
	}

	/**
	 * Without the email provider, nothing is forced and administrators are warned (single site).
	 */
	public function test_without_email_provider() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite, the email provider is forced for required users.' );
		}
		$remove = function ( $providers ) {
			unset( $providers['Two_Factor_Email'] );
			return $providers;
		};
		add_filter( 'two_factor_providers', $remove );
		$admin = $this->user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin->ID );
		}
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $admin->ID ) );

		wp_set_current_user( $admin->ID );
		ob_start();
		PubPla_Gatekeeper_Two_Factor::admin_notice();
		$this->assertStringContainsString( 'email provider', ob_get_clean() );

		remove_filter( 'two_factor_providers', $remove );
		ob_start();
		PubPla_Gatekeeper_Two_Factor::admin_notice();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * On multisite, a subsite that turned off email codes cannot drop two-factor for required users.
	 */
	public function test_subsite_without_email() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Totp' ) );
		$editor = $this->user( 'editor' );
		$this->assertArrayHasKey( 'Two_Factor_Email', Two_Factor_Core::get_supported_providers_for_user( $editor ) );
		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $editor ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $editor->ID ) );

		// Users who are not required follow the site setting.
		$this->assertArrayNotHasKey( 'Two_Factor_Email', Two_Factor_Core::get_supported_providers_for_user( $this->user( 'author' ) ) );
	}

	/**
	 * A session without two-factor is sent to Two Factor's revalidation.
	 */
	public function test_old_session_revalidates() {
		$_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php';
		$this->log_in( $this->user( 'administrator' ), false );
		$location = $this->redirect_of_admin();
		$this->assertStringContainsString( 'action=revalidate_2fa', $location );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( '/wp-admin/options-general.php' ), $location );

		$error = PubPla_Gatekeeper_Two_Factor::rest_authentication_errors( null );
		$this->assertWPError( $error );
		$this->assertSame( PubPla_Gatekeeper_Two_Factor::ERROR_REQUIRED, $error->get_error_code() );
		$this->assertSame( 401, $error->get_error_data()['status'] );
	}

	/**
	 * A session that passed two-factor goes through.
	 */
	public function test_two_factor_session_passes() {
		$this->log_in( $this->user( 'administrator' ), true );
		$this->assertSame( '', $this->redirect_of_admin() );
		$this->assertNull( PubPla_Gatekeeper_Two_Factor::rest_authentication_errors( null ) );
	}

	/**
	 * Users who are not required are not sent anywhere.
	 */
	public function test_author_session_passes() {
		$this->log_in( $this->user( 'author' ), false );
		$this->assertSame( '', $this->redirect_of_admin() );
		$this->assertNull( PubPla_Gatekeeper_Two_Factor::rest_authentication_errors( null ) );
	}

	/**
	 * A REST request whose cookie authentication succeeded is still checked.
	 */
	public function test_rest_after_cookie_check() {
		$this->log_in( $this->user( 'administrator' ), false );
		$this->assertWPError( PubPla_Gatekeeper_Two_Factor::rest_authentication_errors( true ) );

		$other = new WP_Error( 'other', 'Other.' );
		$this->assertSame( $other, PubPla_Gatekeeper_Two_Factor::rest_authentication_errors( $other ) );
	}

	/**
	 * A method that cannot be used (backup codes used up) does not count.
	 */
	public function test_unusable_method() {
		$editor = $this->user( 'editor' );
		update_user_meta( $editor->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Backup_Codes' ) );
		$this->assertContains( 'Two_Factor_Email', Two_Factor_Core::get_enabled_providers_for_user( $editor ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $editor->ID ) );
	}

	/**
	 * Exemptions from other plugins (trusted networks, for example) do not apply to required users.
	 */
	public function test_exemption_ignored() {
		add_filter( 'two_factor_is_required_for_user', '__return_false' );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $this->user( 'editor' )->ID ) );

		$author = $this->user( 'author' );
		update_user_meta( $author->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $author->ID ) );
		remove_filter( 'two_factor_is_required_for_user', '__return_false' );
	}

	/**
	 * Required users cannot use their normal password over the API, even if another plugin allows it.
	 */
	public function test_api_login() {
		add_filter( 'two_factor_user_api_login_enable', '__return_true' );
		$editor = $this->user( 'editor' );
		$author = $this->user( 'author' );
		$this->assertFalse( Two_Factor_Core::is_user_api_login_enabled( $editor->ID ) );
		$this->assertTrue( Two_Factor_Core::is_user_api_login_enabled( $author->ID ) );

		PubPla_Gatekeeper_Two_Factor::app_password_did_authenticate( $editor );
		$this->assertTrue( Two_Factor_Core::is_user_api_login_enabled( $editor->ID ) );

		// The next login attempt in the same request (XML-RPC system.multicall) starts over.
		PubPla_Gatekeeper_Two_Factor::start_attempt( null );
		$this->assertFalse( Two_Factor_Core::is_user_api_login_enabled( $editor->ID ) );
		remove_filter( 'two_factor_user_api_login_enable', '__return_true' );
	}

	/**
	 * The feature is off by default.
	 */
	public function test_off_by_default() {
		remove_filter( 'pubpla_gatekeeper_feature_enabled', array( $this, 'enable_feature' ), 5 );
		$this->assertFalse( PubPla_Gatekeeper_Two_Factor::enabled() );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $this->user( 'administrator' )->ID ) );
	}

	/**
	 * The default tier is T2.
	 */
	public function test_default_min_tier() {
		$this->assertSame( PubPla_Gatekeeper_Tier::T2, PubPla_Gatekeeper_Two_Factor::min_tier() );
	}
}
