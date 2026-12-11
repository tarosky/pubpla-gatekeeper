<?php
/**
 * アプリケーションパスワードの権限別制限
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 権限の強いユーザーのアプリケーションパスワードを止める（#9）
 *
 * アプリケーションパスワードは 2FA もログインロックも通らず、本人のパスワードを変えても
 * 無効にならない。乗っ取られた管理者のアカウントで発行されると、パスワードを戻したあとも
 * 使える裏口になる。そこで、既定では T1（投稿者）までしか使えないようにする。強い権限が
 * 必要な連携には、パスワードでログインできない「連携専用アカウント」を使う。
 *
 * 止めるのは発行と利用だけで、一覧と削除は残す。コアの
 * wp_is_application_passwords_available_for_user で止めると、次の2つが起きるため。
 *
 * - 照合の前に呼ばれるので、どんなパスワードでも「使えない」と返り、アカウントの段階が分かる。
 * - プロフィール画面の一覧と削除も使えなくなり、残ったパスワードを消せない（WP-CLI だけになる）。
 */
class PubPla_Gatekeeper_Application_Passwords {

	/**
	 * 権限別の制限の機能名
	 */
	const FEATURE = 'application_passwords';

	/**
	 * サイト全体で無効にする機能名
	 */
	const FEATURE_DISABLE = 'disable_application_passwords';

	/**
	 * 連携専用アカウントのメタキー（ネットワーク共通）
	 */
	const INTEGRATION_META = '_pubpla_gatekeeper_integration';

	/**
	 * 権限が強すぎて使えないときのエラーコード
	 */
	const ERROR_NOT_ALLOWED = 'pubpla_gatekeeper_application_password_not_allowed';

	/**
	 * 連携専用アカウントがパスワードでログインしようとしたときのエラーコード
	 */
	const ERROR_INTEGRATION = 'pubpla_gatekeeper_integration_account';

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
		add_filter( 'wp_is_application_passwords_available', array( __CLASS__, 'available' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
		add_action( 'wp_authorize_application_password_request_errors', array( __CLASS__, 'authorize_request_errors' ), 10, 3 );
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'application_password_errors' ), 20, 2 );
		add_filter( 'authenticate', array( __CLASS__, 'start_attempt' ), 0 );
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'did_authenticate' ) );
		add_filter( 'pubpla_gatekeeper_authenticate', array( __CLASS__, 'authenticate' ) );
	}

	/**
	 * 権限別の制限が有効か
	 *
	 * @return bool
	 */
	public static function enabled() {
		return PubPla_Gatekeeper_Settings::is_enabled( self::FEATURE );
	}

	/**
	 * アプリケーションパスワードを使える最高の段階
	 *
	 * @return int -1 なら連携専用アカウントだけ
	 */
	public static function max_tier() {
		/**
		 * アプリケーションパスワードを使える最高の段階（-1〜4）
		 *
		 * 連携専用アカウントは段階に関係なく使える。-1 にすると連携専用アカウントだけになる。
		 *
		 * @param int $tier 段階。設定画面の値で、既定は T1（投稿者）
		 */
		return min( PubPla_Gatekeeper_Tier::T4, max( -1, (int) apply_filters( 'pubpla_gatekeeper_application_passwords_max_tier', PubPla_Gatekeeper_Settings::number( 'application_passwords_max_tier' ) ) ) );
	}

	/**
	 * 連携専用アカウントか
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function is_integration( $user_id ) {
		return (bool) get_user_meta( (int) $user_id, self::INTEGRATION_META, true );
	}

	/**
	 * 連携専用アカウントにする
	 *
	 * パスワードではログインできなくなるので、いまのセッションも破棄する。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 書き込めたか（すでに連携専用アカウントなら true）
	 */
	public static function add_integration( $user_id ) {
		$user_id = (int) $user_id;
		if ( self::is_integration( $user_id ) ) {
			return true;
		}
		if ( ! update_user_meta( $user_id, self::INTEGRATION_META, time() ) ) {
			return false;
		}
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		/**
		 * 連携専用アカウントになった
		 *
		 * @param int $user_id ユーザー ID
		 */
		do_action( 'pubpla_gatekeeper_integration_added', $user_id );
		return true;
	}

	/**
	 * 連携専用アカウントをやめる
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 消せたか（もともと連携専用アカウントでなければ true）
	 */
	public static function remove_integration( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! self::is_integration( $user_id ) ) {
			return true;
		}
		if ( ! delete_user_meta( $user_id, self::INTEGRATION_META ) ) {
			return false;
		}
		/**
		 * 連携専用アカウントでなくなった
		 *
		 * @param int $user_id ユーザー ID
		 */
		do_action( 'pubpla_gatekeeper_integration_removed', $user_id );
		return true;
	}

	/**
	 * ユーザーがアプリケーションパスワードを使えるか
	 *
	 * 機能が無効なら、コアのまま全員が使える。
	 *
	 * @param WP_User|int $user ユーザー
	 * @return bool
	 */
	public static function is_allowed( $user ) {
		if ( ! self::enabled() ) {
			return true;
		}
		return self::permits( $user );
	}

	/**
	 * 機能が有効なら、ユーザーがアプリケーションパスワードを使えるか
	 *
	 * 機能がオフのときに、オンにしたら誰が止まるかを設定画面に出すために使う。
	 *
	 * @param WP_User|int $user ユーザー
	 * @return bool
	 */
	public static function permits( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		if ( self::is_integration( $user->ID ) ) {
			return true;
		}
		return PubPla_Gatekeeper_Tier::of( $user ) <= self::max_tier();
	}

	/**
	 * サイト全体で無効にする
	 *
	 * コアが照合の前に、ユーザーに関係なく同じエラーで拒否するので、アカウントの存在は分からない。
	 *
	 * @param bool $available 使えるか
	 * @return bool
	 */
	public static function available( $available ) {
		if ( PubPla_Gatekeeper_Settings::is_enabled( self::FEATURE_DISABLE ) ) {
			return false;
		}
		return $available;
	}

	/**
	 * 使えないユーザーには発行させない
	 *
	 * プロフィール画面と REST API（create_app_password）。管理者が他人に発行するときも、
	 * 発行先のユーザーで判定する。
	 *
	 * @param string[] $caps    必要な権限
	 * @param string   $cap     確かめる権限
	 * @param int      $user_id 操作するユーザー
	 * @param array    $args    発行先のユーザー ID など
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( 'create_app_password' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}
		if ( ! self::is_allowed( (int) $args[0] ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	/**
	 * 「アプリケーションの接続を承認」画面でも拒否する
	 *
	 * この画面の JS なしの承認は、権限を確かめずにパスワードを作る。作られても使うときに
	 * 拒否されるので、ここは画面を出さないためのもの。
	 *
	 * @param WP_Error $error   エラーを追加する
	 * @param array    $request リクエスト
	 * @param WP_User  $user    ユーザー
	 */
	public static function authorize_request_errors( $error, $request, $user ) {
		if ( $user->exists() && ! self::is_allowed( $user ) ) {
			$error->add( self::ERROR_NOT_ALLOWED, self::not_allowed_message() );
		}
	}

	/**
	 * 使えないユーザーのアプリケーションパスワードを拒否する
	 *
	 * コアがパスワードを照合して一致したあとに呼ばれる。パスワードが間違っていれば、コアの
	 * エラーのままなので、パスワードを知らない人にはアカウントの段階は分からない。
	 *
	 * @param WP_Error $error エラーを追加する
	 * @param WP_User  $user  ユーザー
	 */
	public static function application_password_errors( $error, $user ) {
		if ( $error->has_errors() || self::is_allowed( $user ) ) {
			return;
		}
		// パスワードは合っているので、権限の段階を明かしてよい。連携の持ち主が原因を知れるように。
		$error->add( self::ERROR_NOT_ALLOWED, self::not_allowed_message(), array( 'status' => 403 ) );
		/**
		 * 権限の段階のためにアプリケーションパスワードを拒否した
		 *
		 * @param WP_User $user ユーザー
		 */
		do_action( 'pubpla_gatekeeper_application_password_refused', $user );
	}

	/**
	 * 認証の試行ごとに、アプリケーションパスワードで認証したユーザーの記録を消す
	 *
	 * XML-RPC の system.multicall は1つのリクエストで何度も認証する。前の呼び出しが
	 * アプリケーションパスワードで成功したことを、通常のパスワードの呼び出しに引き継がない。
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
	public static function did_authenticate( $user ) {
		self::$app_password_users[] = (int) $user->ID;
	}

	/**
	 * 連携専用アカウントには、パスワードでログインさせない
	 *
	 * XML-RPC ではアプリケーションパスワードも authenticate を通るので、それは通す。
	 *
	 * @param WP_User|WP_Error $user 認証に成功したユーザー
	 * @return WP_User|WP_Error
	 */
	public static function authenticate( $user ) {
		if ( ! $user instanceof WP_User || ! self::is_integration( $user->ID ) ) {
			return $user;
		}
		if ( in_array( (int) $user->ID, self::$app_password_users, true ) ) {
			return $user;
		}
		return new WP_Error(
			self::ERROR_INTEGRATION,
			esc_html__( 'This account is for integrations and cannot log in with a password. Use an application password.', 'pubpla-gatekeeper' )
		);
	}

	/**
	 * 正しい資格情報で拒否したエラーか（ログインロックで数えない）
	 *
	 * パスワードを当てようとしているわけではないので、止めた連携が送り続けても、
	 * アカウント（の持ち主の人間のログイン）をロックしない。
	 *
	 * @param WP_Error|mixed $error wp_login_failed のエラー
	 * @return bool
	 */
	public static function is_refusal( $error ) {
		return $error instanceof WP_Error
			&& in_array( $error->get_error_code(), array( self::ERROR_NOT_ALLOWED, self::ERROR_INTEGRATION ), true );
	}

	/**
	 * 使えないときのメッセージ
	 *
	 * @return string
	 */
	public static function not_allowed_message() {
		return __( 'Application passwords cannot be used by accounts with this role. Ask the site administrator to set up an integration account.', 'pubpla-gatekeeper' );
	}
}
