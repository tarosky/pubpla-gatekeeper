<?php
/**
 * アカウント単位のログインロック
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 失敗をアカウント単位で数え、閾値を超えたらログインを止める（#5）
 *
 * リスト型攻撃は送信元 IP を分散させるので、IP ではなくアカウントで数える。
 *
 * - ロック中は、パスワードが正しくても間違っていても同じエラーを返す。
 *   応答の違いからパスワードの正否を推測させないため。#3 のロック（パスワードが合ったときだけ
 *   ロックを告げる）とは別物で、状態も User_State ではなくここで持つ。
 * - 存在しないユーザー名も同じように数えてロックする。閾値は全員共通にする。段階ごとに
 *   変えると、存在しないユーザー名との違いからアカウントの存在が分かる。
 * - 同じ理由で、ログインのエラー（存在しないユーザー名・メールアドレス、間違ったパスワード）を
 *   1種類にまとめる。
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
	 * 認証情報が正しくないときのエラーコード
	 */
	const ERROR_INVALID = 'pubpla_gatekeeper_invalid_credentials';

	/**
	 * 1種類にまとめるコアのエラーコード
	 */
	const CORE_ERRORS = array( 'invalid_username', 'invalid_email', 'incorrect_password' );

	/**
	 * フックを登録する
	 *
	 * 機能の有効・無効は各フックの中で確かめる（設定を読む前に登録するため）。
	 */
	public static function register() {
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), self::PRIORITY, 3 );
		add_action( 'wp_login_failed', array( __CLASS__, 'record_failure' ) );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'application_passwords_available' ), 10, 2 );
		add_filter( 'shake_error_codes', array( __CLASS__, 'shake_error_codes' ) );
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
		return max( 1, (int) apply_filters( 'pubpla_gatekeeper_lockout_threshold', 5 ) );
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
	 * @param string $identifier ユーザー名かメールアドレス
	 * @return string 空のときは空文字列
	 */
	public static function key( $identifier ) {
		$identifier = trim( (string) $identifier );
		if ( '' === $identifier ) {
			return '';
		}
		// コアの照合と同じ順（ユーザー名、次にメールアドレス）。
		$user = get_user_by( 'login', $identifier );
		if ( ! $user && is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		}
		if ( $user ) {
			return self::user_key( $user->ID );
		}
		return self::PREFIX . 'n' . md5( strtolower( $identifier ) );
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
	 * @param string $key key() の値
	 * @return array{count:int, last:int}|null
	 */
	public static function get_record( $key ) {
		if ( '' === $key ) {
			return null;
		}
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
	 * @param string $key key() の値
	 * @return bool
	 */
	public static function is_locked_out( $key ) {
		$record = self::get_record( $key );
		return $record
			&& $record['count'] >= self::threshold()
			&& ( time() - $record['last'] ) < self::duration();
	}

	/**
	 * ロックが解けるまでの秒数
	 *
	 * @param string $key key() の値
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
	 *
	 * @param string $username ユーザー名かメールアドレス
	 */
	public static function record_failure( $username ) {
		if ( ! self::enabled() ) {
			return;
		}
		$key = self::key( $username );
		if ( '' === $key ) {
			return;
		}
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
			$user = self::user_of( $key );
			/**
			 * アカウントがロックされた
			 *
			 * 存在しないユーザー名のときは、ユーザー ID が 0 になる。
			 *
			 * @param int    $user_id  ユーザー ID（存在しないときは 0）
			 * @param string $username 試されたユーザー名かメールアドレス
			 * @param array  $record   失敗の記録
			 */
			do_action( 'pubpla_gatekeeper_lockout_started', $user, $username, $record );
		}
	}

	/**
	 * 失敗の記録を消す
	 *
	 * @param string $key key() の値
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
	 * ログインを判定する
	 *
	 * それまでの判定（パスワードが正しいか）に関係なく、ロック中なら同じエラーにする。
	 *
	 * @param WP_User|WP_Error|null $user     ここまでの判定
	 * @param string                $username ユーザー名かメールアドレス
	 * @param string                $password パスワード
	 * @return WP_User|WP_Error|null
	 */
	public static function authenticate( $user, $username, $password ) {
		if ( ! self::enabled() || '' === trim( (string) $username ) ) {
			// ユーザー名が空なのは Cookie での確認などで、ここでは扱わない。
			return $user;
		}
		if ( self::is_locked_out( self::key( $username ) ) ) {
			return self::locked_error();
		}
		if ( $user instanceof WP_Error && in_array( $user->get_error_code(), self::CORE_ERRORS, true ) ) {
			return self::invalid_error();
		}
		return $user;
	}

	/**
	 * ロック中はアプリケーションパスワードも使えなくする
	 *
	 * コアはこの判定をアプリケーションパスワードの照合より前に行うので、正しいパスワードでも
	 * 間違ったパスワードでも同じエラーになる。アプリケーションパスワードの失敗は数えない
	 * （推測できない長さの値で、リスト型攻撃の対象にならない）。
	 *
	 * @param bool    $available 使えるか
	 * @param WP_User $user      ユーザー
	 * @return bool
	 */
	public static function application_passwords_available( $available, $user ) {
		if ( ! $available || ! self::enabled() ) {
			return $available;
		}
		return ! self::is_locked_out( self::user_key( $user->ID ) );
	}

	/**
	 * ログインに成功したら記録を消す
	 *
	 * @param string  $user_login ユーザー名
	 * @param WP_User $user       ユーザー
	 */
	public static function on_login( $user_login, $user ) {
		self::clear( self::user_key( $user->ID ) );
	}

	/**
	 * このプラグインのエラーでもログインフォームを揺らす
	 *
	 * @param string[] $codes エラーコード
	 * @return string[]
	 */
	public static function shake_error_codes( $codes ) {
		$codes[] = self::ERROR_LOCKED;
		$codes[] = self::ERROR_INVALID;
		return $codes;
	}

	/**
	 * ロック中のエラー
	 *
	 * @return WP_Error
	 */
	private static function locked_error() {
		return new WP_Error(
			self::ERROR_LOCKED,
			sprintf(
				/* translators: %d: minutes */
				esc_html__( 'ログインの失敗が続いたため、このアカウントへのログインを一時的に止めています。%d 分ほどしてから、もう一度お試しください。', 'pubpla-gatekeeper' ),
				(int) ceil( self::duration() / MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * 認証情報が正しくないときのエラー
	 *
	 * ユーザー名が存在しないときと、パスワードが違うときで同じにする。
	 *
	 * @return WP_Error
	 */
	private static function invalid_error() {
		return new WP_Error(
			self::ERROR_INVALID,
			sprintf(
				'%s <a href="%s">%s</a>',
				esc_html__( 'ユーザー名、メールアドレス、またはパスワードが正しくありません。', 'pubpla-gatekeeper' ),
				esc_url( wp_lostpassword_url() ),
				esc_html__( 'パスワードをお忘れですか？', 'pubpla-gatekeeper' )
			)
		);
	}

	/**
	 * 記録のキーからユーザー ID を取り出す
	 *
	 * @param string $key key() の値
	 * @return int 存在しないユーザー名のときは 0
	 */
	private static function user_of( $key ) {
		$prefix = self::PREFIX . 'u';
		if ( 0 === strpos( $key, $prefix ) ) {
			return (int) substr( $key, strlen( $prefix ) );
		}
		return 0;
	}
}
