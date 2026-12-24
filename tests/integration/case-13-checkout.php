<?php
// 前一次付款還沒有結果就要再付一次：結帳頁沿用同一張訂單改用別家的付款方式，以及查詢的同時剛好有了結果

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSPayPage;
use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderLock;

$gateways = WC()->payment_gateways()->payment_gateways();
$doing    = array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) );
$declined = array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'meta' => array( 'respCode' => '51' ) ) );
$number   = array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'amount' => 1250, 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ) ) ) ) );
$hooks    = array(
	'一般結帳' => 'woocommerce_checkout_order_processed',
	'區塊結帳' => 'woocommerce_store_api_checkout_order_processed',
);

// 命令列沒有購物車，別的外掛會出錯，所以只留這個外掛的動作；真的結帳頁由瀏覽器測試驗。
foreach ( $hooks as $hook ) {
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $priority => $list ) {
		foreach ( $list as $item ) {
			if ( ! is_array( $item['function'] ) || YSPayPage::class !== $item['function'][0] ) {
				remove_action( $hook, $item['function'], $priority );
			}
		}
	}
}

/** PayNow 送來站內付的付款成功通知；回傳狀態碼 */
$notice = function ( array $attempt ) {
	$raw = wp_json_encode( array( 'PaymentNo' => $attempt['key'], 'PaymentIntentId' => $attempt['intent'], 'Status' => 'Success', 'Amount' => $attempt['amount'] ) );
	return YSOnsiteEndpoints::handle( $raw, hash_hmac( 'sha256', $raw, YSPaynowMock::PRIVATE_KEY ) )[0];
};
/** 送出過、確定沒有付成的一筆 */
$refused = function ( $order ) use ( $declined ) {
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], $declined );
	step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
	same( '這一筆確定沒有付成', YSAttempts::STATE_FAILED, attempt( $order, $attempt['key'] )['state'] );
	return $attempt;
};
/** 客人在結帳頁選了別的付款方式，WooCommerce 已經存進同一張訂單 */
$choose = function ( $order, $method = 'bacs' ) use ( $gateways ) {
	$order = wc_get_order( $order->get_id() );
	$order->set_payment_method( $gateways[ $method ] );
	$order->save();
	return $order;
};
/** WooCommerce 準備交給那個付款方式收款；回傳：clear＝可以付，done／open／wait＝擋下來，以及顯示的是哪一種說明 */
$place = function ( $hook, $order ) {
	try {
		'woocommerce_checkout_order_processed' === $hook ? do_action( $hook, $order->get_id(), array(), $order ) : do_action( $hook, $order );
	} catch ( \Exception $e ) {
		$text = $e->getMessage();
		if ( false !== strpos( $text, '已經付款' ) && false !== strpos( $text, 'href="' . esc_url( $order->get_checkout_order_received_url() ) . '"' ) ) {
			return 'done';
		}
		if ( false === strpos( $text, '請先不要重複付款' ) ) {
			return $text;
		}
		return false !== strpos( $text, 'href="' . esc_url( add_query_arg( YSPayPage::RESTART, '1', $order->get_checkout_payment_url() ) ) . '"' ) ? 'open' : 'wait';
	}
	return 'clear';
};

foreach ( $hooks as $name => $hook ) {
	title( $name . '：不用等的情況' );
	$order = make_order( 'ys_paynow_credit' );
	$count = YSPaynowMock::count( 'query' );
	same( '還沒有送出過付款：照常付，不用問 PayNow', array( 'clear', $count ), array( $place( $hook, $choose( $order ) ), YSPaynowMock::count( 'query' ) ) );
	$order = make_order( 'ys_paynow_credit' );
	$refused( $order );
	same( '前一次確定沒有付成：照常付', 'clear', $place( $hook, $choose( $order ) ) );

	title( $name . '：剛送出就改用別家，PayNow 沒有回應' );
	$order = make_order( 'ys_paynow_credit' );
	send_onsite( $order );
	YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
	same( '先不要付', 'wait', $place( $hook, $choose( $order ) ) );
	YSPaynowMock::set( 'rules', array() );

	title( $name . '：銀行驗證做到一半，回來改用別家' );
	$order   = make_order( 'ys_paynow_credit' );
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], $doing );
	same( '先不要付，可以說前一次沒有做完', 'open', $place( $hook, $choose( $order ) ) );
	YSPayPage::restart( $order->get_id() );
	same( '客人說沒有做完：可以付', 'clear', $place( $hook, $choose( $order ) ) );

	title( $name . '：其實已經付成功，網站還不知道' );
	$order   = make_order( 'ys_paynow_credit' );
	$attempt = send_onsite( $order );
	YSPaynowMock::succeed( $attempt['intent'] );
	same( '不能再付', 'done', $place( $hook, $choose( $order ) ) );
	same( '用前一次的付款入帳', array( 'processing', 'ys_paynow_credit' ), array( fresh( $order )->get_status(), fresh( $order )->get_payment_method() ) );

	title( $name . '：其實已經取得虛擬帳號，網站還不知道' );
	$order   = make_order( 'ys_paynow_atm' );
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], $number );
	same( '不能再付', 'done', $place( $hook, $choose( $order ) ) );
	same( '訂單改回虛擬帳號，不會同時列出另一家的匯款帳號，過期照樣自動取消', array( 'on-hold', 'ys_paynow_atm' ), array( fresh( $order )->get_status(), fresh( $order )->get_payment_method() ) );

	title( $name . '：下單的同時，付款成功的通知來了' );
	$order   = make_order( 'ys_paynow_credit' );
	$attempt = send_onsite( $order );
	$loaded  = $choose( $order );
	YSPaynowMock::succeed( $attempt['intent'] );
	same( '通知先入帳', array( 200, 'processing' ), array( $notice( $attempt ), fresh( $order )->get_status() ) );
	same( 'WooCommerce 手上還是未付款的舊資料：不能再付', array( 'pending', 'done' ), array( $loaded->get_status(), $place( $hook, $loaded ) ) );

	title( $name . '：PayNow 說付過款，還沒有確認' );
	$order   = make_order( 'ys_paynow_credit' );
	$attempt = $refused( $order );
	same( '當下查不到，自己接著查', 503, $notice( $attempt ) );
	same( '站內付：先不要付', 'wait', $place( $hook, $choose( $order ) ) );
	$order = make_order( 'paynow-credit' );
	YSOrderLock::run( $order->get_id(), array( $gateways['paynow-credit'], 'open_payment' ) );
	same( '跳轉付款，按上一頁回來：可以改用別家', 'clear', $place( $hook, $choose( $order ) ) );
	YSRecheck::claim( $order->get_id(), attempt( $order )['key'] );
	same( '跳轉付款，PayNow 說付過款：先不要付', 'wait', $place( $hook, $choose( $order ) ) );

	title( $name . '：正在查第二筆的時候，通知說第一筆付款成功' );
	$order  = make_order( 'ys_paynow_credit' );
	$first  = $refused( $order );
	$second = send_onsite( $order );
	YSPaynowMock::intent( $second['intent'], $doing );
	YSPayPage::restart( $order->get_id() );
	$code                         = 0;
	YSPaynowMock::$before['query'] = function () use ( $notice, $first, &$code ) {
		YSPaynowMock::$before = array();
		$code                 = $notice( $first );
	};
	same( '先不要付', 'wait', $place( $hook, $choose( $order ) ) );
	same( '通知真的是在查詢的時候來的', 503, $code );

	title( $name . '：正在查第二筆的時候，第一筆的錢進來了，但是金額不對' );
	$order  = make_order( 'ys_paynow_credit' );
	$first  = $refused( $order );
	$second = send_onsite( $order );
	YSPaynowMock::intent( $second['intent'], $declined );
	YSPaynowMock::$before['query'] = function () use ( $notice, $first ) {
		YSPaynowMock::$before = array();
		YSPaynowMock::succeed( $first['intent'], array( 'amount' => 1000 ) );
		$notice( $first );
	};
	same( '不能再付', 'done', $place( $hook, $choose( $order ) ) );
	same( '訂單真的保留給店家核對', array( 'review', 'on-hold' ), array( attempt( $order, $first['key'] )['flag'], fresh( $order )->get_status() ) );

	title( $name . '：改選的還是 PayNow' );
	$order = make_order( 'ys_paynow_credit' );
	send_onsite( $order );
	$count = YSPaynowMock::count( 'query' );
	foreach ( array( 'ys_paynow_atm', 'paynow-credit' ) as $method ) {
		same( $method . '：到付款頁再確認，這裡不用問', array( 'clear', $count ), array( $place( $hook, $choose( $order, $method ) ), YSPaynowMock::count( 'query' ) ) );
	}
}

title( '已經放行、正在別家的付款頁，排程才查到先前取過號' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
age( $order, $attempt['key'], 16 * MINUTE_IN_SECONDS );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
same( '等了 15 分鐘還沒有回應：可以改用別家', 'clear', $place( 'woocommerce_checkout_order_processed', $choose( $order ) ) );
YSPaynowMock::set( 'rules', array() );
YSPaynowMock::intent( $attempt['intent'], $number );
YSRecheck::run( $order->get_id(), $attempt['key'] );
same( '付款方式不動，別家的付款才對得到訂單', array( 'on-hold', 'bacs' ), array( fresh( $order )->get_status(), fresh( $order )->get_payment_method() ) );

title( '按下付款的同時，通知說前一筆付款成功' );
$order  = make_order( 'ys_paynow_credit' );
$first  = $refused( $order );
$second = send_onsite( $order );
YSPaynowMock::intent( $second['intent'], $doing );
$third                        = step( 'prepare', $order, array( 'again' => '1' ) );
$code                         = 0;
YSPaynowMock::$before['query'] = function () use ( $notice, $first, &$code ) {
	YSPaynowMock::$before = array();
	$code                 = $notice( $first );
};
$check = step( 'check', $order, array( 'attempt' => $third['attempt'] ) );
same( '不送出第三筆', array( 503, true, YSAttempts::STATE_NEW ), array( $code, ! empty( $check['wait'] ), attempt( $order, $third['attempt'] )['state'] ) );

/** 客人打開跳轉付款頁，前面的檢查已經放行；回傳有沒有送往 PayNow 的表單、有沒有請他等、多了幾筆付款 */
$receipt = function ( $order ) use ( $gateways ) {
	$count = count( YSAttempts::all( fresh( $order ) ) );
	ob_start();
	$gateways['paynow-credit']->receipt_page( $order->get_id() );
	$page = ob_get_clean();
	return array( false !== strpos( $page, 'ys-paynow-redirect' ), false !== strpos( $page, '還在確認結果' ), count( YSAttempts::all( fresh( $order ) ) ) - $count );
};
title( '送去 PayNow 的付款頁以前，前一筆剛好有了結果' );
$order = make_order( 'paynow-credit' );
same( '平常：送出', array( true, false, 1 ), $receipt( $order ) );
YSRecheck::claim( $order->get_id(), attempt( $order )['key'] );
same( 'PayNow 說前一筆付過款：請客人等', array( false, true, 0 ), $receipt( $order ) );
$order = make_order( 'paynow-credit' );
YSOrderLock::run( $order->get_id(), array( $gateways['paynow-credit'], 'open_payment' ) );
same( '前一筆入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) ) );
same( '已經付清：不再送出', array( false, true, 0 ), $receipt( $order ) );
