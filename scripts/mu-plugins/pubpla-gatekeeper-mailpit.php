<?php
/**
 * Plugin Name: PubPla Gatekeeper development mail (Mailpit)
 * Description: Sends all mail from the wp-env development environment to Mailpit (#28). Mapped only in development; tests keep core's mock mailer.
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'phpmailer_init',
	function ( $phpmailer ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		$phpmailer->isSMTP();
		$phpmailer->Host        = 'mailpit';
		$phpmailer->Port        = 1025;
		$phpmailer->SMTPAuth    = false;
		$phpmailer->SMTPAutoTLS = false;
		// phpcs:enable
	}
);

// Core's default sender (wordpress@localhost) is not a valid address, so PHPMailer refuses it.
add_filter(
	'wp_mail_from',
	function ( $from ) {
		return '@localhost' === substr( $from, -10 ) ? 'wordpress@example.com' : $from;
	}
);
