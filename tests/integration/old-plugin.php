<?php
/**
 * 只在測試的瀏覽器裡，當作舊的 PayNow 金流還在運作，用來測接手
 *
 * ys_pnp_old=plugin  獨立的舊外掛（測試站上有檔案，平常停用）
 * ys_pnp_old=woomp   好用版擴充內建的 PayNow 金流
 *
 * 啟用清單與舊設定都用過濾器改，資料庫不變；接手時記一個旗標，之後就當作已經停用。
 * 名稱後面加別的字（例如 plugin2），等於重新啟用一次；最後一個字是 b，等於店家後來改過舊外掛的商家代號。
 * 再加 x，等於檔案直接不見了（停用整個好用版擴充、刪掉資料夾），沒有經過這個外掛看得到的停用動作。
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

( function ( string $kind, string $flag ) {
	$settings = array(
		'paynow_payment_web_no'            => 'b' === substr( rtrim( $kind, 'x' ), -1 ) ? 'b123456789' : 'a123456789',
		'paynow_payment_trans_pwd'         => 'old%20pass+1',
		'paynow_payment_testmode_enabled'  => 'yes',
		'paynow_payment_debug_log_enabled' => 'yes',
	);
	foreach ( $settings as $name => $value ) {
		add_filter(
			'pre_option_' . $name,
			function () use ( $value ) {
				return $value;
			}
		);
	}
	if ( 'x' === substr( $kind, -1 ) || 'off' === get_option( $flag ) ) {
		return;
	}
	$stop = function () use ( $flag ) {
		update_option( $flag, 'off', false );
	};

	if ( 0 === strpos( $kind, 'woomp' ) ) {
		$name = 'wc_woomp_setting_paynow_gateway';
		add_filter(
			'pre_option_' . $name,
			function () {
				return 'yes';
			}
		);
		add_filter(
			'pre_update_option_' . $name,
			function ( $value ) use ( $stop ) {
				if ( 'no' === $value ) {
					$stop();
				}
				return $value;
			}
		);
		return;
	}

	$old = 'wc-paynow-payment/wc-paynow-payment.php';
	add_filter(
		'option_active_plugins',
		function ( $list ) use ( $old ) {
			return array_values( array_unique( array_merge( (array) $list, array( $old ) ) ) );
		}
	);
	add_action(
		'deactivated_plugin',
		function ( $plugin ) use ( $old, $stop ) {
			if ( $old === $plugin ) {
				$stop();
			}
		}
	);
} )( $kind, $flag );
