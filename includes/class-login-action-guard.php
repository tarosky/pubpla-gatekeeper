<?php
/**
 * wp-login.php の action の食い違いを拒否する
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Web サーバーと WordPress が別の action を見るリクエストを拒否する
 *
 * Basic 認証で wp-login.php を守り、?action=postpass だけを例外にする構成がある。
 * サーバーはクエリ文字列で判断するが、WordPress は $_REQUEST['action'] を使うので、次の手で
 * 例外を通ったままログイン処理に到達できてしまう。
 *
 * - POST 本文の action で上書きする（既定の request_order は GP で、POST が勝つ）
 * - クエリに action を複数書く（PHP は最後の値を使い、サーバーのルールは最初の値に当たりうる）
 * - max_input_vars を超える変数を前に置き、PHP に action を捨てさせる（既定の login になる）
 *
 * そこで、生のクエリ文字列にある action と、WordPress が実際に使う $_REQUEST['action'] を比べる。
 *
 * どちらも正規の画面からは発生しないので、設定に関係なく常に拒否する。
 *
 * @see https://core.trac.wordpress.org/ticket/52390
 * @see https://core.trac.wordpress.org/ticket/28798#comment:7
 */
class PubPla_Gatekeeper_Login_Action_Guard {

	/**
	 * コンストラクタ
	 */
	public function __construct() {
		// 各 action の処理（login_form_{$action}）より前に止める。
		add_action( 'login_init', array( $this, 'guard' ), 1 );
	}

	/**
	 * 食い違うリクエストなら 400 で止める
	 *
	 * @return void
	 */
	public function guard() {
		// URL に使えない文字だけを取り除く。sanitize_text_field() はタグとみなした部分を丸ごと消すので、
		// ?x=<&action=postpass&y=> のように action を隠せてしまう。
		// %0A なども消えるので postpass%0A と postpass は同じ扱いになるが、実行される action とは
		// 下で必ず比べるので、別の action には化けない。
		$query = isset( $_SERVER['QUERY_STRING'] ) ? wp_sanitize_redirect( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';
		// 値を比べるだけで、何も処理しない。正規の画面に nonce はない。
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$request_action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : null;
		if ( null !== $request_action && wp_unslash( $_REQUEST['action'] ) !== $request_action ) {
			// コアは無害化する前の値を使う。無害化で変わる値は、クエリの action と一致したことにしない。
			$request_action = null;
		}
		// phpcs:enable
		if ( ! self::is_ambiguous( $query, $request_action ) ) {
			return;
		}
		wp_die(
			esc_html__( 'This request is not valid.', 'pubpla-gatekeeper' ),
			esc_html__( 'Bad Request', 'pubpla-gatekeeper' ),
			array( 'response' => 400 )
		);
	}

	/**
	 * action の解釈が食い違いうるか
	 *
	 * @param string     $query          クエリ文字列（$_SERVER['QUERY_STRING']）
	 * @param mixed|null $request_action WordPress が使う $_REQUEST['action']（unslash 済み）。ないか、不正な値なら null
	 * @return bool
	 */
	public static function is_ambiguous( $query, $request_action ) {
		$actions = self::query_actions( $query );
		if ( ! $actions ) {
			// クエリに action がなければ、サーバーの例外にも当たらない。
			return false;
		}
		foreach ( $actions as $action ) {
			if ( ! is_string( $action ) ) {
				// 配列はコアが login 扱いにする。
				return true;
			}
		}
		if ( count( array_unique( $actions ) ) > 1 ) {
			return true;
		}
		// POST での上書きも、PHP が action を取り込まなかった場合（null）も、ここで食い違う。
		return $actions[0] !== $request_action;
	}

	/**
	 * クエリ文字列に含まれる action をすべて取り出す
	 *
	 * $_GET は最後の値しか残さないので、生のクエリ文字列を区切りごとに parse_str() する。
	 * キーの正規化（前後の空白や action[] など）は PHP 自身に任せる。
	 *
	 * @param string $query 生のクエリ文字列
	 * @return array
	 */
	public static function query_actions( $query ) {
		$separators = (string) ini_get( 'arg_separator.input' );
		if ( '' === $separators ) {
			$separators = '&';
		}
		$actions = array();
		foreach ( (array) preg_split( '/[' . preg_quote( $separators, '/' ) . ']/', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parsed = array();
			parse_str( (string) $pair, $parsed );
			if ( array_key_exists( 'action', $parsed ) ) {
				$actions[] = $parsed['action'];
			}
		}
		return $actions;
	}
}
