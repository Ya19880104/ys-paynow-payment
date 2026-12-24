<?php
/**
 * 網頁測試用的小工具（只有帶專用代碼的瀏覽器會載入）
 *
 * ?ys_pnp_tool=order   建立測試訂單，回傳編號、鑰匙、付款網址
 * ?ys_pnp_tool=intent  改一筆付款在 PayNow 的狀態
 * ?ys_pnp_tool=refund  從 PayNow 退款；帶 broken 時，退款之後別的外掛會出錯
 * ?ys_pnp_tool=look    看訂單現在的內容
 * ?ys_pnp_tool=age     讓最近一次付款看起來是好一陣子以前送出的
 * ?ys_pnp_tool=method  直接換掉訂單的付款方式（模擬區塊結帳存草稿時蓋掉）
 * ?ys_pnp_tool=sdk     假的刷卡元件
 * ?ys_pnp_tool=page    區塊結帳測試頁的網址；還沒有就建立一頁私人的
 * ?ys_pnp_tool=user    建立測試會員
 * ?ys_pnp_tool=renewal 建立一張等會員自己付款的續訂訂單
 * ?ys_pnp_tool=login   以測試帳號登入；再帶 ys_pnp_admin 這個 cookie，就能看後台畫面
 * ?ys_pnp_tool=email   看一封訂單信的內容
 * ?ys_pnp_tool=clean   刪除測試訂單、測試會員與狀態
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/erase.php';

use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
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

// 看後台畫面用：測試帳號只在這個瀏覽器裡有管理員的權限，資料庫裡沒有多一個管理員。
if ( isset( $_COOKIE['ys_pnp_admin'] ) ) {
	add_filter(
		'user_has_cap',
		function ( $caps, $need, $args, $user ) {
			return 0 === strpos( $user->user_login, 'pnptest' ) ? array_merge( $caps, get_role( 'administrator' )->capabilities ) : $caps;
		},
		10,
		4
	);
}

// 從結帳頁成立的訂單也標成測試訂單，最後才刪得乾淨。
foreach ( array( 'woocommerce_checkout_create_order', 'woocommerce_store_api_checkout_update_order_meta' ) as $hook ) {
	add_action(
		$hook,
		function ( $order ) {
			$order->update_meta_data( '_ys_pnp_test', '1' );
			if ( $order->get_id() ) {
				$order->save();
			}
		}
	);
}
add_filter(
	'woocommerce_is_checkout',
	function ( $is ) {
		return $is || is_page( 'pnp-test-block-checkout' );
	}
);

// 改訂閱商品的試用天數（0＝首期就要付款，7＝首期 0 元），只影響這個瀏覽器。
if ( isset( $_COOKIE['ys_pnp_trial'] ) ) {
	add_filter(
		'woocommerce_subscriptions_product_trial_length',
		function () {
			return (int) $_COOKIE['ys_pnp_trial'];
		}
	);
	add_filter(
		'woocommerce_subscriptions_product_trial_period',
		function () {
			return 'day';
		}
	);
}

// 續訂也可以選不能自動扣款的付款方式（例如銀行轉帳），只影響這個瀏覽器。
if ( isset( $_COOKIE['ys_pnp_manual'] ) ) {
	add_filter(
		'pre_option_woocommerce_subscriptions_accept_manual_renewals',
		function () {
			return 'yes';
		}
	);
}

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

		if ( 'page' === $tool ) {
			global $wpdb;
			$wpdb->get_var( "SELECT GET_LOCK('ys_pnp_page', 10)" ); // 好幾組同時跑時只建立一頁
			$page = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_name='pnp-test-block-checkout'" );
			if ( ! $page ) {
				$html = new ReflectionMethod( 'WC_Install', 'get_checkout_block_content' );
				if ( PHP_VERSION_ID < 80100 ) {
					$html->setAccessible( true );
				}
				kses_remove_filters();
				$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'PNP TEST block checkout', 'post_name' => 'pnp-test-block-checkout', 'post_content' => wp_slash( $html->invoke( null ) ) ) );
			}
			wp_send_json( array( 'url' => home_url( '/?page_id=' . $page ) ) );
		}

		if ( 'user' === $tool ) {
			$name = 'pnptest' . wp_rand( 100000, 999999 );
			$user = wp_insert_user( array( 'user_login' => $name, 'user_pass' => wp_generate_password( 24 ), 'user_email' => $name . '@example.com', 'role' => 'customer' ) );
			update_user_meta( $user, '_ys_pnp_test', '1' );
			wp_send_json( array( 'id' => $user, 'login' => $name ) );
		}

		if ( 'renewal' === $tool ) {
			$user  = absint( $in['user'] );
			$item  = wc_get_product( absint( $in['product'] ) );
			$order = wc_create_order( array( 'customer_id' => $user ) );
			$order->update_meta_data( '_ys_pnp_test', '1' );
			$order->save();
			$subscription = wcs_create_subscription(
				array(
					'order_id'         => $order->get_id(),
					'customer_id'      => $user,
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'start_date'       => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				)
			);
			$subscription->add_product( $item, 1 );
			$subscription->calculate_totals( false );
			$subscription->update_status( 'active' );
			$renewal = wcs_create_renewal_order( $subscription );
			$renewal->update_meta_data( '_ys_pnp_test', '1' );
			$renewal->save();
			wcs_get_subscription( $subscription->get_id() )->update_status( 'on-hold' );
			wp_send_json( array( 'id' => $renewal->get_id(), 'choose' => $renewal->get_checkout_payment_url(), 'subscription' => $subscription->get_id() ) );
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
			$order->set_created_via( (string) ( $in['via'] ?? '' ) );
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

		if ( 'email' === $tool ) {
			$mails = WC()->mailer()->get_emails();
			$mail  = $mails[ (string) $in['type'] ];
			$order = wc_get_order( absint( $in['id'] ) );
			$mail->object = $order;
			$mail->placeholders['{order_number}'] = $order->get_order_number();
			if ( isset( $in['plain'] ) ) {
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo $mail->get_content_plain();
			} else {
				echo $mail->style_inline( $mail->get_content_html() );
			}
			exit;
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

		if ( 'age' === $tool ) {
			$order = YSOrderLock::fresh( absint( $in['id'] ) );
			if ( ! empty( $in['refund'] ) ) {
				$list = YSRefunds::all( $order );
				foreach ( $list as $id => $record ) {
					$list[ $id ]['time'] -= absint( $in['seconds'] );
				}
				$order->update_meta_data( YSOrderMeta::REFUNDS, $list );
				$order->save();
				wp_send_json( $list );
			}
			$attempt          = YSAttempts::latest( $order );
			$attempt['sent'] -= absint( $in['seconds'] );
			YSAttempts::put( $order, $attempt );
			$order->save();
			wp_send_json( $attempt );
		}

		if ( 'method' === $tool ) {
			$order = wc_get_order( absint( $in['id'] ) );
			$order->set_payment_method( (string) $in['to'] );
			$order->save();
			wp_send_json( array( 'method' => $order->get_payment_method() ) );
		}

		if ( 'set' === $tool ) {
			YSPaynowMock::set( (string) $in['name'], json_decode( (string) $in['value'], true ) );
			wp_send_json( array( 'ok' => true ) );
		}

		if ( 'refund' === $tool ) {
			if ( isset( $in['broken'] ) ) {
				add_action(
					'woocommerce_order_refunded',
					function () {
						throw new Exception( '測試：別的外掛出錯' );
					}
				);
			}
			$done = wc_create_refund( array( 'order_id' => absint( $in['id'] ), 'amount' => (string) $in['amount'], 'refund_payment' => true ) );
			wp_send_json( array( 'done' => is_wp_error( $done ) ? $done->get_error_message() : true ) );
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
					'user'     => $order->get_customer_id(),
					'number'   => (string) $order->get_order_number(),
					'back'     => YSOnsiteEndpoints::back_url( YSAttempts::latest( $order )['key'] ?? '' ),
					'saveCard' => (string) $order->get_meta( YSOrderMeta::SAVE_CARD ),
					'subs'     => function_exists( 'wcs_get_subscriptions_for_order' ) ? array_values(
						array_map(
							function ( $subscription ) {
								return array(
									'id'     => $subscription->get_id(),
									'status' => $subscription->get_status(),
									'method' => $subscription->get_payment_method(),
									'token'  => (string) $subscription->get_meta( YSOrderMeta::CARD_TOKEN ),
								);
							},
							wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) )
						)
					) : array(),
					'notes'    => $notes,
				)
			);
		}

		if ( 'clean' === $tool ) {
			$count = 0;
			foreach ( wc_get_orders( array( 'limit' => 200, 'meta_key' => '_ys_pnp_test', 'meta_compare' => 'EXISTS', 'type' => 'shop_order' ) ) as $order ) {
				ys_pnp_erase( $order );
				++$count;
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			$users = get_users( array( 'meta_key' => '_ys_pnp_test', 'search' => 'pnptest*', 'search_columns' => array( 'user_login' ), 'fields' => 'ID' ) );
			foreach ( $users as $user ) {
				foreach ( WC_Payment_Tokens::get_customer_tokens( $user ) as $token ) {
					$token->delete();
				}
				wp_delete_user( $user );
			}
			global $wpdb;
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( YSPaynowMock::STORE ) . '%' ) ) as $name ) {
				delete_option( $name );
			}
			wp_send_json( array( 'orders' => $count, 'users' => count( $users ) ) );
		}
		wp_send_json( array( 'error' => 'unknown tool' ), 400 );
	},
	1
);
