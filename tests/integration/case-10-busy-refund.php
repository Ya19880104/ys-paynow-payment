<?php
// PayNow 收下退款的當下，別人正在處理同一張訂單（等 15 秒）

use yangsheep\paynow\payment\handlers\YSRefunds;

title( 'PayNow 收下退款時，訂單剛好被別人占住' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
$other                          = null;
YSPaynowMock::$before['refund'] = function () use ( $order, &$other ) {
	$other = hold_lock( $order );
};
$press = function () use ( $order ) {
	$done = wc_create_refund(
		array(
			'order_id'       => $order->get_id(),
			'amount'         => '500',
			'refund_payment' => true,
		)
	);
	return is_wp_error( $done ) ? $done->get_error_message() : true;
};
ok( '請店家按查詢', false !== strpos( (string) $press(), '還沒有記錄結果' ) );
$other->close();
YSPaynowMock::$before = array();
ok( '再退一次先擋下', false !== strpos( (string) $press(), '還沒有確定結果' ) );
YSRefunds::recheck( $order->get_id() );
same( '查詢後補登，只送過一次', array( 500.0, 1 ), array( (float) fresh( $order )->get_total_refunded(), YSPaynowMock::count( 'refund' ) ) );
