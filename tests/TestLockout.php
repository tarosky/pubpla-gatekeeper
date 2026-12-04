<?php
/**
 * Tests for the account lockout.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Failed logins are counted per account.
 */
class TestLockout extends WP_UnitTestCase {

	/**
	 * Remove filters.
	 */
	public function tear_down() {
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_lockout_threshold' );
		remove_all_filters( 'pubpla_gatekeeper_lockout_duration' );
		remove_all_actions( 'pubpla_gatekeeper_lockout_started' );
		remove_all_filters( 'application_password_is_api_request' );
		remove_all_filters( 'wp_is_application_passwords_available' );
		parent::tear_down();
	}

	/**
	 * Create a user with a known password.
	 *
	 * @return WP_User
	 */
	private function user() {
		return self::factory()->user->create_and_get(
			array(
				'user_login' => 'lockout-user',
				'user_email' => 'lockout@example.com',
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
	 * The lockout is on by default.
	 */
	public function test_enabled_by_default() {
		$this->assertTrue( PubPla_Gatekeeper_Lockout::enabled() );
	}

	/**
	 * After the threshold, the account is locked, whether the password is right or wrong.
	 */
	public function test_locks_after_threshold() {
		$this->user();
		$this->fail_login( 'lockout-user', 4 );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ), 'Below the threshold, the right password works.' );

		$this->fail_login( 'lockout-user', 5 );
		$right = wp_authenticate( 'lockout-user', 'correct-password' );
		$wrong = wp_authenticate( 'lockout-user', 'wrong-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $right->get_error_code() );
		$this->assertEquals( $right, $wrong, 'The right password must not be distinguishable.' );
	}

	/**
	 * A successful login resets the count.
	 */
	public function test_success_resets() {
		$user = $this->user();
		$this->fail_login( 'lockout-user', 4 );
		do_action( 'wp_login', $user->user_login, $user );
		$this->assertNull( PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );
		$this->fail_login( 'lockout-user', 4 );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );
	}

	/**
	 * Unknown usernames behave the same as existing ones.
	 */
	public function test_unknown_username_looks_the_same() {
		$this->user();
		$existing = wp_authenticate( 'lockout-user', 'wrong-password' );
		$unknown  = wp_authenticate( 'nobody-here', 'wrong-password' );
		$email    = wp_authenticate( 'nobody@example.com', 'wrong-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_INVALID, $existing->get_error_code() );
		$this->assertEquals( $existing, $unknown );
		$this->assertEquals( $existing, $email );

		$this->fail_login( 'lockout-user', 4 );
		$this->fail_login( 'nobody-here', 5 );
		$this->assertEquals(
			wp_authenticate( 'lockout-user', 'wrong-password' ),
			wp_authenticate( 'nobody-here', 'wrong-password' )
		);
	}

	/**
	 * The username and the email address count toward the same account.
	 */
	public function test_username_and_email_share_count() {
		$this->user();
		$this->fail_login( 'lockout-user', 3 );
		$this->fail_login( 'LOCKOUT@example.com', 2 );
		$result = wp_authenticate( 'lockout-user', 'correct-password' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $result->get_error_code() );
	}

	/**
	 * The lock ends after the duration since the last failure.
	 */
	public function test_lock_slides_and_expires() {
		$user = $this->user();
		$key  = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		$this->fail_login( 'lockout-user', 5 );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::is_locked_out( $key ) );
		$this->assertGreaterThan( 15 * MINUTE_IN_SECONDS - 5, PubPla_Gatekeeper_Lockout::remaining( $key ) );

		// The last failure was 16 minutes ago.
		set_site_transient( $key, array( 'count' => 5, 'last' => time() - 16 * MINUTE_IN_SECONDS ), HOUR_IN_SECONDS );
		$this->assertFalse( PubPla_Gatekeeper_Lockout::is_locked_out( $key ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );

		// An old record starts over instead of adding up.
		set_site_transient( $key, array( 'count' => 5, 'last' => time() - 16 * MINUTE_IN_SECONDS ), HOUR_IN_SECONDS );
		$this->fail_login( 'lockout-user', 1 );
		$this->assertSame( 1, PubPla_Gatekeeper_Lockout::get_record( $key )['count'] );
	}

	/**
	 * Failures while locked extend the lock.
	 */
	public function test_failures_while_locked_extend() {
		$user = $this->user();
		$key  = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		set_site_transient( $key, array( 'count' => 5, 'last' => time() - 14 * MINUTE_IN_SECONDS ), HOUR_IN_SECONDS );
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
		$key = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::is_locked_out( $key ) );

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
		$this->fail_login( 'lockout-user', 7 );
		$this->fail_login( 'nobody-here', 5 );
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
		$this->fail_login( 'lockout-user', 5 );
		$this->assertTrue( PubPla_Gatekeeper_Lockout::clear( $key ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'lockout-user', 'correct-password' ) );
	}

	/**
	 * When the feature is off, nothing is counted and core's errors are kept.
	 */
	public function test_disabled() {
		$user = $this->user();
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->fail_login( 'lockout-user', 10 );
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
		$this->assertSame( '', PubPla_Gatekeeper_Lockout::key( '  ' ) );
	}

	/**
	 * Application passwords are refused while locked, with the same error for right and wrong ones.
	 */
	public function test_application_password_while_locked() {
		$user = $this->user();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		list( $password ) = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'test' ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'lockout-user', $password ) );

		$this->fail_login( 'lockout-user', 5 );
		$right = wp_authenticate_application_password( null, 'lockout-user', $password );
		$wrong = wp_authenticate_application_password( null, 'lockout-user', 'wrong-password' );
		$this->assertWPError( $right );
		$this->assertEquals( $right, $wrong );
	}
}
