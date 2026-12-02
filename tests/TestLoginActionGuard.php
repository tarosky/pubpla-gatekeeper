<?php
/**
 * Tests for the wp-login.php action guard.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Requests where the web server and WordPress may see different actions are rejected.
 */
class TestLoginActionGuard extends WP_UnitTestCase {

	/**
	 * Restore superglobals.
	 */
	public function tear_down() {
		unset( $_SERVER['QUERY_STRING'], $_REQUEST['action'] );
		parent::tear_down();
	}

	/**
	 * The guard is hooked before login_form_{$action}.
	 */
	public function test_hooked_on_login_init() {
		$this->assertTrue( class_exists( 'PubPla_Gatekeeper_Login_Action_Guard' ) );
		$guard = new PubPla_Gatekeeper_Login_Action_Guard();
		$this->assertSame( 1, has_action( 'login_init', array( $guard, 'guard' ) ) );
	}

	/**
	 * Ambiguity check.
	 *
	 * @dataProvider provider_requests
	 * @param string     $query       Raw query string.
	 * @param mixed|null $request_action Action WordPress uses ($_REQUEST).
	 * @param bool       $expected       Whether it is rejected.
	 */
	public function test_is_ambiguous( $query, $request_action, $expected ) {
		$this->assertSame( $expected, PubPla_Gatekeeper_Login_Action_Guard::is_ambiguous( $query, $request_action ) );
	}

	/**
	 * Requests.
	 *
	 * @return array
	 */
	public function provider_requests() {
		return array(
			// Rejected: the bypasses. The second value is $_REQUEST['action'] as PHP built it.
			'POST overrides GET'           => array( 'action=postpass', 'login', true ),
			'duplicate in query'           => array( 'action=postpass&action=login', 'login', true ),
			'duplicate with leading space' => array( 'action=postpass&%20action=login', 'login', true ),
			'dropped by max_input_vars'    => array( 'a=1&action=postpass', null, true ),
			'array in query'               => array( 'action[]=postpass', array( 'postpass' ), true ),
			'array in POST'                => array( 'action=postpass', array( 'login' ), true ),
			// Allowed: what core screens send.
			'login form'                   => array( '', null, false ),
			'login form with redirect'     => array( 'redirect_to=%2Fwp-admin%2F', null, false ),
			'post password form'           => array( 'action=postpass', 'postpass', false ),
			'lost password'                => array( 'action=lostpassword', 'lostpassword', false ),
			'reset password link'          => array( 'login=admin&key=abc&action=rp', 'rp', false ),
			'POST only'                    => array( '', 'login', false ),
			'similar key'                  => array( 'xaction=login&action=postpass', 'postpass', false ),
			'same action twice'            => array( 'action=postpass&action=postpass', 'postpass', false ),
		);
	}

	/**
	 * The guard dies with 400 on a mismatch.
	 */
	public function test_guard_dies() {
		$_SERVER['QUERY_STRING'] = 'action=postpass';
		$_REQUEST['action']      = 'login';
		$guard                   = new PubPla_Gatekeeper_Login_Action_Guard();
		try {
			$guard->guard();
			$this->fail( 'wp_die() was not called.' );
		} catch ( WPDieException $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}
	}

	/**
	 * The guard does nothing on a normal request.
	 */
	public function test_guard_passes() {
		$_SERVER['QUERY_STRING'] = 'action=postpass';
		$_REQUEST['action']      = wp_slash( 'postpass' );
		$guard                   = new PubPla_Gatekeeper_Login_Action_Guard();
		$guard->guard();
		$this->assertTrue( true );
	}
}
