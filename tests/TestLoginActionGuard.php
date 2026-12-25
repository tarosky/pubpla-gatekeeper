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
	 * Sanitizing the input does not hide a mismatch.
	 *
	 * @dataProvider provider_crafted
	 * @param string $query          Raw query string.
	 * @param mixed  $request_action $_REQUEST['action'], or null when PHP dropped it.
	 */
	public function test_guard_rejects_crafted_input( $query, $request_action ) {
		$_SERVER['QUERY_STRING'] = wp_slash( $query );
		if ( null !== $request_action ) {
			$_REQUEST['action'] = wp_slash( $request_action );
		}
		$this->expectException( WPDieException::class );
		( new PubPla_Gatekeeper_Login_Action_Guard() )->guard();
	}

	/**
	 * Crafted requests.
	 *
	 * @return array
	 */
	public function provider_crafted() {
		return array(
			'hidden in a tag'         => array( 'x=<&action=postpass&y=>', 'login' ),
			'encoded key'             => array( 'action=postpass&%61ction=login', 'login' ),
			'encoded value'           => array( 'action=postpass&action=%6Cogin', 'login' ),
			'key cut by NUL'          => array( 'action=postpass&action%00x=login', 'login' ),
			'protocol in the query'   => array( 'x=javascript:1&action=postpass', 'login' ),
			'tag in POST'             => array( 'action=postpass', '<b>postpass' ),
			'octet in POST'           => array( 'action=postpass', 'postpass%20' ),
			'line break in POST'      => array( 'action=postpass', "postpass\n" ),
			'backslash in POST'       => array( 'action=postpass', 'post\\pass' ),
			'line break in the query' => array( 'action=postpass%0A', "postpass\n" ),
			'line break, then login'  => array( 'action=postpass%0A&action=login', 'login' ),
			'line break, then POST'   => array( 'action=postpass%0A&action=postpass', 'login' ),
			'array in POST'           => array( 'action=postpass', array( 'postpass' ) ),
			'dropped by PHP'          => array( 'a=1&action=postpass', null ),
		);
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
