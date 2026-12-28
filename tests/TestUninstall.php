<?php
/**
 * Tests for uninstall.php.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Deleting the plugin removes everything it stored, and nothing else.
 */
class TestUninstall extends WP_UnitTestCase {

	/**
	 * Run uninstall.php as core does.
	 */
	private function uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'pubpla-gatekeeper/pubpla-gatekeeper.php' );
		}
		include dirname( __DIR__ ) . '/uninstall.php';
	}

	/**
	 * Names of the rows the plugin left in the database.
	 *
	 * @return string[]
	 */
	private function stored() {
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( 'gatekeeper' ) . '%';
		$names = array_merge(
			$wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ),
			$wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like ) )
		);
		if ( is_multisite() ) {
			$names = array_merge( $names, $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like ) ) );
		}
		// The daily jobs are in the cron option, and are removed when the plugin is deactivated.
		return array_values( array_unique( $names ) );
	}

	/**
	 * Store every kind of data through the plugin itself.
	 *
	 * @param int $user_id User ID.
	 */
	private function store_everything( $user_id ) {
		foreach ( array_keys( PubPla_Gatekeeper_Settings::defaults() ) as $feature ) {
			update_site_option( 'pubpla_gatekeeper_feature_' . $feature, 1 );
		}
		foreach ( PubPla_Gatekeeper_Settings::numbers() as $key => $number ) {
			update_site_option( 'pubpla_gatekeeper_' . $key, $number['default'] );
		}
		PubPla_Gatekeeper_Login_Errors::dummy_hash();
		PubPla_Gatekeeper_Dormant_Users::start();
		PubPla_Gatekeeper_Dormant_Users::touch( $user_id );
		update_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Users::WARNED_META, time() );
		update_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Users::DEMOTED_META, time() );
		update_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Sweep::NOTICE_META, array( 'bot' => time() ) );
		update_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Sweep::SUPER_ADMIN_META, 1 );
		PubPla_Gatekeeper_Application_Passwords::add_integration( $user_id );
		PubPla_Gatekeeper_Unlock_Token::issue( $user_id );
		PubPla_Gatekeeper_User_State::require_password_change( $user_id );
		PubPla_Gatekeeper_User_State::lock( $user_id );
		PubPla_Gatekeeper_User_State::demote( $user_id, '' );
		PubPla_Gatekeeper_Rate_Counter::increment( 'login_failures' );
		set_site_transient( PubPla_Gatekeeper_Lockout_Alert::SENT_PREFIX . 'failures', time(), HOUR_IN_SECONDS );
		set_site_transient( PubPla_Gatekeeper_Application_Password_Notices::REFUSED_PREFIX . $user_id, time(), HOUR_IN_SECONDS );
		set_site_transient( PubPla_Gatekeeper_Lockout::user_key( $user_id ), array( 'count' => 1 ), HOUR_IN_SECONDS );
	}

	/**
	 * Nothing of the plugin is left, and the roles it removed do not come back.
	 */
	public function test_removes_everything() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->store_everything( $user_id );
		// 15 settings and starting values, 9 kinds of user meta, and 4 transients.
		$this->assertGreaterThanOrEqual( 28, count( $this->stored() ) );

		$this->uninstall();

		$this->assertSame( array(), $this->stored() );
		$this->assertFalse( get_site_option( 'pubpla_gatekeeper_feature_two_factor' ), 'The cache is cleared too.' );
		$this->assertFalse( PubPla_Gatekeeper_User_State::is_locked( $user_id ) );
		$this->assertSame( array(), get_userdata( $user_id )->roles );
	}

	/**
	 * Data of core and other plugins is kept, even when the name looks similar.
	 */
	public function test_keeps_other_data() {
		global $wpdb;
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'App' ) );
		// "_" is a wildcard in LIKE unless it is escaped.
		update_site_option( 'pubplaXgatekeeperXother', 'keep' );
		update_site_option( 'other_pubpla_gatekeeper_x', 'keep' );
		update_user_meta( $user_id, 'other_pubpla_gatekeeper_demotion', 'keep' );
		update_user_meta( $user_id, $wpdb->base_prefix . 'other_pubpla_gatekeeper_demotion', 'keep' );

		$this->uninstall();

		$this->assertSame( 'keep', get_site_option( 'pubplaXgatekeeperXother' ) );
		$this->assertSame( 'keep', get_site_option( 'other_pubpla_gatekeeper_x' ) );
		$this->assertSame( 'keep', get_user_meta( $user_id, 'other_pubpla_gatekeeper_demotion', true ) );
		$this->assertSame( 'keep', get_user_meta( $user_id, $wpdb->base_prefix . 'other_pubpla_gatekeeper_demotion', true ) );
		$this->assertCount( 1, WP_Application_Passwords::get_user_application_passwords( $user_id ) );
		$this->assertSame( array( 'editor' ), get_userdata( $user_id )->roles );
	}

	/**
	 * Demotions are stored per site, and settings per network.
	 *
	 * @group ms-required
	 */
	public function test_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create();
		$blog_id = self::factory()->blog->create();
		add_user_to_blog( $blog_id, $user_id, 'administrator' );
		switch_to_blog( $blog_id );
		PubPla_Gatekeeper_User_State::demote( $user_id, '' );
		restore_current_blog();
		$network_id = self::factory()->network->create();
		update_network_option( $network_id, 'pubpla_gatekeeper_dormant_days', 120 );
		// Left from when the site was not a multisite.
		update_option( 'pubpla_gatekeeper_feature_lockout', 1 );
		update_option( '_site_transient_pubpla_gatekeeper_rate_login_failures', array() );
		$this->assertCount( 4, $this->stored() );

		$this->uninstall();

		$this->assertSame( array(), $this->stored() );
		$this->assertFalse( get_network_option( $network_id, 'pubpla_gatekeeper_dormant_days' ) );
	}
}
