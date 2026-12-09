<?php
/**
 * サイト全体の件数を数える
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 直近1時間の件数を数える（#5）
 *
 * 5 分ごとの枠で数え、直近 12 枠を合計する。名前ごとにネットワーク共通の transient を1つ使う。
 * 読んでから書くので、同時の書き込みは数え漏れることがある。警告や上限の目安に使うだけなので許容する。
 */
class PubPla_Gatekeeper_Rate_Counter {

	/**
	 * transient の接頭辞
	 */
	const PREFIX = 'pubpla_gatekeeper_rate_';

	/**
	 * 枠の長さ（秒）
	 */
	const BUCKET = 300;

	/**
	 * 数える期間（秒）
	 */
	const WINDOW = HOUR_IN_SECONDS;

	/**
	 * 1件数える
	 *
	 * @param string $name 名前
	 * @return int 直近1時間の件数（この1件を含む）
	 */
	public static function increment( $name ) {
		$buckets = self::buckets( $name );
		$current = (int) ( floor( time() / self::BUCKET ) * self::BUCKET );

		$buckets[ $current ] = ( isset( $buckets[ $current ] ) ? $buckets[ $current ] : 0 ) + 1;
		set_site_transient( self::PREFIX . $name, $buckets, self::WINDOW + self::BUCKET );
		return (int) array_sum( $buckets );
	}

	/**
	 * 直近1時間の件数
	 *
	 * @param string $name 名前
	 * @return int
	 */
	public static function count( $name ) {
		return (int) array_sum( self::buckets( $name ) );
	}

	/**
	 * 数え直す
	 *
	 * @param string $name 名前
	 */
	public static function reset( $name ) {
		delete_site_transient( self::PREFIX . $name );
	}

	/**
	 * 期間内の枠
	 *
	 * @param string $name 名前
	 * @return array<int, int> 枠の開始時刻 => 件数
	 */
	private static function buckets( $name ) {
		$saved = get_site_transient( self::PREFIX . $name );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$since   = time() - self::WINDOW;
		$buckets = array();
		foreach ( $saved as $start => $count ) {
			// 枠の終わりが期間内にあるものを残す。
			if ( (int) $start + self::BUCKET > $since ) {
				$buckets[ (int) $start ] = (int) $count;
			}
		}
		return $buckets;
	}
}
