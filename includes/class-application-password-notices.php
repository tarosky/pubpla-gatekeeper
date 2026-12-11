<?php
/**
 * アプリケーションパスワードの通知と自動削除
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 止めたことと発行したことを知らせ、使われていないものを消す（#9）
 *
 * 権限別の制限は、既定で有効にすると、権限の強いアカウントでつないでいた連携を止める。
 * 止めたことに誰も気づかないのが一番困るので、管理者にメールと管理画面で知らせる。
 *
 * - 止めた連携が使われたら、管理者にメールする（ユーザーごとに 1 日 1 通）。
 * - 使えないパスワードを持っているユーザーを、管理画面に一覧で出す。
 * - 発行したら本人に知らせる。連携専用アカウントのときは管理者にも知らせる。
 * - 最後に使われてから（使われていなければ発行から）一定の日数が過ぎたものを毎日消す。
 */
class PubPla_Gatekeeper_Application_Password_Notices {

	/**
	 * 自動削除の cron フック
	 */
	const CRON_HOOK = 'pubpla_gatekeeper_application_password_cleanup';

	/**
	 * 止めたことを知らせた記録の transient の接頭辞（ユーザーごと）
	 */
	const REFUSED_PREFIX = 'pubpla_gatekeeper_app_password_refused_';

	/**
	 * 管理画面の一覧に出す最大のユーザー数
	 */
	const NOTICE_LIMIT = 10;

	/**
	 * 一覧を出す画面（ユーザーをすべて調べるので、関係する画面に絞る）
	 */
	const NOTICE_SCREENS = array( 'dashboard', 'users', 'profile', 'user-edit', 'dashboard-network', 'users-network', 'profile-network', 'user-edit-network' );

	/**
	 * フックを登録する
	 */
	public static function register() {
		add_action( 'pubpla_gatekeeper_application_password_refused', array( __CLASS__, 'notify_refused' ) );
		add_action( 'wp_create_application_password', array( __CLASS__, 'notify_created' ), 10, 2 );
		add_action( 'wp_create_application_password_form', array( __CLASS__, 'create_form_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cleanup' ) );
	}

	/**
	 * 使われていないものを消すまでの日数
	 *
	 * @return int 0 なら消さない
	 */
	public static function expire_days() {
		/**
		 * 使われていないアプリケーションパスワードを消すまでの日数
		 *
		 * 最後に使われた日（使われていなければ発行した日）から数える。コアは最後に使われた日を
		 * 1日に1回しか更新しないので、1日未満の精度はない。
		 *
		 * @param int $days 日数。設定画面の値で、既定は 90。0 なら消さない
		 */
		return max( 0, (int) apply_filters( 'pubpla_gatekeeper_application_password_expire_days', PubPla_Gatekeeper_Settings::number( 'application_password_expire_days' ) ) );
	}

	/**
	 * 毎日の自動削除を予約する
	 *
	 * パスワードはユーザーメタ（インストール全体で共通）にあるので、マルチサイトではメインネットワークの
	 * メインサイトだけで動かす（ネットワークが複数あっても1回だけ）。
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
		// サブサイトから無効化しても、予約したメインサイトで消す。
		switch_to_blog( get_main_site_id( get_main_network_id() ) );
		try {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * アプリケーションパスワードを持っているユーザーの ID
	 *
	 * すべて消したユーザーにも空の配列のメタが残るので、それは除く。
	 *
	 * @return int[]
	 */
	public static function holders() {
		$query = new WP_User_Query(
			array(
				'blog_id'     => 0,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS,
						'value'   => serialize( array() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
						'compare' => '!=',
					),
				),
				'fields'      => 'ID',
				'number'      => -1,
				'orderby'     => 'ID',
				'count_total' => false,
			)
		);
		return array_map( 'intval', $query->get_results() );
	}

	/**
	 * 毎日の自動削除（cron）
	 */
	public static function run_cleanup() {
		self::cleanup();
	}

	/**
	 * 使われていないものを消す
	 *
	 * @param int|null $now 基準の時刻（テスト用）
	 * @return int 消した数
	 */
	public static function cleanup( $now = null ) {
		$days = self::expire_days();
		if ( ! $days || ! PubPla_Gatekeeper_Application_Passwords::enabled() ) {
			return 0;
		}
		$limit   = ( $now ? (int) $now : time() ) - $days * DAY_IN_SECONDS;
		$deleted = 0;
		// 先に ID をすべて取ってから、まとめて読み込みながら処理する（消すと対象から外れるので、
		// ページ送りはしない）。
		foreach ( array_chunk( self::holders(), 200 ) as $ids ) {
			cache_users( $ids );
			foreach ( $ids as $user_id ) {
				$names = array();
				foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
					$last = ! empty( $item['last_used'] ) ? (int) $item['last_used'] : (int) $item['created'];
					if ( $last >= $limit ) {
						continue;
					}
					if ( true === WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] ) ) {
						$names[] = $item['name'];
					}
				}
				if ( $names ) {
					$deleted += count( $names );
					self::send( 'deleted', get_userdata( $user_id ), $names );
				}
			}
		}
		return $deleted;
	}

	/**
	 * 止めた連携が使われたことを、管理者に知らせる（ユーザーごとに 1 日 1 通）
	 *
	 * パスワードが合ったあとにだけ呼ばれるので、応答の中で送っても何も漏れない。
	 *
	 * @param WP_User $user ユーザー
	 */
	public static function notify_refused( $user ) {
		$key = self::REFUSED_PREFIX . $user->ID;
		if ( get_site_transient( $key ) ) {
			return;
		}
		// 送る前に記録する。送れなくても、リクエストのたびに送り直さない。
		set_site_transient( $key, time(), DAY_IN_SECONDS );
		self::send( 'refused', $user );
	}

	/**
	 * 発行したことを知らせる
	 *
	 * 本人には必ず、連携専用アカウントなら管理者にも。連携専用アカウントは権限が強いことが多く、
	 * 発行は管理者がする操作なので、知らない発行は乗っ取りの兆候になる。
	 *
	 * WordPress 7.2 からはコアが本人に知らせる（wp_application_password_created_notification）ので、
	 * 本人へはそれより前のバージョンでだけ送る。
	 *
	 * @param int   $user_id ユーザー ID
	 * @param array $item    発行したパスワードの情報（name など）
	 */
	public static function notify_created( $user_id, $item ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		$names = array( isset( $item['name'] ) ? (string) $item['name'] : '' );
		if ( ! function_exists( 'wp_application_password_created_notification' ) ) {
			self::send( 'created', $user, $names );
		}
		if ( PubPla_Gatekeeper_Application_Passwords::is_integration( $user->ID ) ) {
			self::send( 'created_integration', $user, $names );
		}
	}

	/**
	 * メールを送る
	 *
	 * @param string   $type  種類（refused, created, created_integration, deleted）
	 * @param WP_User  $user  対象のユーザー
	 * @param string[] $names アプリケーションパスワードの名前
	 * @return bool 送ったか
	 */
	public static function send( $type, $user, $names = array() ) {
		$email = self::email( $type, $user, $names );
		if ( ! $email ) {
			return false;
		}
		return wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
	}

	/**
	 * メールの内容
	 *
	 * @param string   $type  種類（refused, created, created_integration, deleted）
	 * @param WP_User  $user  対象のユーザー
	 * @param string[] $names アプリケーションパスワードの名前
	 * @return array{to:string, subject:string, message:string, headers:string|string[]}|null 送らないときは null
	 */
	public static function email( $type, $user, $names = array() ) {
		$site    = wp_specialchars_decode( (string) get_site_option( 'site_name', get_option( 'blogname' ) ), ENT_QUOTES );
		$admin   = PubPla_Gatekeeper_Lockout_Alert::recipient();
		$profile = is_multisite() ? network_admin_url( 'user-edit.php?user_id=' . $user->ID ) : admin_url( 'user-edit.php?user_id=' . $user->ID );
		$list    = implode( "\n", array_map( static function ( $name ) {
			return '- ' . $name;
		}, $names ) );
		switch ( $type ) {
			case 'refused':
				$to = $admin;
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] An application password was refused', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					/* translators: %s: user login */
					sprintf( __( 'An application password of %s was used, but it was refused because application passwords are not allowed for accounts with this role.', 'pubpla-gatekeeper' ), $user->user_login ),
					__( 'An integration (a mobile app, an external service, and so on) that uses it has stopped working.', 'pubpla-gatekeeper' ),
					'',
					__( 'If the integration is needed, create a separate account with only the role it needs, make it an integration account, and create an application password for it:', 'pubpla-gatekeeper' ),
					'wp pubpla-gatekeeper integration add <user>',
					'',
					__( 'Then delete the old application passwords:', 'pubpla-gatekeeper' ),
					$profile,
					'',
					__( 'You will not get this notice again for this account for 24 hours.', 'pubpla-gatekeeper' ),
				);
				break;
			case 'created':
				$to = $user->user_email;
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] A new application password was created', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					/* translators: %s: user login */
					sprintf( __( 'A new application password was created for your account (%s):', 'pubpla-gatekeeper' ), $user->user_login ),
					$list,
					'',
					__( 'If you did not do this, delete it from your profile and contact the site administrator:', 'pubpla-gatekeeper' ),
					$profile,
				);
				break;
			case 'created_integration':
				$to = $admin;
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] An application password was created for an integration account', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					/* translators: %s: user login */
					sprintf( __( 'A new application password was created for the integration account %s:', 'pubpla-gatekeeper' ), $user->user_login ),
					$list,
					'',
					__( 'If nobody on your team did this, delete it and check who can manage users:', 'pubpla-gatekeeper' ),
					$profile,
				);
				break;
			case 'deleted':
				$to   = $user->user_email;
				$days = self::expire_days();
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] Unused application passwords were deleted', 'pubpla-gatekeeper' ), $site );
				$lines   = array(
					sprintf(
						/* translators: 1: user login, 2: number of days */
						_n( 'These application passwords of your account (%1$s) were not used for %2$d day and were deleted:', 'These application passwords of your account (%1$s) were not used for %2$d days and were deleted:', $days, 'pubpla-gatekeeper' ),
						$user->user_login,
						$days
					),
					$list,
					'',
					__( 'If an integration still needs one, create a new application password from your profile.', 'pubpla-gatekeeper' ),
					$profile,
				);
				break;
			default:
				return null;
		}
		$email = array(
			'to'      => (string) $to,
			'subject' => $subject,
			'message' => implode( "\n", $lines ) . "\n",
			'headers' => '',
		);
		/**
		 * アプリケーションパスワードについてのメールの内容
		 *
		 * to を空にすると送らない。
		 *
		 * @param array    $email to, subject, message, headers
		 * @param string   $type  種類（refused, created, created_integration, deleted）
		 * @param WP_User  $user  対象のユーザー
		 * @param string[] $names アプリケーションパスワードの名前
		 */
		$email = apply_filters( 'pubpla_gatekeeper_application_password_email', $email, $type, $user, $names );
		return empty( $email['to'] ) ? null : $email;
	}

	/**
	 * 発行できないユーザーのプロフィール画面で、理由を出す
	 *
	 * コアは発行のフォームを出したまま、送ると権限のエラーにするので、先に説明する。
	 *
	 * @param WP_User $user プロフィールのユーザー
	 */
	public static function create_form_notice( $user ) {
		if ( PubPla_Gatekeeper_Application_Passwords::is_allowed( $user ) ) {
			return;
		}
		printf( '<p class="description">%s</p>', esc_html( PubPla_Gatekeeper_Application_Passwords::not_allowed_message() ) );
	}

	/**
	 * 使えないアプリケーションパスワードを持っているユーザー
	 *
	 * @return WP_User[]
	 */
	public static function blocked_holders() {
		$users = array();
		$ids   = self::holders();
		// ユーザーとメタをまとめて読む（1人ずつ読むと、持ち主の数だけクエリが増える）。
		cache_users( $ids );
		foreach ( $ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user && ! PubPla_Gatekeeper_Application_Passwords::is_allowed( $user ) ) {
				$users[] = $user;
			}
		}
		return $users;
	}

	/**
	 * アプリケーションパスワードを持っているユーザーの数を、段階ごとに数える
	 *
	 * 連携専用アカウントは段階に関係なく使えるので数えない。設定画面で、機能をオンにする前や
	 * 許可する段階を変える前に、どの段階を選べば誰が止まるかを見せるために使う。
	 *
	 * @return array<int, int> 段階 => 人数（段階の昇順）
	 */
	public static function holder_tiers() {
		$counts = array();
		$ids    = self::holders();
		cache_users( $ids );
		foreach ( $ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user || PubPla_Gatekeeper_Application_Passwords::is_integration( $user_id ) ) {
				continue;
			}
			$tier            = PubPla_Gatekeeper_Tier::of( $user );
			$counts[ $tier ] = ( isset( $counts[ $tier ] ) ? $counts[ $tier ] : 0 ) + 1;
		}
		ksort( $counts );
		return $counts;
	}

	/**
	 * 使えないアプリケーションパスワードの持ち主を、管理者に一覧で知らせる
	 *
	 * パスワードを消すか、連携専用アカウントに移すまで出し続ける。
	 */
	public static function admin_notice() {
		if ( ! PubPla_Gatekeeper_Application_Passwords::enabled() ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::NOTICE_SCREENS, true ) ) {
			return;
		}
		if ( ! current_user_can( is_multisite() ? 'manage_network_users' : 'edit_users' ) ) {
			return;
		}
		$users = self::blocked_holders();
		if ( ! $users ) {
			return;
		}
		$items = array();
		foreach ( array_slice( $users, 0, self::NOTICE_LIMIT ) as $user ) {
			$names   = wp_list_pluck( WP_Application_Passwords::get_user_application_passwords( $user->ID ), 'name' );
			$url     = is_multisite() ? network_admin_url( 'user-edit.php?user_id=' . $user->ID ) : admin_url( 'user-edit.php?user_id=' . $user->ID );
			$items[] = sprintf(
				'<li><a href="%s">%s</a>: %s</li>',
				esc_url( $url . '#application-passwords-section' ),
				esc_html( $user->user_login ),
				esc_html( implode( ', ', $names ) )
			);
		}
		$more = count( $users ) - count( $items );
		if ( $more > 0 ) {
			/* translators: %d: number of users */
			$items[] = '<li>' . esc_html( sprintf( _n( 'and %d more user', 'and %d more users', $more, 'pubpla-gatekeeper' ), $more ) ) . '</li>';
		}
		$message = sprintf(
			'<p>%s</p><ul>%s</ul><p>%s <code>wp pubpla-gatekeeper integration add &lt;user&gt;</code></p>',
			esc_html__( 'PubPla Gatekeeper refuses the application passwords of these users because their roles are too strong. Integrations that use them do not work.', 'pubpla-gatekeeper' ),
			implode( '', $items ),
			esc_html__( 'Delete them, and if an integration is needed, move it to a separate account with only the role it needs and make it an integration account:', 'pubpla-gatekeeper' )
		);
		wp_admin_notice(
			$message,
			array(
				'type'           => 'warning',
				'paragraph_wrap' => false,
			)
		);
	}
}
