<?php
/**
 * 休眠ユーザーの毎日の処理
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 予告・ロック・降格を進め、降格を戻す（#6）
 *
 * WP-Cron（毎日）と WP-CLI（wp pubpla-gatekeeper dormant check）の両方から同じ処理を呼ぶ。
 * WP-Cron はアクセスがないと動かないので、サーバーの cron から WP-CLI で動かせるようにしてある。
 * 何度動かしても、同じ日に同じユーザーへの処理は重ならない。
 */
class PubPla_Gatekeeper_Dormant_Sweep {

	/**
	 * cron フック
	 */
	const CRON_HOOK = 'pubpla_gatekeeper_dormant_check';

	/**
	 * 同じユーザーについて、管理者に同じ種類の知らせを繰り返さない日数
	 */
	const NOTICE_INTERVAL_DAYS = 30;

	/**
	 * 管理者に知らせた記録（ユーザーメタ、種類 => 時刻）
	 */
	const NOTICE_META = '_pubpla_gatekeeper_dormant_notice';

	/**
	 * 特権管理者の権限を外したネットワークの ID（ユーザーメタ）
	 */
	const SUPER_ADMIN_META = '_pubpla_gatekeeper_dormant_super_admin';

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
	}

	/**
	 * 毎日の処理を予約する
	 *
	 * 状態はユーザーメタ（インストール全体で共通）にあるので、マルチサイトではメインネットワークの
	 * メインサイトだけで動かす。
	 */
	public static function schedule() {
		if ( ! is_main_site() || ! is_main_network() || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
	}

	/**
	 * 予約を消す（無効化したとき）
	 */
	public static function unschedule() {
		if ( ! is_multisite() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		switch_to_blog( get_main_site_id( get_main_network_id() ) );
		try {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * 毎日の処理（cron）
	 */
	public static function run_cron() {
		self::run();
	}

	/**
	 * 判定して、予告・ロック・降格を進める
	 *
	 * 最後に、その日の出来事をまとめて管理者に1通で知らせる。
	 *
	 * @param int|null $now     基準の時刻（テスト用）
	 * @param bool     $dry_run 判定だけして、何も変えない
	 * @return array<int, array{user_id: int, event: string, reason: string}> 出来事（warned, locked, demoted, not_demoted, bot）
	 */
	public static function run( $now = null, $dry_run = false ) {
		if ( ! PubPla_Gatekeeper_Dormant_Users::enabled() ) {
			return array();
		}
		$now = $now ? (int) $now : time();
		if ( ! $dry_run ) {
			PubPla_Gatekeeper_Dormant_Users::start();
		}
		$events = array();
		foreach ( array_chunk( PubPla_Gatekeeper_Dormant_Users::candidates(), 200 ) as $ids ) {
			cache_users( $ids );
			foreach ( $ids as $user_id ) {
				$user = get_userdata( $user_id );
				if ( ! $user ) {
					continue;
				}
				$event = self::step( $user, PubPla_Gatekeeper_Dormant_Users::evaluate( $user, $now ), $now, $dry_run );
				if ( $event ) {
					$events[] = array_merge( array( 'user_id' => $user->ID ), $event );
				}
			}
		}
		if ( $events && ! $dry_run ) {
			PubPla_Gatekeeper_Dormant_Notices::digest( $events );
		}
		return $events;
	}

	/**
	 * 1人分を進める
	 *
	 * @param WP_User $user    ユーザー
	 * @param array   $status  判定の結果
	 * @param int     $now     基準の時刻
	 * @param bool    $dry_run 何も変えない
	 * @return array{event: string, reason: string}|null
	 */
	private static function step( $user, $status, $now, $dry_run ) {
		if ( in_array( $status['state'], array( PubPla_Gatekeeper_Dormant_Users::LOCK, PubPla_Gatekeeper_Dormant_Users::DEMOTE ), true ) ) {
			// メタはまとめて先に読んでいる（cache_users()）。処理の間にログインした人を止めないように、
			// 止める直前に読み直して判定し直す。
			clean_user_cache( $user );
			$fresh = get_userdata( $user->ID );
			if ( ! $fresh ) {
				return null;
			}
			$user   = $fresh;
			$status = PubPla_Gatekeeper_Dormant_Users::evaluate( $user, $now );
		}
		switch ( $status['state'] ) {
			case PubPla_Gatekeeper_Dormant_Users::WARN:
				if ( ! $dry_run ) {
					// 送れなくても記録する。メールが届かないサイトで、いつまでもロックしないことにはしない。
					update_user_meta( $user->ID, PubPla_Gatekeeper_Dormant_Users::WARNED_META, $now );
					PubPla_Gatekeeper_Dormant_Notices::warn( $user, $status['next'] );
				}
				return self::event( 'warned' );

			case PubPla_Gatekeeper_Dormant_Users::LOCK:
				if ( ! $dry_run && ! PubPla_Gatekeeper_User_State::lock( $user->ID, PubPla_Gatekeeper_User_State::DORMANT, PubPla_Gatekeeper_Dormant_Users::SOURCE ) ) {
					return null;
				}
				return self::event( 'locked' );

			case PubPla_Gatekeeper_Dormant_Users::DEMOTE:
				$blocker = self::blocker( $user );
				if ( $blocker ) {
					return self::notice_due( $user->ID, 'not_demoted', $now, $dry_run ) ? self::event( 'not_demoted', $blocker ) : null;
				}
				if ( ! $dry_run && ! self::demote( $user, $now ) ) {
					return self::notice_due( $user->ID, 'not_demoted', $now, $dry_run ) ? self::event( 'not_demoted', 'super_admin_not_revoked' ) : null;
				}
				return self::event( 'demoted' );

			case PubPla_Gatekeeper_Dormant_Users::BOT:
				return self::notice_due( $user->ID, 'bot', $now, $dry_run ) ? self::event( 'bot' ) : null;
		}
		return null;
	}

	/**
	 * 出来事
	 *
	 * @param string $event  種類
	 * @param string $reason 理由
	 * @return array{event: string, reason: string}
	 */
	private static function event( $event, $reason = '' ) {
		return array(
			'event'  => $event,
			'reason' => $reason,
		);
	}

	/**
	 * 管理者に知らせる時期か（同じ種類は NOTICE_INTERVAL_DAYS に1回）
	 *
	 * @param int    $user_id ユーザー ID
	 * @param string $type    種類
	 * @param int    $now     基準の時刻
	 * @param bool   $dry_run 記録しない
	 * @return bool
	 */
	private static function notice_due( $user_id, $type, $now, $dry_run ) {
		$notices = get_user_meta( $user_id, self::NOTICE_META, true );
		$notices = is_array( $notices ) ? $notices : array();
		if ( isset( $notices[ $type ] ) && $now - (int) $notices[ $type ] < self::NOTICE_INTERVAL_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		if ( ! $dry_run ) {
			$notices[ $type ] = $now;
			update_user_meta( $user_id, self::NOTICE_META, $notices );
		}
		return true;
	}

	/**
	 * 降格できない理由
	 *
	 * 最後の管理者（マルチサイトでは最後の特権管理者）を降格すると、誰もサイトを管理できなくなる。
	 * コアはネットワークの管理者メールアドレスのユーザーと、$super_admins で固定された特権管理者の
	 * 権限を外せない。
	 *
	 * @param WP_User $user ユーザー
	 * @return string 降格できるなら空
	 */
	public static function blocker( $user ) {
		if ( is_multisite() ) {
			if ( ! is_super_admin( $user->ID ) ) {
				return '';
			}
			// WordPress 6.9 より前は、ネットワークの管理者メールアドレスのユーザーも外せない。
			if ( isset( $GLOBALS['super_admins'] ) || 0 === strcasecmp( (string) get_site_option( 'admin_email' ), $user->user_email ) ) {
				return 'fixed_super_admin';
			}
			foreach ( get_super_admins() as $login ) {
				$other = get_user_by( 'login', $login );
				if ( $other && $other->ID !== $user->ID && ! PubPla_Gatekeeper_User_State::is_locked( $other->ID ) ) {
					return '';
				}
			}
			return 'last_admin';
		}
		$caps = array();
		foreach ( PubPla_Gatekeeper_Tier::capabilities() as $tier => $list ) {
			if ( (int) $tier >= PubPla_Gatekeeper_Tier::T3 ) {
				$caps = array_merge( $caps, (array) $list );
			}
		}
		$admins = get_users(
			array(
				'capability__in' => $caps,
				'exclude'        => array( $user->ID ),
				'fields'         => 'ID',
				'number'         => -1,
			)
		);
		foreach ( $admins as $admin_id ) {
			// 検索は権限名が保存されているかで探すので、個別に false で与えたものも含む。実際の段階で確かめる。
			if ( ! PubPla_Gatekeeper_User_State::is_locked( (int) $admin_id ) && PubPla_Gatekeeper_Tier::at_least( (int) $admin_id, PubPla_Gatekeeper_Tier::T3 ) ) {
				return '';
			}
		}
		return PubPla_Gatekeeper_Tier::at_least( $user, PubPla_Gatekeeper_Tier::T3 ) ? 'last_admin' : '';
	}

	/**
	 * 降格する
	 *
	 * 所属する全サイト（アーカイブ済みのサイトも含む）でロールを外し（元のロールはサイトごとに保存）、
	 * 特権管理者の権限も外す。アプリケーションパスワードはすべて消す（期間内に使われていないものだけが
	 * 残っている）。特権管理者の権限を外せなければ、何も変えない。
	 *
	 * @param WP_User  $user ユーザー
	 * @param int|null $now  時刻
	 * @return bool 降格したか
	 */
	public static function demote( $user, $now = null ) {
		$user_id = $user->ID;
		if ( is_multisite() ) {
			if ( is_super_admin( $user_id ) ) {
				// $super_admins で固定されている、などで外せなければ何も変えない。
				if ( ! revoke_super_admin( $user_id ) ) {
					return false;
				}
				// 特権管理者はネットワークごと。戻すときに、外したネットワークでだけ戻す。
				update_user_meta( $user_id, self::SUPER_ADMIN_META, get_current_network_id() );
			}
			foreach ( array_keys( get_blogs_of_user( $user_id, true ) ) as $site_id ) {
				switch_to_blog( $site_id );
				try {
					self::demote_on_current_site( $user_id );
				} finally {
					restore_current_blog();
				}
			}
		} else {
			self::demote_on_current_site( $user_id );
		}
		WP_Application_Passwords::delete_all_application_passwords( $user_id );
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		update_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Users::DEMOTED_META, $now ? (int) $now : time() );
		/**
		 * 休眠ユーザーを降格した
		 *
		 * サイトごとのロールの変更は pubpla_gatekeeper_user_demoted でも知らされる。
		 *
		 * @param int $user_id ユーザー ID
		 */
		do_action( 'pubpla_gatekeeper_dormant_user_demoted', $user_id );
		return true;
	}

	/**
	 * いまのサイトでロールを外す
	 *
	 * @param int $user_id ユーザー ID
	 */
	private static function demote_on_current_site( $user_id ) {
		$user = get_userdata( $user_id );
		// ロールがなく、権限を直接与えられているだけのユーザーも外す。
		if ( $user && $user->caps ) {
			PubPla_Gatekeeper_User_State::demote( $user_id, '', PubPla_Gatekeeper_Dormant_Users::SOURCE );
		}
	}

	/**
	 * 休眠と降格を戻す
	 *
	 * ロックを解き、この機能が外したロールと特権管理者の権限を戻す。降格のあとに管理者がロールを
	 * 変えたサイトでは、その判断を優先する（PubPla_Gatekeeper_User_State::restore()）。
	 * 特権管理者の権限は、外したネットワークでだけ戻す。戻せなければ記録を残す
	 * （pending_super_admin()。外したネットワークの --url で、もう一度実行する）。
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 何かを戻したか
	 */
	public static function restore( $user_id ) {
		$done = false;
		$lock = PubPla_Gatekeeper_User_State::get_lock( $user_id );
		if ( $lock && PubPla_Gatekeeper_User_State::DORMANT === $lock['reason'] ) {
			$done = PubPla_Gatekeeper_User_State::unlock( $user_id );
		}
		if ( is_multisite() ) {
			if ( self::pending_super_admin( $user_id ) === get_current_network_id() ) {
				grant_super_admin( $user_id );
				if ( is_super_admin( $user_id ) ) {
					delete_user_meta( $user_id, self::SUPER_ADMIN_META );
					$done = true;
				}
			}
			foreach ( array_keys( get_blogs_of_user( $user_id, true ) ) as $site_id ) {
				switch_to_blog( $site_id );
				try {
					$done = self::restore_on_current_site( $user_id ) || $done;
				} finally {
					restore_current_blog();
				}
			}
		} else {
			$done = self::restore_on_current_site( $user_id ) || $done;
		}
		if ( delete_user_meta( $user_id, PubPla_Gatekeeper_Dormant_Users::DEMOTED_META ) ) {
			$done = true;
		}
		if ( $done ) {
			PubPla_Gatekeeper_Dormant_Users::touch( $user_id );
		}
		return $done;
	}

	/**
	 * 特権管理者の権限を外したまま、戻していないネットワーク
	 *
	 * @param int $user_id ユーザー ID
	 * @return int ネットワーク ID。なければ 0
	 */
	public static function pending_super_admin( $user_id ) {
		return (int) get_user_meta( $user_id, self::SUPER_ADMIN_META, true );
	}

	/**
	 * いまのサイトで、この機能が外したロールを戻す
	 *
	 * @param int $user_id ユーザー ID
	 * @return bool 降格の記録があったか
	 */
	private static function restore_on_current_site( $user_id ) {
		$demotion = PubPla_Gatekeeper_User_State::get_demotion( $user_id );
		if ( ! $demotion || PubPla_Gatekeeper_Dormant_Users::SOURCE !== $demotion['source'] ) {
			return false;
		}
		PubPla_Gatekeeper_User_State::restore( $user_id );
		return true;
	}
}
