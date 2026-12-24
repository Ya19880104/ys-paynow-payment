<?php
/**
 * 測試站用：BEGIN YS PAYNOW TEST 2026-12-24，測完移除
 *
 * 只對命令列測試、或帶專用代碼的瀏覽器生效；其他人完全不受影響。
 */

defined( 'ABSPATH' ) || exit;

( function () {
	$root = __DIR__;
	$code = defined( 'YS_PNP_TEST_CODE' ) ? YS_PNP_TEST_CODE : '';
	$cli  = defined( 'WP_CLI' ) && getenv( 'YS_PNP_TEST' );
	$web  = 32 === strlen( $code ) && isset( $_COOKIE['ys_pnp_test'] ) && hash_equals( $code, (string) $_COOKIE['ys_pnp_test'] );
	if ( ! $cli && ! $web ) {
		return;
	}

	// YS_PNP_HPOS=no：這一次執行改用舊的訂單儲存方式（只在記憶體裡改，不動設定）。
	if ( $cli && 'no' === getenv( 'YS_PNP_HPOS' ) ) {
		foreach ( array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled' ) as $name ) {
			add_filter(
				'pre_option_' . $name,
				function () {
					return 'no';
				}
			);
		}
	}

	// 只在這個瀏覽器裡當作舊的 PayNow 金流還在運作，用來測接手。
	// 背景排程的請求不算：它沿用上一頁的 cookie，會把已經換掉的舊設定又帶回來。
	if ( $web && 'as_async_request_queue_runner' !== ( $_REQUEST['action'] ?? '' ) && isset( $_COOKIE['ys_pnp_old'], $_COOKIE['ys_pnp_state'] ) && preg_match( '/^(plugin|woomp)[a-z0-9]{0,8}$/D', (string) $_COOKIE['ys_pnp_old'] ) && preg_match( '/^[a-z0-9]{1,16}$/D', (string) $_COOKIE['ys_pnp_state'] ) ) {
		$kind = (string) $_COOKIE['ys_pnp_old'];
		$flag = 'ys_pnp_mock_state_' . $_COOKIE['ys_pnp_state'] . '_' . $kind;
		require $root . '/old-plugin.php';
	}

	add_action(
		'plugins_loaded',
		function () use ( $root, $web ) {
			if ( ! class_exists( 'yangsheep\\paynow\\payment\\YSPaynowPayment' ) ) {
				return;
			}
			require_once $root . '/paynow-mock.php';
			$mode                  = isset( $_COOKIE['ys_pnp_mode'] ) ? (string) $_COOKIE['ys_pnp_mode'] : 'full';
			YSPaynowMock::$persist = $web || 'web' === getenv( 'YS_PNP_TEST' );
			if ( $web && isset( $_COOKIE['ys_pnp_state'] ) && preg_match( '/^[a-z0-9]{1,16}$/D', (string) $_COOKIE['ys_pnp_state'] ) ) {
				YSPaynowMock::$store = YSPaynowMock::STORE . '_' . $_COOKIE['ys_pnp_state'];
			}
			YSPaynowMock::start( 'full' === $mode );
			if ( $web ) {
				require_once $root . '/web.php';
			}
		},
		6
	);
} )();
