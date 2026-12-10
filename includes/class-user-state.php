<?php
/**
 * ユーザーの状態
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * ユーザーの状態を読み書きする
 *
 * 状態は互いに独立した3つの軸に分ける。1つにまとめると、たとえば「ロック中」かつ
 * 「パスワード変更待ち」のユーザーをロック解除したときに、変更待ちの情報が消えるため。
 *
 * 1. ログインの可否: 通常 / ロック中（locked）/ 休眠（dormant）。ロック中と休眠の挙動は同じで、理由だけが違う。
 * 2. パスワード変更待ち: あり / なし。パスワードが変わると自動で消える。
 * 3. 降格の記録: 元のロール。ロールはサイトごとにあるので、サイトごとに保存する。
 *
 * 1 と 2 はユーザーメタ（マルチサイトでもネットワーク共通）に保存する。
 * 状態が変わるたびにアクションフックを発火する（監査ログに流せるように）。
 */
class PubPla_Gatekeeper_User_State {

	/**
	 * ロックの理由: 失敗回数の超過など
	 */
	const LOCKED = 'locked';

	/**
	 * ロックの理由: 休眠
	 */
	const DORMANT = 'dormant';

	/**
	 * ロックのメタキー
	 */
	const LOCK_META = '_pubpla_gatekeeper_lock';

	/**
	 * パスワード変更待ちのメタキー
	 */
	const PASSWORD_META = '_pubpla_gatekeeper_password_change';

	/**
	 * 降格の記録のメタキー（サイトごとに接頭辞が付く）
	 */
	const DEMOTION_META = 'pubpla_gatekeeper_demotion';

	/**
	 * フックを登録する
	 */
	public static function register() {
		// コアの wp_set_password()（パスワードのリセットなど）
		add_action( 'wp_set_password', array( __CLASS__, 'on_set_password' ), 10, 3 );
		// プロフィール画面や wp_update_user() での変更。WP 6.9 からは wp_set_password も発火するが、
		// 6.6〜6.8 では発火しないので、こちらで拾う（二重に呼ばれても、2回目は変更待ちがないので何もしない）。
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
	}

	// ------------------------------------------------------------------
	// 1. ログインの可否
	// ------------------------------------------------------------------

	/**
	 * ロックする
	 *
	 * ログイン中のセッションもすべて破棄する。
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $reason  self::LOCKED または self::DORMANT
	 * @param string $source  ロックした機能などの名前（記録用）
	 * @return bool ロックしたか（ユーザーがいない、理由が不正なら false）
	 */
	public static function lock( $user_id, $reason = self::LOCKED, $source = '' ) {
		if ( ! in_array( $reason, array( self::LOCKED, self::DORMANT ), true ) || ! get_userdata( $user_id ) ) {
			return false;
		}
		$lock = array(
			'reason' => $reason,
			'source' => (string) $source,
			'since'  => time(),
		);
		if ( ! update_user_meta( $user_id, self::LOCK_META, $lock ) && self::get_lock( $user_id ) !== $lock ) {
			// 書き込みに失敗した（同じ値がすでに保存されている場合は false でも成功とみなす）。
			return false;
		}
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		/**
		 * ユーザーがロックされた
		 *
		 * @param int   $user_id ユーザー ID
		 * @param array $lock    reason, source, since
		 */
		do_action( 'pubpla_gatekeeper_user_locked', $user_id, $lock );
		return true;
	}

	/**
	 * ロックを解除する
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 解除したか（ロックされていない、または書き込みに失敗したら false）
	 */
	public static function unlock( $user_id ) {
		$lock = self::get_lock( $user_id );
		if ( ! $lock || ! delete_user_meta( $user_id, self::LOCK_META ) ) {
			return false;
		}
		/**
		 * ユーザーのロックが解除された
		 *
		 * @param int   $user_id ユーザー ID
		 * @param array $lock    解除されたロック
		 */
		do_action( 'pubpla_gatekeeper_user_unlocked', $user_id, $lock );
		return true;
	}

	/**
	 * ロックの内容
	 *
	 * @param int $user_id ユーザー ID
	 * @return array{reason: string, source: string, since: int}|null ロックされていなければ null
	 */
	public static function get_lock( $user_id ) {
		$lock = get_user_meta( $user_id, self::LOCK_META, true );
		if ( ! is_array( $lock ) || empty( $lock['reason'] ) ) {
			return null;
		}
		return array(
			'reason' => (string) $lock['reason'],
			'source' => isset( $lock['source'] ) ? (string) $lock['source'] : '',
			'since'  => isset( $lock['since'] ) ? (int) $lock['since'] : 0,
		);
	}

	/**
	 * ロックされているか（休眠を含む）
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function is_locked( $user_id ) {
		return null !== self::get_lock( $user_id );
	}

	// ------------------------------------------------------------------
	// 2. パスワード変更待ち
	// ------------------------------------------------------------------

	/**
	 * パスワードの変更を求める
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $source  求めた機能などの名前（記録用）
	 * @return bool
	 */
	public static function require_password_change( $user_id, $source = '' ) {
		if ( ! get_userdata( $user_id ) ) {
			return false;
		}
		$pending = array(
			'source' => (string) $source,
			'since'  => time(),
		);
		update_user_meta( $user_id, self::PASSWORD_META, $pending );
		/**
		 * パスワードの変更が求められた
		 *
		 * @param int   $user_id ユーザー ID
		 * @param array $pending source, since
		 */
		do_action( 'pubpla_gatekeeper_password_change_required', $user_id, $pending );
		return true;
	}

	/**
	 * パスワード変更待ちを消す
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 消したか（変更待ちでなければ false）
	 */
	public static function clear_password_change( $user_id ) {
		if ( ! self::needs_password_change( $user_id ) ) {
			return false;
		}
		delete_user_meta( $user_id, self::PASSWORD_META );
		/**
		 * パスワード変更待ちが消えた
		 *
		 * @param int $user_id ユーザー ID
		 */
		do_action( 'pubpla_gatekeeper_password_change_cleared', $user_id );
		return true;
	}

	/**
	 * パスワードの変更待ちか
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool
	 */
	public static function needs_password_change( $user_id ) {
		return is_array( get_user_meta( $user_id, self::PASSWORD_META, true ) );
	}

	/**
	 * wp_set_password() でパスワードが変わった
	 *
	 * WP 6.8 からは、古い方式のハッシュをログイン時に同じパスワードで作り直す（再ハッシュ）。
	 * これはパスワードの変更ではないので、元のハッシュと同じパスワードなら変更待ちを残す。
	 * 第3引数（元のユーザー）がない古い WP では、変更とみなす。
	 *
	 * @param string       $password      新しいパスワード
	 * @param int          $user_id       ユーザー ID
	 * @param WP_User|null $old_user_data 変更前のユーザー
	 */
	public static function on_set_password( $password, $user_id, $old_user_data = null ) {
		if ( $old_user_data instanceof WP_User && wp_check_password( $password, $old_user_data->user_pass, (int) $user_id ) ) {
			return;
		}
		self::clear_password_change( (int) $user_id );
	}

	/**
	 * プロフィールの更新でパスワードが変わった
	 *
	 * @param int     $user_id       ユーザー ID
	 * @param WP_User $old_user_data 更新前のユーザー
	 */
	public static function on_profile_update( $user_id, $old_user_data ) {
		$user = get_userdata( $user_id );
		if ( $user && $user->user_pass !== $old_user_data->user_pass ) {
			self::clear_password_change( (int) $user_id );
		}
	}

	// ------------------------------------------------------------------
	// 3. 降格（いまのサイトだけ）
	// ------------------------------------------------------------------

	/**
	 * 降格する
	 *
	 * いまのサイトのロールを保存して、指定したロールにする。ロールとは別に直接与えられた権限
	 * （add_cap()）も外して保存する。すでに降格済みなら何もしない（元のロールを上書きしないため）。
	 * 特権管理者の権限はロールではないので、ここでは外さない。
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $role    降格先のロール。空ならロールなし（サイトには所属したまま）
	 * @param string $source  降格した機能などの名前（記録用）
	 * @return bool 降格したか
	 */
	public static function demote( $user_id, $role = 'subscriber', $source = '' ) {
		$user = get_userdata( $user_id );
		if ( ! $user || self::get_demotion( $user_id ) || ( '' !== $role && ! get_role( $role ) ) ) {
			return false;
		}
		// 所属していないサイトで set_role() すると、降格ではなく加入になる。アーカイブ済みのサイトも
		// 降格できるように、is_user_member_of_blog() ではなく権限のメタがあるかで確かめる。
		if ( is_multisite() && ! metadata_exists( 'user', $user_id, $user->cap_key ) ) {
			return false;
		}
		$caps = array();
		foreach ( (array) $user->caps as $cap => $grant ) {
			if ( ! wp_roles()->is_role( $cap ) ) {
				$caps[ $cap ] = (bool) $grant;
			}
		}
		$demotion = array(
			'roles'  => array_values( $user->roles ),
			'caps'   => $caps,
			'to'     => $role,
			'source' => (string) $source,
			'since'  => time(),
		);
		update_user_meta( $user_id, self::demotion_key(), $demotion );
		$user->set_role( $role );
		foreach ( array_keys( $caps ) as $cap ) {
			$user->remove_cap( $cap );
		}
		/**
		 * ユーザーが降格された（いまのサイト）
		 *
		 * @param int   $user_id  ユーザー ID
		 * @param array $demotion roles（元のロール）, to, source, since
		 */
		do_action( 'pubpla_gatekeeper_user_demoted', $user_id, $demotion );
		return true;
	}

	/**
	 * 降格を戻す
	 *
	 * 降格のあとに管理者がロールを変えていたら、その判断を優先して記録だけを消す。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 元のロールに戻したか
	 */
	public static function restore( $user_id ) {
		$demotion = self::get_demotion( $user_id );
		$user     = get_userdata( $user_id );
		if ( ! $demotion || ! $user ) {
			return false;
		}
		delete_user_meta( $user_id, self::demotion_key() );
		$expected = '' === $demotion['to'] ? array() : array( $demotion['to'] );
		if ( array_values( $user->roles ) !== $expected ) {
			/**
			 * 降格のあとに管理者がロールを変えていたので、元のロールに戻さず記録だけを消した
			 *
			 * @param int      $user_id  ユーザー ID
			 * @param array    $demotion 消した降格の記録
			 * @param string[] $roles    いまのロール
			 */
			do_action( 'pubpla_gatekeeper_demotion_discarded', $user_id, $demotion, array_values( $user->roles ) );
			return false;
		}
		$user->set_role( '' );
		foreach ( $demotion['roles'] as $role ) {
			$user->add_role( $role );
		}
		foreach ( $demotion['caps'] as $cap => $grant ) {
			$user->add_cap( $cap, $grant );
		}
		/**
		 * ユーザーの降格が戻された（いまのサイト）
		 *
		 * @param int   $user_id  ユーザー ID
		 * @param array $demotion 戻した降格の記録
		 */
		do_action( 'pubpla_gatekeeper_user_restored', $user_id, $demotion );
		return true;
	}

	/**
	 * いまのサイトでの降格の記録
	 *
	 * @param int $user_id ユーザー ID
	 * @return array{roles: string[], caps: array<string, bool>, to: string, source: string, since: int}|null 降格されていなければ null
	 */
	public static function get_demotion( $user_id ) {
		$demotion = get_user_meta( $user_id, self::demotion_key(), true );
		if ( ! is_array( $demotion ) || ! isset( $demotion['roles'], $demotion['to'] ) ) {
			return null;
		}
		return array(
			'roles'  => array_map( 'strval', (array) $demotion['roles'] ),
			'caps'   => isset( $demotion['caps'] ) ? array_map( 'boolval', (array) $demotion['caps'] ) : array(),
			'to'     => (string) $demotion['to'],
			'source' => isset( $demotion['source'] ) ? (string) $demotion['source'] : '',
			'since'  => isset( $demotion['since'] ) ? (int) $demotion['since'] : 0,
		);
	}

	/**
	 * 降格の記録のメタキー（ロールと同じく、サイトごとの接頭辞を付ける）
	 *
	 * @return string
	 */
	private static function demotion_key() {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::DEMOTION_META;
	}
}
