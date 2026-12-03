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
 * サイトごとに変えたい場合は pubpla_gatekeeper_feature_enabled フィルターで上書きする。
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
			'post_password' => true,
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
		if ( is_array( $saved ) && array_key_exists( $feature, $saved ) ) {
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
}
