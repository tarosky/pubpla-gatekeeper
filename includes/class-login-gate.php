<?php
/**
 * ログインの関門
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * ログインを許すかを決める
 *
 * 画面ではなく authenticate で強制するので、独自のログインフォーム、XML-RPC、
 * REST API からのログインも同じ扱いになる。アプリケーションパスワードは authenticate を
 * 通らない経路（determine_current_user）があるので、照合のあとのフックで別に塞ぐ。
 *
 * ロックは機能が書き込む状態なので、どの機能が有効かに関係なく常に効かせる。
 * 機能を止めても、ロック中のユーザーが入れるようにはならない（解除は WP-CLI など）。
 */
class PubPla_Gatekeeper_Login_Gate {

	/**
	 * 優先度。コアのパスワード確認（20）やスパムの確認（99）のあと
	 */
	const PRIORITY = 100;

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), self::PRIORITY, 3 );
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'application_password_errors' ), 10, 2 );
	}

	/**
	 * ログインを判定する
	 *
	 * 認証に成功したユーザーだけを見る。パスワードが違うときは、コアのエラーをそのまま返す
	 * （ロックされているかどうかを、パスワードを知らない人に漏らさない）。
	 *
	 * @param WP_User|WP_Error|null $user     ここまでの判定
	 * @param string                $username ユーザー名
	 * @param string                $password パスワード
	 * @return WP_User|WP_Error|null
	 */
	public static function authenticate( $user, $username, $password ) {
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		$lock = PubPla_Gatekeeper_User_State::get_lock( $user->ID );
		if ( $lock && PubPla_Gatekeeper_User_State::DORMANT === $lock['reason'] ) {
			// 休眠中は、メールのリンクから入れば解ける。機能を止めていても同じ（戻る道を残す）。
			$user = PubPla_Gatekeeper_Dormant_Users::login( $user );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
		} elseif ( $lock ) {
			return new WP_Error(
				'pubpla_gatekeeper_locked',
				esc_html__( 'This account is locked. Please contact the site administrator.', 'pubpla-gatekeeper' )
			);
		}
		/**
		 * ログインを許すかを各機能が判定する
		 *
		 * 拒否するときは WP_Error を返す。認証に成功したユーザーだけが渡される。
		 *
		 * @param WP_User|WP_Error $user     認証に成功したユーザー
		 * @param string           $username ユーザー名
		 * @param string           $password パスワード
		 */
		return apply_filters( 'pubpla_gatekeeper_authenticate', $user, $username, $password );
	}

	/**
	 * 正しい資格情報を、権限や状態で拒否したエラーか
	 *
	 * ログインロックやサイト全体の通知は、これを失敗として数えない。本人やその連携が
	 * 繰り返しても、アカウントを締め出したり、攻撃と誤報したりしないため。
	 *
	 * @param WP_Error|null $error 失敗の理由
	 * @return bool
	 */
	public static function is_refusal( $error ) {
		return PubPla_Gatekeeper_Application_Passwords::is_refusal( $error )
			|| ( $error instanceof WP_Error && PubPla_Gatekeeper_Dormant_Users::ERROR_DORMANT === $error->get_error_code() );
	}

	/**
	 * ロック中のユーザーはアプリケーションパスワードでも拒否する
	 *
	 * コアがアプリケーションパスワードを照合して一致したあとに呼ばれる。照合の前に拒否すると
	 * （wp_is_application_passwords_available_for_user など）、間違ったパスワードでも
	 * 「使えない」という別のエラーになり、ロックされていることが分かってしまう。
	 *
	 * @param WP_Error $error    エラーを追加する
	 * @param WP_User  $user     ユーザー
	 */
	public static function application_password_errors( $error, $user ) {
		if ( PubPla_Gatekeeper_User_State::is_locked( $user->ID ) ) {
			$error->add( 'pubpla_gatekeeper_locked', esc_html__( 'This account is locked. Please contact the site administrator.', 'pubpla-gatekeeper' ) );
		}
	}
}
