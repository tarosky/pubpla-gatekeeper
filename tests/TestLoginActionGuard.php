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
		unset( $_SERVER['QUERY_STRING'], $_POST['action'] );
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
	 * @param mixed|null $post_action POST action.
	 * @param bool       $expected    Whether it is rejected.
	 */
	public function test_is_ambiguous( $query, $post_action, $expected ) {
		$this->assertSame( $expected, PubPla_Gatekeeper_Login_Action_Guard::is_ambiguous( $query, $post_action ) );
	}

	/**
	 * Requests.
	 *
	 * @return array
	 */
	public function provider_requests() {
		return array(
			// Rejected: the bypasses.
			'POST overrides GET'          => array( 'action=postpass', 'login', true ),
			'duplicate in query'          => array( 'action=postpass&action=login', null, true ),
			'duplicate with leading space' => array( 'action=postpass&%20action=login', null, true ),
			'array in query'              => array( 'action[]=postpass', null, true ),
			'array in POST'               => array( 'action=postpass', array( 'login' ), true ),
			// Allowed: what core screens send.
			'login form'                  => array( '', null, false ),
			'login form with redirect'    => array( 'redirect_to=%2Fwp-admin%2F', null, false ),
			'post password form'          => array( 'action=postpass', null, false ),
			'same action in both'         => array( 'action=postpass', 'postpass', false ),
			'lost password'               => array( 'action=lostpassword', null, false ),
			'reset password link'         => array( 'login=admin&key=abc&action=rp', null, false ),
			'POST only'                   => array( '', 'login', false ),
			'similar key'                 => array( 'xaction=login&action=postpass', null, false ),
			'same action twice'           => array( 'action=postpass&action=postpass', null, false ),
		);
	}

	/**
	 * The guard dies with 400 on a mismatch.
	 */
	public function test_guard_dies() {
		$_SERVER['QUERY_STRING'] = 'action=postpass';
		$_POST['action']         = 'login';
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
		$_POST['action']         = wp_slash( 'postpass' );
		$guard                   = new PubPla_Gatekeeper_Login_Action_Guard();
		$guard->guard();
		$this->assertTrue( true );
	}
}
