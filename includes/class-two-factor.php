<?php
/**
 * 2FA の強制
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 権限の強いユーザーに 2FA を強制する（#8）
 *
 * 2FA そのものは Two Factor プラグインに任せ、ここでは強制だけを行う。
 *
 * - 対象（既定 T2 以上）で 2FA を設定していないユーザーには、Two Factor のメールのコードを
 *   有効にする。パスワードだけではログインできない。「未設定なら設定画面にだけ入れる」方式は
 *   採らない。パスワードを盗んだ人が先に自分の端末を登録して、アカウントを乗っ取れるため。
 * - 2FA を通っていないセッション（機能を有効にする前からのログインなど）は、管理画面では
 *   Two Factor の再認証に送り、Ajax と REST（Cookie での認証）では拒否する。
 * - Two Factor が有効でないとき、メールのコードが使えないときは何もせず、管理者に警告を出す。
 *   メールが届かないサイトで有効にすると、対象者はログインできなくなる（Development.md）。
 */
class PubPla_Gatekeeper_Two_Factor {

	/**
	 * 機能名
	 */
	const FEATURE = 'two_factor';

	/**
	 * 強制するプロバイダー
	 */
	const EMAIL_PROVIDER = 'Two_Factor_Email';

	/**
	 * 対応する Two Factor の最低バージョン（get_supported_providers_for_user() など）
	 */
	const MIN_VERSION = '0.14.0';

	/**
	 * 2FA を通っていないセッションのエラーコード
	 */
	const ERROR_REQUIRED = 'pubpla_gatekeeper_two_factor_required';

	/**
	 * ユーザーごとの段階（このリクエストの間だけ覚える）
	 *
	 * Two Factor は1回の表示で何度もプロバイダーを問い合わせるので、毎回計算しない。
	 *
	 * @var array<int, int>
	 */
	private static $tiers = array();

	/**
	 * このリクエストでアプリケーションパスワードで認証したユーザーの ID
	 *
	 * @var int[]
	 */
	private static $app_password_users = array();

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_filter( 'two_factor_enabled_providers_for_user', array( __CLASS__, 'enabled_providers' ), 100, 2 );
		add_filter( 'two_factor_providers_for_user', array( __CLASS__, 'providers_for_user' ), 100, 2 );
		// 対象者には、Two Factor の免除（信頼済みのネットワークなど）や API での
		// パスワードログインの許可を効かせない。
		add_filter( 'two_factor_is_required_for_user', array( __CLASS__, 'is_required_for_user' ), PHP_INT_MAX, 2 );
		add_filter( 'two_factor_user_api_login_enable', array( __CLASS__, 'api_login_enable' ), PHP_INT_MAX, 2 );
		add_filter( 'authenticate', array( __CLASS__, 'start_attempt' ), 0 );
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'app_password_did_authenticate' ) );
		add_action( 'admin_init', array( __CLASS__, 'require_session' ), 1 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 110 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'admin_notice' ) );
		// 権限が変わったら、段階を計算し直す。
		add_action( 'set_user_role', array( __CLASS__, 'flush_tier' ) );
		add_action( 'add_user_role', array( __CLASS__, 'flush_tier' ) );
		add_action( 'remove_user_role', array( __CLASS__, 'flush_tier' ) );
		add_action( 'granted_super_admin', array( __CLASS__, 'flush_tier' ) );
		add_action( 'revoked_super_admin', array( __CLASS__, 'flush_tier' ) );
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
	 * 対応するバージョンの Two Factor プラグインが動いているか
	 *
	 * @return bool
	 */
	public static function available() {
		if ( ! class_exists( 'Two_Factor_Core' ) ) {
			return false;
		}
		$version = defined( 'TWO_FACTOR_VERSION' ) ? (string) constant( 'TWO_FACTOR_VERSION' ) : '0';
		return version_compare( $version, self::MIN_VERSION, '>=' );
	}

	/**
	 * 2FA を強制する最低の段階
	 *
	 * @return int
	 */
	public static function min_tier() {
		/**
		 * 2FA を強制する最低の段階（0〜4）
		 *
		 * @param int $tier 段階。設定画面の値で、既定は T2（編集者）
		 */
		return min( PubPla_Gatekeeper_Tier::T4, max( PubPla_Gatekeeper_Tier::T0, (int) apply_filters( 'pubpla_gatekeeper_two_factor_min_tier', PubPla_Gatekeeper_Settings::number( 'two_factor_min_tier' ) ) ) );
	}

	/**
	 * ユーザーに 2FA を強制するか
	 *
	 * @param WP_User|int $user ユーザー
	 * @return bool
	 */
	public static function is_required( $user ) {
		if ( ! self::enabled() || ! self::available() ) {
			return false;
		}
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		if ( ! isset( self::$tiers[ $user->ID ] ) ) {
			self::$tiers[ $user->ID ] = PubPla_Gatekeeper_Tier::of( $user );
		}
		return self::$tiers[ $user->ID ] >= self::min_tier();
	}

	/**
	 * 覚えている段階を消す
	 *
	 * @param int $user_id ユーザー ID
	 */
	public static function flush_tier( $user_id ) {
		unset( self::$tiers[ (int) $user_id ] );
	}

	/**
	 * メールのコードが使えるか
	 *
	 * サイトによっては two_factor_providers などで外している。
	 *
	 * @param WP_User|int $user ユーザー
	 * @return bool
	 */
	public static function email_available( $user ) {
		if ( ! self::available() ) {
			return false;
		}
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		$providers = Two_Factor_Core::get_supported_providers_for_user( $user );
		return isset( $providers[ self::EMAIL_PROVIDER ] ) && $providers[ self::EMAIL_PROVIDER ]->is_available_for_user( $user );
	}

	/**
	 * マルチサイトでは、子サイトでメールのコードを外していても、対象者には使わせる
	 *
	 * Two Factor 0.16 以降は、使える方式をサイトごとに設定できる。ユーザーとログインは
	 * ネットワークで共有されるので、子サイトの設定でネットワーク全体の 2FA を外させない。
	 * 単一サイトでは、サイトの設定に従う（外していれば警告だけ）。
	 *
	 * @param array<string, object>|mixed $providers 使える方式（プロバイダーのインスタンス）
	 * @param WP_User|int|null            $user      ユーザー
	 * @return array<string, object>|mixed
	 */
	public static function providers_for_user( $providers, $user ) {
		if ( ! is_multisite() || ! is_array( $providers ) || isset( $providers[ self::EMAIL_PROVIDER ] ) || ! $user || ! self::is_required( $user ) ) {
			return $providers;
		}
		if ( ! class_exists( self::EMAIL_PROVIDER ) && defined( 'TWO_FACTOR_DIR' ) ) {
			$file = constant( 'TWO_FACTOR_DIR' ) . 'providers/class-two-factor-email.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
		if ( class_exists( self::EMAIL_PROVIDER ) ) {
			$providers[ self::EMAIL_PROVIDER ] = call_user_func( array( self::EMAIL_PROVIDER, 'get_instance' ) );
		}
		return $providers;
	}

	/**
	 * Two Factor のプラグインファイル（プラグインのディレクトリからの相対パス）
	 *
	 * @return string
	 */
	public static function plugin_basename() {
		return defined( 'TWO_FACTOR_DIR' ) ? plugin_basename( constant( 'TWO_FACTOR_DIR' ) . 'two-factor.php' ) : 'two-factor/two-factor.php';
	}

	/**
	 * 使える 2FA がない対象者に、メールのコードを有効にする
	 *
	 * 有効にした方式があっても、使えなければ（リカバリーコードを使い切った、など）足す。
	 * 保存はしない。権限が下がれば、強制も外れる。
	 *
	 * @param string[]|mixed $providers 有効なプロバイダー
	 * @param int            $user_id   ユーザー ID
	 * @return string[]|mixed
	 */
	public static function enabled_providers( $providers, $user_id ) {
		if ( ! is_array( $providers ) || ! self::is_required( $user_id ) || ! self::email_available( $user_id ) ) {
			return $providers;
		}
		$user      = get_userdata( (int) $user_id );
		$supported = Two_Factor_Core::get_supported_providers_for_user( $user );
		foreach ( $providers as $key ) {
			if ( isset( $supported[ $key ] ) && $supported[ $key ]->is_available_for_user( $user ) ) {
				return $providers;
			}
		}
		$providers[] = self::EMAIL_PROVIDER;
		return array_values( array_unique( $providers ) );
	}

	/**
	 * 対象者には、Two Factor の免除を効かせない
	 *
	 * ほかのプラグインが false を返していても（信頼済みのネットワークなど）、使える方式が
	 * あれば 2FA を求める。
	 *
	 * @param bool    $required 2FA を求めるか
	 * @param WP_User $user     ユーザー
	 * @return bool
	 */
	public static function is_required_for_user( $required, $user ) {
		if ( $required || ! self::is_required( $user ) ) {
			return $required;
		}
		$provider = Two_Factor_Core::get_primary_provider_for_user( $user );
		return $provider && ! is_wp_error( $provider ) ? true : $required;
	}

	/**
	 * 認証の試行ごとに、アプリケーションパスワードで認証したユーザーの記録を消す
	 *
	 * XML-RPC の system.multicall は1つのリクエストで何度も認証する。前の呼び出しが
	 * アプリケーションパスワードで成功したことを、通常のパスワードの呼び出しに引き継がない
	 * （引き継ぐと、API でのパスワードログインが 2FA なしで通る）。
	 *
	 * @param WP_User|WP_Error|null $user ここまでの判定（そのまま返す）
	 * @return WP_User|WP_Error|null
	 */
	public static function start_attempt( $user ) {
		self::$app_password_users = array();
		return $user;
	}

	/**
	 * アプリケーションパスワードで認証したユーザーを覚える
	 *
	 * @param WP_User $user ユーザー
	 */
	public static function app_password_did_authenticate( $user ) {
		self::$app_password_users[] = (int) $user->ID;
	}

	/**
	 * 対象者には、API（XML-RPC など）で通常のパスワードを使わせない
	 *
	 * アプリケーションパスワードで認証したときだけ通す（Two Factor の既定と同じ）。
	 * ほかのプラグインが通常のパスワードを許していても、対象者には効かせない。
	 *
	 * @param bool $enabled API でのログインを許すか
	 * @param int  $user_id ユーザー ID
	 * @return bool
	 */
	public static function api_login_enable( $enabled, $user_id ) {
		if ( ! $enabled || ! self::is_required( $user_id ) ) {
			return $enabled;
		}
		return in_array( (int) $user_id, self::$app_password_users, true );
	}

	/**
	 * 現在のセッションが、強制の対象なのに 2FA を通っていないか
	 *
	 * @return bool
	 */
	public static function session_lacks_two_factor() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user = wp_get_current_user();
		if ( ! self::is_required( $user ) || ! Two_Factor_Core::is_user_using_two_factor( $user->ID ) ) {
			return false;
		}
		return ! Two_Factor_Core::is_current_user_session_two_factor();
	}

	/**
	 * 2FA を通っていないセッションを、管理画面に入れない
	 *
	 * 画面なら Two Factor の再認証へ送り、Ajax なら拒否する。
	 */
	public static function require_session() {
		if ( ! self::session_lacks_two_factor() ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			wp_die( esc_html( self::required_message() ), 403 );
		}
		$url = Two_Factor_Core::get_user_two_factor_revalidate_url();
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$url = add_query_arg( 'redirect_to', rawurlencode( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ), $url );
		}
		self::redirect( $url );
	}

	/**
	 * リダイレクトして終える
	 *
	 * 行き先は Two Factor が作るログイン画面の URL なので、wp_safe_redirect() は使わない。
	 * 公開サイトと管理画面のホストが違うと、ログイン画面への正当なリダイレクトを拒否されるため。
	 *
	 * @param string $url 行き先
	 */
	public static function redirect( $url ) {
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 上記。
		exit;
	}

	/**
	 * 2FA を通っていないセッションでは、REST API を使わせない
	 *
	 * Cookie で認証したときだけ。アプリケーションパスワードは #9 で扱う。
	 *
	 * @param WP_Error|null|true $result ここまでの判定
	 * @return WP_Error|null|true
	 */
	public static function rest_authentication_errors( $result ) {
		// Cookie での認証に成功したとき（true）も確かめる。エラーはそのまま返す。
		if ( is_wp_error( $result ) || rest_get_authenticated_app_password() || ! self::session_lacks_two_factor() ) {
			return $result;
		}
		return new WP_Error( self::ERROR_REQUIRED, self::required_message(), array( 'status' => 401 ) );
	}

	/**
	 * 2FA を通っていないセッションへのメッセージ
	 *
	 * @return string
	 */
	public static function required_message() {
		return __( 'Your account requires two-factor authentication. Log in again with it.', 'pubpla-gatekeeper' );
	}

	/**
	 * 強制できないときに、管理者へ警告する
	 */
	public static function admin_notice() {
		if ( ! self::enabled() ) {
			return;
		}
		$capability = is_multisite() ? 'manage_network_plugins' : 'activate_plugins';
		if ( ! current_user_can( $capability ) ) {
			return;
		}
		if ( is_multisite() && is_network_admin() && self::available() && ! is_plugin_active_for_network( self::plugin_basename() ) ) {
			$message = __( 'PubPla Gatekeeper requires two-factor authentication only on sites where the Two Factor plugin is active. Users and logins are shared by the network, so network-activate Two Factor; otherwise privileged users can log in with only a password through the other sites.', 'pubpla-gatekeeper' );
		} elseif ( ! self::available() ) {
			$message = sprintf(
				/* translators: %s: version number */
				__( 'PubPla Gatekeeper cannot require two-factor authentication because the Two Factor plugin (version %s or later) is not active. Install and activate it, or turn off the two_factor feature.', 'pubpla-gatekeeper' ),
				self::MIN_VERSION
			);
		} elseif ( ! self::email_available( wp_get_current_user() ) ) {
			$message = __( 'PubPla Gatekeeper cannot require two-factor authentication because the email provider of the Two Factor plugin is turned off. Users who have not set up two-factor authentication can still log in with only a password.', 'pubpla-gatekeeper' );
		} else {
			return;
		}
		wp_admin_notice( esc_html( $message ), array( 'type' => 'warning' ) );
	}
}
