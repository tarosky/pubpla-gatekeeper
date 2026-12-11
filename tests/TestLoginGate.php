<?php
/**
 * Tests for the login gate.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Locked users cannot log in.
 */
class TestLoginGate extends WP_UnitTestCase {

	/**
	 * Remove filters.
	 */
	public function tear_down() {
		remove_all_filters( 'pubpla_gatekeeper_authenticate' );
		remove_all_filters( 'application_password_is_api_request' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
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
				'user_login' => 'gate-user',
				'user_pass'  => 'correct-password',
			)
		);
	}

	/**
	 * Users who are not locked log in normally.
	 */
	public function test_normal_user_logs_in() {
		$user   = $this->user();
		$result = wp_authenticate( 'gate-user', 'correct-password' );
		$this->assertInstanceOf( WP_User::class, $result );
		$this->assertSame( $user->ID, $result->ID );
	}

	/**
	 * Locked and dormant users are rejected with the right password.
	 *
	 * @dataProvider provider_reasons
	 * @param string $reason Lock reason.
	 */
	public function test_locked_user_rejected( $reason ) {
		$user = $this->user();
		PubPla_Gatekeeper_User_State::lock( $user->ID, $reason );
		$result = wp_authenticate( 'gate-user', 'correct-password' );
		$this->assertWPError( $result );
		// Dormant users get their own message and a link by email (TestDormantUsers).
		$expected = PubPla_Gatekeeper_User_State::DORMANT === $reason ? PubPla_Gatekeeper_Dormant_Users::ERROR_DORMANT : 'pubpla_gatekeeper_locked';
		$this->assertSame( $expected, $result->get_error_code() );
	}

	/**
	 * Lock reasons.
	 *
	 * @return array
	 */
	public function provider_reasons() {
		return array(
			'locked'  => array( PubPla_Gatekeeper_User_State::LOCKED ),
			'dormant' => array( PubPla_Gatekeeper_User_State::DORMANT ),
		);
	}

	/**
	 * With a wrong password, core's error is returned, so the lock is not revealed.
	 */
	public function test_wrong_password_does_not_reveal_lock() {
		$user     = $this->user();
		$unlocked = wp_authenticate( 'gate-user', 'wrong-password' );
		PubPla_Gatekeeper_User_State::lock( $user->ID );
		$result = wp_authenticate( 'gate-user', 'wrong-password' );
		$this->assertWPError( $result );
		$this->assertEquals( $unlocked, $result );
	}

	/**
	 * Features can reject a login through the filter, after the password check.
	 */
	public function test_features_can_reject() {
		$this->user();
		$seen = null;
		add_filter(
			'pubpla_gatekeeper_authenticate',
			function ( $user ) use ( &$seen ) {
				$seen = $user;
				return new WP_Error( 'feature_said_no' );
			}
		);
		$result = wp_authenticate( 'gate-user', 'correct-password' );
		$this->assertSame( 'feature_said_no', $result->get_error_code() );
		$this->assertInstanceOf( WP_User::class, $seen );

		$seen = null;
		wp_authenticate( 'gate-user', 'wrong-password' );
		$this->assertNull( $seen, 'Failed logins are not passed to features.' );
	}

	/**
	 * Application passwords do not go through the authenticate filter on API requests, so they are blocked after the password matches.
	 */
	public function test_application_password_rejected() {
		$user = $this->user();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		list( $password ) = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'test' ) );

		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'gate-user', $password ) );

		PubPla_Gatekeeper_User_State::lock( $user->ID );
		$result = wp_authenticate_application_password( null, 'gate-user', $password );
		$this->assertWPError( $result );
		$this->assertSame( 'pubpla_gatekeeper_locked', $result->get_error_code() );

		// With a wrong application password, the error is the same as for users who are not locked.
		$result = wp_authenticate_application_password( null, 'gate-user', 'wrong-password' );
		$this->assertSame( 'incorrect_password', $result->get_error_code() );
	}
}
