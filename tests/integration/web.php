<?php
/**
 * 網頁測試用的小工具（只有帶專用代碼的瀏覽器會載入）
 *
 * ?ys_pnp_tool=order   建立測試訂單，回傳編號、鑰匙、付款網址
 * ?ys_pnp_tool=intent  改一筆付款在 PayNow 的狀態
 * ?ys_pnp_tool=look    看訂單現在的內容
 * ?ys_pnp_tool=sdk     假的刷卡元件
 * ?ys_pnp_tool=login   以測試帳號登入
 * ?ys_pnp_tool=clean   刪除測試訂單與狀態
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

add_filter(
	'woocommerce_payment_complete_order_status',
	function ( $status, $id ) {
		$order = wc_get_order( $id );
		return $order && $order->get_meta( '_ys_pnp_test' ) ? 'processing' : $status;
	},
	5,
	2
);
add_action(
	'woocommerce_payment_complete',
	function ( $id ) {
		$order = wc_get_order( $id );
		if ( $order && $order->get_meta( '_ys_pnp_test' ) ) {
			$order->add_order_note( 'TEST payment_complete' );
		}
	}
);

// 用假的刷卡元件；ys_pnp_sdk=real 時用真的。
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( wp_script_is( 'ys-paynow-pay', 'enqueued' ) && 'real' !== ( $_COOKIE['ys_pnp_sdk'] ?? '' ) ) {
			wp_add_inline_script( 'ys-paynow-pay', 'window.ysPaynowPay.sdk=' . wp_json_encode( home_url( '/?ys_pnp_tool=sdk' ) ) . ';', 'before' );
		}
	},
	99
);

add_action(
	'wp_loaded',
	function () {
		$tool = isset( $_REQUEST['ys_pnp_tool'] ) ? (string) $_REQUEST['ys_pnp_tool'] : '';
		if ( '' === $tool ) {
			return;
		}
		nocache_headers();
		$in = wp_unslash( $_REQUEST );

		if ( 'sdk' === $tool ) {
			header( 'Content-Type: text/javascript; charset=utf-8' );
			readfile( __DIR__ . '/fake-sdk.js' );
			exit;
		}

		if ( 'login' === $tool ) {
			$user = get_user_by( 'login', (string) $in['user'] );
			if ( $user && 0 === strpos( $user->user_login, 'pnptest' ) ) {
				wp_set_auth_cookie( $user->ID, false );
				wp_send_json( array( 'user' => $user->ID ) );
			}
			wp_send_json( array( 'error' => 'only pnptest users' ), 403 );
		}

		if ( 'order' === $tool ) {
			$order = wc_create_order( array( 'customer_id' => absint( $in['user'] ?? 0 ) ) );
			$fee   = new WC_Order_Item_Fee();
			$fee->set_name( 'YS PayNow 測試項目' );
			$fee->set_total( (string) absint( $in['total'] ?? 1250 ) );
			$fee->set_tax_status( 'none' );
			$order->add_item( $fee );
			$order->set_billing_first_name( '測試' );
			$order->set_billing_last_name( '王' );
			$order->set_billing_email( 'pnp-test@example.com' );
			$order->set_billing_phone( '0912345678' );
			$order->set_billing_country( 'TW' );
			$order->update_meta_data( '_ys_pnp_test', '1' );
			$order->calculate_totals( false );
			$order->set_payment_method( WC()->payment_gateways()->payment_gateways()[ $in['method'] ] );
			$order->save();
			wp_send_json(
				array(
					'id'     => $order->get_id(),
					'number' => (string) $order->get_order_number(),
					'key'    => $order->get_order_key(),
					'pay'    => $order->get_checkout_payment_url( true ),
					'choose' => $order->get_checkout_payment_url(),
					'thanks' => $order->get_checkout_order_received_url(),
				)
			);
		}

		if ( 'intent' === $tool ) {
			$change = json_decode( (string) $in['change'], true );
			if ( 'success' === $change ) {
				YSPaynowMock::succeed( $in['id'] );
			} else {
				YSPaynowMock::intent( $in['id'], (array) $change );
			}
			wp_send_json( YSPaynowMock::get( 'intents', array() )[ $in['id'] ] );
		}

		if ( 'set' === $tool ) {
			YSPaynowMock::set( (string) $in['name'], json_decode( (string) $in['value'], true ) );
			wp_send_json( array( 'ok' => true ) );
		}

		if ( 'look' === $tool ) {
			$order = YSOrderLock::fresh( absint( $in['id'] ) );
			$notes = array();
			foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
				$notes[] = $note->content;
			}
			wp_send_json(
				array(
					'status'   => $order->get_status(),
					'method'   => $order->get_payment_method(),
					'txn'      => $order->get_transaction_id(),
					'paid'     => (bool) $order->get_date_paid(),
					'attempts' => array_values( YSAttempts::all( $order ) ),
					'refunds'  => array_values( YSRefunds::all( $order ) ),
					'review'   => (string) $order->get_meta( YSOrderMeta::REVIEW ),
					'notes'    => $notes,
				)
			);
		}

		if ( 'clean' === $tool ) {
			$count = 0;
			foreach ( wc_get_orders( array( 'limit' => 200, 'meta_key' => '_ys_pnp_test', 'meta_compare' => 'EXISTS', 'type' => 'shop_order' ) ) as $order ) {
				$order->delete( true );
				++$count;
			}
			delete_option( YSPaynowMock::STORE );
			wp_send_json( array( 'deleted' => $count ) );
		}
		wp_send_json( array( 'error' => 'unknown tool' ), 400 );
	},
	1
);
