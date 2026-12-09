<?php
/**
 * Tests for the site-wide alert and the unlock email limit.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Many failures across the site notify the administrator and cap the unlock emails.
 */
class TestLockoutAlert extends WP_UnitTestCase {

	/**
	 * Reset counters and the mailer.
	 */
	public function set_up() {
		parent::set_up();
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		PubPla_Gatekeeper_Rate_Counter::reset( PubPla_Gatekeeper_Lockout_Alert::COUNTER );
		PubPla_Gatekeeper_Rate_Counter::reset( PubPla_Gatekeeper_Unlock_Email::COUNTER );
		delete_site_transient( PubPla_Gatekeeper_Lockout_Alert::SENT_PREFIX . PubPla_Gatekeeper_Lockout_Alert::TYPE_FAILURES );
		delete_site_transient( PubPla_Gatekeeper_Lockout_Alert::SENT_PREFIX . PubPla_Gatekeeper_Lockout_Alert::TYPE_UNLOCK_PAUSED );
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
	 * Remove filters.
	 */
	public function tear_down() {
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		remove_all_filters( 'pubpla_gatekeeper_feature_enabled' );
		remove_all_filters( 'pubpla_gatekeeper_alert_threshold' );
		remove_all_filters( 'pubpla_gatekeeper_alert_email' );
		remove_all_filters( 'pubpla_gatekeeper_unlock_email_limit' );
		reset_phpmailer_instance();
		parent::tear_down();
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
	 * Sent mails.
	 *
	 * @return array
	 */
	private function mails() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * Mails sent to the administrator.
	 *
	 * @return array
	 */
	private function admin_mails() {
		$admin = PubPla_Gatekeeper_Lockout_Alert::recipient();
		return array_values(
			array_filter(
				$this->mails(),
				function ( $mail ) use ( $admin ) {
					return $admin === $mail['to'][0][0];
				}
			)
		);
	}

	/**
	 * Set the alert threshold.
	 *
	 * @param int $threshold Threshold.
	 */
	private function set_threshold( $threshold ) {
		add_filter(
			'pubpla_gatekeeper_alert_threshold',
			function () use ( $threshold ) {
				return $threshold;
			}
		);
	}

	/**
	 * Set the unlock email limit.
	 *
	 * @param int $limit Limit.
	 */
	private function set_limit( $limit ) {
		add_filter(
			'pubpla_gatekeeper_unlock_email_limit',
			function () use ( $limit ) {
				return $limit;
			}
		);
	}

	/**
	 * Create users.
	 *
	 * @param int $number How many.
	 * @return WP_User[]
	 */
	private function users( $number ) {
		$users = array();
		for ( $i = 1; $i <= $number; $i++ ) {
			$users[] = self::factory()->user->create_and_get(
				array(
					'user_login' => "surge-user-{$i}",
					'user_email' => "surge{$i}@example.com",
				)
			);
		}
		return $users;
	}

	/**
	 * The defaults are 100 failures and 20 emails in an hour.
	 */
	public function test_defaults() {
		$this->assertSame( 100, PubPla_Gatekeeper_Lockout_Alert::threshold() );
		$this->assertSame( 20, PubPla_Gatekeeper_Unlock_Email::limit() );
	}

	/**
	 * Reaching the threshold sends one notice, and no more for a while.
	 */
	public function test_alert_once() {
		$this->set_threshold( 5 );
		$this->fail_login( 'nobody-a', 4 );
		$this->assertCount( 0, $this->admin_mails() );

		// Unknown usernames count like real ones.
		$this->fail_login( 'nobody-b', 1 );
		$mails = $this->admin_mails();
		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( 'Many failed logins', $mails[0]['subject'] );
		$this->assertStringContainsString( '5 failed logins', $mails[0]['body'] );

		$this->fail_login( 'nobody-c', 20 );
		$this->assertCount( 1, $this->admin_mails() );
	}

	/**
	 * After the interval, another notice can be sent.
	 */
	public function test_alert_again_after_interval() {
		$this->set_threshold( 2 );
		$this->fail_login( 'nobody', 2 );
		$this->assertCount( 1, $this->admin_mails() );

		delete_site_transient( PubPla_Gatekeeper_Lockout_Alert::SENT_PREFIX . PubPla_Gatekeeper_Lockout_Alert::TYPE_FAILURES );
		$this->fail_login( 'nobody', 1 );
		$this->assertCount( 2, $this->admin_mails() );
	}

	/**
	 * A threshold of 0 turns the alert off.
	 */
	public function test_alert_off() {
		$this->set_threshold( 0 );
		$this->fail_login( 'nobody', 5 );
		$this->assertCount( 0, $this->admin_mails() );
	}

	/**
	 * Nothing is counted while the lockout feature is off.
	 */
	public function test_disabled() {
		add_filter( 'pubpla_gatekeeper_feature_enabled', '__return_false' );
		$this->fail_login( 'nobody', 3 );
		$this->assertSame( 0, PubPla_Gatekeeper_Rate_Counter::count( PubPla_Gatekeeper_Lockout_Alert::COUNTER ) );
	}

	/**
	 * The alert email can be changed or cancelled.
	 */
	public function test_alert_email_filter() {
		$this->set_threshold( 1 );
		add_filter( 'pubpla_gatekeeper_alert_email', '__return_empty_array' );
		$this->fail_login( 'nobody', 1 );
		$this->assertCount( 0, $this->mails() );
	}

	/**
	 * Counts older than an hour are dropped.
	 */
	public function test_counter_window() {
		$name  = 'test_window';
		$start = (int) ( floor( time() / PubPla_Gatekeeper_Rate_Counter::BUCKET ) * PubPla_Gatekeeper_Rate_Counter::BUCKET );
		set_site_transient(
			PubPla_Gatekeeper_Rate_Counter::PREFIX . $name,
			array(
				$start - HOUR_IN_SECONDS - PubPla_Gatekeeper_Rate_Counter::BUCKET => 50,
				$start - HOUR_IN_SECONDS + PubPla_Gatekeeper_Rate_Counter::BUCKET => 3,
				$start => 2,
			)
		);
		$this->assertSame( 5, PubPla_Gatekeeper_Rate_Counter::count( $name ) );
		$this->assertSame( 6, PubPla_Gatekeeper_Rate_Counter::increment( $name ) );
		PubPla_Gatekeeper_Rate_Counter::reset( $name );
	}

	/**
	 * At the limit, unlock emails stop and the administrator is told once.
	 */
	public function test_unlock_email_limit() {
		$this->set_threshold( 0 );
		$this->set_limit( 2 );
		$users = $this->users( 4 );

		foreach ( array_slice( $users, 0, 2 ) as $user ) {
			$this->fail_login( $user->user_login, PubPla_Gatekeeper_Lockout::threshold() );
		}
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Email::paused() );
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertTrue( PubPla_Gatekeeper_Unlock_Email::paused() );
		$this->assertSame( array( 'surge1@example.com', 'surge2@example.com', PubPla_Gatekeeper_Lockout_Alert::recipient() ), array_map( fn( $mail ) => $mail['to'][0][0], $this->mails() ) );
		$mails = $this->mails();
		$this->assertStringContainsString( 'Unlock emails are paused', end( $mails )['subject'] );

		// More locked accounts get no mail, and the administrator is not told again.
		foreach ( array_slice( $users, 2 ) as $user ) {
			$this->fail_login( $user->user_login, PubPla_Gatekeeper_Lockout::threshold() );
		}
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertCount( 3, $this->mails() );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $users[3]->ID ) );

		// The message does not change, so the limit does not reveal which accounts exist.
		$this->fail_login( 'nobody', PubPla_Gatekeeper_Lockout::threshold() );
		$messages = array();
		foreach ( array( $users[3]->user_login, 'nobody' ) as $username ) {
			$error = wp_authenticate( $username, 'wrong-password' );
			$this->assertSame( PubPla_Gatekeeper_Lockout::ERROR_LOCKED, $error->get_error_code() );
			$messages[] = $error->get_error_message();
		}
		$this->assertSame( PubPla_Gatekeeper_Lockout::locked_error()->get_error_message(), $messages[0] );
		$this->assertSame( $messages[0], $messages[1] );
	}

	/**
	 * A locked account that reaches the limit while queued is told in the same request.
	 */
	public function test_limit_reached_in_queue() {
		$this->set_threshold( 0 );
		$this->set_limit( 1 );
		$users = $this->users( 2 );
		foreach ( $users as $user ) {
			$this->fail_login( $user->user_login, PubPla_Gatekeeper_Lockout::threshold() );
		}
		PubPla_Gatekeeper_Unlock_Email::send_queued();
		$this->assertSame( array( 'surge1@example.com', PubPla_Gatekeeper_Lockout_Alert::recipient() ), array_map( fn( $mail ) => $mail['to'][0][0], $this->mails() ) );
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Token::exists( $users[1]->ID ) );
	}

	/**
	 * A limit of 0 means no limit.
	 */
	public function test_no_limit() {
		$this->set_limit( 0 );
		PubPla_Gatekeeper_Rate_Counter::reset( PubPla_Gatekeeper_Unlock_Email::COUNTER );
		for ( $i = 0; $i < 30; $i++ ) {
			PubPla_Gatekeeper_Rate_Counter::increment( PubPla_Gatekeeper_Unlock_Email::COUNTER );
		}
		$this->assertFalse( PubPla_Gatekeeper_Unlock_Email::paused() );
	}
}
