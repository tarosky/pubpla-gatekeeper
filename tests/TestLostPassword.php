<?php
/**
 * Tests for the lost password screen.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * The lost password screen answers the same for every username.
 */
class TestLostPassword extends WP_UnitTestCase {

	/**
	 * Saved superglobals.
	 *
	 * @var array
	 */
	private $saved;

	/**
	 * Simulate a POST to wp-login.php?action=lostpassword.
	 */
	public function set_up() {
		parent::set_up();
		$this->saved = array( $_SERVER, $_GET, $_POST, $_REQUEST );
		PubPla_Gatekeeper_Lost_Password::send_queued();
		reset_phpmailer_instance();
		add_filter(
			'wp_mail_from',
			function () {
				return 'wordpress@example.com';
			}
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( $location );
			}
		);
		self::factory()->user->create(
			array(
				'user_login' => 'reset-user',
				'user_email' => 'reset@example.com',
			)
		);
	}

	/**
	 * Restore superglobals.
	 */
	public function tear_down() {
		list( $_SERVER, $_GET, $_POST, $_REQUEST ) = $this->saved;
		PubPla_Gatekeeper_Lost_Password::send_queued();
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Enter the lost password request, as wp-login.php does.
	 */
	private function start_request() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		do_action( 'login_form_lostpassword' );
	}

	/**
	 * Submit the form the way wp-login.php does, and return where it redirects.
	 *
	 * @param string $user_login Username or email address.
	 * @return string|WP_Error The redirect location, or the errors shown on the form.
	 */
	private function submit( $user_login ) {
		// phpcs:disable WordPress.Security.SafeRedirect,WordPress.Security.ValidatedSanitizedInput -- The same as wp-login.php.
		$this->start_request();
		$_POST['user_login'] = $user_login;
		$errors              = retrieve_password( $user_login );
		try {
			if ( ! is_wp_error( $errors ) ) {
				// What wp-login.php does on success.
				wp_safe_redirect( ! empty( $_REQUEST['redirect_to'] ) ? $_REQUEST['redirect_to'] : 'wp-login.php?checkemail=confirm' );
			}
			// What wp-login.php adds after a failure.
			if ( isset( $_GET['error'] ) ) {
				$errors->add( $_GET['error'], 'Your password reset link has expired.' );
			}
			do_action( 'lost_password', $errors );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		// phpcs:enable
		return $errors;
	}

	/**
	 * The redirect wp-login.php makes after a successful request.
	 *
	 * @return string
	 */
	private function success() {
		try {
			wp_safe_redirect( 'wp-login.php?checkemail=confirm' );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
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
	 * Unknown usernames and email addresses get the same redirect as real ones.
	 */
	public function test_same_response() {
		foreach ( array( 'reset-user', 'reset@example.com', 'nobody', 'nobody@example.com' ) as $user_login ) {
			$this->assertSame( $this->success(), $this->submit( $user_login ), $user_login );
		}
	}

	/**
	 * The mail is sent after the response, once, with the wp_mail filter applied once.
	 */
	public function test_mail_after_response() {
		$filtered = 0;
		add_filter(
			'wp_mail',
			function ( $atts ) use ( &$filtered ) {
				++$filtered;
				return $atts;
			}
		);
		$this->submit( 'reset-user' );
		$this->assertCount( 0, $this->mails() );
		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( PubPla_Gatekeeper_Lost_Password::class, 'send_queued' ) ) );

		PubPla_Gatekeeper_Lost_Password::send_queued();
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( 'reset@example.com', $mails[0]['to'][0][0] );
		$this->assertStringContainsString( 'action=rp', $mails[0]['body'] );
		$this->assertSame( 2, $filtered, 'Once when core sent it, once when it was sent again.' );
	}

	/**
	 * Mail that another plugin already handled is not sent again.
	 */
	public function test_mail_handled_by_another_plugin() {
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( $this->success(), $this->submit( 'reset-user' ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		PubPla_Gatekeeper_Lost_Password::send_queued();
		$this->assertCount( 0, $this->mails() );
	}

	/**
	 * Users who may not reset their password get the same response.
	 */
	public function test_password_reset_not_allowed() {
		add_filter( 'allow_password_reset', '__return_false' );
		$this->assertSame( $this->success(), $this->submit( 'reset-user' ) );
	}

	/**
	 * redirect_to is kept, as core does.
	 */
	public function test_redirect_to() {
		$_REQUEST['redirect_to'] = home_url( '/done/' );
		$this->assertSame( home_url( '/done/' ), $this->submit( 'nobody' ) );
		$this->assertSame( home_url( '/done/' ), $this->submit( 'reset-user' ) );
	}

	/**
	 * Link notices that core adds only after a failure do not change the response.
	 */
	public function test_link_notice() {
		$_GET['error'] = 'expiredkey';
		$this->assertSame( $this->success(), $this->submit( 'nobody' ) );
		$this->assertSame( $this->success(), $this->submit( 'reset-user' ) );
	}

	/**
	 * An invalid redirect_to fails the same way for real and unknown accounts.
	 */
	public function test_invalid_redirect_to() {
		$_REQUEST['redirect_to'] = array( 'x' );
		$results                 = array();
		foreach ( array( 'reset-user', 'nobody' ) as $user_login ) {
			try {
				$results[] = $this->submit( $user_login );
			} catch ( Throwable $e ) {
				$results[] = get_class( $e );
			}
		}
		$this->assertSame( $results[0], $results[1] );
	}

	/**
	 * A crafted redirect_to goes to the same place for real and unknown accounts.
	 *
	 * @dataProvider provider_crafted_redirect_to
	 * @param mixed $redirect_to The value sent.
	 */
	public function test_crafted_redirect_to( $redirect_to ) {
		$results = array();
		foreach ( array( 'reset-user', 'nobody' ) as $user_login ) {
			$_REQUEST['redirect_to'] = wp_slash( $redirect_to );
			$results[]               = $this->submit( $user_login );
		}
		$this->assertIsString( $results[0] );
		$this->assertSame( $results[0], $results[1] );
	}

	/**
	 * Values that slashing or sanitizing changes.
	 *
	 * @return array
	 */
	public function provider_crafted_redirect_to() {
		return array(
			'NUL'           => array( "/a\0b/" ),
			'only NUL'      => array( "\0" ),
			'quotes'        => array( '/a\'b"c/' ),
			'backslash'     => array( '/a\\0b/' ),
			'line break'    => array( "/a\r\nb%0d%0a/" ),
			'multibyte'     => array( '/日本語 /' ),
			'external site' => array( 'https://evil.example.com/' ),
			'array'         => array( array( 'x' ) ),
		);
	}

	/**
	 * Another mail sent in between is not taken for the reset mail.
	 */
	public function test_other_mail_in_between() {
		add_filter(
			'retrieve_password_notification_email',
			function ( $email ) {
				wp_mail( 'audit@example.com', 'Audit', 'A reset was requested.' );
				return $email;
			},
			PHP_INT_MAX
		);
		$this->submit( 'reset-user' );
		$this->assertSame( array( 'audit@example.com' ), array_map( fn( $mail ) => $mail['to'][0][0], $this->mails() ) );
		PubPla_Gatekeeper_Lost_Password::send_queued();
		$this->assertSame( array( 'audit@example.com', 'reset@example.com' ), array_map( fn( $mail ) => $mail['to'][0][0], $this->mails() ) );
	}

	/**
	 * Values core fills in for a partial notification email are kept.
	 */
	public function test_partial_notification_email() {
		add_filter(
			'retrieve_password_notification_email',
			function () {
				return array( 'subject' => 'Custom &amp; subject' );
			}
		);
		$this->submit( 'reset-user' );
		PubPla_Gatekeeper_Lost_Password::send_queued();
		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( 'reset@example.com', $mails[0]['to'][0][0] );
		$this->assertSame( 'Custom & subject', $mails[0]['subject'] );
		$this->assertStringContainsString( 'action=rp', $mails[0]['body'] );
	}

	/**
	 * An empty field still shows the error.
	 */
	public function test_empty_username() {
		$errors = $this->submit( '' );
		$this->assertInstanceOf( WP_Error::class, $errors );
		$this->assertSame( array( 'empty_username' ), $errors->get_error_codes() );
	}

	/**
	 * Other errors are shown without the ones that reveal the account.
	 */
	public function test_other_errors() {
		add_action(
			'lostpassword_post',
			function ( $errors ) {
				$errors->add( 'captcha', 'Wrong CAPTCHA.' );
			}
		);
		$errors = $this->submit( 'nobody@example.com' );
		$this->assertInstanceOf( WP_Error::class, $errors );
		$this->assertSame( array( 'captcha' ), $errors->get_error_codes() );
	}

	/**
	 * Outside wp-login.php (the users screen), core sends the mail at once.
	 */
	public function test_outside_login_screen() {
		$this->assertTrue( retrieve_password( 'reset-user' ) );
		$this->assertCount( 1, $this->mails() );
	}

	/**
	 * The confirmation says that the mail goes only to existing accounts.
	 */
	public function test_confirm_message() {
		$_GET['checkemail'] = 'confirm';
		$errors             = new WP_Error( 'confirm', 'Check your email for the confirmation link.', 'message' );
		$errors             = apply_filters( 'wp_login_errors', $errors, '' );
		$this->assertStringContainsString( 'If there is an account', $errors->get_error_message( 'confirm' ) );
		$this->assertSame( 'message', $errors->get_error_data( 'confirm' ) );
	}

	/**
	 * With the feature off, core's behavior stays.
	 */
	public function test_disabled() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$errors = $this->submit( 'nobody' );
		$this->assertInstanceOf( WP_Error::class, $errors );
		$this->assertContains( 'invalidcombo', $errors->get_error_codes() );

		$this->submit( 'reset-user' );
		$this->assertCount( 1, $this->mails() );
	}
}
