<?php
// 資料庫寫入失敗（例如忙碌時互相等待而被拒絕）：WooCommerce 不會回報，外掛要自己確認有存到，沒有就不送出

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

$gateways = WC()->payment_gateways()->payment_gateways();
$open     = function ( $order ) use ( $gateways ) {
	return YSOrderLock::run( $order->get_id(), array( $gateways['paynow-credit'], 'open_payment' ) );
};

title( '跳轉付款：付款紀錄沒有存到' );
$order  = make_order( 'paynow-credit' );
$answer = broken_db(
	'/' . YSOrderMeta::ATTEMPTS . '/',
	function () use ( $open, $order ) {
		return $open( $order );
	}
);
same( '不送客人去付款', array( true, null ), array( is_wp_error( $answer ), attempt( $order ) ) );
$fields = $open( $order );
same( '重新整理就可以付', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) ) );

title( '站內付：按下付款時沒有存到' );
$order = make_order( 'ys_paynow_credit' );
$ready = step( 'prepare', $order );
$check = broken_db(
	'/' . YSOrderMeta::ATTEMPTS . '/',
	function () use ( $order, $ready ) {
		return step( 'check', $order, array( 'attempt' => $ready['attempt'] ) );
	}
);
same( '請客人重新整理，不送出', array( true, null, YSAttempts::STATE_NEW ), array( $check['reload'] ?? null, $check['ok'] ?? null, attempt( $order, $ready['attempt'] )['state'] ) );
same( '再按一次就可以', array( 'ok' => true ), step( 'check', $order, array( 'attempt' => $ready['attempt'] ) ) );

title( '入帳時訂單沒有存到' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
$status = YSOrderLock::fresh( $order->get_id() )->get_status();
$answer = broken_db(
	'/wc_orders`? |_posts`? SET .*wc-processing|_date_paid|_paid_date/s',
	function () use ( $order, $attempt ) {
		return step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
	}
);
same( '不會說已經付款', array( null, 'pending', YSAttempts::STATE_SENT ), array( $answer['go'] ?? null, fresh( $order )->get_status(), attempt( $order, $attempt['key'] )['state'] ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '下一次查詢就入帳', array( 'processing', YSAttempts::STATE_PAID ), array( fresh( $order )->get_status(), attempt( $order, $attempt['key'] )['state'] ) );

title( '入帳了，但這次付款沒有記到' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
broken_db(
	'/' . YSOrderMeta::ATTEMPTS . '/',
	function () use ( $order, $attempt ) {
		return step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
	}
);
same( '訂單已入帳', array( 'processing', YSAttempts::STATE_SENT ), array( fresh( $order )->get_status(), attempt( $order, $attempt['key'] )['state'] ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
$attempt = attempt( $order, $attempt['key'] );
same( '補記，不當成重複付款', array( YSAttempts::STATE_PAID, '', 0, 1 ), array( $attempt['state'], $attempt['flag'], notes( $order, '退掉其中一筆' ), completed( $order ) ) );

title( '退款紀錄沒有存到' );
$count  = YSPaynowMock::count( 'refund' );
$refund = function () use ( $order ) {
	return wc_create_refund(
		array(
			'order_id'       => $order->get_id(),
			'amount'         => '300',
			'refund_payment' => true,
		)
	);
};
$answer = broken_db( '/' . YSOrderMeta::REFUNDS . '/', $refund );
same( '不送出退款', array( true, $count, 0.0 ), array( is_wp_error( $answer ), YSPaynowMock::count( 'refund' ), (float) fresh( $order )->get_total_refunded() ) );
$answer = $refund();
same( '再退一次就可以', array( false, $count + 1, 300.0 ), array( is_wp_error( $answer ), YSPaynowMock::count( 'refund' ), (float) fresh( $order )->get_total_refunded() ) );
same( '有退款紀錄', 1, count( YSRefunds::all( fresh( $order ) ) ) );
