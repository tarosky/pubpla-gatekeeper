<?php
/**
 * Tests for permission tiers.
 *
 * @package PubPla_Gatekeeper
 */

/**
 * Permission tiers (T0-T4).
 */
class TestTier extends WP_UnitTestCase {

	/**
	 * Remove filters and custom roles.
	 */
	public function tear_down() {
		remove_all_filters( 'pubpla_gatekeeper_tier_capabilities' );
		remove_all_filters( 'pubpla_gatekeeper_user_tier' );
		remove_role( 'pubpla_options_only' );
		parent::tear_down();
	}

	/**
	 * Default roles map to tiers. On multisite, only super admins can manage plugins, so site admins are T3.
	 *
	 * @dataProvider provider_roles
	 * @param string $role   Role.
	 * @param int    $single Expected tier on a single site.
	 * @param int    $multi  Expected tier on multisite.
	 */
	public function test_roles( $role, $single, $multi ) {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		$this->assertSame( is_multisite() ? $multi : $single, PubPla_Gatekeeper_Tier::of( $user_id ) );
	}

	/**
	 * Roles.
	 *
	 * @return array
	 */
	public function provider_roles() {
		return array(
			'subscriber'    => array( 'subscriber', 0, 0 ),
			'contributor'   => array( 'contributor', 1, 1 ),
			'author'        => array( 'author', 1, 1 ),
			'editor'        => array( 'editor', 2, 2 ),
			'administrator' => array( 'administrator', 4, 3 ),
		);
	}

	/**
	 * A WP_User object gives the same result as its ID.
	 */
	public function test_user_object() {
		$user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T2, PubPla_Gatekeeper_Tier::of( $user ) );
	}

	/**
	 * On a single site, the object passed in is used as is, including capabilities changed in memory.
	 */
	public function test_single_site_uses_given_object() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Multisite reloads the user for each site.' );
		}
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->allcaps['manage_options'] = true;
		$this->assertSame( PubPla_Gatekeeper_Tier::T3, PubPla_Gatekeeper_Tier::of( $user ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user->ID ) );
	}

	/**
	 * The current site is restored even when a filter throws.
	 */
	public function test_multisite_restores_site_on_exception() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $user_id, 'editor' );
		add_filter(
			'pubpla_gatekeeper_tier_capabilities',
			function ( $capabilities ) use ( $site_id ) {
				if ( get_current_blog_id() === $site_id ) {
					throw new RuntimeException( 'boom' );
				}
				return $capabilities;
			}
		);
		try {
			PubPla_Gatekeeper_Tier::of( $user_id );
			$this->fail( 'The exception should propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertSame( get_main_site_id(), get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	/**
	 * Users without a role, and missing users, are T0.
	 */
	public function test_no_role_and_missing_user() {
		$user_id = self::factory()->user->create( array( 'role' => '' ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user_id ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( 999999 ) );
	}

	/**
	 * Custom roles are judged by their capabilities, not their name.
	 */
	public function test_custom_role() {
		add_role( 'pubpla_options_only', 'Options only', array( 'read' => true, 'manage_options' => true ) );
		$user_id = self::factory()->user->create( array( 'role' => 'pubpla_options_only' ) );
		$this->assertSame( PubPla_Gatekeeper_Tier::T3, PubPla_Gatekeeper_Tier::of( $user_id ) );
	}

	/**
	 * When plugin and theme management is denied (as with DISALLOW_FILE_MODS), admins drop to T3.
	 */
	public function test_file_mods_denied() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Site admins are already T3 on multisite.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$deny    = function ( $caps, $cap ) {
			return in_array( $cap, array( 'install_plugins', 'upload_plugins', 'edit_plugins', 'edit_themes', 'update_core' ), true ) ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$tier = PubPla_Gatekeeper_Tier::of( $user_id );
		remove_filter( 'map_meta_cap', $deny, 10 );
		$this->assertSame( PubPla_Gatekeeper_Tier::T3, $tier );
	}

	/**
	 * The capabilities for each tier can be changed.
	 */
	public function test_capabilities_filter() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		add_filter(
			'pubpla_gatekeeper_tier_capabilities',
			function ( $capabilities ) {
				$capabilities[ PubPla_Gatekeeper_Tier::T2 ][] = 'publish_posts';
				return $capabilities;
			}
		);
		$this->assertSame( PubPla_Gatekeeper_Tier::T2, PubPla_Gatekeeper_Tier::of( $user_id ) );
	}

	/**
	 * The result can be changed, and stays within T0-T4.
	 *
	 * @dataProvider provider_user_tier_filter
	 * @param int $filtered Value returned by the filter.
	 * @param int $expected Expected tier.
	 */
	public function test_user_tier_filter( $filtered, $expected ) {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_filter(
			'pubpla_gatekeeper_user_tier',
			function () use ( $filtered ) {
				return $filtered;
			}
		);
		$this->assertSame( $expected, PubPla_Gatekeeper_Tier::of( $user_id ) );
	}

	/**
	 * Filtered values.
	 *
	 * @return array
	 */
	public function provider_user_tier_filter() {
		return array(
			'raise'     => array( 3, 3 ),
			'too high'  => array( 9, 4 ),
			'too low'   => array( -1, 0 ),
			'as string' => array( '2', 2 ),
		);
	}

	/**
	 * Comparison helper.
	 */
	public function test_at_least() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertTrue( PubPla_Gatekeeper_Tier::at_least( $user_id, PubPla_Gatekeeper_Tier::T2 ) );
		$this->assertFalse( PubPla_Gatekeeper_Tier::at_least( $user_id, PubPla_Gatekeeper_Tier::T3 ) );
	}

	/**
	 * On multisite, the highest tier across the user's sites wins, whichever site is current.
	 */
	public function test_multisite_highest_site_wins() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $user_id, 'administrator' );

		$this->assertSame( PubPla_Gatekeeper_Tier::T3, PubPla_Gatekeeper_Tier::of( $user_id ) );
		$this->assertSame( get_main_site_id(), get_current_blog_id(), 'The current site is restored.' );

		switch_to_blog( $site_id );
		$this->assertSame( PubPla_Gatekeeper_Tier::T3, PubPla_Gatekeeper_Tier::of( $user_id ) );
		restore_current_blog();
	}

	/**
	 * Super admins are T4, even without a role on any site.
	 */
	public function test_multisite_super_admin() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		remove_user_from_blog( $user_id, get_main_site_id() );
		grant_super_admin( $user_id );
		$this->assertSame( PubPla_Gatekeeper_Tier::T4, PubPla_Gatekeeper_Tier::of( $user_id ) );
		revoke_super_admin( $user_id );
	}

	/**
	 * Network users who belong to no site are T0.
	 */
	public function test_multisite_no_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		remove_user_from_blog( $user_id, get_main_site_id() );
		$this->assertSame( PubPla_Gatekeeper_Tier::T0, PubPla_Gatekeeper_Tier::of( $user_id ) );
	}
}
