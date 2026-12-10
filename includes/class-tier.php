<?php
/**
 * 権限の段階（T0〜T4）
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * ユーザーの権限の段階を判定する
 *
 * ロール名ではなく、実際に持っている権限で判定する。カスタムロールや
 * DISALLOW_FILE_MODS で権限を削った環境でも、持っている権限どおりの段階になる。
 *
 * マルチサイトでは、所属している全サイトのうち最も高い段階をとる。
 * ユーザーとログインはネットワークで共有されるので、権限の低いサイトから入っても
 * 守りが弱くならないようにするため。
 */
class PubPla_Gatekeeper_Tier {

	/**
	 * 閲覧のみ（購読者など）
	 */
	const T0 = 0;

	/**
	 * 自分の投稿を書ける（投稿者・寄稿者）
	 */
	const T1 = 1;

	/**
	 * 他人の投稿や HTML を扱える（編集者）
	 */
	const T2 = 2;

	/**
	 * サイトの設定やユーザーを扱える（管理者）
	 */
	const T3 = 3;

	/**
	 * コードを入れ替えられる（プラグイン・テーマ・コアの更新、特権管理者）
	 */
	const T4 = 4;

	/**
	 * 段階ごとに、それを満たす権限
	 *
	 * どれか1つでも持っていれば、その段階になる。高い段階から順に見る。
	 * T0 は権限がなくても該当する（最低の段階）ので、ここには含めない。
	 *
	 * @return array<int, string[]>
	 */
	public static function capabilities() {
		$capabilities = array(
			self::T4 => array( 'install_plugins', 'upload_plugins', 'edit_plugins', 'edit_themes', 'update_core' ),
			self::T3 => array( 'manage_options', 'promote_users', 'create_users', 'edit_users' ),
			self::T2 => array( 'edit_others_posts', 'unfiltered_html' ),
			self::T1 => array( 'edit_posts' ),
		);
		/**
		 * 段階の判定に使う権限を変える
		 *
		 * @param array<int, string[]> $capabilities 段階 => 権限の一覧
		 */
		return (array) apply_filters( 'pubpla_gatekeeper_tier_capabilities', $capabilities );
	}

	/**
	 * ユーザーの段階
	 *
	 * @param WP_User|int $user ユーザーまたはユーザー ID
	 * @return int self::T0 〜 self::T4
	 */
	public static function of( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user || ! $user->exists() ) {
			return self::T0;
		}
		if ( is_multisite() ) {
			$tier = self::of_network( $user->ID );
		} else {
			// 渡されたオブジェクトのまま判定する（リクエスト内で変えた権限も反映される）。
			$tier = self::on_current_site( $user );
		}
		/**
		 * ユーザーの段階を変える
		 *
		 * @param int     $tier 段階（0〜4）
		 * @param WP_User $user ユーザー
		 */
		$tier = (int) apply_filters( 'pubpla_gatekeeper_user_tier', $tier, $user );
		return max( self::T0, min( self::T4, $tier ) );
	}

	/**
	 * ユーザーが指定した段階以上か
	 *
	 * @param WP_User|int $user ユーザーまたはユーザー ID
	 * @param int         $tier 段階
	 * @return bool
	 */
	public static function at_least( $user, $tier ) {
		return self::of( $user ) >= $tier;
	}

	/**
	 * 段階の表示名
	 *
	 * @param int $tier 段階
	 * @return string
	 */
	public static function label( $tier ) {
		return sprintf( 'T%d', $tier );
	}

	/**
	 * マルチサイトでの段階（所属する全サイトの最大）
	 *
	 * @param int $user_id ユーザー ID
	 * @return int
	 */
	private static function of_network( $user_id ) {
		// 特権管理者はネットワーク全体を管理できるので、サイトを見るまでもない。
		if ( is_super_admin( $user_id ) ) {
			return self::T4;
		}
		// 現在のユーザーを決めている途中（determine_current_user でのアプリケーションパスワードの
		// 照合など）は、switch_to_blog() が現在のユーザーを尋ね（コアの wp_switch_roles_and_user）、
		// 決め直しが無限に再帰する。その間だけ、未ログインのユーザーを仮に置く。アクションは発火
		// させず、終わったら「未決定」に戻すので、コアがこのあと決めるユーザーは変わらない。
		global $current_user;
		$placeholder = doing_filter( 'determine_current_user' ) && ! $current_user instanceof WP_User;
		if ( $placeholder ) {
			$current_user = new WP_User( 0 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		$tier = self::T0;
		try {
			foreach ( array_keys( get_blogs_of_user( $user_id ) ) as $site_id ) {
				switch_to_blog( $site_id );
				try {
					// ユーザーオブジェクトはサイトごとに権限が違うので、ID から読み直す。
					$tier = max( $tier, self::on_current_site( $user_id ) );
				} finally {
					// フィルターが例外を投げても、呼び出し元のサイトに戻す。
					restore_current_blog();
				}
				if ( self::T4 === $tier ) {
					break;
				}
			}
		} finally {
			if ( $placeholder ) {
				$current_user = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		return $tier;
	}

	/**
	 * いまのサイトでの段階
	 *
	 * @param WP_User|int $user ユーザーまたはユーザー ID
	 * @return int
	 */
	private static function on_current_site( $user ) {
		$capabilities = self::capabilities();
		krsort( $capabilities );
		foreach ( $capabilities as $tier => $caps ) {
			foreach ( (array) $caps as $cap ) {
				if ( user_can( $user, $cap ) ) {
					return (int) $tier;
				}
			}
		}
		return self::T0;
	}
}
