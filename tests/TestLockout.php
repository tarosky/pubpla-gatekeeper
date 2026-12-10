<?php
/**
 * Tests for the account lockout and the login errors.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Failed logins are counted per account.
 */
class TestLockout extends WP_UnitTestCase {

	/**
	 * Saved $_SERVER.
	 *
	 * @var array
	 */
	private $server;

	/**
	 * Save globals.
	 */
	public function set_up() {
		parent::set_up();
		$this->server = $_SERVER;
	}

	/**
	 * Remove filters and restore globals.
	 */
	public function tear_down() {
		global $wp_rest_application_password_status;
		$_SERVER                             = $this->server;
		$wp_rest_application_password_status = null;
		$refused                             = new ReflectionProperty( PubPla_Gatekeeper_Lockout::class, 'refused_app_password' );
		$refused->setAccessible( true );
		$refused->setValue( null, false );
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_lockout_threshold' );
		remove_all_filters( 'pubpla_gatekeeper_lockout_duration' );
		remove_all_actions( 'pubpla_gatekeeper_lockout_started' );
		remove_all_filters( 'check_password' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		remove_filter( 'application_password_is_api_request', '__return_true' );
		parent::tear_down();
	}

	/**
	 * Create a user with a known password.
	 *
	 * @param string $login Login.
	 * @param string $email Email.
	 * @return WP_User
	 */
	private function user( $login = 'lockout-user', $email = 'lockout@example.com' ) {
		return self::factory()->user->create_and_get(
			array(
				'user_login' => $login,
				'user_email' => $email,
				'user_pass'  => 'correct-password',
			)
		);
	}

	/**
	 * Fail to log in.
	 *
	 * @param string $username Username.
	 * @param int    $times    How many times.
	 */
	private function fail_login( $username, $times ) {
		for ( $i = 0; $i < $times; $i++ ) {
			wp_authenticate( $username, 'wrong-password' );
		}
	}

	/**
	 * Fail as many times as the threshold, which locks the account.
	 *
	 * @param string $username Username or email.
	 */
	private function lock_out( $username ) {
		$this->fail_login( $username, PubPla_Gatekeeper_Lockout::threshold() );
	}

	/**
	 * Fail one time fewer than the threshold.
	 *
	 * @param string $username Username or email.
	 */
	private function almost_lock_out( $username ) {
		$this->fail_login( $username, PubPla_Gatekeeper_Lockout::threshold() - 1 );
	}

	/**
	 * Count password hash checks.
	 *
	 * @return callable Returns the count since the last call.
	 */
	private function count_hash_checks() {
		$count = 0;
		add_filter(
			'check_password',
			function ( $check ) use ( &$count ) {
				++$count;
				return $check;
			}
		);
		return function () use ( &$count ) {
			$current = $count;
			$count   = 0;
			return $current;
		};
	}

	/**
	 * Enable application passwords for API requests.
	 *
	 * @param WP_User $user User.
	 * @return string The application password.
	 */
	private function app_password( $user ) {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		list( $password ) = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'test' ) );
		return $password;
	}

	/**
	 * The lockout is on by default.
	 */
	public function test_enabled_by_default() {
		$this->assertTrue( PubPla_Gatekeeper_Lockout::enabled() );
		$this->assertSame( 10, PubPla_Gatekeeper_Lockout::threshold() );
	}

	/**
	 * The lockout message tells how long to wait, with a plural form.
	 */
	public function test_locked_message() {
		$this->assertStringContainsString( 'try again in 15 minutes', PubPla_Gatekeeper_Lockout::locked_error()->get_error_message() );
		add_filter(
			'pubpla_gatekeeper_lockout_duration',
			function () {
				return MINUTE_IN_SECONDS;
			}
		);
		$this->assertStringContainsString( 'try again in 1 minute.', PubPla_Gatekeeper_Lockout::locked_error()->get_error_message() );
	}

	/**
	 * After the threshold, the account is locked, whether the password is right or wrong.
	 */
	public function test_locks_after_threshold() {
		$this->user();
		$this->almost_lock_out( 'lockout-user' );
		$this->assertSame( PubPla_Gatekeeper_Login_Errors::ERROR_INVALID, wp_authenticate( 'lockout-user', 'wrong-password' )->get_error_code() );
		$right = wp_authenticate( 'lockout-user', 'correct-password' );
		$wrong = wp_authenticate( 'lockout-user', 'wrong-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $right->get_error_code() );
		$this->assertEquals( $right, $wrong, 'The right password must not be distinguishable.' );
	}

	/**
	 * While locked, the password is not checked, so a right password causes no side effects such as a rehash.
	 */
	public function test_locked_password_is_not_checked() {
		global $wpdb;
		$user = $this->user();
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$old_hash = ( new PasswordHash( 8, true ) )->HashPassword( 'correct-password' );
		$wpdb->update( $wpdb->users, array( 'user_pass' => $old_hash ), array( 'ID' => $user->ID ) );
		clean_user_cache( $user->ID );

		$this->lock_out( 'lockout-user' );
		$checks = $this->count_hash_checks();
		wp_authenticate( 'lockout-user', 'correct-password' );
		wp_authenticate( 'lockout@example.com', 'correct-password' );
		$this->assertSame( 0, $checks() );
		$this->assertSame( $old_hash, get_userdata( $user->ID )->user_pass );
	}

	/**
	 * A successful login with a password resets the count.
	 */
	public function test_success_resets() {
		$user = $this->user();
		$this->almost_lock_out( 'lockout-user' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );
		$this->assertNull( PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );
	}

	/**
	 * A sign-in with a cookie only (no username) does not reset the count.
	 */
	public function test_cookie_sign_in_keeps_count() {
		$user = $this->user();
		$this->lock_out( 'lockout-user' );
		$this->assertSame( $user, PubPla_Gatekeeper_Lockout::authenticate( $user, '' ) );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::is_locked_out( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );
	}

	/**
	 * Unknown usernames behave the same as existing ones, including the cost of the hash check.
	 */
	public function test_unknown_username_looks_the_same() {
		$this->user();
		$checks   = $this->count_hash_checks();
		$existing = wp_authenticate( 'lockout-user', 'wrong-password' );
		$this->assertSame( 1, $checks() );
		$unknown = wp_authenticate( 'nobody-here', 'wrong-password' );
		$this->assertSame( 1, $checks(), 'A dummy hash is checked for unknown usernames.' );
		$email = wp_authenticate( 'nobody@example.com', 'wrong-password' );
		$this->assertSame( 1, $checks() );
		$this->assertSame( PubPla_Gatekeeper_Login_Errors::ERROR_INVALID, $existing->get_error_code() );
		$this->assertEquals( $existing, $unknown );
		$this->assertEquals( $existing, $email );

		$this->almost_lock_out( 'lockout-user' );
		$this->lock_out( 'nobody-here' );
		$checks();
		$this->assertEquals(
			wp_authenticate( 'lockout-user', 'wrong-password' ),
			wp_authenticate( 'nobody-here', 'wrong-password' )
		);
		$this->assertSame( 0, $checks(), 'Locked logins check no hash.' );
	}

	/**
	 * The dummy hash uses core's current method.
	 */
	public function test_dummy_hash() {
		$hash = PubPla_Gatekeeper_Login_Errors::dummy_hash();
		$this->assertNotEmpty( $hash );
		$this->assertSame( $hash, PubPla_Gatekeeper_Login_Errors::dummy_hash(), 'It is saved.' );
		if ( function_exists( 'wp_password_needs_rehash' ) ) {
			$this->assertFalse( wp_password_needs_rehash( $hash ) );
			update_site_option( PubPla_Gatekeeper_Login_Errors::DUMMY_HASH_OPTION, '$P$Bold.hash.from.phpass.0000000' );
			$this->assertNotSame( '$P$Bold.hash.from.phpass.0000000', PubPla_Gatekeeper_Login_Errors::dummy_hash(), 'An old method is replaced.' );
		}
	}

	/**
	 * The username and the email address count toward the same account.
	 */
	public function test_username_and_email_share_count() {
		$this->user();
		$this->fail_login( 'lockout-user', PubPla_Gatekeeper_Lockout::threshold() - 2 );
		$this->fail_login( 'LOCKOUT@example.com', 2 );
		$result = wp_authenticate( 'lockout-user', 'correct-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $result->get_error_code() );
	}

	/**
	 * When a username is another user's email address, core tries both, so both are counted and checked.
	 */
	public function test_username_colliding_with_email() {
		$owner = $this->user( 'owner', 'shared@example.com' );
		$other = $this->user( 'shared@example.com', 'other@example.com' );
		$this->assertSame(
			array( PubPla_Gatekeeper_Lockout::user_key( $other->ID ), PubPla_Gatekeeper_Lockout::user_key( $owner->ID ) ),
			PubPla_Gatekeeper_Lockout::keys( 'shared@example.com' )
		);

		$this->lock_out( 'owner' );
		$result = wp_authenticate( 'shared@example.com', 'correct-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $result->get_error_code(), 'The locked owner cannot log in by the email.' );
	}

	/**
	 * The lock ends after the duration since the last failure.
	 */
	public function test_lock_slides_and_expires() {
		$user = $this->user();
		$key  = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		$this->lock_out( 'lockout-user' );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::is_locked_out( $key ) );
		$this->assertGreaterThan( 15 * MINUTE_IN_SECONDS - 5, PubPla_Gatekeeper_Lockout::remaining( $key ) );

		// The last failure was 16 minutes ago.
		$old = array(
			'count' => PubPla_Gatekeeper_Lockout::threshold(),
			'last'  => time() - 16 * MINUTE_IN_SECONDS,
		);
		set_site_transient( $key, $old, HOUR_IN_SECONDS );
		$this->assertFalse( PubPla_Gatekeeper_Lockout::is_locked_out( $key ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );

		// An old record starts over instead of adding up.
		set_site_transient( $key, $old, HOUR_IN_SECONDS );
		$this->fail_login( 'lockout-user', 1 );
		$this->assertSame( 1, PubPla_Gatekeeper_Lockout::get_record( $key )['count'] );
	}

	/**
	 * Failures while locked extend the lock.
	 */
	public function test_failures_while_locked_extend() {
		$user = $this->user();
		$key  = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		set_site_transient(
			$key,
			array(
				'count' => PubPla_Gatekeeper_Lockout::threshold(),
				'last'  => time() - 14 * MINUTE_IN_SECONDS,
			),
			HOUR_IN_SECONDS
		);
		$this->assertLessThanOrEqual( MINUTE_IN_SECONDS, PubPla_Gatekeeper_Lockout::remaining( $key ) );
		$this->fail_login( 'lockout-user', 1 );
		$this->assertGreaterThan( 14 * MINUTE_IN_SECONDS, PubPla_Gatekeeper_Lockout::remaining( $key ) );
	}

	/**
	 * The threshold and the duration can be filtered.
	 */
	public function test_filters() {
		$user = $this->user();
		add_filter(
			'pubpla_gatekeeper_lockout_threshold',
			function () {
				return 2;
			}
		);
		$this->fail_login( 'lockout-user', 2 );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::is_locked_out( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );

		add_filter(
			'pubpla_gatekeeper_lockout_duration',
			function () {
				return 0;
			}
		);
		$this->assertSame( 1, PubPla_Gatekeeper_Lockout::duration(), 'The duration is at least one second.' );
	}

	/**
	 * The started action fires once per lock, with 0 for unknown users.
	 */
	public function test_started_action() {
		$user  = $this->user();
		$calls = array();
		add_action(
			'pubpla_gatekeeper_lockout_started',
			function ( $user_id, $username ) use ( &$calls ) {
				$calls[] = array( $user_id, $username );
			},
			10,
			2
		);
		$this->fail_login( 'lockout-user', PubPla_Gatekeeper_Lockout::threshold() + 2 );
		$this->lock_out( 'nobody-here' );
		$this->assertSame(
			array(
				array( $user->ID, 'lockout-user' ),
				array( 0, 'nobody-here' ),
			),
			$calls
		);
	}

	/**
	 * Clearing removes the lock and reports whether there was a record.
	 */
	public function test_clear() {
		$user = $this->user();
		$key  = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		$this->assertFalse( PubPla_Gatekeeper_Lockout::clear( $key ) );
		$this->lock_out( 'lockout-user' );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::clear( $key ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );
	}

	/**
	 * When the feature is off, nothing is counted and core's errors are kept.
	 */
	public function test_disabled() {
		$user = $this->user();
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->fail_login( 'lockout-user', PubPla_Gatekeeper_Lockout::threshold() * 2 );
		$this->assertNull( PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );
		$this->assertSame( 'incorrect_password', wp_authenticate( 'lockout-user', 'wrong-password' )->get_error_code() );
		$this->assertSame( 'invalid_username', wp_authenticate( 'nobody-here', 'wrong-password' )->get_error_code() );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );
	}

	/**
	 * Empty usernames (cookie checks) are left to core and not counted.
	 */
	public function test_empty_username_ignored() {
		$this->assertSame( 'empty_username', wp_authenticate( '', 'wrong-password' )->get_error_code() );
		$this->assertSame( array(), PubPla_Gatekeeper_Lockout::keys( '  ' ) );
	}

	/**
	 * Application passwords are refused while locked, with the same error for right and wrong ones.
	 */
	public function test_application_password_while_locked() {
		$user     = $this->user();
		$password = $this->app_password( $user );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'lockout-user', $password ) );

		$this->lock_out( 'lockout-user' );
		$right = wp_authenticate_application_password( null, 'lockout-user', $password );
		$wrong = wp_authenticate_application_password( null, 'lockout-user', 'wrong-password' );
		$this->assertWPError( $right );
		$this->assertEquals( $right, $wrong );
	}

	/**
	 * Outside authentication (the profile screen, the REST API for managing them),
	 * application passwords stay available, so a leaked one can be revoked.
	 */
	public function test_application_passwords_manageable_while_locked() {
		$user = $this->user();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->lock_out( 'lockout-user' );
		$this->assertTrue( wp_is_application_passwords_available_for_user( $user ) );
	}

	/**
	 * REST API errors for application passwords do not tell whether the user exists or is locked.
	 */
	public function test_rest_errors_are_the_same() {
		$user     = $this->user();
		$password = $this->app_password( $user );

		$rest_error = function ( $login, $pass ) {
			global $wp_rest_application_password_status;
			$wp_rest_application_password_status = null;
			$_SERVER['PHP_AUTH_USER']            = $login;
			$_SERVER['PHP_AUTH_PW']              = $pass;
			wp_validate_application_password( false );
			return apply_filters( 'rest_authentication_errors', null );
		};

		$wrong   = $rest_error( 'lockout-user', 'wrong-password' );
		$unknown = $rest_error( 'nobody-here', 'wrong-password' );
		$this->assertSame( PubPla_Gatekeeper_Login_Errors::ERROR_INVALID, $wrong->get_error_code() );
		$this->assertSame( 401, $wrong->get_error_data()['status'] );
		$this->assertEquals( $wrong, $unknown );

		$this->lock_out( 'lockout-user' );
		$this->assertEquals( $wrong, $rest_error( 'lockout-user', $password ), 'A lock is not revealed.' );
	}
}
