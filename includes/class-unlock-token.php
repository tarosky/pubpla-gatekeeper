<?php
/**
 * ロック解除メールのトークン
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * ロック中でもログインできる、使い捨てのトークン（#5）
 *
 * ユーザーごとに1つだけ持つ。値そのものは保存せず、ハッシュと期限だけをユーザーメタ
 * （ネットワーク共通）に置く。
 */
class PubPla_Gatekeeper_Unlock_Token {

	/**
	 * ユーザーメタのキー
	 */
	const META = '_pubpla_gatekeeper_unlock_token';

	/**
	 * 有効期間（秒）
	 *
	 * 有効なトークンがある間は、次のメールを送らない。攻撃が続いても、メールはこの間隔より
	 * 頻繁には届かない。
	 *
	 * @return int
	 */
	public static function ttl() {
		/**
		 * ロック解除メールのトークンの有効期間（秒）
		 *
		 * @param int $ttl 秒
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'pubpla_gatekeeper_unlock_token_ttl', HOUR_IN_SECONDS ) );
	}

	/**
	 * トークンを発行する。前のトークンは無効になる
	 *
	 * @param int $user_id ユーザー ID
	 * @return string|false トークン。保存できなければ false
	 */
	public static function issue( $user_id ) {
		$token  = wp_generate_password( 32, false );
		$record = array(
			'hash'    => self::hash( $token ),
			'expires' => time() + self::ttl(),
		);
		return update_user_meta( $user_id, self::META, $record ) ? $token : false;
	}

	/**
	 * 有効なトークンがあるか
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function exists( $user_id ) {
		return null !== self::record( $user_id );
	}

	/**
	 * トークンが正しいか（消費しない）
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $token   トークン
	 * @return bool
	 */
	public static function verify( $user_id, $token ) {
		$record = self::record( $user_id );
		return $record && '' !== $token && hash_equals( $record['hash'], self::hash( $token ) );
	}

	/**
	 * トークンが正しければ消費する
	 *
	 * 正しくないトークンでは消さない（他人が適当な値を送って、本人のトークンを無効にできないように）。
	 * 照合した値と一致する行だけを消し、消せたリクエストだけが成功する。同じリンクの POST が
	 * 重なっても1回しか通らず、その間に発行された次のトークンを消すこともない。
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $token   トークン
	 * @return bool 正しくて、消費できたか
	 */
	public static function consume( $user_id, $token ) {
		if ( ! self::verify( $user_id, $token ) ) {
			return false;
		}
		return delete_user_meta( $user_id, self::META, get_user_meta( $user_id, self::META, true ) );
	}

	/**
	 * トークンを消す
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function delete( $user_id ) {
		return delete_user_meta( $user_id, self::META );
	}

	/**
	 * 期限内のトークンの記録
	 *
	 * @param int $user_id ユーザー ID
	 * @return array{hash:string, expires:int}|null
	 */
	private static function record( $user_id ) {
		$record = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $record ) || empty( $record['hash'] ) || empty( $record['expires'] ) ) {
			return null;
		}
		if ( (int) $record['expires'] <= time() ) {
			return null;
		}
		return array(
			'hash'    => (string) $record['hash'],
			'expires' => (int) $record['expires'],
		);
	}

	/**
	 * トークンのハッシュ
	 *
	 * 推測できない長さの乱数なので、ソルトや遅いハッシュはいらない。
	 *
	 * @param string $token トークン
	 * @return string
	 */
	private static function hash( $token ) {
		return hash( 'sha256', $token );
	}
}
