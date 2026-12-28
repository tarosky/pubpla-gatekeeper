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
 * - リンクはそのサイトの普段のログイン画面を開く。トークンは login_form などのフックで、隠し項目
 *   としてフォームに足す。専用の画面を作らないのは、ログイン画面を置き換えるプラグインでも
 *   同じように動くようにするため（#43）。
 * - 開いてもトークンは消費しない（メールのゲートウェイがリンクを開いても問題ない）。フォームから
 *   POST したときだけ、ロック中でもパスワードを照合する。トークンは照合の前に消費する（成否を
 *   問わず1回きり）。
 * - アカウントのロックは解かない。リンクを受け取った人だけがログインできる。
 * - メールは応答を返したあとに送る（fastcgi_finish_request() などが使えるとき）。送るのは
 *   実在するアカウントだけなので、送る時間が応答に乗ると、アカウントの存在が分かる。
 * - サイト全体で直近1時間に送った数が上限（既定 20）に達したら、個別のメールを止めて、
 *   管理者に知らせる。多数のアカウントへのリスト型攻撃で、サイトのメール送信を使い切らないため。
 * - 休眠中のアカウント（#6）に正しいパスワードが入ったときも、同じ仕組みで送る（文面だけが違う）。
 */
class PubPla_Gatekeeper_Unlock_Email {

	/**
	 * リンクの URL でユーザー ID を渡すパラメーター
	 */
	const QUERY_USER = 'pubpla_gatekeeper_user';

	/**
	 * リンクの URL でトークンを渡すパラメーター
	 */
	const QUERY_TOKEN = 'pubpla_gatekeeper_token';

	/**
	 * ログインフォームでトークンを送るフィールド
	 */
	const FIELD = 'pubpla_gatekeeper_unlock_token';

	/**
	 * 送った数を数える名前（PubPla_Gatekeeper_Rate_Counter）
	 */
	const COUNTER = 'unlock_emails';

	/**
	 * メールの種類: 失敗が多くてロックされた（#5）
	 */
	const TYPE_LOCKOUT = 'lockout';

	/**
	 * メールの種類: 休眠中（#6）
	 */
	const TYPE_DORMANT = 'dormant';

	/**
	 * 応答のあとに送るメール（ユーザー ID => 種類）
	 *
	 * @var array<int, string>
	 */
	private static $queue = array();

	/**
	 * このログインの試行で、トークンを消費したユーザーの ID
	 *
	 * ロック中の照合（bypass）と休眠の解除（PubPla_Gatekeeper_Dormant_Users）の両方が使うので、
	 * 1回の試行で消費したことを覚えておく。
	 *
	 * @var int[]
	 */
	private static $consumed = array();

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
		add_action( 'init', array( __CLASS__, 'protect_url' ) );
		// wp-login.php と、ログイン画面を置き換えるプラグイン。
		add_action( 'login_form', array( __CLASS__, 'print_field' ) );
		add_filter( 'wp_login_errors', array( __CLASS__, 'add_message' ) );
		// テーマなどが wp_login_form() で作ったフォーム。
		add_filter( 'login_form_defaults', array( __CLASS__, 'clean_redirect' ) );
		add_filter( 'login_form_top', array( __CLASS__, 'prepend_message' ) );
		add_filter( 'login_form_middle', array( __CLASS__, 'append_field' ) );
		// ログインの試行ごとに、消費したトークンの記録を消す（XML-RPC の system.multicall など）。
		add_filter( 'authenticate', array( __CLASS__, 'start_attempt' ), 0 );
	}

	/**
	 * ログインの試行が始まった
	 *
	 * @param WP_User|WP_Error|null $user ここまでの判定
	 * @return WP_User|WP_Error|null
	 */
	public static function start_attempt( $user ) {
		self::$consumed = array();
		return $user;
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
			if ( $user_id ) {
				self::queue( $user_id, self::TYPE_LOCKOUT );
			}
		}
	}

	/**
	 * 有効なトークンがなければ、応答のあとでメールを送る
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $type    種類（self::TYPE_LOCKOUT, self::TYPE_DORMANT）
	 */
	public static function queue( $user_id, $type = self::TYPE_LOCKOUT ) {
		if ( isset( self::$queue[ $user_id ] ) || PubPla_Gatekeeper_Unlock_Token::exists( $user_id ) ) {
			return;
		}
		if ( self::paused() ) {
			// 知らせるのも応答のあと。実在するアカウントのときだけ起きるので。
			self::$notify_paused = true;
		} else {
			self::$queue[ $user_id ] = $type;
		}
		if ( ! has_action( 'shutdown', array( __CLASS__, 'send_queued' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'send_queued' ), PHP_INT_MAX );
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
		PubPla_Gatekeeper::finish_response();
		foreach ( $queue as $user_id => $type ) {
			self::send( $user_id, $type );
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
	 * @param int    $user_id ユーザー ID
	 * @param string $type    種類（self::TYPE_LOCKOUT, self::TYPE_DORMANT）
	 * @return bool 送れたか
	 */
	public static function send( $user_id, $type = self::TYPE_LOCKOUT ) {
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
		$email = self::email( $user, self::url( $user->ID, $token ), $type );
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
	 * トークン付きのログイン画面の URL
	 *
	 * どのページでもログイン画面になりうるので、ほかと重ならない名前で渡す。「key」も使わない。
	 * wp-login.php は ?key= があるとパスワードの再設定に切り替える。
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $token   トークン
	 * @return string
	 */
	public static function url( $user_id, $token ) {
		return add_query_arg(
			array(
				self::QUERY_USER  => (int) $user_id,
				self::QUERY_TOKEN => rawurlencode( $token ),
			),
			wp_login_url()
		);
	}

	/**
	 * メールの内容
	 *
	 * @param WP_User $user ユーザー
	 * @param string  $url  トークン付きのフォームの URL
	 * @param string  $type 種類（self::TYPE_LOCKOUT, self::TYPE_DORMANT）
	 * @return array{to:string, subject:string, message:string, headers:string|string[]}
	 */
	public static function email( $user, $url, $type = self::TYPE_LOCKOUT ) {
		$site    = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		$minutes = (int) floor( PubPla_Gatekeeper_Unlock_Token::ttl() / MINUTE_IN_SECONDS );
		if ( self::TYPE_DORMANT === $type ) {
			$email = self::dormant_email( $user, $url, $site, $minutes );
			/** This filter is documented below. */
			return apply_filters( 'pubpla_gatekeeper_unlock_email', $email, $user, $url, $type );
		}
		$lines = array(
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
		$email = array(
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
		 * @param string  $type  種類（lockout: 失敗が多くてロックされた, dormant: 休眠中）
		 */
		return apply_filters( 'pubpla_gatekeeper_unlock_email', $email, $user, $url, $type );
	}

	/**
	 * 休眠中のアカウントへのメールの内容
	 *
	 * 正しいパスワードが入ったときだけ送る。本人でなければ、パスワードが漏れている。
	 *
	 * @param WP_User $user    ユーザー
	 * @param string  $url     トークン付きのフォームの URL
	 * @param string  $site    サイト名
	 * @param int     $minutes リンクの有効期間（分）
	 * @return array{to:string, subject:string, message:string, headers:string}
	 */
	private static function dormant_email( $user, $url, $site, $minutes ) {
		$lines = array(
			/* translators: 1: user login, 2: site name */
			sprintf( __( 'Someone entered the right password for your account (%1$s) on %2$s. The account has not been used for a long time, so logins to it are paused.', 'pubpla-gatekeeper' ), $user->user_login, $site ),
			'',
			sprintf(
				/* translators: %d: minutes */
				_n(
					'If it was you, log in from the link below with the same password. The link works only once and expires in %d minute.',
					'If it was you, log in from the link below with the same password. The link works only once and expires in %d minutes.',
					$minutes,
					'pubpla-gatekeeper'
				),
				$minutes
			),
			$url,
			'',
			__( 'If it was not you, your password has leaked. Do not use the link. Change your password here, and tell the site administrator:', 'pubpla-gatekeeper' ),
			wp_lostpassword_url(),
		);
		return array(
			'to'      => $user->user_email,
			/* translators: %s: site name */
			'subject' => sprintf( __( '[%s] Log in to your paused account', 'pubpla-gatekeeper' ), $site ),
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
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
		return self::use_token( $user->ID ) || $bypass;
	}

	/**
	 * POST されたトークンが正しければ消費する
	 *
	 * 同じ試行の中で消費済みなら、もう一度は消費せずに true を返す（ロック中で休眠中のアカウントでは、
	 * ロックの照合と休眠の解除の両方が尋ねる）。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function use_token( $user_id ) {
		if ( in_array( (int) $user_id, self::$consumed, true ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- トークンそのものが検証になる。
		$token = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		if ( '' === $token || ! PubPla_Gatekeeper_Unlock_Token::consume( $user_id, $token ) ) {
			return false;
		}
		self::$consumed[] = (int) $user_id;
		return true;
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
	 * トークン付きのフォームを出せるか
	 *
	 * 休眠中のアカウントは、ロックの機能を止めていても出す（休眠は機能を止めても解けないので、
	 * 戻る道を残す）。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	private static function form_available( $user_id ) {
		if ( PubPla_Gatekeeper_Lockout::enabled() ) {
			return true;
		}
		$lock = PubPla_Gatekeeper_User_State::get_lock( $user_id );
		return $lock && PubPla_Gatekeeper_User_State::DORMANT === $lock['reason'];
	}

	/**
	 * メールのリンクから開いたか
	 *
	 * @return bool
	 */
	private static function is_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- トークンそのものが検証になる。
		return isset( $_GET[ self::QUERY_USER ], $_GET[ self::QUERY_TOKEN ] );
	}

	/**
	 * リンクのトークンが正しければ、そのユーザーとトークンを返す（トークンは消費しない）
	 *
	 * @return array{user:WP_User, token:string}|null
	 */
	private static function link() {
		if ( ! self::is_link() ) {
			return null;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- トークンそのものが検証になる。
		$user_id = absint( $_GET[ self::QUERY_USER ] );
		$token   = is_string( $_GET[ self::QUERY_TOKEN ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_TOKEN ] ) ) : '';
		// phpcs:enable
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! self::form_available( $user->ID ) || ! PubPla_Gatekeeper_Unlock_Token::verify( $user->ID, $token ) ) {
			return null;
		}
		return array(
			'user'  => $user,
			'token' => $token,
		);
	}

	/**
	 * リンクから開いたページをキャッシュさせず、URL のトークンを Referer に載せない
	 */
	public static function protect_url() {
		if ( ! self::is_link() || headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		// wp-login.php では、コアがこのあとの login_init でヘッダーを上書きする。
		add_filter(
			'admin_referrer_policy',
			function () {
				return 'no-referrer';
			}
		);
		// ログイン画面では strict-origin-when-cross-origin の meta が login_head に登録され、同じ
		// オリジンには URL を送ってしまう。登録はこのあとなので、login_head の中で外す。
		add_action(
			'login_head',
			function () {
				remove_action( 'login_head', 'wp_strict_cross_origin_referrer' );
				echo '<meta name="referrer" content="no-referrer" />' . "\n";
			},
			1
		);
	}

	/**
	 * トークンの隠し項目。リンクから開いていなければ空
	 *
	 * @return string
	 */
	private static function field() {
		$link = self::link();
		return $link ? sprintf( '<input type="hidden" name="%s" value="%s" />', esc_attr( self::FIELD ), esc_attr( $link['token'] ) ) : '';
	}

	/**
	 * ログインフォームに隠し項目を出す
	 */
	public static function print_field() {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- field() でエスケープ済み。
		echo self::field();
	}

	/**
	 * wp_login_form() のフォームに隠し項目を足す
	 *
	 * @param string $content フォームの途中に足す HTML
	 * @return string
	 */
	public static function append_field( $content ) {
		return $content . self::field();
	}

	/**
	 * wp_login_form() の既定の戻り先（今の URL）から、リンクのパラメーターを除く
	 *
	 * 残すと、ログインしたあとに使用済みのリンクへ戻る。
	 *
	 * @param array $defaults wp_login_form() の既定値
	 * @return array
	 */
	public static function clean_redirect( $defaults ) {
		if ( self::is_link() && isset( $defaults['redirect'] ) ) {
			$defaults['redirect'] = remove_query_arg( array( self::QUERY_USER, self::QUERY_TOKEN ), $defaults['redirect'] );
		}
		return $defaults;
	}

	/**
	 * リンクから開いた人へのメッセージ
	 *
	 * @return WP_Error メッセージがなければ空
	 */
	private static function message() {
		$message = new WP_Error();
		// フォームが同じ URL に送信することもある。送信の結果には、その画面のエラーだけを出す。
		if ( ! self::is_link() || ! empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 送信かどうかだけを見る。
			return $message;
		}
		$link = self::link();
		if ( $link ) {
			$message->add(
				'pubpla_gatekeeper_unlock_link',
				sprintf(
					/* translators: %s: user login */
					esc_html__( 'You opened the link in our email, so you can log in as %s even while logins to the account are paused. You can try your password only once.', 'pubpla-gatekeeper' ),
					'<strong>' . esc_html( $link['user']->user_login ) . '</strong>'
				),
				'message'
			);
		} else {
			$message->add( 'pubpla_gatekeeper_invalid_unlock_link', esc_html__( 'This link is invalid or has expired.', 'pubpla-gatekeeper' ) );
		}
		return $message;
	}

	/**
	 * ログイン画面にメッセージを足す
	 *
	 * @param WP_Error $errors ログイン画面のエラーとメッセージ
	 * @return WP_Error
	 */
	public static function add_message( $errors ) {
		$errors->merge_from( self::message() );
		return $errors;
	}

	/**
	 * wp_login_form() のフォームの先頭にメッセージを足す
	 *
	 * @param string $content フォームの先頭に足す HTML
	 * @return string
	 */
	public static function prepend_message( $content ) {
		$message = self::message()->get_error_message();
		return $message ? $content . '<p class="message">' . $message . '</p>' : $content;
	}
}
