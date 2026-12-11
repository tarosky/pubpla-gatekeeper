<?php
/**
 * プラグインのメインクラス
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * プラグインのメインクラス
 */
class PubPla_Gatekeeper {

	/**
	 * シングルトンインスタンス
	 *
	 * @var PubPla_Gatekeeper
	 */
	private static $instance = null;

	/**
	 * シングルトンパターンでインスタンスを取得
	 *
	 * @return PubPla_Gatekeeper
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * コンストラクタ
	 */
	private function __construct() {
		$this->load_dependencies();

		// 設定の登録（サニタイズ）と設定画面。
		PubPla_Gatekeeper_Settings::register();
		PubPla_Gatekeeper_Settings_Screen::register();
		// ユーザーの状態と、ロック中のユーザーを止める関門（設定に関係なく常に有効）。
		// ほかのプラグインが init より前に現在のユーザーを確定させても（determine_current_user）
		// 関門が効くように、読み込んだ時点で登録する。
		PubPla_Gatekeeper_User_State::register();
		PubPla_Gatekeeper_Login_Gate::register();
		// アカウント単位のログインロック。有効かどうかはフックの中で確かめる。
		PubPla_Gatekeeper_Lockout::register();
		PubPla_Gatekeeper_Login_Errors::register();
		PubPla_Gatekeeper_Unlock_Email::register();
		PubPla_Gatekeeper_Lockout_Alert::register();
		PubPla_Gatekeeper_Lost_Password::register();
		// 2FA の強制。Two Factor プラグインが動いているかはフックの中で確かめる。
		PubPla_Gatekeeper_Two_Factor::register();
		// アプリケーションパスワードの権限別制限。
		PubPla_Gatekeeper_Application_Passwords::register();
		PubPla_Gatekeeper_Application_Password_Notices::register();
		// 休眠ユーザーの隔離。有効かどうかはフックの中で確かめる。
		PubPla_Gatekeeper_Dormant_Users::register();
		PubPla_Gatekeeper_Dormant_Sweep::register();

		add_action( 'init', array( $this, 'init' ) );
	}

	/**
	 * プラグインの初期化
	 */
	public function init() {
		// REST APIの初期化
		new PubPla_Gatekeeper_Rest_Post_Password();

		// wp-login.php の action の食い違いを拒否（設定に関係なく常に有効）
		new PubPla_Gatekeeper_Login_Action_Guard();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-command.php';
			WP_CLI::add_command( 'pubpla-gatekeeper', 'PubPla_Gatekeeper_Command' );
		}

		// フック登録（スクリプトは wp-dependencies.json から init で登録済み）
		add_filter( 'the_password_form', array( $this, 'override_password_form' ), 10, 2 );
	}

	/**
	 * 応答をクライアントに返し終える（このあとの処理の時間を応答に乗せない）
	 *
	 * 実在するアカウントにだけメールを送るとき、送る時間からアカウントの存在が分からないようにする。
	 * PHP-FPM（fastcgi_finish_request）と LiteSpeed でだけ効く。Apache の mod_php などでは何もせず、
	 * 時間の差は残る。
	 */
	public static function finish_response() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * 依存ファイルの読み込み
	 */
	private function load_dependencies() {
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-settings.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-settings-screen.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-tier.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-user-state.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-login-gate.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-lockout.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-login-errors.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-unlock-token.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-unlock-email.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-rate-counter.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-lockout-alert.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-lost-password.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-two-factor.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-application-passwords.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-application-password-notices.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-dormant-users.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-dormant-sweep.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-dormant-notices.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-rest-post-password-override.php';
		require_once PUBPLA_GATEKEEPER_PATH . 'includes/class-login-action-guard.php';
	}

	/**
	 * パスワードフォームを変更する
	 *
	 * @param string   $output パスワードフォームのHTML出力
	 * @param \WP_Post $post   投稿オブジェクト
	 *
	 * @return string
	 */
	public function override_password_form( $output, $post ) {
		if ( ! PubPla_Gatekeeper_Settings::is_enabled( 'post_password' ) ) {
			// 無効ならコアのフォーム（wp-login.php?action=postpass）のまま。
			return $output;
		}
		if ( ! is_post_publicly_viewable( $post ) ) {
			// 下書きのプレビューなど。エンドポイントは非公開の投稿を「見つからない」とするので、
			// コアの wp-login.php に送る。プレビューできるのはログイン済みのユーザーに限られる。
			return $output;
		}
		// エンドポイントは JS なしのフォーム送信にもリダイレクトで応えるので、送信先は常に書き換える。
		// JS はエラーをフォーム上に表示するための上乗せで、未ビルドなら登録されず何もしない。
		$rest_endpoint = rest_url( 'pubpla-gatekeeper/v1/post-password/' . $post->ID );
		wp_enqueue_script( 'pubpla-gatekeeper-post-password' );
		// JS は印の付いたフォームだけを扱う。コアのままのフォーム（機能が無効なサイトなど）には触れない。
		return preg_replace(
			'/action="[^"]+"/u',
			sprintf( 'action="%s" data-pubpla-gatekeeper="post-password"', esc_url( $rest_endpoint ) ),
			$output,
			1
		);
	}
}
