<?php
/**
 * 機能ごとのオン・オフ
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 機能ごとのオン・オフと既定値
 *
 * 保存先はネットワーク全体で1つ（get_site_option）。プラグインはネットワーク有効化専用なので、
 * 設定もネットワーク単位にそろえる。単一サイトでは通常のオプションになる。
 * 優先順位は「定数 > 保存値 > 既定値」で、最後に pubpla_gatekeeper_feature_enabled フィルターを通す。
 * サイトごとに変えたい場合はフィルターで上書きする。
 *
 * 管理画面ができるまでは WP-CLI で切り替える（Development.md を参照）。
 */
class PubPla_Gatekeeper_Settings {

	/**
	 * オプション名
	 */
	const OPTION = 'pubpla_gatekeeper_features';

	/**
	 * 機能と既定値の一覧
	 *
	 * 既定値はここだけで決める。
	 *
	 * @return array<string, bool>
	 */
	public static function defaults() {
		return array(
			// 投稿パスワードのフォームを REST で処理する（Basic 認証併用モード、#1）。
			'post_password'                 => true,
			// 失敗をアカウント単位で数えてロックし、ログインのエラーを1種類にまとめる（#5）。
			'lockout'                       => true,
			// 権限の強いユーザーに 2FA を強制する（#8。Two Factor プラグインが必要）。
			// 既定はオフ。メールが送れないサイトで更新しただけで、編集者以上を締め出さないため。
			'two_factor'                    => false,
			// 権限の強いユーザー（既定 T2 以上）のアプリケーションパスワードを止める（#9）。
			// 既定はオフ。更新しただけで、編集者や管理者のアカウントでつないでいる連携を止めないため。
			'application_passwords'         => false,
			// アプリケーションパスワードをサイト全体で無効にする（#9。連携専用アカウントも含む）。
			'disable_application_passwords' => false,
			// 長く使われていない権限の強いアカウント（既定 T2 以上）を休眠させ、降格する（#6）。
			// 既定はオフ。更新しただけで、しばらく使っていない管理者を止めないため。
			'dormant_users'                 => false,
		);
	}

	/**
	 * 機能が有効か
	 *
	 * @param string $feature 機能名（defaults() のキー）
	 * @return bool
	 */
	public static function is_enabled( $feature ) {
		$defaults = self::defaults();
		$saved    = get_site_option( self::OPTION, array() );
		$constant = self::constant_name( $feature );
		if ( defined( $constant ) ) {
			// wp-config.php で固定する。管理画面や WP-CLI からは変えられない。
			$enabled = wp_validate_boolean( constant( $constant ) );
		} elseif ( is_array( $saved ) && array_key_exists( $feature, $saved ) ) {
			// WP-CLI は既定で文字列として保存する（"0" や "false"）。
			$enabled = wp_validate_boolean( $saved[ $feature ] );
		} else {
			$enabled = ! empty( $defaults[ $feature ] );
		}
		/**
		 * 機能が有効かを上書きする
		 *
		 * @param bool   $enabled 有効か
		 * @param string $feature 機能名
		 */
		return (bool) apply_filters( 'pubpla_gatekeeper_feature_enabled', $enabled, $feature );
	}

	/**
	 * 機能を固定する定数の名前
	 *
	 * 例: post_password => PUBPLA_GATEKEEPER_FEATURE_POST_PASSWORD
	 *
	 * @param string $feature 機能名
	 * @return string
	 */
	public static function constant_name( $feature ) {
		return 'PUBPLA_GATEKEEPER_FEATURE_' . strtoupper( $feature );
	}
}
