<?php
/**
 * ログインのエラーをそろえる
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * アカウントが存在するかを、ログインの応答から分からなくする（#5）
 *
 * コアは「ユーザー名が存在しない」と「パスワードが違う」で別のエラーを返し、存在しない
 * ユーザー名ではパスワードのハッシュを照合しない（応答が速い）。ロックの挙動を存在しない
 * ユーザー名とそろえても、ここから分かってしまうので、ロックと一緒に有効にする（機能 lockout）。
 *
 * パスワードリセットの画面は PubPla_Gatekeeper_Lost_Password がそろえる。
 */
class PubPla_Gatekeeper_Login_Errors {

	/**
	 * authenticate の優先度。ロック（110）のあと
	 */
	const PRIORITY = 120;

	/**
	 * 認証情報が正しくないときのエラーコード
	 */
	const ERROR_INVALID = 'pubpla_gatekeeper_invalid_credentials';

	/**
	 * 1種類にまとめるコアのエラーコード
	 */
	const CORE_ERRORS = array( 'invalid_username', 'invalid_email', 'incorrect_password' );

	/**
	 * 存在しないユーザー名のときに照合するダミーのハッシュ（ネットワーク共通のオプション）
	 */
	const DUMMY_HASH_OPTION = 'pubpla_gatekeeper_dummy_hash';

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), self::PRIORITY, 3 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 100 );
		add_filter( 'shake_error_codes', array( __CLASS__, 'shake_error_codes' ) );
	}

	/**
	 * ログインのエラーを1種類にする
	 *
	 * 存在しないユーザー名では、ダミーのハッシュを照合して処理時間をそろえる。
	 *
	 * @param WP_User|WP_Error|null $user     ここまでの判定
	 * @param string                $username ユーザー名かメールアドレス
	 * @param string                $password パスワード
	 * @return WP_User|WP_Error|null
	 */
	public static function authenticate( $user, $username, $password ) {
		if ( ! $user instanceof WP_Error || ! in_array( $user->get_error_code(), self::CORE_ERRORS, true ) ) {
			return $user;
		}
		if ( ! PubPla_Gatekeeper_Lockout::enabled() ) {
			return $user;
		}
		if ( in_array( $user->get_error_code(), array( 'invalid_username', 'invalid_email' ), true ) ) {
			wp_check_password( (string) $password, self::dummy_hash() );
		}
		return self::invalid_error();
	}

	/**
	 * REST API のアプリケーションパスワードのエラーも1種類にする
	 *
	 * REST は authenticate を通らず、コアがエラーをそのまま返す。ロック中で使えないとき
	 * （application_passwords_disabled_for_user）も、ロックを明かさずに同じエラーにする。
	 *
	 * @param WP_Error|null|true $result ここまでの判定
	 * @return WP_Error|null|true
	 */
	public static function rest_authentication_errors( $result ) {
		if ( ! $result instanceof WP_Error || ! PubPla_Gatekeeper_Lockout::enabled() ) {
			return $result;
		}
		$code = $result->get_error_code();
		if ( in_array( $code, self::CORE_ERRORS, true )
			|| ( 'application_passwords_disabled_for_user' === $code && PubPla_Gatekeeper_Lockout::refused_app_password() ) ) {
			$error = self::invalid_error();
			$error->add_data( array( 'status' => 401 ) );
			return $error;
		}
		return $result;
	}

	/**
	 * このプラグインのエラーでもログインフォームを揺らす
	 *
	 * @param string[] $codes エラーコード
	 * @return string[]
	 */
	public static function shake_error_codes( $codes ) {
		$codes[] = PubPla_Gatekeeper_Lockout::ERROR_LOCKED;
		$codes[] = self::ERROR_INVALID;
		return $codes;
	}

	/**
	 * 認証情報が正しくないときのエラー
	 *
	 * @return WP_Error
	 */
	public static function invalid_error() {
		return new WP_Error(
			self::ERROR_INVALID,
			sprintf(
				'%s <a href="%s">%s</a>',
				esc_html__( 'The username, email address, or password is incorrect.', 'pubpla-gatekeeper' ),
				esc_url( wp_lostpassword_url() ),
				esc_html__( 'Lost your password?', 'pubpla-gatekeeper' )
			)
		);
	}

	/**
	 * ダミーのハッシュ
	 *
	 * 実在するユーザーと同じ方式・コストで照合されるよう、コアの wp_hash_password() で作って保存する。
	 * コアの方式が変わったら作り直す。
	 *
	 * @return string
	 */
	public static function dummy_hash() {
		$hash = get_site_option( self::DUMMY_HASH_OPTION, '' );
		$old  = ! is_string( $hash ) || '' === $hash
			|| ( function_exists( 'wp_password_needs_rehash' ) && wp_password_needs_rehash( $hash ) );
		if ( $old ) {
			$hash = wp_hash_password( wp_generate_password( 32, true, true ) );
			update_site_option( self::DUMMY_HASH_OPTION, $hash );
		}
		return $hash;
	}
}
