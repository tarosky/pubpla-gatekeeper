<?php
/**
 * ロック解除メール
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * ロックされたアカウントの持ち主に、ロック中でもログインできるリンクを送る（#5）
 *
 * - ロック中の失敗のたびに、有効なトークンがなければメールを送る。有効なトークンがある間は
 *   送らないので、攻撃が続いてもメールはトークンの有効期間（既定 1 時間）に1通まで。
 *   ボタンで送らせる方式にしないのは、メール爆撃の入口を増やさないため。
 * - リンクはトークンを埋め込んだログインフォームを開くだけで、開いてもトークンは消費しない
 *   （メールのゲートウェイがリンクを開いても問題ない）。フォームから POST したときだけ、
 *   ロック中でもパスワードを照合する。トークンは照合の前に消費する（成否を問わず1回きり）。
 * - アカウントのロックは解かない。リンクを受け取った人だけがログインできる。
 * - メールは応答を返したあとに送る（fastcgi_finish_request() などが使えるとき）。送るのは
 *   実在するアカウントだけなので、送る時間が応答に乗ると、アカウントの存在が分かる。
 * - サイト全体で直近1時間に送った数が上限（既定 20）に達したら、個別のメールを止めて、
 *   管理者に知らせる。多数のアカウントへのリスト型攻撃で、サイトのメール送信を使い切らないため。
 */
class PubPla_Gatekeeper_Unlock_Email {

	/**
	 * wp-login.php の action
	 */
	const ACTION = 'pubpla-gatekeeper-unlock';

	/**
	 * ログインフォームでトークンを送るフィールド
	 */
	const FIELD = 'pubpla_gatekeeper_unlock_token';

	/**
	 * 送った数を数える名前（PubPla_Gatekeeper_Rate_Counter）
	 */
	const COUNTER = 'unlock_emails';

	/**
	 * 応答のあとに送るユーザー ID
	 *
	 * @var int[]
	 */
	private static $queue = array();

	/**
	 * 応答のあとに、メールを止めたことを管理者に知らせるか
	 *
	 * @var bool
	 */
	private static $notify_paused = false;

	/**
	 * フックを登録する
	 */
	public static function register() {
		// ロックの記録（優先度 10）のあとで判定する。
		add_action( 'wp_login_failed', array( __CLASS__, 'maybe_send' ), 20 );
		add_filter( 'pubpla_gatekeeper_lockout_bypass', array( __CLASS__, 'bypass' ), 10, 2 );
		add_action( 'pubpla_gatekeeper_lockout_cleared', array( __CLASS__, 'lockout_cleared' ) );
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), PubPla_Gatekeeper_Lockout::PRIORITY + 5, 2 );
		add_action( 'login_form_' . self::ACTION, array( __CLASS__, 'render_form' ) );
	}

	/**
	 * サイト全体で、直近1時間に送ってよいメールの数
	 *
	 * @return int 0 なら上限なし
	 */
	public static function limit() {
		/**
		 * ロック解除メールの上限（サイト全体、直近1時間）
		 *
		 * @param int $limit 通数。0 なら上限なし
		 */
		return max( 0, (int) apply_filters( 'pubpla_gatekeeper_unlock_email_limit', 20 ) );
	}

	/**
	 * 上限に達して、メールを止めているか
	 *
	 * @return bool
	 */
	public static function paused() {
		$limit = self::limit();
		return $limit && PubPla_Gatekeeper_Rate_Counter::count( self::COUNTER ) >= $limit;
	}

	/**
	 * ロック中の失敗なら、トークンを発行してメールを送る
	 *
	 * @param string $username ユーザー名かメールアドレス
	 */
	public static function maybe_send( $username ) {
		if ( ! PubPla_Gatekeeper_Lockout::enabled() ) {
			return;
		}
		foreach ( PubPla_Gatekeeper_Lockout::keys( $username ) as $key ) {
			if ( ! PubPla_Gatekeeper_Lockout::is_locked_out( $key ) ) {
				continue;
			}
			$user_id = PubPla_Gatekeeper_Lockout::user_of( $key );
			if ( ! $user_id || in_array( $user_id, self::$queue, true ) || PubPla_Gatekeeper_Unlock_Token::exists( $user_id ) ) {
				continue;
			}
			if ( self::paused() ) {
				// 知らせるのも応答のあと。実在するアカウントのときだけ起きるので。
				self::$notify_paused = true;
			} else {
				self::$queue[] = $user_id;
			}
			if ( ! has_action( 'shutdown', array( __CLASS__, 'send_queued' ) ) ) {
				add_action( 'shutdown', array( __CLASS__, 'send_queued' ), PHP_INT_MAX );
			}
		}
	}

	/**
	 * 応答を返してから、たまったメールを送る
	 */
	public static function send_queued() {
		$queue       = self::$queue;
		self::$queue = array();
		if ( ! $queue && ! self::$notify_paused ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		foreach ( $queue as $user_id ) {
			self::send( $user_id );
		}
		// send() でも上限に達したら立つ。
		if ( self::$notify_paused ) {
			self::$notify_paused = false;
			PubPla_Gatekeeper_Lockout_Alert::notify( PubPla_Gatekeeper_Lockout_Alert::TYPE_UNLOCK_PAUSED, PubPla_Gatekeeper_Rate_Counter::count( self::COUNTER ) );
		}
	}

	/**
	 * トークンを発行して、メールを送る
	 *
	 * 送れなかったら、トークンを消す（次の失敗で、もう一度送る）。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 送れたか
	 */
	public static function send( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		// 同じアカウントへの失敗が重なると、どれもキューに入れた時点ではトークンがない。
		// 送る直前にもう一度確かめて、重複を減らす（完全には防げない）。
		if ( PubPla_Gatekeeper_Unlock_Token::exists( $user->ID ) ) {
			return false;
		}
		// キューにたまっている間に上限に達することもある（管理者には send_queued() が知らせる）。
		if ( self::paused() ) {
			return false;
		}
		$token = PubPla_Gatekeeper_Unlock_Token::issue( $user->ID );
		if ( false === $token ) {
			return false;
		}
		$email = self::email( $user, self::url( $user->ID, $token ) );
		// 送れなくても数える。メールサーバーに送ろうとした回数を抑えるため。
		// 上限に達したかは数えた時点で決める。送り終えてから数え直すと、その間に古い枠が
		// 期間外になって、上限に達したことを見落とす。
		$count = PubPla_Gatekeeper_Rate_Counter::increment( self::COUNTER );
		if ( self::limit() && $count >= self::limit() ) {
			self::$notify_paused = true;
		}
		$sent = wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
		if ( ! $sent ) {
			PubPla_Gatekeeper_Unlock_Token::delete( $user->ID );
		}
		return $sent;
	}

	/**
	 * トークン付きのフォームの URL
	 *
	 * トークンを「key」で渡さない。wp-login.php は ?key= があるとパスワードの再設定に切り替える。
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $token   トークン
	 * @return string
	 */
	public static function url( $user_id, $token ) {
		return add_query_arg(
			array(
				'action' => self::ACTION,
				'user'   => (int) $user_id,
				'token'  => rawurlencode( $token ),
			),
			wp_login_url()
		);
	}

	/**
	 * メールの内容
	 *
	 * @param WP_User $user ユーザー
	 * @param string  $url  トークン付きのフォームの URL
	 * @return array{to:string, subject:string, message:string, headers:string|string[]}
	 */
	public static function email( $user, $url ) {
		$site    = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		$minutes = (int) floor( PubPla_Gatekeeper_Unlock_Token::ttl() / MINUTE_IN_SECONDS );
		$lines   = array(
			/* translators: %s: site name */
			sprintf( __( 'There have been too many failed attempts to log in to your account on %s, so logins to it are paused.', 'pubpla-gatekeeper' ), $site ),
			'',
			sprintf(
				/* translators: %d: minutes */
				_n(
					'If it was you, log in from the link below. The link works only once and expires in %d minute.',
					'If it was you, log in from the link below. The link works only once and expires in %d minutes.',
					$minutes,
					'pubpla-gatekeeper'
				),
				$minutes
			),
			$url,
			'',
			__( 'If it was not you, someone is trying to guess your password. If you use the same password on other sites, it may have leaked. Change your password here:', 'pubpla-gatekeeper' ),
			wp_lostpassword_url(),
		);
		$email   = array(
			'to'      => $user->user_email,
			/* translators: %s: site name */
			'subject' => sprintf( __( '[%s] Logins to your account are paused', 'pubpla-gatekeeper' ), $site ),
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
		/**
		 * ロック解除メールの内容
		 *
		 * @param array   $email to, subject, message, headers
		 * @param WP_User $user  ユーザー
		 * @param string  $url   トークン付きのフォームの URL
		 */
		return apply_filters( 'pubpla_gatekeeper_unlock_email', $email, $user, $url );
	}

	/**
	 * POST されたトークンが正しければ、ロック中でも照合させる
	 *
	 * トークンは照合の前に消費する。パスワードを間違えたら、もう使えない。
	 *
	 * @param bool    $bypass 照合させるか
	 * @param WP_User $user   ユーザー
	 * @return bool
	 */
	public static function bypass( $bypass, $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- トークンそのものが検証になる。
		$token = isset( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : '';
		if ( ! is_string( $token ) || '' === $token ) {
			return $bypass;
		}
		return PubPla_Gatekeeper_Unlock_Token::consume( $user->ID, $token ) || $bypass;
	}

	/**
	 * パスワードでログインできたら、トークンを消す
	 *
	 * ロックの記録が期限切れで残っていなくても消す（lockout_cleared は起きない）。残っていると、
	 * 次にロックされたときにメールが送られない。
	 *
	 * @param WP_User|WP_Error|null $user     ここまでの判定
	 * @param string                $username ユーザー名かメールアドレス
	 * @return WP_User|WP_Error|null
	 */
	public static function authenticate( $user, $username ) {
		if ( $user instanceof WP_User && '' !== trim( (string) $username ) && PubPla_Gatekeeper_Lockout::enabled() ) {
			PubPla_Gatekeeper_Unlock_Token::delete( $user->ID );
		}
		return $user;
	}

	/**
	 * ロックが解けたら、トークンも消す
	 *
	 * 残っていると、次に攻撃されたときにメールが送られない。
	 *
	 * @param int $user_id ユーザー ID（存在しないときは 0）
	 */
	public static function lockout_cleared( $user_id ) {
		if ( $user_id ) {
			PubPla_Gatekeeper_Unlock_Token::delete( $user_id );
		}
	}

	/**
	 * トークン付きのログインフォームを表示する（トークンは消費しない）
	 */
	public static function render_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- トークンそのものが検証になる。
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$token   = isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		// phpcs:enable
		$user = $user_id ? get_userdata( $user_id ) : false;

		nocache_headers();
		// URL にトークンがあるので、Referer に載せない。コアは login_header() の中で
		// strict-origin-when-cross-origin の meta を登録し、同じオリジンには URL を送ってしまう。
		// 登録はこのあとなので、login_head の中で外す。
		header( 'Referrer-Policy: no-referrer' );
		add_action(
			'login_head',
			function () {
				remove_action( 'login_head', 'wp_strict_cross_origin_referrer' );
				echo '<meta name="referrer" content="no-referrer" />' . "\n";
			},
			1
		);
		if ( ! $user || ! PubPla_Gatekeeper_Lockout::enabled() || ! PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token ) ) {
			login_header(
				__( 'Log In', 'pubpla-gatekeeper' ),
				'',
				new WP_Error( 'pubpla_gatekeeper_invalid_unlock_link', esc_html__( 'This link is invalid or has expired.', 'pubpla-gatekeeper' ) )
			);
			printf( '<p id="nav"><a href="%s">%s</a></p>', esc_url( wp_login_url() ), esc_html__( 'Log in', 'pubpla-gatekeeper' ) );
			login_footer();
			exit;
		}

		login_header(
			__( 'Log In', 'pubpla-gatekeeper' ),
			'<p class="message">' . esc_html__( 'Enter your password to log in. This form works only once.', 'pubpla-gatekeeper' ) . '</p>'
		);
		$field = sprintf( '<input type="hidden" name="%s" value="%s" />', esc_attr( self::FIELD ), esc_attr( $token ) );
		add_filter(
			'login_form_middle',
			function ( $content ) use ( $field ) {
				return $content . $field;
			}
		);
		wp_login_form(
			array(
				'value_username' => $user->user_login,
				'redirect'       => admin_url(),
			)
		);
		login_footer( 'user_pass' );
		exit;
	}
}
