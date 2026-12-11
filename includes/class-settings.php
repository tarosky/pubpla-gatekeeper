<?php
/**
 * 設定（機能のオン・オフと数値）
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 設定の一覧、既定値、読み出し
 *
 * 設定は1つずつ別のオプションに保存する（例: pubpla_gatekeeper_feature_two_factor、
 * pubpla_gatekeeper_dormant_days）。1つの配列にまとめると、キーごとに型やサニタイズを宣言できず、
 * WP-CLI でも全体を書き直すしかないため。
 *
 * 保存先はネットワーク全体で共通（get_site_option）。プラグインはネットワーク有効化専用なので、
 * 設定もネットワーク単位にそろえる。単一サイトでは通常のオプションになる。
 *
 * 機能の優先順位は「定数 > 保存値 > 既定値」で、最後に pubpla_gatekeeper_feature_enabled フィルターを通す。
 * 数値は「保存値 > 既定値」で、最後に各機能のフィルター（オプションと同じ名前）を通す。
 * サイトごとに変えたい場合はフィルターで上書きする。
 */
class PubPla_Gatekeeper_Settings {

	/**
	 * 機能のオプション名の接頭辞
	 */
	const FEATURE_PREFIX = 'pubpla_gatekeeper_feature_';

	/**
	 * 数値のオプション名の接頭辞
	 */
	const NUMBER_PREFIX = 'pubpla_gatekeeper_';

	/**
	 * Settings API のグループ名（設定画面のフォーム）
	 */
	const GROUP = 'pubpla_gatekeeper';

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
	 * 数値の設定と、既定値・範囲の一覧
	 *
	 * キーはオプション名とフィルター名から接頭辞 pubpla_gatekeeper_ を除いたもの。
	 * 範囲は保存するときに丸める。ほかの値に依存する範囲（予告は休眠より短い、など）は、
	 * 各機能の読み出し側で丸める。
	 *
	 * @return array<string, array{default: int, min: int, max: int|null}>
	 */
	public static function numbers() {
		return array(
			// 2FA を強制する最低の段階（#8）。
			'two_factor_min_tier'              => array(
				'default' => PubPla_Gatekeeper_Tier::T2,
				'min'     => PubPla_Gatekeeper_Tier::T0,
				'max'     => PubPla_Gatekeeper_Tier::T4,
			),
			// アプリケーションパスワードを使える最高の段階。-1 なら連携専用アカウントだけ（#9）。
			'application_passwords_max_tier'   => array(
				'default' => PubPla_Gatekeeper_Tier::T1,
				'min'     => -1,
				'max'     => PubPla_Gatekeeper_Tier::T4,
			),
			// 使われていないアプリケーションパスワードを消すまでの日数。0 なら消さない（#9）。
			'application_password_expire_days' => array(
				'default' => 90,
				'min'     => 0,
				'max'     => null,
			),
			// 休眠の対象にする最低の段階（#6）。
			'dormant_min_tier'                 => array(
				'default' => PubPla_Gatekeeper_Tier::T2,
				'min'     => PubPla_Gatekeeper_Tier::T1,
				'max'     => PubPla_Gatekeeper_Tier::T4,
			),
			// 最後のアクティビティから休眠とするまでの日数（#6）。
			'dormant_days'                     => array(
				'default' => 90,
				'min'     => 2,
				'max'     => null,
			),
			// 休眠の何日前に予告するか（#6）。
			'dormant_warning_days'             => array(
				'default' => 14,
				'min'     => 1,
				'max'     => null,
			),
			// 休眠から降格するまでの日数。0 なら降格しない（#6）。
			'dormant_demote_days'              => array(
				'default' => 90,
				'min'     => 0,
				'max'     => null,
			),
		);
	}

	/**
	 * 設定をオプションとして登録する
	 *
	 * サニタイズは sanitize_option_{$option} で、update_option() と update_site_option() の両方に効く。
	 * 管理画面だけでなく WP-CLI での保存にも効くように、init で登録する。
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_settings' ) );
	}

	/**
	 * register_setting() で登録する
	 */
	public static function register_settings() {
		foreach ( array_keys( self::defaults() ) as $feature ) {
			self::register_option( self::option_name( $feature ), 'boolean', array( __CLASS__, 'sanitize_boolean' ) );
		}
		foreach ( array_keys( self::numbers() ) as $key ) {
			self::register_option(
				self::number_option_name( $key ),
				'integer',
				function ( $value ) use ( $key ) {
					return self::sanitize_number( $key, $value );
				}
			);
		}
	}

	/**
	 * オプションを1つ登録する
	 *
	 * update_network_option() は、サニタイズの前に旧値と比べる。まだ保存していないオプションの旧値は
	 * false なので、false を渡すと何も保存されず、既定でオンの機能を切れない。
	 * pre_update_site_option_{$option} で先にそろえておく。
	 *
	 * @param string   $option   オプション名
	 * @param string   $type     型
	 * @param callable $sanitize サニタイズ
	 */
	private static function register_option( $option, $type, $sanitize ) {
		register_setting(
			self::GROUP,
			$option,
			array(
				'type'              => $type,
				'sanitize_callback' => $sanitize,
				'show_in_rest'      => false,
			)
		);
		add_filter( 'pre_update_site_option_' . $option, $sanitize );
	}

	/**
	 * 機能のオプション名
	 *
	 * @param string $feature 機能名（defaults() のキー）
	 * @return string
	 */
	public static function option_name( $feature ) {
		return self::FEATURE_PREFIX . $feature;
	}

	/**
	 * 数値のオプション名（フィルター名と同じ）
	 *
	 * @param string $key 数値の名前（numbers() のキー）
	 * @return string
	 */
	public static function number_option_name( $key ) {
		return self::NUMBER_PREFIX . $key;
	}

	/**
	 * 機能が有効か
	 *
	 * @param string $feature 機能名（defaults() のキー）
	 * @return bool
	 */
	public static function is_enabled( $feature ) {
		$enabled = self::feature_value( $feature );
		/**
		 * 機能が有効かを上書きする
		 *
		 * @param bool   $enabled 有効か
		 * @param string $feature 機能名
		 */
		return (bool) apply_filters( 'pubpla_gatekeeper_feature_enabled', $enabled, $feature );
	}

	/**
	 * フィルターを通す前の、機能のオン・オフ
	 *
	 * @param string $feature 機能名
	 * @return bool
	 */
	public static function feature_value( $feature ) {
		switch ( self::feature_source( $feature ) ) {
			case 'constant':
				// wp-config.php で固定する。管理画面や WP-CLI からは変えられない。
				return wp_validate_boolean( constant( self::constant_name( $feature ) ) );
			case 'saved':
				// WP-CLI は既定で文字列として保存する（"0" や "false"）。
				return wp_validate_boolean( get_site_option( self::option_name( $feature ) ) );
			default:
				$defaults = self::defaults();
				return ! empty( $defaults[ $feature ] );
		}
	}

	/**
	 * 機能の値がどこから来ているか
	 *
	 * @param string $feature 機能名
	 * @return string constant / saved / default
	 */
	public static function feature_source( $feature ) {
		if ( defined( self::constant_name( $feature ) ) ) {
			return 'constant';
		}
		if ( null !== get_site_option( self::option_name( $feature ), null ) ) {
			return 'saved';
		}
		return 'default';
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

	/**
	 * フィルターを通す前の数値（保存値、なければ既定値）
	 *
	 * 各機能はこれを既定値として、自分のフィルターに通す。
	 *
	 * @param string $key 数値の名前（numbers() のキー）
	 * @return int
	 */
	public static function number( $key ) {
		$numbers = self::numbers();
		if ( ! isset( $numbers[ $key ] ) ) {
			return 0;
		}
		$saved = get_site_option( self::number_option_name( $key ), null );
		if ( null === $saved || '' === $saved || ! is_numeric( $saved ) ) {
			return $numbers[ $key ]['default'];
		}
		return self::clamp( $key, (int) $saved );
	}

	/**
	 * 機能のオン・オフを保存用にそろえる
	 *
	 * 文字列の "false" や "0" もオフとして読む（WP-CLI は既定で文字列として保存する）。
	 *
	 * @param mixed $value 値
	 * @return int 1 または 0
	 */
	public static function sanitize_boolean( $value ) {
		return wp_validate_boolean( $value ) ? 1 : 0;
	}

	/**
	 * 数値を保存用にそろえる
	 *
	 * 数値でなければ既定値に、範囲の外なら端に丸める。
	 *
	 * @param string $key   数値の名前
	 * @param mixed  $value 値
	 * @return int
	 */
	public static function sanitize_number( $key, $value ) {
		$numbers = self::numbers();
		if ( ! isset( $numbers[ $key ] ) ) {
			return 0;
		}
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( ! is_numeric( $value ) ) {
			return $numbers[ $key ]['default'];
		}
		return self::clamp( $key, (int) $value );
	}

	/**
	 * 範囲に丸める
	 *
	 * @param string $key   数値の名前
	 * @param int    $value 値
	 * @return int
	 */
	private static function clamp( $key, $value ) {
		$numbers = self::numbers();
		$value   = max( $numbers[ $key ]['min'], $value );
		if ( null !== $numbers[ $key ]['max'] ) {
			$value = min( $numbers[ $key ]['max'], $value );
		}
		return $value;
	}
}
