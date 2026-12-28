<?php
/**
 * Tests for the unlock email.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * A locked account gets a one-time link to log in.
 */
class TestUnlockEmail extends WP_UnitTestCase {

	/**
	 * Saved $_POST.
	 *
	 * @var array
	 */
	private $post;

	/**
	 * Saved $_GET.
	 *
	 * @var array
	 */
	private $get;

	/**
	 * Save globals and reset the mailer.
	 */
	public function set_up() {
		parent::set_up();
		$this->post = $_POST;
		$this->get  = $_GET;
		// Other tests may leave mails in the queue.
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		reset_phpmailer_instance();
		// The test domain (localhost) makes core's default sender invalid.
		add_filter(
			'wp_mail_from',
			function () {
				return 'wordpress@example.com';
			}
		);
	}

	/**
	 * Restore globals.
	 */
	public function tear_down() {
		$_POST = $this->post;
		$_GET  = $this->get;
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_unlock_token_ttl' );
		remove_all_filters( 'pubpla_gatekeeper_unlock_email' );
		remove_all_filters( 'pre_wp_mail' );
		reset_phpmailer_instance();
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
				'user_login' => 'unlock-user',
				'user_email' => 'unlock@example.com',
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
	 * Lock the account and send the queued mail, as at the end of the request.
	 *
	 * @param string $username Username.
	 */
	private function lock_out( $username ) {
		$this->fail_login( $username, PubPla_Gatekeeper_Lockout::threshold() );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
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
	 * The token in the last mail.
	 *
	 * @return string
	 */
	private function token_from_mail() {
		$mails = $this->mails();
		$this->assertNotEmpty( $mails );
		$this->assertSame( 1, preg_match( '/[?&]pubpla_gatekeeper_token=([A-Za-z0-9]+)/', end( $mails )['body'], $matches ) );
		return $matches[1];
	}

	/**
	 * Log in from the form in the mail.
	 *
	 * @param string $password Password.
	 * @param string $token    Token.
	 * @return WP_User|WP_Error
	 */
	private function login_with_token( $password, $token ) {
		$_POST[ PubPla_Gatekeeper_Unlock_Email::FIELD ] = $token;
		$result = wp_authenticate( 'unlock-user', $password );
		unset( $_POST[ PubPla_Gatekeeper_Unlock_Email::FIELD ] );
		return $result;
	}

	/**
	 * Locking sends one mail, after the response, with the link and the password reset link.
	 */
	public function test_lock_sends_mail() {
		$user = $this->user();
		$this->fail_login( 'unlock-user', PubPla_Gatekeeper_Lockout::threshold() - 1 );
		$this->assertFalse( has_action( 'shutdown', array( PubPla_Gatekeeper_Unlock_Email::class, 'send_queued' ) ) );
		wp_authenticate( 'unlock-user', 'wrong-password' );
		$this->assertEmpty( $this->mails(), 'The mail is sent after the response.' );
		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( PubPla_Gatekeeper_Unlock_Email::class, 'send_queued' ) ) );

		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( 'unlock@example.com', $mails[0]['to'][0][0] );
		$this->assertStringNotContainsString( 'action=pubpla', $mails[0]['body'], 'The link opens the usual login screen.' );
		$this->assertStringContainsString( PubPla_Gatekeeper_Unlock_Email::QUERY_USER . '=' . $user->ID, $mails[0]['body'] );
		$this->assertStringContainsString( wp_lostpassword_url(), $mails[0]['body'] );
		$this->assertStringContainsString( 'expires in 60 minutes', $mails[0]['body'] );
		$this->assertStringNotContainsString( 'key=', $mails[0]['body'], 'wp-login.php treats ?key= as a password reset.' );
	}

	/**
	 * While a token is valid, no more mail is sent, however long the attack goes on.
	 */
	public function test_no_mail_while_token_is_valid() {
		$this->user();
		$this->lock_out( 'unlock-user' );
		$this->fail_login( 'unlock-user', 20 );
		$this->fail_login( 'unlock@example.com', 5 );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 1, $this->mails() );
	}

	/**
	 * After the token expires, the next failure sends a new mail.
	 */
	public function test_mail_again_after_token_expires() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		update_user_meta(
			$user->ID,
			PubPla_Gatekeeper_Unlock_Token::META,
			array(
				'hash'    => 'old',
				'expires' => time() - 1,
			)
		);
		$this->fail_login( 'unlock-user', 1 );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 2, $this->mails() );
	}

	/**
	 * Unknown usernames get the same message, but no mail.
	 */
	public function test_unknown_username_gets_no_mail() {
		$this->user();
		$this->lock_out( 'nobody-here' );
		$this->assertEmpty( $this->mails() );
		$unknown = wp_authenticate( 'nobody-here', 'wrong-password' );
		$this->lock_out( 'unlock-user' );
		$this->assertEquals( wp_authenticate( 'unlock-user', 'wrong-password' ), $unknown );
		$this->assertStringContainsString( 'check your email', $unknown->get_error_message() );
	}

	/**
	 * The token lets the right password log in while locked, but the account stays locked for others.
	 */
	public function test_token_logs_in_while_locked() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		$token = $this->token_from_mail();

		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, wp_authenticate( 'unlock-user', 'correct-password' )->get_error_code() );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $this->login_with_token( 'correct-password', 'wrong-token' )->get_error_code() );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ), 'A wrong token does not use up the right one.' );

		$result = $this->login_with_token( 'correct-password', $token );
		$this->assertInstanceOf( WP_User::class, $result );
		$this->assertSame( $user->ID, $result->ID );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
		$this->assertNull( PubPla_Gatekeeper_Lockout::get_record( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) ), 'The login clears the count.' );

		$this->lock_out( 'unlock-user' );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $this->login_with_token( 'correct-password', $token )->get_error_code(), 'The token works only once.' );
	}

	/**
	 * A wrong password uses up the token, and the next failure sends a new mail.
	 */
	public function test_wrong_password_uses_up_token() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		$token = $this->token_from_mail();

		$result = $this->login_with_token( 'wrong-password', $token );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $result->get_error_code() );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token ) );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 2, $this->mails() );
		$this->assertNotSame( $token, $this->token_from_mail() );
	}

	/**
	 * A token works only for its own user.
	 */
	public function test_token_of_another_user() {
		$this->user();
		$other = self::factory()->user->create_and_get(
			array(
				'user_login' => 'other-user',
				'user_email' => 'other@example.com',
			)
		);
		$this->lock_out( 'unlock-user' );
		$token = PubPla_Gatekeeper_Unlock_Token::issue( $other->ID );
		$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $this->login_with_token( 'correct-password', $token )->get_error_code() );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::exists( $other->ID ) );
	}

	/**
	 * Verifying does not use up the token, so opening the link is safe.
	 */
	public function test_verify_does_not_consume() {
		$user  = $this->user();
		$token = PubPla_Gatekeeper_Unlock_Token::issue( $user->ID );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token ) );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token ) );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, '' ) );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token . 'x' ) );
		$this->assertStringNotContainsString( $token, maybe_serialize( get_user_meta( $user->ID, PubPla_Gatekeeper_Unlock_Token::META, true ) ), 'Only the hash is stored.' );
	}

	/**
	 * Clearing the lockout (a login, or WP-CLI) also deletes the token, so the next attack sends a mail.
	 */
	public function test_clearing_lockout_deletes_token() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
		PubPla_Gatekeeper_Lockout::clear( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
	}

	/**
	 * A login with a password deletes the token even after the lockout record has expired.
	 */
	public function test_login_deletes_token_after_record_expires() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		delete_site_transient( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'unlock-user', 'correct-password' ) );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
	}

	/**
	 * Consuming deletes only the token that was verified, so a token issued in between survives.
	 */
	public function test_consume_keeps_newer_token() {
		$user  = $this->user();
		$old   = PubPla_Gatekeeper_Unlock_Token::issue( $user->ID );
		$newer = null;
		// Another request issues a new token between the check and the delete.
		add_filter(
			'delete_user_metadata',
			function ( $check, $object_id ) use ( &$newer ) {
				if ( null === $newer ) {
					$newer = PubPla_Gatekeeper_Unlock_Token::issue( $object_id );
				}
				return $check;
			},
			10,
			2
		);
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::consume( $user->ID, $old ) );
		remove_all_filters( 'delete_user_metadata' );
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $newer ) );
	}

	/**
	 * When the mail fails, the token is deleted, so the next failure tries again.
	 */
	public function test_failed_mail_deletes_token() {
		$user = $this->user();
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->lock_out( 'unlock-user' );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
	}

	/**
	 * The email can be filtered.
	 */
	public function test_email_filter() {
		$this->user();
		add_filter(
			'pubpla_gatekeeper_unlock_email',
			function ( $email ) {
				$email['subject'] = 'Custom';
				return $email;
			}
		);
		$this->lock_out( 'unlock-user' );
		$this->assertSame( 'Custom', $this->mails()[0]['subject'] );
	}

	/**
	 * When the feature is off, no mail is sent and tokens do nothing.
	 */
	public function test_disabled() {
		$user = $this->user();
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->lock_out( 'unlock-user' );
		$this->assertEmpty( $this->mails() );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) );
	}

	/**
	 * Open the link in the mail.
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   Token.
	 */
	private function open_link( $user_id, $token ) {
		$_GET[ PubPla_Gatekeeper_Unlock_Email::QUERY_USER ]  = (string) $user_id;
		$_GET[ PubPla_Gatekeeper_Unlock_Email::QUERY_TOKEN ] = $token;
	}

	/**
	 * The link adds the token and a message to any login form, and does not use up the token.
	 */
	public function test_link_adds_field_and_message() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		$token = $this->token_from_mail();
		$this->open_link( $user->ID, $token );
		$field = sprintf( '<input type="hidden" name="%s" value="%s" />', PubPla_Gatekeeper_Unlock_Email::FIELD, $token );

		$this->assertSame( $field, get_echo( 'do_action', array( 'login_form' ) ) );
		$errors = apply_filters( 'wp_login_errors', new WP_Error(), '' );
		$this->assertSame( array( 'pubpla_gatekeeper_unlock_link' ), $errors->get_error_codes() );
		$this->assertSame( 'message', $errors->get_error_data(), 'Login screens show it as a message, not an error.' );
		$this->assertStringContainsString( 'unlock-user', $errors->get_error_message() );

		$form = wp_login_form( array( 'echo' => false ) );
		$this->assertStringContainsString( $field, $form );
		$this->assertStringContainsString( 'You opened the link in our email', $form );

		$this->assertInstanceOf( WP_User::class, $this->login_with_token( 'correct-password', $token ) );
	}

	/**
	 * A wrong token, or a token of another user, adds only an error.
	 */
	public function test_invalid_link() {
		$user = $this->user();
		$this->lock_out( 'unlock-user' );
		$token = $this->token_from_mail();
		$links = array(
			'wrong token'  => array( $user->ID, 'wrong' ),
			'other user'   => array( self::factory()->user->create(), $token ),
			'unknown user' => array( 999999, $token ),
			'array'        => array( $user->ID, array( $token ) ),
		);
		foreach ( $links as $name => $link ) {
			$this->open_link( $link[0], $link[1] );
			$this->assertSame( '', get_echo( 'do_action', array( 'login_form' ) ), $name );
			$errors = apply_filters( 'wp_login_errors', new WP_Error(), '' );
			$this->assertSame( array( 'pubpla_gatekeeper_invalid_unlock_link' ), $errors->get_error_codes(), $name );
		}
	}

	/**
	 * Without the link, and in the result of a submitted form, nothing is added.
	 */
	public function test_no_message_without_link_or_after_post() {
		$this->assertSame( '', get_echo( 'do_action', array( 'login_form' ) ) );
		$this->assertFalse( apply_filters( 'wp_login_errors', new WP_Error(), '' )->has_errors() );
		$this->assertStringNotContainsString( PubPla_Gatekeeper_Unlock_Email::FIELD, wp_login_form( array( 'echo' => false ) ) );

		$this->open_link( $this->user()->ID, 'used' );
		$_POST['log'] = 'unlock-user';
		$this->assertFalse( apply_filters( 'wp_login_errors', new WP_Error(), '' )->has_errors() );
	}

	/**
	 * After logging in with wp_login_form(), the user does not return to the used link.
	 */
	public function test_redirect_has_no_link_parameters() {
		$this->open_link( 1, 'token' );
		$url      = PubPla_Gatekeeper_Unlock_Email::url( 1, 'token' );
		$defaults = apply_filters( 'login_form_defaults', array( 'redirect' => add_query_arg( 'keep', '1', $url ) ) );
		$this->assertSame( add_query_arg( 'keep', '1', wp_login_url() ), $defaults['redirect'] );
	}
}
