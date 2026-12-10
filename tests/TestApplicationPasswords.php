<?php
/**
 * Tests for the application password restrictions.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Privileged users cannot use application passwords, except integration accounts.
 */
class TestApplicationPasswords extends WP_UnitTestCase {

	/**
	 * Reset the mailer and treat requests as API requests.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		add_filter( 'application_password_is_api_request', '__return_true' );
		// Core supports application passwords only on HTTPS or local environments (not in CI).
		// Priority 5, so that the plugin's site-wide switch (10) still applies.
		add_filter( 'wp_is_application_passwords_available', '__return_true', 5 );
		// The feature is off by default.
		add_filter( 'pubpla_gatekeeper_feature_enabled', array( $this, 'enable_feature' ), 5, 2 );
		// The test domain (localhost) makes core's default sender invalid.
		add_filter(
			'wp_mail_from',
			function () {
				return 'wordpress@example.com';
			}
		);
	}

	/**
	 * Remove filters.
	 */
	public function tear_down() {
		remove_all_filters( 'application_password_is_api_request' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true', 5 );
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_application_passwords_max_tier' );
		remove_all_filters( 'pubpla_gatekeeper_application_password_expire_days' );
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
		return PubPla_Gatekeeper_Application_Passwords::FEATURE === $feature ? true : $enabled;
	}

	/**
	 * The feature is off by default, so updating the plugin does not stop integrations.
	 */
	public function test_off_by_default() {
		remove_filter( 'pubpla_gatekeeper_feature_enabled', array( $this, 'enable_feature' ), 5 );
		$this->assertFalse( PubPla_Gatekeeper_Application_Passwords::enabled() );
		list( , $password ) = $this->user_with_password( 'administrator', 'app-admin' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'app-admin', $password ) );
	}

	/**
	 * Create a user with a role and an application password.
	 *
	 * @param string $role  Role.
	 * @param string $login Login.
	 * @return array{0: WP_User, 1: string, 2: array} User, raw application password, item.
	 */
	private function user_with_password( $role, $login ) {
		$user = self::factory()->user->create_and_get(
			array(
				'user_login' => $login,
				'user_pass'  => 'correct-password',
				'role'       => $role,
			)
		);
		// Creating it sends a mail; start each test with an empty mailbox.
		list( $password, $item ) = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Test App' ) );
		reset_phpmailer_instance();
		return array( $user, $password, $item );
	}

	/**
	 * Sent mails.
	 *
	 * @return array
	 */
	private function mails() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * Turn a feature on or off.
	 *
	 * @param string $feature Feature.
	 * @param bool   $enabled Enabled.
	 */
	private function set_feature( $feature, $enabled ) {
		add_filter(
			'pubpla_gatekeeper_feature_enabled',
			function ( $value, $name ) use ( $feature, $enabled ) {
				return $name === $feature ? $enabled : $value;
			},
			10,
			2
		);
	}

	/**
	 * Authors (T1) can use application passwords.
	 */
	public function test_author_allowed() {
		list( $user, $password ) = $this->user_with_password( 'author', 'app-author' );
		$result                  = wp_authenticate_application_password( null, 'app-author', $password );
		$this->assertInstanceOf( WP_User::class, $result );
		$this->assertSame( $user->ID, $result->ID );
	}

	/**
	 * Editors (T2) and administrators are refused with the right password.
	 *
	 * @dataProvider provider_privileged_roles
	 * @param string $role Role.
	 */
	public function test_privileged_refused( $role ) {
		list( , $password ) = $this->user_with_password( $role, 'app-privileged' );
		$result             = wp_authenticate_application_password( null, 'app-privileged', $password );
		$this->assertWPError( $result );
		$this->assertSame( PubPla_Gatekeeper_Application_Passwords::ERROR_NOT_ALLOWED, $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Roles above T1.
	 *
	 * @return array
	 */
	public function provider_privileged_roles() {
		return array(
			'editor'        => array( 'editor' ),
			'administrator' => array( 'administrator' ),
		);
	}

	/**
	 * A wrong password gets core's error, so the tier is not revealed.
	 */
	public function test_wrong_password_does_not_reveal_tier() {
		$this->user_with_password( 'editor', 'app-editor' );
		$result = wp_authenticate_application_password( null, 'app-editor', 'abcdabcdabcdabcdabcdabcd' );
		$this->assertWPError( $result );
		$this->assertSame( 'incorrect_password', $result->get_error_code() );
	}

	/**
	 * Listing and deleting stay available, so leftover passwords can be removed.
	 */
	public function test_still_available_for_listing() {
		list( $user ) = $this->user_with_password( 'editor', 'app-editor' );
		$this->assertTrue( wp_is_application_passwords_available_for_user( $user ) );
	}

	/**
	 * Integration accounts can use them whatever their role.
	 */
	public function test_integration_allowed() {
		list( $user, $password ) = $this->user_with_password( 'editor', 'app-bot' );
		$this->assertTrue( PubPla_Gatekeeper_Application_Passwords::add_integration( $user->ID ) );
		$result = wp_authenticate_application_password( null, 'app-bot', $password );
		$this->assertInstanceOf( WP_User::class, $result );
	}

	/**
	 * Integration accounts cannot log in with their password, but can with an application password (XML-RPC).
	 */
	public function test_integration_password_login_refused() {
		list( $user, $password ) = $this->user_with_password( 'editor', 'app-bot' );
		PubPla_Gatekeeper_Application_Passwords::add_integration( $user->ID );

		remove_all_filters( 'application_password_is_api_request' );
		$result = wp_authenticate( 'app-bot', 'correct-password' );
		$this->assertWPError( $result );
		$this->assertSame( PubPla_Gatekeeper_Application_Passwords::ERROR_INTEGRATION, $result->get_error_code() );

		add_filter( 'application_password_is_api_request', '__return_true' );
		$result = wp_authenticate( 'app-bot', $password );
		$this->assertInstanceOf( WP_User::class, $result );
	}

	/**
	 * Making an integration account logs it out, and removing it brings the password login back.
	 */
	public function test_add_and_remove_integration() {
		list( $user ) = $this->user_with_password( 'editor', 'app-bot' );
		$manager      = WP_Session_Tokens::get_instance( $user->ID );
		$manager->create( time() + HOUR_IN_SECONDS );
		$this->assertNotEmpty( $manager->get_all() );

		PubPla_Gatekeeper_Application_Passwords::add_integration( $user->ID );
		$this->assertEmpty( $manager->get_all() );
		$this->assertTrue( PubPla_Gatekeeper_Application_Passwords::is_integration( $user->ID ) );

		$this->assertTrue( PubPla_Gatekeeper_Application_Passwords::remove_integration( $user->ID ) );
		$this->assertFalse( PubPla_Gatekeeper_Application_Passwords::is_integration( $user->ID ) );
		remove_all_filters( 'application_password_is_api_request' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'app-bot', 'correct-password' ) );
	}

	/**
	 * Refusals over XML-RPC do not lock the account: the credentials are right.
	 */
	public function test_refusal_not_counted_as_failure() {
		list( $user, $password ) = $this->user_with_password( 'editor', 'app-editor' );
		$threshold               = PubPla_Gatekeeper_Lockout::threshold();
		for ( $i = 0; $i <= $threshold; $i++ ) {
			$result = wp_authenticate( 'app-editor', $password );
			$this->assertSame( PubPla_Gatekeeper_Application_Passwords::ERROR_NOT_ALLOWED, $result->get_error_code() );
		}
		$this->assertEmpty( PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ) );
		remove_all_filters( 'application_password_is_api_request' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'app-editor', 'correct-password' ) );
	}

	/**
	 * With the feature off, everyone can use them.
	 */
	public function test_feature_off() {
		$this->set_feature( PubPla_Gatekeeper_Application_Passwords::FEATURE, false );
		list( , $password ) = $this->user_with_password( 'administrator', 'app-admin' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, 'app-admin', $password ) );
	}

	/**
	 * The maximum tier can be lowered so that only integration accounts are allowed.
	 */
	public function test_max_tier_filter() {
		add_filter(
			'pubpla_gatekeeper_application_passwords_max_tier',
			function () {
				return -1;
			}
		);
		list( $author ) = $this->user_with_password( 'author', 'app-author' );
		list( $bot )    = $this->user_with_password( 'administrator', 'app-bot' );
		PubPla_Gatekeeper_Application_Passwords::add_integration( $bot->ID );
		$this->assertFalse( PubPla_Gatekeeper_Application_Passwords::is_allowed( $author ) );
		$this->assertTrue( PubPla_Gatekeeper_Application_Passwords::is_allowed( $bot ) );
	}

	/**
	 * The site-wide switch turns application passwords off for everyone.
	 */
	public function test_disable_site_wide() {
		$this->assertTrue( wp_is_application_passwords_available() );
		$this->set_feature( PubPla_Gatekeeper_Application_Passwords::FEATURE_DISABLE, true );
		$this->assertFalse( wp_is_application_passwords_available() );
	}

	/**
	 * Creating is refused for privileged users, also when an administrator creates it for them.
	 */
	public function test_create_capability() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$bot    = self::factory()->user->create( array( 'role' => 'editor' ) );
		PubPla_Gatekeeper_Application_Passwords::add_integration( $bot );

		$this->assertTrue( user_can( $admin, 'create_app_password', $author ) );
		$this->assertFalse( user_can( $admin, 'create_app_password', $editor ) );
		$this->assertFalse( user_can( $admin, 'create_app_password', $admin ) );
		$this->assertTrue( user_can( $admin, 'create_app_password', $bot ) );
		$this->assertFalse( user_can( $editor, 'create_app_password', $editor ) );
	}

	/**
	 * The "Authorize Application" screen is refused for privileged users.
	 */
	public function test_authorize_request_refused() {
		$editor = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$author = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$this->assertWPError( wp_is_authorize_application_password_request_valid( array( 'app_name' => 'App' ), $editor ) );
		$this->assertTrue( wp_is_authorize_application_password_request_valid( array( 'app_name' => 'App' ), $author ) );
	}

	/**
	 * The administrator is told once a day per user that an integration was refused.
	 */
	public function test_refused_notice_once_per_user() {
		list( $editor, $password ) = $this->user_with_password( 'editor', 'app-editor' );
		delete_site_transient( PubPla_Gatekeeper_Application_Password_Notices::REFUSED_PREFIX . $editor->ID );
		wp_authenticate_application_password( null, 'app-editor', $password );
		wp_authenticate_application_password( null, 'app-editor', $password );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( PubPla_Gatekeeper_Lockout_Alert::recipient(), $mails[0]['to'][0][0] );
		$this->assertStringContainsString( 'app-editor', $mails[0]['body'] );
	}

	/**
	 * Recipients of the sent mails.
	 *
	 * @return string[]
	 */
	private function recipients() {
		return array_map(
			function ( $mail ) {
				return $mail['to'][0][0];
			},
			$this->mails()
		);
	}

	/**
	 * Creating one tells the user (core does it since WordPress 7.2), and the administrator too for integration accounts.
	 */
	public function test_created_notice() {
		$author = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_email' => 'author@example.com',
			)
		);
		WP_Application_Passwords::create_new_application_password( $author->ID, array( 'name' => 'Phone' ) );
		$this->assertSame( array( 'author@example.com' ), $this->recipients() );
		$this->assertStringContainsString( 'Phone', $this->mails()[0]['body'] );

		reset_phpmailer_instance();
		$bot = self::factory()->user->create_and_get(
			array(
				'role'       => 'editor',
				'user_email' => 'bot@example.com',
			)
		);
		PubPla_Gatekeeper_Application_Passwords::add_integration( $bot->ID );
		WP_Application_Passwords::create_new_application_password( $bot->ID, array( 'name' => 'PubPla' ) );
		$this->assertSame( array( 'bot@example.com', PubPla_Gatekeeper_Lockout_Alert::recipient() ), $this->recipients() );
	}

	/**
	 * Set when an application password was created and last used.
	 *
	 * @param int      $user_id   User ID.
	 * @param string   $uuid      UUID.
	 * @param int      $created   Created.
	 * @param int|null $last_used Last used.
	 */
	private function set_times( $user_id, $uuid, $created, $last_used ) {
		$items = WP_Application_Passwords::get_user_application_passwords( $user_id );
		foreach ( $items as $i => $item ) {
			if ( $item['uuid'] === $uuid ) {
				$items[ $i ]['created']   = $created;
				$items[ $i ]['last_used'] = $last_used;
			}
		}
		update_user_meta( $user_id, WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, $items );
	}

	/**
	 * Unused application passwords are deleted after 90 days, and the user is told.
	 */
	public function test_cleanup() {
		$now                     = time();
		list( $user, , $unused ) = $this->user_with_password( 'author', 'app-author' );
		list( , $used )          = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Used' ) );
		list( , $fresh )         = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Fresh' ) );
		reset_phpmailer_instance();
		$this->set_times( $user->ID, $unused['uuid'], $now - 91 * DAY_IN_SECONDS, null );
		$this->set_times( $user->ID, $used['uuid'], $now - 200 * DAY_IN_SECONDS, $now - 10 * DAY_IN_SECONDS );
		$this->set_times( $user->ID, $fresh['uuid'], $now - 10 * DAY_IN_SECONDS, null );

		$this->assertSame( 1, PubPla_Gatekeeper_Application_Password_Notices::cleanup( $now ) );
		$names = wp_list_pluck( WP_Application_Passwords::get_user_application_passwords( $user->ID ), 'name' );
		$this->assertSame( array( 'Used', 'Fresh' ), array_values( $names ) );
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( $user->user_email, $mails[0]['to'][0][0] );
		$this->assertStringContainsString( 'Test App', $mails[0]['body'] );

		// The used one expires 90 days after it was last used, the fresh one 90 days after it was created.
		$this->assertSame( 0, PubPla_Gatekeeper_Application_Password_Notices::cleanup( $now + 79 * DAY_IN_SECONDS ) );
		$this->assertSame( 2, PubPla_Gatekeeper_Application_Password_Notices::cleanup( $now + 81 * DAY_IN_SECONDS ) );
	}

	/**
	 * 0 days turns the cleanup off.
	 */
	public function test_cleanup_off() {
		add_filter(
			'pubpla_gatekeeper_application_password_expire_days',
			function () {
				return 0;
			}
		);
		list( $user, , $item ) = $this->user_with_password( 'author', 'app-author' );
		$this->set_times( $user->ID, $item['uuid'], time() - 1000 * DAY_IN_SECONDS, null );
		$this->assertSame( 0, PubPla_Gatekeeper_Application_Password_Notices::cleanup() );
		$this->assertCount( 1, WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/**
	 * The administrator sees the users whose passwords are refused, until they are deleted.
	 */
	public function test_blocked_holders() {
		list( $editor, , $item ) = $this->user_with_password( 'editor', 'app-editor' );
		$this->user_with_password( 'author', 'app-author' );
		$bot = $this->user_with_password( 'administrator', 'app-bot' )[0];
		PubPla_Gatekeeper_Application_Passwords::add_integration( $bot->ID );

		$this->assertSame( array( $editor->ID ), wp_list_pluck( PubPla_Gatekeeper_Application_Password_Notices::blocked_holders(), 'ID' ) );
		WP_Application_Passwords::delete_application_password( $editor->ID, $item['uuid'] );
		$this->assertSame( array(), PubPla_Gatekeeper_Application_Password_Notices::blocked_holders() );
	}

	/**
	 * An earlier application password login in the same request (XML-RPC system.multicall) does not let the password in.
	 */
	public function test_integration_multicall() {
		list( $user, $password ) = $this->user_with_password( 'editor', 'app-bot' );
		PubPla_Gatekeeper_Application_Passwords::add_integration( $user->ID );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'app-bot', $password ) );
		$result = wp_authenticate( 'app-bot', 'correct-password' );
		$this->assertWPError( $result );
		$this->assertSame( PubPla_Gatekeeper_Application_Passwords::ERROR_INTEGRATION, $result->get_error_code() );
	}

	/**
	 * Determining the current user with a refused application password works, also on multisite.
	 *
	 * On multisite, the tier switches sites, and core asks for the current user on each switch
	 * while the user is still being determined.
	 */
	public function test_determine_user_with_refused_password() {
		list( , $password )       = $this->user_with_password( 'editor', 'app-editor' );
		$server                   = $_SERVER;
		$_SERVER['PHP_AUTH_USER'] = 'app-editor';
		$_SERVER['PHP_AUTH_PW']   = $password;
		$GLOBALS['wp_rest_application_password_status'] = null;
		$GLOBALS['current_user']                        = null;
		try {
			$user   = wp_get_current_user();
			$status = $GLOBALS['wp_rest_application_password_status'];
		} finally {
			$_SERVER = $server;
			$GLOBALS['wp_rest_application_password_status'] = null;
			wp_set_current_user( 0 );
		}
		$this->assertSame( 0, $user->ID );
		$this->assertWPError( $status );
		$this->assertSame( PubPla_Gatekeeper_Application_Passwords::ERROR_NOT_ALLOWED, $status->get_error_code() );
	}
}
