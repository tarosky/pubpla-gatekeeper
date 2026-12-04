<?php
/**
 * WP-CLI コマンド
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inspect and manage PubPla Gatekeeper.
 */
class PubPla_Gatekeeper_Command extends WP_CLI_Command {

	/**
	 * Show the permission tier (T0-T4) of users.
	 *
	 * On multisite, the tier is the highest one across the sites the user belongs to.
	 *
	 * ## OPTIONS
	 *
	 * <user>...
	 * : User ID, login, or email.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pubpla-gatekeeper tier admin
	 *
	 * @param string[]              $args       Users.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function tier( $args, $assoc_args ) {
		$fetcher = new \WP_CLI\Fetchers\User();
		$rows    = array();
		foreach ( $fetcher->get_many( $args ) as $user ) {
			$rows[] = array(
				'ID'         => $user->ID,
				'user_login' => $user->user_login,
				'tier'       => PubPla_Gatekeeper_Tier::label( PubPla_Gatekeeper_Tier::of( $user ) ),
			);
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'user_login', 'tier' ) );
	}

	/**
	 * Show the state of users: lock, login lockout, pending password change, and demotion on the current site.
	 *
	 * `lockout` is the number of seconds until the lockout after failed logins ends.
	 *
	 * ## OPTIONS
	 *
	 * <user>...
	 * : User ID, login, or email.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pubpla-gatekeeper state admin
	 *     wp pubpla-gatekeeper state admin --url=example.com/site2
	 *
	 * @param string[]              $args       Users.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function state( $args, $assoc_args ) {
		$fetcher = new \WP_CLI\Fetchers\User();
		$rows    = array();
		foreach ( $fetcher->get_many( $args ) as $user ) {
			$lock     = PubPla_Gatekeeper_User_State::get_lock( $user->ID );
			$lockout  = PubPla_Gatekeeper_Lockout::remaining( PubPla_Gatekeeper_Lockout::user_key( $user->ID ) );
			$demotion = PubPla_Gatekeeper_User_State::get_demotion( $user->ID );
			$rows[]   = array(
				'ID'              => $user->ID,
				'user_login'      => $user->user_login,
				'lock'            => $lock ? $lock['reason'] : '',
				'lockout'         => $lockout ? $lockout : '',
				'password_change' => PubPla_Gatekeeper_User_State::needs_password_change( $user->ID ) ? 'pending' : '',
				'demoted_from'    => $demotion ? implode( ',', $demotion['roles'] ) : '',
			);
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'user_login', 'lock', 'lockout', 'password_change', 'demoted_from' ) );
	}

	/**
	 * Unlock users: the lock (including dormant), and the lockout after failed logins.
	 *
	 * ## OPTIONS
	 *
	 * <user>...
	 * : User ID, login, or email.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pubpla-gatekeeper unlock admin
	 *
	 * @param string[] $args Users.
	 */
	public function unlock( $args ) {
		$fetcher = new \WP_CLI\Fetchers\User();
		$failed  = false;
		foreach ( $fetcher->get_many( $args ) as $user ) {
			$key     = PubPla_Gatekeeper_Lockout::user_key( $user->ID );
			$locked  = PubPla_Gatekeeper_User_State::is_locked( $user->ID );
			$lockout = (bool) PubPla_Gatekeeper_Lockout::get_record( $key );
			if ( ! $locked && ! $lockout ) {
				\WP_CLI::warning( sprintf( '%s is not locked.', $user->user_login ) );
				continue;
			}
			// 失敗の記録は、ロックに達していなくても消す（数え直しにする）。
			if ( ( $locked && ! PubPla_Gatekeeper_User_State::unlock( $user->ID ) )
				|| ( $lockout && ! PubPla_Gatekeeper_Lockout::clear( $key ) ) ) {
				\WP_CLI::error( sprintf( 'Could not unlock %s.', $user->user_login ), false );
				$failed = true;
				continue;
			}
			\WP_CLI::success( sprintf( 'Unlocked %s.', $user->user_login ) );
		}
		if ( $failed ) {
			\WP_CLI::halt( 1 );
		}
	}
}
