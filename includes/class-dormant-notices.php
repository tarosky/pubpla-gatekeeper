<?php
/**
 * 休眠ユーザーのメール
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 本人への予告と、管理者へのまとめのメール（#6）
 *
 * 休眠中のログインで送る解除メールは PubPla_Gatekeeper_Unlock_Email が送る。
 */
class PubPla_Gatekeeper_Dormant_Notices {

	/**
	 * 本人に予告する
	 *
	 * メールのリンクは開いても生存確認にならない。ログインしたときだけ数える。
	 *
	 * @param WP_User $user    ユーザー
	 * @param int     $lock_at ロックする時刻
	 * @return bool 送ったか
	 */
	public static function warn( $user, $lock_at ) {
		$active = PubPla_Gatekeeper_Dormant_Users::last_active( $user->ID );
		$lines  = array(
			sprintf(
				/* translators: 1: user login, 2: site name */
				__( 'Your account (%1$s) on %2$s has not been used for a long time.', 'pubpla-gatekeeper' ),
				$user->user_login,
				self::site_name()
			),
			$active
				/* translators: %s: date */
				? sprintf( __( 'Last activity: %s', 'pubpla-gatekeeper' ), self::date( $active ) )
				: __( 'Last activity: none recorded', 'pubpla-gatekeeper' ),
			'',
			sprintf(
				/* translators: %s: date */
				__( 'If you do not log in by %s, logins to the account will be paused to protect the site. To keep using it, log in here:', 'pubpla-gatekeeper' ),
				self::date( $lock_at )
			),
			wp_login_url(),
			'',
			__( 'Even after logins are paused, you can log in again: enter your password, and we will send a link to log in to this address.', 'pubpla-gatekeeper' ),
			__( 'If you no longer need the account, ask the site administrator to delete it.', 'pubpla-gatekeeper' ),
		);
		$email  = array(
			'to'      => $user->user_email,
			/* translators: %s: site name */
			'subject' => sprintf( __( '[%s] Your account will be paused', 'pubpla-gatekeeper' ), self::site_name() ),
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
		return self::send( $email, 'warning', array( 'user' => $user ) );
	}

	/**
	 * その日の出来事を、管理者に1通で知らせる
	 *
	 * @param array<int, array{user_id: int, event: string, reason: string}> $events 出来事
	 * @return bool 送ったか
	 */
	public static function digest( $events ) {
		$groups = array();
		foreach ( $events as $event ) {
			$user = get_userdata( $event['user_id'] );
			if ( $user ) {
				$groups[ $event['event'] ][] = '- ' . $user->user_login . ' <' . $user->user_email . '>' . ( $event['reason'] ? ' (' . $event['reason'] . ')' : '' );
			}
		}
		$headings = array(
			'warned'      => __( 'Warned (logins will be paused unless they log in):', 'pubpla-gatekeeper' ),
			'locked'      => __( 'Paused (they can log in again with their password and a link sent by email):', 'pubpla-gatekeeper' ),
			'demoted'     => __( 'Demoted (roles removed on every site; application passwords deleted). To restore:', 'pubpla-gatekeeper' ) . ' wp pubpla-gatekeeper dormant restore <user>',
			'not_demoted' => __( 'Not demoted, because the site would have no administrator left. Check these accounts:', 'pubpla-gatekeeper' ),
			'bot'         => __( 'Used only with application passwords. They are not paused, so that integrations keep working. Move each integration to a separate account with only the role it needs:', 'pubpla-gatekeeper' ) . ' wp pubpla-gatekeeper integration add <user>',
		);
		$lines    = array(
			/* translators: %s: site name */
			sprintf( __( 'PubPla Gatekeeper checked accounts not used for a long time on %s.', 'pubpla-gatekeeper' ), self::site_name() ),
		);
		foreach ( $headings as $type => $heading ) {
			if ( empty( $groups[ $type ] ) ) {
				continue;
			}
			$lines[] = '';
			$lines[] = $heading;
			$lines   = array_merge( $lines, $groups[ $type ] );
		}
		if ( 1 === count( $lines ) ) {
			return false;
		}
		$lines[] = '';
		$lines[] = __( 'To see every account:', 'pubpla-gatekeeper' ) . ' wp pubpla-gatekeeper dormant list';
		$email   = array(
			'to'      => PubPla_Gatekeeper_Lockout_Alert::recipient(),
			/* translators: %s: site name */
			'subject' => sprintf( __( '[%s] Accounts not used for a long time', 'pubpla-gatekeeper' ), self::site_name() ),
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
		return self::send( $email, 'digest', array( 'events' => $events ) );
	}

	/**
	 * 送る
	 *
	 * @param array  $email 内容
	 * @param string $type  種類（warning, digest）
	 * @param array  $data  user（warning）, events（digest）
	 * @return bool
	 */
	private static function send( $email, $type, $data ) {
		/**
		 * 休眠ユーザーについてのメールの内容
		 *
		 * to を空にすると送らない。
		 *
		 * @param array  $email to, subject, message, headers
		 * @param string $type  種類（warning: 本人への予告, digest: 管理者へのまとめ）
		 * @param array  $data  user（warning）, events（digest）
		 */
		$email = apply_filters( 'pubpla_gatekeeper_dormant_email', $email, $type, $data );
		if ( empty( $email['to'] ) ) {
			return false;
		}
		return wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
	}

	/**
	 * サイト名（マルチサイトではネットワーク名）
	 *
	 * @return string
	 */
	private static function site_name() {
		return wp_specialchars_decode( (string) get_site_option( 'site_name', get_option( 'blogname' ) ), ENT_QUOTES );
	}

	/**
	 * 日付
	 *
	 * @param int $timestamp 時刻
	 * @return string
	 */
	private static function date( $timestamp ) {
		return wp_date( (string) get_option( 'date_format' ), $timestamp );
	}
}
