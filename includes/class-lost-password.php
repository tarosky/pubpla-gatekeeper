<?php
/**
 * パスワードリセットの画面でアカウントの存在を漏らさない
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * パスワードリセットを、アカウントがあってもなくても同じ応答にする（#24）
 *
 * コアの wp-login.php?action=lostpassword は、存在しないユーザー名・メールアドレスに
 * 「そのアカウントはありません」と返す。ログインのエラーを1種類にしても（#5）、ここから
 * アカウントの存在が分かる。
 *
 * - 存在しない（invalid_email、invalidcombo）、リセットを許していない（no_password_reset）、
 *   メールを送れなかった（retrieve_password_email_failure）は、成功と同じリダイレクトにする。
 *   ほかのエラー（未入力、CAPTCHA など）はそのまま出すが、存在を示すエラーは取り除く。
 * - 送信後の画面の文面を「該当するアカウントがあれば」に変える。
 * - メールは応答を返したあとに送る。送るのは実在するアカウントだけなので、送る時間が応答に乗ると
 *   存在が分かる（PubPla_Gatekeeper_Unlock_Email と同じ）。リセットキーの保存はコアのまま
 *   リクエスト中に行うので、その分（データベースへの書き込み1回）の差は残る。
 *
 * 対象は wp-login.php のパスワードリセットだけ。管理画面からの「パスワードリセットを送信」は、
 * 管理者が結果を知る必要があるので、コアのまま。ログインのエラーとそろえるので、機能 lockout と
 * 一緒に有効にする。
 */
class PubPla_Gatekeeper_Lost_Password {

	/**
	 * 成功と同じ応答にするエラーコード
	 */
	const HIDDEN_ERRORS = array( 'invalid_email', 'invalidcombo', 'no_password_reset', 'retrieve_password_email_failure' );

	/**
	 * 判定に使わないエラーコード
	 *
	 * コアは ?error=invalidkey などがあると、retrieve_password() のあとでリンクの状態を知らせる
	 * エラーを足す。成功ならその前にリダイレクトするので、存在しないアカウントにだけ付く。
	 */
	const NOTICE_ERRORS = array( 'invalidkey', 'expiredkey' );

	/**
	 * 応答のあとに送るメール（wp_mail() の引数）
	 *
	 * @var array[]
	 */
	private static $queue = array();

	/**
	 * これから送られるパスワードリセットのメールの宛先
	 *
	 * @var string|null
	 */
	private static $expected_to = null;

	/**
	 * 次の wp_mail() を止めて、キューに入れるか
	 *
	 * @var bool
	 */
	private static $capture = false;

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_action( 'login_form_lostpassword', array( __CLASS__, 'sanitize_redirect_to' ), PHP_INT_MIN );
		add_action( 'login_form_retrievepassword', array( __CLASS__, 'sanitize_redirect_to' ), PHP_INT_MIN );
		add_filter( 'retrieve_password_notification_email', array( __CLASS__, 'expect' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_mail', array( __CLASS__, 'capture' ), PHP_INT_MIN );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'pre_wp_mail' ), PHP_INT_MAX );
		add_action( 'lost_password', array( __CLASS__, 'lost_password' ) );
		add_filter( 'wp_login_errors', array( __CLASS__, 'login_errors' ) );
	}

	/**
	 * 機能が有効か
	 *
	 * @return bool
	 */
	public static function enabled() {
		return PubPla_Gatekeeper_Lockout::enabled();
	}

	/**
	 * wp-login.php でパスワードリセットを送信しているところか
	 *
	 * @return bool
	 */
	public static function is_request() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
			&& ( did_action( 'login_form_lostpassword' ) || did_action( 'login_form_retrievepassword' ) );
	}

	/**
	 * 戻り先を、コアが使う前に無害化する
	 *
	 * 成功したときにリダイレクトするのはコアで、$_REQUEST の値をそのまま使う。こちらのリダイレクト
	 * だけを無害化すると、細工した値（NUL など）で行き先が変わり、アカウントの存在が分かる。
	 * 先に $_REQUEST を無害化しておけば、どちらも同じ値になる。
	 */
	public static function sanitize_redirect_to() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- コアのフォームに nonce はない。
		if ( ! self::enabled() || ! self::is_request() || ! isset( $_REQUEST['redirect_to'] ) ) {
			return;
		}
		$_REQUEST['redirect_to'] = is_string( $_REQUEST['redirect_to'] )
			? wp_slash( wp_sanitize_redirect( wp_unslash( $_REQUEST['redirect_to'] ) ) )
			: '';
		// phpcs:enable
	}

	/**
	 * これから送られるパスワードリセットのメールの宛先を覚える
	 *
	 * コアはこのあと、値を既定値で補って wp_mail() を呼ぶ。その間にロケールを戻すので、
	 * ほかのプラグインが別のメールを送ることもある。宛先で見分ける。
	 *
	 * @param array|mixed $email      to, subject, message, headers
	 * @param string      $key        リセットキー
	 * @param string      $user_login ユーザー名
	 * @param WP_User     $user_data  ユーザー
	 * @return array|mixed
	 */
	public static function expect( $email, $key, $user_login, $user_data ) {
		if ( self::enabled() && self::is_request() ) {
			self::$expected_to = is_array( $email ) && isset( $email['to'] ) ? $email['to'] : $user_data->user_email;
		}
		return $email;
	}

	/**
	 * パスワードリセットのメールの引数を取っておき、wp_mail() を止める準備をする
	 *
	 * wp_mail フィルターの最初に、コアが渡した引数のまま取る。応答のあとにこの引数で送り直すので、
	 * wp_mail フィルターはそのときにかかる（ここでの結果は使わない）。
	 *
	 * @param array $atts wp_mail() の引数
	 * @return array
	 */
	public static function capture( $atts ) {
		if ( null === self::$expected_to || ! isset( $atts['to'] ) || $atts['to'] !== self::$expected_to ) {
			return $atts;
		}
		self::$expected_to = null;
		self::$queue[]     = $atts;
		self::$capture     = true;
		if ( ! has_action( 'shutdown', array( __CLASS__, 'send_queued' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'send_queued' ), PHP_INT_MAX );
		}
		return $atts;
	}

	/**
	 * キューに入れたメールの wp_mail() を止める
	 *
	 * コアには送れたと返す。送れたかどうかは応答に出さない。
	 *
	 * @param null|bool $result null なら送る
	 * @return null|bool
	 */
	public static function pre_wp_mail( $result ) {
		if ( ! self::$capture ) {
			return $result;
		}
		self::$capture = false;
		if ( null !== $result ) {
			// ほかのプラグインがすでに送った（API での送信など）。送り直さない。
			array_pop( self::$queue );
			return $result;
		}
		return true;
	}

	/**
	 * 応答を返してから、たまったメールを送る
	 */
	public static function send_queued() {
		$queue       = self::$queue;
		self::$queue = array();
		if ( ! $queue ) {
			return;
		}
		PubPla_Gatekeeper::finish_response();
		foreach ( $queue as $atts ) {
			wp_mail( $atts['to'], $atts['subject'], $atts['message'], $atts['headers'], $atts['attachments'] );
		}
	}

	/**
	 * アカウントの存在を示すエラーなら、成功と同じ画面へ送る
	 *
	 * コアは retrieve_password() のエラーを受け取ったあと、画面を出す前にこのアクションを呼ぶ。
	 *
	 * @param WP_Error $errors retrieve_password() のエラー
	 */
	public static function lost_password( $errors ) {
		if ( ! self::enabled() || ! self::is_request() || ! $errors->has_errors() ) {
			return;
		}
		if ( ! array_diff( $errors->get_error_codes(), self::HIDDEN_ERRORS, self::NOTICE_ERRORS ) ) {
			// 成功したときのコアと同じ行き先にする（sanitize_redirect_to() を参照）。
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- コアのフォームに nonce はない。
			$redirect_to = ! empty( $_REQUEST['redirect_to'] ) ? wp_sanitize_redirect( wp_unslash( $_REQUEST['redirect_to'] ) ) : 'wp-login.php?checkemail=confirm';
			self::redirect( $redirect_to );
			return;
		}
		// CAPTCHA などのエラーと一緒なら、存在を示すエラーだけを取り除く。
		foreach ( self::HIDDEN_ERRORS as $code ) {
			$errors->remove( $code );
		}
	}

	/**
	 * リダイレクトして終える
	 *
	 * @param string $location 行き先（別のサイトなら wp_safe_redirect() が管理画面に変える）
	 */
	public static function redirect( $location ) {
		wp_safe_redirect( $location );
		exit;
	}

	/**
	 * 送信後の画面の文面を、アカウントがなくても正しいものにする
	 *
	 * @param WP_Error $errors ログイン画面のメッセージ
	 * @return WP_Error
	 */
	public static function login_errors( $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示だけ。
		$checkemail = isset( $_GET['checkemail'] ) && is_string( $_GET['checkemail'] ) ? sanitize_key( $_GET['checkemail'] ) : '';
		if ( 'confirm' !== $checkemail || ! $errors->get_error_message( 'confirm' ) || ! self::enabled() ) {
			return $errors;
		}
		$errors->remove( 'confirm' );
		$errors->add(
			'confirm',
			sprintf(
				/* translators: %s: login URL */
				__( 'If there is an account with that username or email address, we sent it an email with a link to reset the password. Check your email, then visit the <a href="%s">login page</a>.', 'pubpla-gatekeeper' ),
				esc_url( wp_login_url() )
			),
			'message'
		);
		return $errors;
	}
}
