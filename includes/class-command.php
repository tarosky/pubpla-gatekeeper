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
				'integration'     => PubPla_Gatekeeper_Application_Passwords::is_integration( $user->ID ) ? 'yes' : '',
			);
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'user_login', 'lock', 'lockout', 'password_change', 'demoted_from', 'integration' ) );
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

	/**
	 * Manage integration accounts, which can use application passwords whatever their role, but cannot log in with a password.
	 *
	 * Making a user an integration account also logs them out everywhere.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - add
	 *   - remove
	 *   - list
	 * ---
	 *
	 * [<user>...]
	 * : User ID, login, or email. Required for add and remove.
	 *
	 * [--format=<format>]
	 * : Output format of list.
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
	 *     wp pubpla-gatekeeper integration add pubpla-bot
	 *     wp pubpla-gatekeeper integration list
	 *
	 * @param string[]              $args       Action and users.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function integration( $args, $assoc_args ) {
		$action = array_shift( $args );
		if ( 'list' === $action ) {
			$users = get_users(
				array(
					'blog_id'  => 0,
					'meta_key' => PubPla_Gatekeeper_Application_Passwords::INTEGRATION_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'orderby'  => 'ID',
				)
			);
			$rows  = array();
			foreach ( $users as $user ) {
				$rows[] = array(
					'ID'                    => $user->ID,
					'user_login'            => $user->user_login,
					'tier'                  => PubPla_Gatekeeper_Tier::label( PubPla_Gatekeeper_Tier::of( $user ) ),
					'application_passwords' => count( WP_Application_Passwords::get_user_application_passwords( $user->ID ) ),
				);
			}
			\WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'ID', 'user_login', 'tier', 'application_passwords' ) );
			return;
		}
		if ( ! $args ) {
			\WP_CLI::error( 'Specify at least one user.' );
		}
		$fetcher = new \WP_CLI\Fetchers\User();
		$failed  = false;
		foreach ( $fetcher->get_many( $args ) as $user ) {
			$done = 'add' === $action
				? PubPla_Gatekeeper_Application_Passwords::add_integration( $user->ID )
				: PubPla_Gatekeeper_Application_Passwords::remove_integration( $user->ID );
			if ( ! $done ) {
				\WP_CLI::error( sprintf( 'Could not update %s.', $user->user_login ), false );
				$failed = true;
				continue;
			}
			\WP_CLI::success(
				'add' === $action
					? sprintf( '%s is an integration account. It cannot log in with a password.', $user->user_login )
					: sprintf( '%s is no longer an integration account.', $user->user_login )
			);
		}
		if ( $failed ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Manage dormant users: privileged accounts not used for a long time.
	 *
	 * `check` warns, pauses, and demotes users whose time has come, and mails the administrator a summary. WP-Cron runs it daily; run it from the server's cron on sites with few visits. `list` shows every account that can become dormant (also as a CSV report for access reviews); it also works while the feature is off, to see who would be affected before turning it on. `restore` unlocks users and gives back the roles and super admin status that this feature removed.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - check
	 *   - list
	 *   - restore
	 * ---
	 *
	 * [<user>...]
	 * : User ID, login, or email. Required for restore.
	 *
	 * [--dry-run]
	 * : With check, only show what would happen.
	 *
	 * [--format=<format>]
	 * : Output format of check and list.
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
	 *     wp pubpla-gatekeeper dormant check --dry-run
	 *     wp pubpla-gatekeeper dormant list --format=csv > dormant.csv
	 *     wp pubpla-gatekeeper dormant restore editor
	 *
	 * @param string[]              $args       Action and users.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function dormant( $args, $assoc_args ) {
		$action = array_shift( $args );
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		if ( 'restore' === $action ) {
			if ( ! $args ) {
				\WP_CLI::error( 'Specify at least one user.' );
			}
			$fetcher = new \WP_CLI\Fetchers\User();
			foreach ( $fetcher->get_many( $args ) as $user ) {
				$restored = PubPla_Gatekeeper_Dormant_Sweep::restore( $user->ID );
				$network  = PubPla_Gatekeeper_Dormant_Sweep::pending_super_admin( $user->ID );
				if ( $network ) {
					\WP_CLI::warning( sprintf( 'Could not restore the super admin status of %1$s. Run this again on network %2$d (with its --url), and check that $super_admins is not defined.', $user->user_login, $network ) );
				}
				if ( $restored ) {
					\WP_CLI::success( sprintf( 'Restored %s.', $user->user_login ) );
				} elseif ( ! $network ) {
					\WP_CLI::warning( sprintf( '%s is not dormant or demoted.', $user->user_login ) );
				}
			}
			return;
		}
		if ( 'check' === $action ) {
			if ( ! PubPla_Gatekeeper_Dormant_Users::enabled() ) {
				\WP_CLI::error( sprintf( 'The %s feature is off.', PubPla_Gatekeeper_Dormant_Users::FEATURE ) );
			}
			$rows = array();
			foreach ( PubPla_Gatekeeper_Dormant_Sweep::run( null, \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) as $event ) {
				$user   = get_userdata( $event['user_id'] );
				$rows[] = array(
					'ID'         => $event['user_id'],
					'user_login' => $user ? $user->user_login : '',
					'event'      => $event['event'],
					'reason'     => $event['reason'],
				);
			}
			\WP_CLI\Utils\format_items( $format, $rows, array( 'ID', 'user_login', 'event', 'reason' ) );
			return;
		}
		$rows = array();
		$date = static function ( $timestamp ) {
			return $timestamp ? wp_date( 'Y-m-d', $timestamp ) : '';
		};
		foreach ( array_chunk( PubPla_Gatekeeper_Dormant_Users::candidates(), 200 ) as $ids ) {
			cache_users( $ids );
			foreach ( $ids as $user_id ) {
				$user = get_userdata( $user_id );
				if ( ! $user ) {
					continue;
				}
				$status = PubPla_Gatekeeper_Dormant_Users::evaluate( $user );
				$rows[] = array(
					'ID'                   => $user->ID,
					'user_login'           => $user->user_login,
					'user_email'           => $user->user_email,
					'tier'                 => PubPla_Gatekeeper_Tier::label( PubPla_Gatekeeper_Tier::of( $user ) ),
					'state'                => $status['state'],
					'last_active'          => $date( $status['last_active'] ),
					'application_password' => $date( PubPla_Gatekeeper_Dormant_Users::application_password_used( $user->ID ) ),
					'next'                 => $date( $status['next'] ),
				);
			}
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'ID', 'user_login', 'user_email', 'tier', 'state', 'last_active', 'application_password', 'next' ) );
	}
}
