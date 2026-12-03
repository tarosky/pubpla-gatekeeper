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
}
