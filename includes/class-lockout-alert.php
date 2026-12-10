<?php
/**
 * サイト全体のログイン失敗の警告
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 管理者に知らせる（#5）
 *
 * - サイト全体のログイン失敗が、直近1時間で閾値（既定 100）に達したとき。アカウントあたりの
 *   回数を閾値未満に抑えて多数のアカウントを試す攻撃（パスワードスプレー）は、ロックでは
 *   気づけないので、失敗の数で見る。
 * - ロック解除メールが上限に達して、個別のメールを止めたとき（PubPla_Gatekeeper_Unlock_Email）。
 *
 * どちらも種類ごとに 24 時間に1通。攻撃が続いても、管理者のメールボックスを埋めない。
 * 送ったことは transient で覚えるので、同時のリクエストがまれに2通送ることはある。
 */
class PubPla_Gatekeeper_Lockout_Alert {

	/**
	 * 失敗を数える名前（PubPla_Gatekeeper_Rate_Counter）
	 */
	const COUNTER = 'login_failures';

	/**
	 * 失敗が多いときの通知
	 */
	const TYPE_FAILURES = 'failures';

	/**
	 * ロック解除メールを止めたときの通知
	 */
	const TYPE_UNLOCK_PAUSED = 'unlock_email_paused';

	/**
	 * 通知したことを覚える transient の接頭辞
	 */
	const SENT_PREFIX = 'pubpla_gatekeeper_alert_sent_';

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_action( 'wp_login_failed', array( __CLASS__, 'record_failure' ), 30, 2 );
	}

	/**
	 * 失敗が多いと判断する、直近1時間の失敗の数
	 *
	 * @return int 0 なら通知しない
	 */
	public static function threshold() {
		/**
		 * 管理者に知らせる、サイト全体のログイン失敗の数（直近1時間）
		 *
		 * @param int $threshold 回数。0 なら知らせない
		 */
		return max( 0, (int) apply_filters( 'pubpla_gatekeeper_alert_threshold', 100 ) );
	}

	/**
	 * 同じ種類の通知の間隔（秒）
	 *
	 * @return int
	 */
	public static function interval() {
		/**
		 * 同じ種類の通知を再び送るまでの秒数
		 *
		 * @param int $interval 秒
		 */
		return max( HOUR_IN_SECONDS, (int) apply_filters( 'pubpla_gatekeeper_alert_interval', DAY_IN_SECONDS ) );
	}

	/**
	 * ログインの失敗を数え、多ければ知らせる
	 *
	 * 存在しないユーザー名でも同じように数える。送るかどうかはサイト全体の状態で決まるので、
	 * ここで送っても、応答時間からアカウントの存在は分からない。
	 * 正しい資格情報を権限などで拒否したものは、攻撃ではないので数えない。
	 *
	 * @param string        $username ユーザー名かメールアドレス
	 * @param WP_Error|null $error    失敗の理由
	 */
	public static function record_failure( $username = '', $error = null ) {
		if ( ! PubPla_Gatekeeper_Lockout::enabled() || PubPla_Gatekeeper_Application_Passwords::is_refusal( $error ) ) {
			return;
		}
		$count     = PubPla_Gatekeeper_Rate_Counter::increment( self::COUNTER );
		$threshold = self::threshold();
		if ( $threshold && $count >= $threshold ) {
			self::notify( self::TYPE_FAILURES, $count );
		}
	}

	/**
	 * 管理者に知らせる（種類ごとに間隔をあける）
	 *
	 * @param string $type  種類（TYPE_*）
	 * @param int    $count 直近1時間の件数
	 * @return bool 送ったか
	 */
	public static function notify( $type, $count ) {
		$key = self::SENT_PREFIX . $type;
		if ( get_site_transient( $key ) ) {
			return false;
		}
		// 送る前に記録する。送れなくても、失敗のたびに送り直さない。
		set_site_transient( $key, time(), self::interval() );
		$email = self::email( $type, $count );
		if ( ! $email ) {
			return false;
		}
		return wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
	}

	/**
	 * 通知の宛先（ネットワークの管理者。単一サイトではサイトの管理者）
	 *
	 * @return string
	 */
	public static function recipient() {
		return (string) get_site_option( 'admin_email' );
	}

	/**
	 * 通知の内容
	 *
	 * @param string $type  種類（TYPE_*）
	 * @param int    $count 直近1時間の件数
	 * @return array{to:string, subject:string, message:string, headers:string|string[]}|null 送らないときは null
	 */
	public static function email( $type, $count ) {
		$site  = wp_specialchars_decode( (string) get_site_option( 'site_name', get_option( 'blogname' ) ), ENT_QUOTES );
		$hours = (int) floor( self::interval() / HOUR_IN_SECONDS );
		switch ( $type ) {
			case self::TYPE_FAILURES:
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] Many failed logins', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					/* translators: %d: number of failed logins */
					sprintf( _n( 'There was %d failed login in the last hour.', 'There were %d failed logins in the last hour.', $count, 'pubpla-gatekeeper' ), $count ),
					__( 'Someone may be trying passwords on many accounts. Each account is paused after too many failures, but attacks that try only a few passwords on each account are not stopped by that.', 'pubpla-gatekeeper' ),
					'',
					__( 'Consider asking users to use strong, unique passwords, and limiting access to the login screen.', 'pubpla-gatekeeper' ),
				);
				break;
			case self::TYPE_UNLOCK_PAUSED:
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] Unlock emails are paused', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					/* translators: %d: number of emails */
					sprintf( _n( '%d email with a login link was sent to a locked account in the last hour.', '%d emails with a login link were sent to locked accounts in the last hour.', $count, 'pubpla-gatekeeper' ), $count ),
					__( 'Many accounts are being attacked, so no more of these emails are sent for now, to keep your mail server from being flooded. They start again when fewer have been sent in the last hour.', 'pubpla-gatekeeper' ),
					'',
					__( 'Meanwhile, locked users who get no email are asked to wait or contact the site administrator. Each account can log in again when the failures stop. To unlock an account now, run:', 'pubpla-gatekeeper' ),
					'wp pubpla-gatekeeper unlock <user>',
				);
				break;
			default:
				return null;
		}
		$lines[] = '';
		/* translators: %d: hours */
		$lines[] = sprintf( _n( 'You will not get this notice again for %d hour.', 'You will not get this notice again for %d hours.', $hours, 'pubpla-gatekeeper' ), $hours );
		$email   = array(
			'to'      => self::recipient(),
			'subject' => $subject,
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
		/**
		 * 管理者への通知の内容
		 *
		 * @param array  $email to, subject, message, headers
		 * @param string $type  種類（failures か unlock_email_paused）
		 * @param int    $count 直近1時間の件数
		 */
		$email = apply_filters( 'pubpla_gatekeeper_alert_email', $email, $type, $count );
		return empty( $email['to'] ) ? null : $email;
	}
}
