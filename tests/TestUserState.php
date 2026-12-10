<?php
/**
 * Tests for user states.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * User states: lock, pending password change, and demotion.
 */
class TestUserState extends WP_UnitTestCase {

	/**
	 * Actions fired during the test.
	 *
	 * @var array<string, array>
	 */
	private $fired = array();

	/**
	 * Record state actions.
	 */
	public function set_up() {
		parent::set_up();
		$this->fired = array();
		foreach ( array( 'user_locked', 'user_unlocked', 'password_change_required', 'password_change_cleared', 'user_demoted', 'user_restored', 'demotion_discarded' ) as $name ) {
			add_action(
				'pubpla_gatekeeper_' . $name,
				function ( ...$args ) use ( $name ) {
					$this->fired[ $name ] = $args;
				},
				10,
				3
			);
		}
	}

	/**
	 * Lock and unlock, with actions.
	 */
	public function test_lock_and_unlock() {
		$user_id = self::factory()->user->create();
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user_id ) );

		$this->assertTrue( PubPla_Gatekeeper_User_State::lock( $user_id, PubPla_Gatekeeper_User_State::DORMANT, 'dormant_accounts' ) );
		$lock = PubPla_Gatekeeper_User_State::get_lock( $user_id );
		$this->assertSame( 'dormant', $lock['reason'] );
		$this->assertSame( 'dormant_accounts', $lock['source'] );
		$this->assertGreaterThan( 0, $lock['since'] );
		$this->assertSame( array( $user_id, $lock ), $this->fired['user_locked'] );

		$this->assertTrue( PubPla_Gatekeeper_User_State::unlock( $user_id ) );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user_id ) );
		$this->assertSame( array( $user_id, $lock ), $this->fired['user_unlocked'] );
		$this->assertFalse( PubPla_Gatekeeper_User_State::unlock( $user_id ), 'Nothing to unlock.' );
	}

	/**
	 * Invalid reasons and missing users are not locked.
	 */
	public function test_lock_rejects_invalid() {
		$user_id = self::factory()->user->create();
		$this->assertFalse( PubPla_Gatekeeper_User_State::lock( $user_id, 'banned' ) );
		$this->assertFalse( PubPla_Gatekeeper_User_State::lock( 999999 ) );
		$this->assertArrayNotHasKey( 'user_locked', $this->fired );
	}

	/**
	 * Locking ends the sessions the user is logged in with.
	 */
	public function test_lock_destroys_sessions() {
		$user_id  = self::factory()->user->create();
		$sessions = WP_Session_Tokens::get_instance( $user_id );
		$sessions->create( time() + HOUR_IN_SECONDS );
		$this->assertCount( 1, $sessions->get_all() );

		PubPla_Gatekeeper_User_State::lock( $user_id );
		$this->assertCount( 0, $sessions->get_all() );
	}

	/**
	 * The axes are independent: unlocking keeps a pending password change.
	 */
	public function test_axes_are_independent() {
		$user_id = self::factory()->user->create();
		PubPla_Gatekeeper_User_State::lock( $user_id );
		PubPla_Gatekeeper_User_State::require_password_change( $user_id, 'breached_password' );
		PubPla_Gatekeeper_User_State::unlock( $user_id );
		$this->assertTrue( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ) );
	}

	/**
	 * A pending password change is cleared by wp_set_password() (password reset, etc.).
	 */
	public function test_password_change_cleared_by_set_password() {
		$user_id = self::factory()->user->create();
		$this->assertTrue( PubPla_Gatekeeper_User_State::require_password_change( $user_id, 'breached_password' ) );
		$this->assertTrue( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ) );
		$this->assertSame( 'breached_password', $this->fired['password_change_required'][1]['source'] );

		wp_set_password( 'new-password', $user_id );
		$this->assertFalse( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ) );
		$this->assertSame( $user_id, $this->fired['password_change_cleared'][0] );
	}

	/**
	 * Rehashing the same password at login (WP 6.8+) is not a password change.
	 */
	public function test_rehash_keeps_password_change() {
		global $wpdb;
		$user_id = self::factory()->user->create( array( 'user_login' => 'rehash-user' ) );
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$old_hash = ( new PasswordHash( 8, true ) )->HashPassword( 'same-password' );
		$wpdb->update( $wpdb->users, array( 'user_pass' => $old_hash ), array( 'ID' => $user_id ) );
		clean_user_cache( $user_id );
		PubPla_Gatekeeper_User_State::require_password_change( $user_id );

		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'rehash-user', 'same-password' ) );
		if ( function_exists( 'wp_password_needs_rehash' ) ) {
			$this->assertNotSame( $old_hash, get_userdata( $user_id )->user_pass, 'Core rehashed the password.' );
		}
		$this->assertTrue( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ) );
	}

	/**
	 * A pending password change is cleared by wp_update_user() (profile screen), but not by other edits.
	 */
	public function test_password_change_cleared_by_profile_update() {
		$user_id = self::factory()->user->create();
		PubPla_Gatekeeper_User_State::require_password_change( $user_id );

		wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => 'Renamed',
			)
		);
		$this->assertTrue( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ), 'Other edits keep it.' );

		wp_update_user(
			array(
				'ID'        => $user_id,
				'user_pass' => 'another-password',
			)
		);
		$this->assertFalse( PubPla_Gatekeeper_User_State::needs_password_change( $user_id ) );
	}

	/**
	 * Demote and restore the original roles.
	 */
	public function test_demote_and_restore() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$user    = get_userdata( $user_id );
		$user->add_role( 'author' );

		$this->assertTrue( PubPla_Gatekeeper_User_State::demote( $user_id, 'subscriber', 'dormant_accounts' ) );
		$this->assertSame( array( 'subscriber' ), array_values( get_userdata( $user_id )->roles ) );
		$demotion = PubPla_Gatekeeper_User_State::get_demotion( $user_id );
		$this->assertSame( array( 'editor', 'author' ), $demotion['roles'] );
		$this->assertSame( array( $user_id, $demotion ), $this->fired['user_demoted'] );

		$this->assertFalse( PubPla_Gatekeeper_User_State::demote( $user_id, 'subscriber' ), 'The original roles are not overwritten.' );

		$this->assertTrue( PubPla_Gatekeeper_User_State::restore( $user_id ) );
		$this->assertSame( array( 'editor', 'author' ), array_values( get_userdata( $user_id )->roles ) );
		$this->assertNull( PubPla_Gatekeeper_User_State::get_demotion( $user_id ) );
		$this->assertSame( array( $user_id, $demotion ), $this->fired['user_restored'] );
	}

	/**
	 * Demote to no role, and restore.
	 */
	public function test_demote_to_no_role() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertTrue( PubPla_Gatekeeper_User_State::demote( $user_id, '' ) );
		$this->assertSame( array(), get_userdata( $user_id )->roles );
		$this->assertTrue( PubPla_Gatekeeper_User_State::restore( $user_id ) );
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $user_id )->roles ) );
	}

	/**
	 * If an admin changed the role after the demotion, restoring keeps the admin's choice.
	 */
	public function test_restore_respects_manual_change() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		PubPla_Gatekeeper_User_State::demote( $user_id );
		get_userdata( $user_id )->set_role( 'author' );

		$this->assertFalse( PubPla_Gatekeeper_User_State::restore( $user_id ) );
		$this->assertSame( array( 'author' ), array_values( get_userdata( $user_id )->roles ) );
		$this->assertNull( PubPla_Gatekeeper_User_State::get_demotion( $user_id ), 'The record is removed.' );
		$this->assertArrayNotHasKey( 'user_restored', $this->fired );
		$this->assertSame( array( 'author' ), $this->fired['demotion_discarded'][2], 'Discarding is audited too.' );
	}

	/**
	 * A failed write is not reported as a lock, and sessions are kept.
	 */
	public function test_lock_write_failure() {
		$user_id  = self::factory()->user->create();
		$sessions = WP_Session_Tokens::get_instance( $user_id );
		$sessions->create( time() + HOUR_IN_SECONDS );
		add_filter( 'update_user_metadata', array( $this, 'fail_lock_write' ), 10, 3 );
		$result = PubPla_Gatekeeper_User_State::lock( $user_id );
		remove_filter( 'update_user_metadata', array( $this, 'fail_lock_write' ), 10 );

		$this->assertFalse( $result );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user_id ) );
		$this->assertCount( 1, $sessions->get_all() );
		$this->assertArrayNotHasKey( 'user_locked', $this->fired );
	}

	/**
	 * A failed delete is not reported as an unlock.
	 */
	public function test_unlock_write_failure() {
		$user_id = self::factory()->user->create();
		PubPla_Gatekeeper_User_State::lock( $user_id );
		add_filter( 'delete_user_metadata', array( $this, 'fail_lock_write' ), 10, 3 );
		$result = PubPla_Gatekeeper_User_State::unlock( $user_id );
		remove_filter( 'delete_user_metadata', array( $this, 'fail_lock_write' ), 10 );

		$this->assertFalse( $result );
		$this->assertTrue( PubPla_Gatekeeper_User_State::is_locked( $user_id ) );
		$this->assertArrayNotHasKey( 'user_unlocked', $this->fired );
	}

	/**
	 * Make writes to the lock meta fail, as a database error would.
	 *
	 * @param mixed  $check    Short-circuit value.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	public function fail_lock_write( $check, $user_id, $meta_key ) {
		return PubPla_Gatekeeper_User_State::LOCK_META === $meta_key ? false : $check;
	}

	/**
	 * Unknown roles are rejected.
	 */
	public function test_demote_to_unknown_role() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( PubPla_Gatekeeper_User_State::demote( $user_id, 'no_such_role' ) );
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $user_id )->roles ) );
	}

	/**
	 * On multisite, demotion is per site; locks are network-wide.
	 */
	public function test_multisite_scope() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $user_id, 'administrator' );

		switch_to_blog( $site_id );
		PubPla_Gatekeeper_User_State::demote( $user_id );
		PubPla_Gatekeeper_User_State::lock( $user_id );
		$this->assertSame( array( 'subscriber' ), array_values( get_userdata( $user_id )->roles ) );
		restore_current_blog();

		$this->assertNull( PubPla_Gatekeeper_User_State::get_demotion( $user_id ), 'Not demoted on the main site.' );
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $user_id )->roles ) );
		$this->assertTrue( PubPla_Gatekeeper_User_State::is_locked( $user_id ), 'Locked everywhere.' );

		switch_to_blog( $site_id );
		$this->assertTrue( PubPla_Gatekeeper_User_State::restore( $user_id ) );
		$this->assertSame( array( 'administrator' ), array_values( get_userdata( $user_id )->roles ) );
		restore_current_blog();
	}

	/**
	 * On multisite, demoting on a site the user does not belong to would add them to it, so it is refused.
	 */
	public function test_multisite_demote_non_member() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$this->assertFalse( PubPla_Gatekeeper_User_State::demote( $user_id ) );
		$this->assertFalse( is_user_member_of_blog( $user_id ) );
		restore_current_blog();
	}
}
