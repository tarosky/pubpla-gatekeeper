<?php
/**
 * 休眠ユーザーの判定
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 長く使われていない権限の強いアカウントを判定する（#6）
 *
 * - 対象は既定で T2 以上（編集者を含む）。連携専用アカウント（#9）は対象外。
 * - アクティビティは、ログイン中のユーザーのリクエスト（有効な認証 Cookie）で記録する。
 *   2FA を終えるまで Cookie は発行されないので、パスワードだけでは記録されない。書き込みは 1 日 1 回まで。
 * - 期間内にアプリケーションパスワードが使われたアカウントは、ボットとして使われているとみなし、
 *   ロックも降格もしない（本番の連携を壊さない）。管理者に連携専用アカウントへの移行を促す。
 * - 予告メールを送ってから一定の日数がたつまでは、ロックしない。機能をオンにした直後に、
 *   長く使われていないアカウントを予告なしに止めないため。
 * - 休眠中でも、正しいパスワードを入れた本人には解除メールを送る（ロック解除メールの仕組みを流用）。
 *   間違ったパスワードには通常のエラーを返す。
 *
 * 毎日の処理（予告・ロック・降格）は PubPla_Gatekeeper_Dormant_Sweep、メールは
 * PubPla_Gatekeeper_Dormant_Notices。
 */
class PubPla_Gatekeeper_Dormant_Users {

	/**
	 * 機能名
	 */
	const FEATURE = 'dormant_users';

	/**
	 * ロックや降格の記録に残す名前
	 */
	const SOURCE = 'dormant_users';

	/**
	 * 休眠中にログインしようとしたときのエラーコード
	 */
	const ERROR_DORMANT = 'pubpla_gatekeeper_dormant';

	/**
	 * 最後のアクティビティ（ユーザーメタ、ネットワーク共通）
	 */
	const ACTIVE_META = '_pubpla_gatekeeper_last_active';

	/**
	 * 予告メールを送った時刻（ユーザーメタ）
	 */
	const WARNED_META = '_pubpla_gatekeeper_dormant_warned';

	/**
	 * 降格した時刻（ユーザーメタ）
	 */
	const DEMOTED_META = '_pubpla_gatekeeper_dormant_demoted';

	/**
	 * 機能を最初にオンにした時刻（ネットワーク共通のオプション）
	 */
	const START_OPTION = 'pubpla_gatekeeper_dormant_start';

	/**
	 * 判定の結果: 対象外（段階が低い、連携専用アカウント）
	 */
	const EXEMPT = 'exempt';

	/**
	 * 判定の結果: 使われている
	 */
	const ACTIVE = 'active';

	/**
	 * 判定の結果: 期間内にアプリケーションパスワードだけが使われている
	 */
	const BOT = 'bot';

	/**
	 * 判定の結果: 予告メールを送る時期
	 */
	const WARN = 'warn';

	/**
	 * 判定の結果: 予告済みで、ロックを待っている
	 */
	const WARNED = 'warned';

	/**
	 * 判定の結果: ロックする時期
	 */
	const LOCK = 'lock';

	/**
	 * 判定の結果: 休眠中
	 */
	const DORMANT = 'dormant';

	/**
	 * 判定の結果: 降格する時期
	 */
	const DEMOTE = 'demote';

	/**
	 * 判定の結果: 降格済み
	 */
	const DEMOTED = 'demoted';

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_action( 'auth_cookie_valid', array( __CLASS__, 'record_cookie' ), 10, 2 );
		add_action( 'pubpla_gatekeeper_user_unlocked', array( __CLASS__, 'on_unlocked' ), 10, 2 );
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
	 * 対象にする段階（これ以上）
	 *
	 * @return int 1〜4
	 */
	public static function min_tier() {
		/**
		 * 休眠の対象にする段階（これ以上）
		 *
		 * @param int $tier 段階。設定画面の値で、既定は T2（編集者以上）
		 */
		return max( PubPla_Gatekeeper_Tier::T1, min( PubPla_Gatekeeper_Tier::T4, (int) apply_filters( 'pubpla_gatekeeper_dormant_min_tier', PubPla_Gatekeeper_Settings::number( 'dormant_min_tier' ) ) ) );
	}

	/**
	 * 休眠とするまでの日数
	 *
	 * @return int
	 */
	public static function dormant_days() {
		/**
		 * 最後のアクティビティから休眠とするまでの日数
		 *
		 * @param int $days 日数。設定画面の値で、既定は 90
		 */
		return max( 2, (int) apply_filters( 'pubpla_gatekeeper_dormant_days', PubPla_Gatekeeper_Settings::number( 'dormant_days' ) ) );
	}

	/**
	 * 休眠の何日前に予告するか
	 *
	 * @return int 1 以上、休眠までの日数未満
	 */
	public static function warning_days() {
		/**
		 * 休眠の何日前に予告メールを送るか
		 *
		 * 予告を送ってからこの日数がたつまでは、ロックしない。
		 *
		 * @param int $days 日数。設定画面の値で、既定は 14
		 */
		$days = (int) apply_filters( 'pubpla_gatekeeper_dormant_warning_days', PubPla_Gatekeeper_Settings::number( 'dormant_warning_days' ) );
		return max( 1, min( self::dormant_days() - 1, $days ) );
	}

	/**
	 * 休眠から降格までの日数
	 *
	 * @return int 0 なら降格しない
	 */
	public static function demote_days() {
		/**
		 * 休眠から降格するまでの日数
		 *
		 * @param int $days 日数。設定画面の値で、既定は 90。0 なら降格しない
		 */
		return max( 0, (int) apply_filters( 'pubpla_gatekeeper_dormant_demote_days', PubPla_Gatekeeper_Settings::number( 'dormant_demote_days' ) ) );
	}

	/**
	 * 期間の起点（機能を最初にオンにした時刻）
	 *
	 * 記録がなく、機能がオンなら、いまを記録する。アクティビティは機能がオンの間だけ記録するので、
	 * それより前に使っていた人を、記録がないという理由だけで休眠にしない。
	 *
	 * @param bool $save 記録がなければ保存する（一覧やドライランでは保存しない）
	 * @return int 記録がなく、保存もしなければ 0
	 */
	public static function start( $save = true ) {
		$start = (int) get_site_option( self::START_OPTION, 0 );
		if ( ! $start && $save && self::enabled() ) {
			$start = time();
			update_site_option( self::START_OPTION, $start );
		}
		return $start;
	}

	/**
	 * 最後のアクティビティ
	 *
	 * @param int $user_id ユーザー ID
	 * @return int 記録がなければ 0
	 */
	public static function last_active( $user_id ) {
		return (int) get_user_meta( $user_id, self::ACTIVE_META, true );
	}

	/**
	 * アクティビティを記録する（予告の記録も消す）
	 *
	 * @param int      $user_id ユーザー ID
	 * @param int|null $now     時刻（テスト用）
	 */
	public static function touch( $user_id, $now = null ) {
		update_user_meta( $user_id, self::ACTIVE_META, $now ? (int) $now : time() );
		delete_user_meta( $user_id, self::WARNED_META );
	}

	/**
	 * ログイン中のリクエストを、アクティビティとして記録する（1 日 1 回まで）
	 *
	 * @param string[] $cookie_elements Cookie の中身
	 * @param WP_User  $user            ユーザー
	 */
	public static function record_cookie( $cookie_elements, $user ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( time() - self::last_active( $user->ID ) < DAY_IN_SECONDS ) {
			return;
		}
		self::start();
		self::touch( $user->ID );
	}

	/**
	 * 休眠のロックが解けたら、アクティビティとして記録する
	 *
	 * メールのリンクからのログインでも、WP-CLI での解除でも。記録しないと、次の判定でまた予告される。
	 *
	 * @param int   $user_id ユーザー ID
	 * @param array $lock    解除されたロック
	 */
	public static function on_unlocked( $user_id, $lock ) {
		if ( isset( $lock['reason'] ) && PubPla_Gatekeeper_User_State::DORMANT === $lock['reason'] ) {
			self::touch( $user_id );
		}
	}

	/**
	 * 休眠中のユーザーが正しいパスワードを入れた
	 *
	 * ログインの関門（PubPla_Gatekeeper_Login_Gate）が、パスワードの照合に成功したあとに呼ぶ。
	 * メールのリンクのトークンがあれば、休眠を解いて通す。なければ解除メールを送ってエラーにする。
	 * 休眠を知らせるのはパスワードを知っている人だけなので、文面で休眠を明かしてよい。
	 *
	 * @param WP_User $user ユーザー
	 * @return WP_User|WP_Error
	 */
	public static function login( $user ) {
		if ( PubPla_Gatekeeper_Unlock_Email::use_token( $user->ID ) && PubPla_Gatekeeper_User_State::unlock( $user->ID ) ) {
			return $user;
		}
		PubPla_Gatekeeper_Unlock_Email::queue( $user->ID, PubPla_Gatekeeper_Unlock_Email::TYPE_DORMANT );
		return new WP_Error(
			self::ERROR_DORMANT,
			esc_html__( 'This account has not been used for a long time, so logins to it are paused. We sent a link to log in to the email address of the account. If no email arrives, contact the site administrator.', 'pubpla-gatekeeper' )
		);
	}

	/**
	 * 期間内にアプリケーションパスワードが最後に使われた時刻
	 *
	 * @param int $user_id ユーザー ID
	 * @return int 使われていなければ 0
	 */
	public static function application_password_used( $user_id ) {
		$last = 0;
		foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			$last = max( $last, empty( $item['last_used'] ) ? 0 : (int) $item['last_used'] );
		}
		return $last;
	}

	/**
	 * ユーザーを判定する
	 *
	 * @param WP_User  $user ユーザー
	 * @param int|null $now  基準の時刻（テスト用）
	 * @return array{state: string, last_active: int, next: int} next は次の段階に進む時刻（なければ 0）
	 */
	public static function evaluate( $user, $now = null ) {
		$now      = $now ? (int) $now : time();
		$day      = DAY_IN_SECONDS;
		$active   = self::last_active( $user->ID );
		$lock     = PubPla_Gatekeeper_User_State::get_lock( $user->ID );
		$dormant  = $lock && PubPla_Gatekeeper_User_State::DORMANT === $lock['reason'];
		$demoted  = (int) get_user_meta( $user->ID, self::DEMOTED_META, true );
		$eligible = ! PubPla_Gatekeeper_Application_Passwords::is_integration( $user->ID )
			&& PubPla_Gatekeeper_Tier::at_least( $user, self::min_tier() );
		$result   = array(
			'state'       => self::EXEMPT,
			'last_active' => $active,
			'next'        => 0,
		);

		if ( $demoted ) {
			$result['state'] = self::DEMOTED;
			return $result;
		}
		if ( $dormant ) {
			$result['state'] = self::DORMANT;
			$days            = self::demote_days();
			// 休眠中はアプリケーションパスワードも使えないが、期間をフィルターで延ばしたときに、
			// 新しい期間の中で使われていたアカウントは降格しない。
			if ( $eligible && $days && self::application_password_used( $user->ID ) <= $now - self::dormant_days() * $day ) {
				$result['next'] = $lock['since'] + $days * $day;
				if ( $now >= $result['next'] ) {
					$result['state'] = self::DEMOTE;
				}
			}
			return $result;
		}
		if ( ! $eligible || $lock ) {
			// ほかの理由でロックされているユーザーは、そちらに任せる。
			return $result;
		}

		// 起点の記録がまだない（機能をオンにしてから一度も動いていない）なら、いまが起点になる。
		$start      = self::start( false );
		$registered = strtotime( $user->user_registered . ' UTC' );
		$baseline   = max( $active, $start ? $start : $now, $registered ? (int) $registered : 0 );
		$lock_at    = $baseline + self::dormant_days() * $day;
		$warn_at    = $lock_at - self::warning_days() * $day;
		if ( $now < $warn_at ) {
			$result['state'] = self::ACTIVE;
			$result['next']  = $warn_at;
			return $result;
		}
		if ( self::application_password_used( $user->ID ) > $now - self::dormant_days() * $day ) {
			$result['state'] = self::BOT;
			return $result;
		}
		$warned = (int) get_user_meta( $user->ID, self::WARNED_META, true );
		if ( $warned < $baseline ) {
			// 予告していない（または、予告のあとで使われた）。
			$result['state'] = self::WARN;
			$result['next']  = max( $lock_at, $now + self::warning_days() * $day );
			return $result;
		}
		$result['next']  = max( $lock_at, $warned + self::warning_days() * $day );
		$result['state'] = $now >= $result['next'] ? self::LOCK : self::WARNED;
		return $result;
	}

	/**
	 * 判定の対象になりうるユーザーの ID
	 *
	 * 対象の段階の権限を持つユーザー（マルチサイトでは全サイト）、特権管理者、休眠中・降格済みのユーザー。
	 * 権限ではなく pubpla_gatekeeper_user_tier フィルターだけで段階を上げたユーザーは含まれない。
	 *
	 * @return int[]
	 */
	public static function candidates() {
		$caps = array();
		foreach ( PubPla_Gatekeeper_Tier::capabilities() as $tier => $list ) {
			if ( (int) $tier >= self::min_tier() ) {
				$caps = array_merge( $caps, (array) $list );
			}
		}
		$ids   = array();
		$sites = is_multisite() ? get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) : array( 0 );
		foreach ( $sites as $site_id ) {
			if ( $site_id ) {
				switch_to_blog( $site_id );
			}
			try {
				$ids = array_merge(
					$ids,
					get_users(
						array(
							'capability__in' => $caps,
							'fields'         => 'ID',
							'number'         => -1,
						)
					)
				);
			} finally {
				if ( $site_id ) {
					restore_current_blog();
				}
			}
		}
		if ( is_multisite() ) {
			foreach ( get_super_admins() as $login ) {
				$user = get_user_by( 'login', $login );
				if ( $user ) {
					$ids[] = $user->ID;
				}
			}
		}
		foreach ( array( PubPla_Gatekeeper_User_State::LOCK_META, self::DEMOTED_META ) as $key ) {
			$ids = array_merge(
				$ids,
				get_users(
					array(
						'blog_id'  => 0,
						'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'fields'   => 'ID',
						'number'   => -1,
					)
				)
			);
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}
}
