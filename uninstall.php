<?php
/**
 * プラグインを削除したときに、保存したデータをすべて消す
 *
 * 名前を1つずつ並べず接頭辞で探すので、機能を足しても消し漏れない。そのため、保存するものの
 * 名前は必ず接頭辞 pubpla_gatekeeper_ で始める（TestUninstall で確かめている）。
 *
 * 降格したユーザーのロールは戻さない。長く使われていない強いアカウントを、削除と同時に
 * 復活させないため。元のロールの記録も消えるので、必要なら削除する前に戻しておく。
 *
 * @package PubPla_Gatekeeper
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- 接頭辞で探す API がなく、削除のときに1回だけ動く。
$pubpla_gatekeeper_likes = array(
	$wpdb->esc_like( 'pubpla_gatekeeper_' ) . '%',
	$wpdb->esc_like( '_site_transient_pubpla_gatekeeper_' ) . '%',
	$wpdb->esc_like( '_site_transient_timeout_pubpla_gatekeeper_' ) . '%',
);

// 設定と、一時的な記録（ログインの失敗回数など）。マルチサイトでは、すべてのネットワークから消す。
if ( is_multisite() ) {
	$pubpla_gatekeeper_rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT site_id, meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s",
			$pubpla_gatekeeper_likes[0],
			$pubpla_gatekeeper_likes[1],
			$pubpla_gatekeeper_likes[2]
		)
	);
	foreach ( $pubpla_gatekeeper_rows as $pubpla_gatekeeper_row ) {
		delete_network_option( (int) $pubpla_gatekeeper_row->site_id, $pubpla_gatekeeper_row->meta_key );
	}
	// シングルサイトだった頃のデータは、メインサイトのオプションに残っている。
	switch_to_blog( get_main_site_id( get_main_network_id() ) );
}
$pubpla_gatekeeper_names = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$pubpla_gatekeeper_likes[0],
		$pubpla_gatekeeper_likes[1],
		$pubpla_gatekeeper_likes[2]
	)
);
array_map( 'delete_option', $pubpla_gatekeeper_names );
if ( is_multisite() ) {
	restore_current_blog();
}

// ユーザーの状態。降格の記録だけは、ロールと同じくサイトごとの接頭辞（wp_、wp_2_ など）が付く。
$pubpla_gatekeeper_keys = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
		$wpdb->esc_like( '_pubpla_gatekeeper_' ) . '%',
		$wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( 'pubpla_gatekeeper_demotion' )
	)
);
// LIKE の % は「数字と _」に絞れないので、ほかのプラグインの似た名前をここで除く。
$pubpla_gatekeeper_keys = preg_grep(
	'/^(_pubpla_gatekeeper_.+|' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?pubpla_gatekeeper_demotion)$/',
	$pubpla_gatekeeper_keys
);
foreach ( $pubpla_gatekeeper_keys as $pubpla_gatekeeper_key ) {
	delete_metadata( 'user', 0, $pubpla_gatekeeper_key, '', true );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery
