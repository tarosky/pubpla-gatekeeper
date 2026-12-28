<?php
/**
 * Tests for dormant users.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Privileged accounts not used for a long time are warned, paused, and demoted.
 */
class TestDormantUsers extends WP_UnitTestCase {

	/**
	 * Saved $_POST.
	 *
	 * @var array
	 */
	private $post;

	/**
	 * Turn the feature on and reset the mailer.
	 */
	public function set_up() {
		parent::set_up();
		$this->post = $_POST;
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		reset_phpmailer_instance();
		add_filter( 'pubpla_gatekeeper_feature_enabled', array( $this, 'enable_feature' ), 5, 2 );
		// Core supports application passwords only on HTTPS or local environments (not in CI).
		add_filter( 'wp_is_application_passwords_available', '__return_true', 5 );
		add_filter(
			'wp_mail_from',
			function () {
				return 'wordpress@example.com';
			}
		);
		// Count from now, as if the feature had just been turned on.
		update_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION, time() );
	}

	/**
	 * Restore globals and filters.
	 */
	public function tear_down() {
		$_POST = $this->post;
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true', 5 );
		remove_all_filters( 'pubpla_gatekeeper_dormant_min_tier' );
		remove_all_filters( 'pubpla_gatekeeper_dormant_demote_days' );
		remove_all_filters( 'pubpla_gatekeeper_dormant_days' );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Turn the feature on.
	 *
	 * @param bool   $enabled Enabled.
	 * @param string $feature Feature.
	 * @return bool
	 */
	public function enable_feature( $enabled, $feature ) {
		return PubPla_Gatekeeper_Dormant_Users::FEATURE === $feature ? true : $enabled;
	}

	/**
	 * Create a user with a known password.
	 *
	 * @param string $role Role.
	 * @return WP_User
	 */
	private function user( $role = 'editor' ) {
		return self::factory()->user->create_and_get(
			array(
				'user_login' => 'dormant-' . $role,
				'user_email' => 'dormant-' . $role . '@example.com',
				'user_pass'  => 'correct-password',
				'role'       => $role,
			)
		);
	}

	/**
	 * Days from now.
	 *
	 * @param int $days Days.
	 * @return int
	 */
	private function days( $days ) {
		return time() + $days * DAY_IN_SECONDS;
	}

	/**
	 * State of a user.
	 *
	 * @param WP_User $user User.
	 * @param int     $now  Time.
	 * @return string
	 */
	private function state( $user, $now ) {
		return PubPla_Gatekeeper_Dormant_Users::evaluate( $user, $now )['state'];
	}

	/**
	 * Events of a user in a check.
	 *
	 * @param WP_User $user User.
	 * @param int     $now  Time.
	 * @return string[]
	 */
	private function run_for( $user, $now ) {
		$events = array();
		foreach ( PubPla_Gatekeeper_Dormant_Sweep::run( $now ) as $event ) {
			if ( $event['user_id'] === $user->ID ) {
				$events[] = $event['event'];
			}
		}
		return $events;
	}

	/**
	 * Sent mails to an address.
	 *
	 * @param string $to Address.
	 * @return array
	 */
	private function mails_to( $to ) {
		return array_values(
			array_filter(
				tests_retrieve_phpmailer_instance()->mock_sent,
				function ( $mail ) use ( $to ) {
					return $mail['to'][0][0] === $to;
				}
			)
		);
	}

	/**
	 * Summaries sent to the administrator.
	 *
	 * @return array
	 */
	private function digests() {
		return array_values(
			array_filter(
				tests_retrieve_phpmailer_instance()->mock_sent,
				function ( $mail ) {
					return false !== strpos( $mail['subject'], 'Accounts not used for a long time' );
				}
			)
		);
	}

	/**
	 * Set when an application password was last used.
	 *
	 * Core's update_application_password() changes only the name.
	 *
	 * @param int $user_id   User ID.
	 * @param int $last_used Time.
	 */
	private function set_last_used( $user_id, $last_used ) {
		$items = WP_Application_Passwords::get_user_application_passwords( $user_id );
		foreach ( $items as &$item ) {
			$item['last_used'] = $last_used;
		}
		update_user_meta( $user_id, WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, $items );
	}

	/**
	 * Off by default; nothing happens while it is off.
	 */
	public function test_off_by_default() {
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		$this->assertFalse( PubPla_Gatekeeper_Dormant_Users::enabled() );
		$this->user();
		$this->assertSame( array(), PubPla_Gatekeeper_Dormant_Sweep::run( $this->days( 365 ) ) );
	}

	/**
	 * A user goes from active to warned, paused, and demoted. A warning comes first.
	 */
	public function test_stages() {
		$user = $this->user();
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ACTIVE, $this->state( $user, $this->days( 75 ) ) );

		// 76 days: 14 days before 90.
		$this->assertSame( array( 'warned' ), $this->run_for( $user, $this->days( 76 ) ) );
		$this->assertCount( 1, $this->mails_to( $user->user_email ) );
		$this->assertStringContainsString( wp_login_url(), $this->mails_to( $user->user_email )[0]['body'] );
		$this->assertCount( 1, $this->digests(), 'The administrator gets a summary.' );
		$this->assertStringContainsString( $user->user_login, $this->digests()[0]['body'] );
		$this->assertSame( array(), $this->run_for( $user, $this->days( 80 ) ), 'Warned once.' );

		$this->assertSame( array( 'locked' ), $this->run_for( $user, $this->days( 90 ) ) );
		$lock = PubPla_Gatekeeper_User_State::get_lock( $user->ID );
		$this->assertSame( PubPla_Gatekeeper_User_State::DORMANT, $lock['reason'] );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DORMANT, $this->state( $user, $this->days( 1 ) ) );

		// Demotion counts from the lock (set at the real time).
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DORMANT, $this->state( $user, $this->days( 89 ) ) );
		$this->assertSame( array( 'demoted' ), $this->run_for( $user, $this->days( 91 ) ) );
		$user = get_userdata( $user->ID );
		$this->assertSame( array(), $user->roles );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DEMOTED, $this->state( $user, $this->days( 200 ) ) );
	}

	/**
	 * Long-inactive users are warned before they are paused, even when the feature was just turned on.
	 */
	public function test_warning_before_lock() {
		$user = $this->user();
		update_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Users::ACTIVE_META, $this->days( -400 ) );
		update_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION, $this->days( -400 ) );
		wp_update_user(
			array(
				'ID'              => $user->ID,
				'user_registered' => gmdate( 'Y-m-d H:i:s', $this->days( -500 ) ),
			)
		);
		$user = get_userdata( $user->ID );
		$this->assertSame( array( 'warned' ), $this->run_for( $user, time() ) );
		$this->assertSame( array(), $this->run_for( $user, $this->days( 13 ) ) );
		$this->assertSame( array( 'locked' ), $this->run_for( $user, $this->days( 14 ) ) );
	}

	/**
	 * Activity resets the count, and a warning given before it no longer counts.
	 */
	public function test_activity() {
		$user = $this->user();
		$this->run_for( $user, $this->days( 80 ) );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::WARNED, $this->state( $user, $this->days( 85 ) ) );

		do_action( 'auth_cookie_valid', array(), $user );
		$active = PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID );
		$this->assertGreaterThanOrEqual( time() - 1, $active );
		$this->assertSame( '', get_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Users::WARNED_META, true ) );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ACTIVE, $this->state( $user, $this->days( 75 ) ) );

		// Written at most once a day.
		update_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Users::ACTIVE_META, $active - 3600 );
		do_action( 'auth_cookie_valid', array(), $user );
		$this->assertSame( $active - 3600, PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID ) );

		// Not recorded while the feature is off.
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		update_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Users::ACTIVE_META, 1 );
		do_action( 'auth_cookie_valid', array(), $user );
		$this->assertSame( 1, PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID ) );
	}

	/**
	 * Accounts used with application passwords are not paused; the administrator is told once a month.
	 */
	public function test_bot() {
		$user = $this->user();
		WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Bot' ) );
		$this->set_last_used( $user->ID, $this->days( 70 ) );

		$this->assertSame( array( 'bot' ), $this->run_for( $user, $this->days( 100 ) ) );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user->ID ) );
		$digests = $this->digests();
		$this->assertStringContainsString( 'integration add', end( $digests )['body'] );
		$this->assertSame( array(), $this->run_for( $user, $this->days( 101 ) ), 'Not repeated for 30 days.' );
		$this->assertSame( array( 'bot' ), $this->run_for( $user, $this->days( 131 ) ) );

		// When the application password is no longer used, the account is warned as usual.
		$this->assertSame( array( 'warned' ), $this->run_for( $user, $this->days( 161 ) ) );
	}

	/**
	 * Integration accounts and users below the tier are not checked.
	 */
	public function test_exempt() {
		$author = $this->user( 'author' );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::EXEMPT, $this->state( $author, $this->days( 365 ) ) );
		$this->assertNotContains( $author->ID, PubPla_Gatekeeper_Dormant_Users::candidates() );

		$editor = $this->user();
		PubPla_Gatekeeper_Application_Passwords::add_integration( $editor->ID );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::EXEMPT, $this->state( $editor, $this->days( 365 ) ) );

		add_filter(
			'pubpla_gatekeeper_dormant_min_tier',
			function () {
				return PubPla_Gatekeeper_Tier::T1;
			}
		);
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::WARN, $this->state( $author, $this->days( 80 ) ) );
	}

	/**
	 * A wrong password gets the usual error; the right one gets the dormant message and a link.
	 */
	public function test_login_while_dormant() {
		$user = $this->user();
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );

		$wrong = wp_authenticate( $user->user_login, 'wrong-password' );
		$this->assertSame( PubPla_Gatekeeper_Login_Errors::ERROR_INVALID, $wrong->get_error_code() );

		$before = PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) );
		$right  = wp_authenticate( $user->user_login, 'correct-password' );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ERROR_DORMANT, $right->get_error_code() );
		$after = PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) );
		$this->assertSame( $before['count'], $after['count'], 'Not counted as a failure.' );

		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$mails = $this->mails_to( $user->user_email );
		$this->assertCount( 1, $mails );
		$this->assertSame( 1, preg_match( '/[?&]pubpla_gatekeeper_token=([A-Za-z0-9]+)/', $mails[0]['body'], $matches ) );

		// Another try while the link is valid sends no more mail.
		wp_authenticate( $user->user_login, 'correct-password' );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 1, $this->mails_to( $user->user_email ) );

		$_POST[ PubPla_Gatekeeper_Unlock_Email::FIELD ] = $matches[1];
		$this->assertInstanceOf( WP_Error::class, wp_authenticate( $user->user_login, 'wrong-password' ), 'A wrong password does not unlock.' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( $user->user_login, 'correct-password' ) );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user->ID ) );
		$this->assertGreaterThanOrEqual( time() - 1, PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID ) );
	}

	/**
	 * The dormant message also works when the login lockout is off.
	 */
	public function test_login_without_lockout() {
		add_filter(
			'pubpla_gatekeeper_feature_enabled',
			function ( $enabled, $feature ) {
				return PubPla_Gatekeeper_Lockout::FEATURE === $feature ? false : $enabled;
			},
			10,
			2
		);
		$user = $this->user();
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ERROR_DORMANT, wp_authenticate( $user->user_login, 'correct-password' )->get_error_code() );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 1, $this->mails_to( $user->user_email ) );
	}

	/**
	 * Demotion removes roles and application passwords; restore gives the roles back.
	 */
	public function test_demote_and_restore() {
		$user = $this->user();
		WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Old' ) );
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		PubPla_Gatekeeper_Dormant_Sweep::demote( $user );

		$this->assertSame( array(), get_userdata( $user->ID )->roles );
		$this->assertSame( array(), WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user->ID ) );
		$this->assertContains( $user->ID, PubPla_Gatekeeper_Dormant_Users::candidates(), 'Demoted users stay in the list.' );

		$this->assertTrue( PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID ) );
		$this->assertSame( array( 'editor' ), get_userdata( $user->ID )->roles );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user->ID ) );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ACTIVE, $this->state( get_userdata( $user->ID ), $this->days( 1 ) ) );
		$this->assertFalse( PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID ), 'Nothing left to restore.' );
	}

	/**
	 * With no demotion period, dormant users stay paused but keep their roles.
	 */
	public function test_no_demotion() {
		add_filter( 'pubpla_gatekeeper_dormant_demote_days', '__return_zero' );
		$user = $this->user();
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DORMANT, $this->state( $user, $this->days( 1000 ) ) );
	}

	/**
	 * The last administrator is not demoted; the administrator is told instead.
	 */
	public function test_last_admin() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite, the last super admin is checked.' );
		}
		$user = $this->user( 'administrator' );
		// Every other administrator is locked.
		foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
			if ( $admin->ID !== $user->ID ) {
				PubPla_Gatekeeper_User_State::lock( $admin->ID );
			}
		}
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		$this->assertSame( 'last_admin', PubPla_Gatekeeper_Dormant_Sweep::blocker( $user ) );
		$this->assertSame( array( 'not_demoted' ), $this->run_for( $user, $this->days( 91 ) ) );
		$this->assertSame( array( 'administrator' ), get_userdata( $user->ID )->roles );
		$this->assertSame( array(), $this->run_for( $user, $this->days( 92 ) ), 'Not repeated for 30 days.' );

		$editor = $this->user();
		$this->assertSame( '', PubPla_Gatekeeper_Dormant_Sweep::blocker( $editor ), 'Editors do not keep the site manageable.' );
	}

	/**
	 * On multisite, super admin status is removed and restored, and roles on every site.
	 */
	public function test_multisite_super_admin() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user = $this->user();
		grant_super_admin( $user->ID );
		$site = self::factory()->blog->create();
		add_user_to_blog( $site, $user->ID, 'author' );

		$this->assertSame( '', PubPla_Gatekeeper_Dormant_Sweep::blocker( $user ) );
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		PubPla_Gatekeeper_Dormant_Sweep::demote( $user );
		$this->assertFalse( is_super_admin( $user->ID ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user->ID ) );

		$this->assertTrue( PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID ) );
		$this->assertTrue( is_super_admin( $user->ID ) );
		switch_to_blog( $site );
		$this->assertSame( array( 'author' ), get_userdata( $user->ID )->roles );
		restore_current_blog();
		$this->assertSame( array( 'editor' ), get_userdata( $user->ID )->roles );
	}

	/**
	 * Capabilities given directly to the user are removed and restored too.
	 */
	public function test_direct_capabilities() {
		$user = $this->user( 'author' );
		$user->add_cap( 'edit_others_posts' );
		$this->assertTrue( PubPla_Gatekeeper_Tier::at_least( $user->ID, PubPla_Gatekeeper_Tier::T2 ) );
		PubPla_Gatekeeper_Dormant_Sweep::demote( get_userdata( $user->ID ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user->ID ) );
		PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID );
		$user = get_userdata( $user->ID );
		$this->assertSame( array( 'author' ), $user->roles );
		$this->assertTrue( $user->has_cap( 'edit_others_posts' ) );
	}

	/**
	 * A capability stored as false does not count as another administrator.
	 */
	public function test_last_admin_ignores_denied_capability() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$user = $this->user( 'administrator' );
		foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
			if ( $admin->ID !== $user->ID ) {
				PubPla_Gatekeeper_User_State::lock( $admin->ID );
			}
		}
		$other = $this->user( 'subscriber' );
		$other->add_cap( 'manage_options', false );
		$this->assertSame( 'last_admin', PubPla_Gatekeeper_Dormant_Sweep::blocker( $user ) );
	}

	/**
	 * A dry run does not save the starting point.
	 */
	public function test_dry_run_keeps_start() {
		delete_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION );
		$user = $this->user();
		PubPla_Gatekeeper_Dormant_Sweep::run( $this->days( 1 ), true );
		$this->assertFalse( get_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION ) );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::ACTIVE, $this->state( $user, time() ) );
		$this->assertFalse( get_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION ), 'Listing does not save it either.' );
		PubPla_Gatekeeper_Dormant_Sweep::run( $this->days( 1 ) );
		$this->assertNotFalse( get_site_option( PubPla_Gatekeeper_Dormant_Users::START_OPTION ) );
	}

	/**
	 * A paused account used through an application password within a longer period is not demoted.
	 */
	public function test_no_demotion_after_recent_application_password() {
		$user = $this->user();
		WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Bot' ) );
		$this->set_last_used( $user->ID, $this->days( -100 ) );
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DEMOTE, $this->state( $user, $this->days( 91 ) ) );
		add_filter(
			'pubpla_gatekeeper_dormant_days',
			function () {
				return 365;
			}
		);
		$this->assertSame( PubPla_Gatekeeper_Dormant_Users::DORMANT, $this->state( $user, $this->days( 91 ) ) );
	}

	/**
	 * On multisite, archived sites are demoted and restored too, and super admin status is restored only on its network.
	 */
	public function test_multisite_archived_site_and_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user = $this->user();
		grant_super_admin( $user->ID );
		$site = self::factory()->blog->create();
		add_user_to_blog( $site, $user->ID, 'editor' );
		update_blog_status( $site, 'archived', '1' );

		$this->assertTrue( PubPla_Gatekeeper_Dormant_Sweep::demote( $user ) );
		$this->assertSame( get_current_network_id(), PubPla_Gatekeeper_Dormant_Sweep::pending_super_admin( $user->ID ) );
		switch_to_blog( $site );
		$this->assertSame( array(), get_userdata( $user->ID )->roles, 'Archived sites are demoted too.' );
		restore_current_blog();

		// On another network, the status is not granted.
		update_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Sweep::SUPER_ADMIN_META, get_current_network_id() + 1 );
		PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID );
		$this->assertFalse( is_super_admin( $user->ID ) );
		$this->assertSame( get_current_network_id() + 1, PubPla_Gatekeeper_Dormant_Sweep::pending_super_admin( $user->ID ) );
		switch_to_blog( $site );
		$this->assertSame( array( 'editor' ), get_userdata( $user->ID )->roles, 'Archived sites are restored too.' );
		restore_current_blog();
	}

	/**
	 * Unlocking a dormant user with WP-CLI counts as activity.
	 */
	public function test_unlock_counts_as_activity() {
		$user = $this->user();
		PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE );
		PubPla_Gatekeeper_User_State::unlock( $user->ID );
		$this->assertGreaterThanOrEqual( time() - 1, PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID ) );
	}
}
