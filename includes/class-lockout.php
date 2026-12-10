<?php
/**
 * アカウント単位のログインロック
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 失敗をアカウント単位で数え、閾値に達したらログインを止める（#5）
 *
 * リスト型攻撃は送信元 IP を分散させるので、IP ではなくアカウントで数える。
 *
 * - ロック中は、パスワードを照合せずに拒否する（wp_authenticate_user）。正しいパスワードの
 *   ときだけ起きる処理（古いハッシュの再ハッシュなど）から、正否を推測させないため。
 *   #3 のロック（パスワードが合ったときだけロックを告げる）とは別物で、状態も User_State
 *   ではなくここで持つ。
 * - 存在しないユーザー名も同じように数えてロックする。閾値は全員共通にする。段階ごとに
 *   変えると、存在しないユーザー名との違いからアカウントの存在が分かる。
 *   エラーをそろえるのは PubPla_Gatekeeper_Login_Errors。
 * - ロックは最後の失敗から一定時間（既定 15 分）で解ける。失敗が続く限り延びる。
 *
 * 失敗の記録はネットワーク共通の transient に置く。存在しないユーザー名はユーザーメタに
 * 書けないため。永続オブジェクトキャッシュから追い出されたら、記録は消える（締め出す側ではなく
 * 通す側に倒れる）。
 */
class PubPla_Gatekeeper_Lockout {

	/**
	 * 機能名
	 */
	const FEATURE = 'lockout';

	/**
	 * authenticate の優先度。ログインの関門（100）のあとで、結果を上書きする
	 */
	const PRIORITY = 110;

	/**
	 * transient の接頭辞
	 */
	const PREFIX = 'pubpla_gatekeeper_lockout_';

	/**
	 * ロック中のエラーコード
	 */
	const ERROR_LOCKED = 'pubpla_gatekeeper_lockout';

	/**
	 * アプリケーションパスワードで認証している最中か
	 *
	 * @var bool
	 */
	private static $app_password_auth = false;

	/**
	 * このリクエストで、ロック中のためにアプリケーションパスワードを拒否したか
	 *
	 * @var bool
	 */
	private static $refused_app_password = false;

	/**
	 * このリクエストで、ロック中でも照合を許したユーザーの ID（ロック解除メールのトークン）
	 *
	 * @var int
	 */
	private static $bypassed_user = 0;

	/**
	 * フックを登録する
	 *
	 * 機能の有効・無効は各フックの中で確かめる（設定を読む前に登録するため）。
	 */
	public static function register() {
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'before_password_check' ) );
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), self::PRIORITY, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'record_failure' ), 10, 2 );
		// アプリケーションパスワードの認証の間だけ、使えなくする。
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'start_app_password_auth' ), PHP_INT_MAX );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'application_passwords_available' ), 10, 2 );
		add_action( 'application_password_failed_authentication', array( __CLASS__, 'end_app_password_auth' ) );
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'end_app_password_auth' ) );
	}

	/**
	 * 機能が有効か
	 *
	 * @return bool
	 */
	public static function enabled() {
		return PubPla_Gatekeeper_Settings::is_enabled( self::FEATURE );
	}

	/**
	 * ロックするまでの失敗回数
	 *
	 * @return int
	 */
	public static function threshold() {
		/**
		 * ロックするまでの失敗回数
		 *
		 * 全員共通。ユーザーごとに変えると、アカウントの存在が分かる。
		 *
		 * @param int $threshold 回数
		 */
		return max( 1, (int) apply_filters( 'pubpla_gatekeeper_lockout_threshold', 10 ) );
	}

	/**
	 * ロックの期間（最後の失敗からの秒数）
	 *
	 * @return int
	 */
	public static function duration() {
		/**
		 * ロックの期間（最後の失敗からの秒数）
		 *
		 * @param int $duration 秒数
		 */
		return max( 1, (int) apply_filters( 'pubpla_gatekeeper_lockout_duration', 15 * MINUTE_IN_SECONDS ) );
	}

	/**
	 * ユーザー名かメールアドレスから、記録のキーを作る
	 *
	 * 実在するユーザーはユーザー ID で数えるので、ユーザー名とメールアドレスのどちらで
	 * 試されても同じアカウントとして数える。存在しないものは、入力を正規化したハッシュで数える。
	 *
	 * コアはユーザー名で照合して失敗すると、同じ値をメールアドレスとしても照合する。あるユーザーの
	 * ユーザー名が別のユーザーのメールアドレスと同じなら、両方のキーを返す。
	 *
	 * @param string $identifier ユーザー名かメールアドレス
	 * @return string[] 空のときは空の配列
	 */
	public static function keys( $identifier ) {
		$identifier = trim( (string) $identifier );
		if ( '' === $identifier ) {
			return array();
		}
		$keys = array();
		$user = get_user_by( 'login', $identifier );
		if ( $user ) {
			$keys[] = self::user_key( $user->ID );
		}
		if ( is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
			if ( $user ) {
				$keys[] = self::user_key( $user->ID );
			}
		}
		if ( ! $keys ) {
			$keys[] = self::PREFIX . 'n' . md5( strtolower( $identifier ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * ユーザー ID の記録のキー
	 *
	 * @param int $user_id ユーザー ID
	 * @return string
	 */
	public static function user_key( $user_id ) {
		return self::PREFIX . 'u' . (int) $user_id;
	}

	/**
	 * 失敗の記録
	 *
	 * @param string $key 記録のキー
	 * @return array{count:int, last:int}|null
	 */
	public static function get_record( $key ) {
		$record = get_site_transient( $key );
		if ( ! is_array( $record ) || ! isset( $record['count'], $record['last'] ) ) {
			return null;
		}
		return array(
			'count' => (int) $record['count'],
			'last'  => (int) $record['last'],
		);
	}

	/**
	 * ロック中か
	 *
	 * transient の期限が切れていなくても、最後の失敗から期間が過ぎていれば解けている
	 * （期間をフィルターで縮めた場合など）。
	 *
	 * @param string $key 記録のキー
	 * @return bool
	 */
	public static function is_locked_out( $key ) {
		$record = self::get_record( $key );
		return $record
			&& $record['count'] >= self::threshold()
			&& ( time() - $record['last'] ) < self::duration();
	}

	/**
	 * ユーザー名かメールアドレスがロック中か
	 *
	 * @param string $identifier ユーザー名かメールアドレス
	 * @return bool
	 */
	public static function is_identifier_locked_out( $identifier ) {
		foreach ( self::keys( $identifier ) as $key ) {
			if ( self::is_locked_out( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * ロックが解けるまでの秒数
	 *
	 * @param string $key 記録のキー
	 * @return int ロックされていなければ 0
	 */
	public static function remaining( $key ) {
		if ( ! self::is_locked_out( $key ) ) {
			return 0;
		}
		$record = self::get_record( $key );
		return $record ? max( 0, $record['last'] + self::duration() - time() ) : 0;
	}

	/**
	 * ログインの失敗を記録する
	 *
	 * ロック中の失敗も数え、期間を延ばす（攻撃が続く限りロックを保つ）。
	 * wp_authenticate() を通る経路（ログインフォーム、wp_signon()、XML-RPC）が対象。
	 * XML-RPC はアプリケーションパスワードも同じ欄で受け取るので、その失敗も数える。
	 * 正しい資格情報を権限などで拒否したもの（連携専用アカウントなど）は数えない。
	 *
	 * @param string        $username ユーザー名かメールアドレス
	 * @param WP_Error|null $error    失敗の理由
	 */
	public static function record_failure( $username, $error = null ) {
		if ( ! self::enabled() || PubPla_Gatekeeper_Application_Passwords::is_refusal( $error ) ) {
			return;
		}
		foreach ( self::keys( $username ) as $key ) {
			self::increment( $key, $username );
		}
	}

	/**
	 * 失敗の記録を消す
	 *
	 * @param string $key 記録のキー
	 * @return bool 記録があって消したか
	 */
	public static function clear( $key ) {
		if ( ! self::get_record( $key ) ) {
			return false;
		}
		if ( ! delete_site_transient( $key ) ) {
			return false;
		}
		/**
		 * 失敗の記録が消された（ロックの解除を含む）
		 *
		 * @param int    $user_id ユーザー ID（存在しないときは 0）
		 * @param string $key     記録のキー
		 */
		do_action( 'pubpla_gatekeeper_lockout_cleared', self::user_of( $key ), $key );
		return true;
	}

	/**
	 * パスワードを照合する前に、ロック中のユーザーを止める
	 *
	 * コアのユーザー名・メールアドレスでの認証が、照合の直前に呼ぶ。
	 *
	 * @param WP_User|WP_Error $user ユーザー
	 * @return WP_User|WP_Error
	 */
	public static function before_password_check( $user ) {
		self::$bypassed_user = 0;
		if ( ! $user instanceof WP_User || ! self::enabled() || ! self::is_locked_out( self::user_key( $user->ID ) ) ) {
			return $user;
		}
		/**
		 * ロック中でも、このユーザーのパスワードを照合させるか
		 *
		 * ロック解除メールのトークンが使う。true を返したら、その照合の結果がそのまま使われる。
		 *
		 * @param bool    $bypass 照合させるか
		 * @param WP_User $user   ユーザー
		 */
		if ( true === apply_filters( 'pubpla_gatekeeper_lockout_bypass', false, $user ) ) {
			self::$bypassed_user = (int) $user->ID;
			return $user;
		}
		return self::locked_error();
	}

	/**
	 * ログインを判定する
	 *
	 * それまでの判定に関係なく、ロック中なら同じエラーにする（存在しないユーザー名や、
	 * XML-RPC でのアプリケーションパスワードなど、照合の前に止められない経路も含めて）。
	 * パスワードで認証できたら、失敗の記録を消す。Cookie だけでのサインイン（ユーザー名が空）では
	 * 消さない。
	 *
	 * @param WP_User|WP_Error|null $user     ここまでの判定
	 * @param string                $username ユーザー名かメールアドレス
	 * @return WP_User|WP_Error|null
	 */
	public static function authenticate( $user, $username ) {
		if ( ! self::enabled() || '' === trim( (string) $username ) ) {
			return $user;
		}
		$bypassed = $user instanceof WP_User && self::$bypassed_user && (int) $user->ID === self::$bypassed_user;
		if ( ! $bypassed && self::is_identifier_locked_out( $username ) ) {
			return self::locked_error();
		}
		if ( $user instanceof WP_User ) {
			self::clear( self::user_key( $user->ID ) );
		}
		return $user;
	}

	/**
	 * アプリケーションパスワードの認証が始まった
	 *
	 * コアはこのフィルターを通したあと、ユーザーを探して
	 * wp_is_application_passwords_available_for_user を呼び、それから照合する。
	 *
	 * @param bool $is_api_request API のリクエストか
	 * @return bool
	 */
	public static function start_app_password_auth( $is_api_request ) {
		self::$app_password_auth = (bool) $is_api_request;
		return $is_api_request;
	}

	/**
	 * アプリケーションパスワードの認証が終わった
	 */
	public static function end_app_password_auth() {
		self::$app_password_auth = false;
	}

	/**
	 * ロック中はアプリケーションパスワードで認証させない
	 *
	 * 照合より前に判定されるので、正しいパスワードでも間違ったパスワードでも同じエラーになる。
	 * 認証の最中だけ効かせる。プロフィール画面などでの管理（漏れた鍵の失効）は止めない。
	 * REST での失敗は数えない（推測できない長さの値で、リスト型攻撃の対象にならない）。
	 *
	 * @param bool    $available 使えるか
	 * @param WP_User $user      ユーザー
	 * @return bool
	 */
	public static function application_passwords_available( $available, $user ) {
		if ( ! $available || ! self::$app_password_auth || ! self::enabled() ) {
			return $available;
		}
		if ( self::is_locked_out( self::user_key( $user->ID ) ) ) {
			self::$refused_app_password = true;
			return false;
		}
		return $available;
	}

	/**
	 * このリクエストで、ロック中のためにアプリケーションパスワードを拒否したか
	 *
	 * REST の応答でロックを明かさないために使う（PubPla_Gatekeeper_Login_Errors）。
	 *
	 * @return bool
	 */
	public static function refused_app_password() {
		return self::$refused_app_password;
	}

	/**
	 * ロック中のエラー
	 *
	 * @return WP_Error
	 */
	public static function locked_error() {
		$minutes = max( 1, (int) ceil( self::duration() / MINUTE_IN_SECONDS ) );
		$message = sprintf(
			/* translators: %d: minutes until the account can log in again */
			_n(
				'Too many failed login attempts. Logins to this account are paused for now. Please try again in %d minute.',
				'Too many failed login attempts. Logins to this account are paused for now. Please try again in %d minutes.',
				$minutes,
				'pubpla-gatekeeper'
			),
			$minutes
		);
		// 存在しないユーザー名でも、メールの上限（PubPla_Gatekeeper_Unlock_Email::paused()）に
		// 達していても、同じ文面にする。上限に達するかどうかは実在するアカウントへの送信だけで
		// 決まるので、文面を切り替えると、それを手がかりにアカウントの存在を調べられる。
		$message .= ' ' . __( 'If this is your account, check your email for a link to log in. If no email arrives, wait until then or contact the site administrator.', 'pubpla-gatekeeper' );
		return new WP_Error( self::ERROR_LOCKED, esc_html( $message ) );
	}

	/**
	 * 失敗を1回数える
	 *
	 * @param string $key      記録のキー
	 * @param string $username 試されたユーザー名かメールアドレス
	 */
	private static function increment( $key, $username ) {
		$record = self::get_record( $key );
		// 期間が過ぎた記録は数え直す。
		if ( ! $record || ( time() - $record['last'] ) >= self::duration() ) {
			$record = array(
				'count' => 0,
				'last'  => 0,
			);
		}
		$was_locked      = $record['count'] >= self::threshold();
		$record['count'] = $record['count'] + 1;
		$record['last']  = time();
		set_site_transient( $key, $record, self::duration() );

		if ( ! $was_locked && $record['count'] >= self::threshold() ) {
			/**
			 * アカウントがロックされた
			 *
			 * 存在しないユーザー名のときは、ユーザー ID が 0 になる。
			 *
			 * @param int    $user_id  ユーザー ID（存在しないときは 0）
			 * @param string $username 試されたユーザー名かメールアドレス
			 * @param array  $record   失敗の記録
			 */
			do_action( 'pubpla_gatekeeper_lockout_started', self::user_of( $key ), $username, $record );
		}
	}

	/**
	 * 記録のキーからユーザー ID を取り出す
	 *
	 * @param string $key 記録のキー
	 * @return int 存在しないユーザー名のときは 0
	 */
	public static function user_of( $key ) {
		$prefix = self::PREFIX . 'u';
		if ( 0 === strpos( $key, $prefix ) ) {
			return (int) substr( $key, strlen( $prefix ) );
		}
		return 0;
	}
}
