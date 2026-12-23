<?php
// 退款：兩條路線、舊外掛收的款

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

$gateways = WC()->payment_gateways()->payment_gateways();
/** 和後台按「退款」相同 */
$refund = function ( $order, $amount, $reason = '測試退款' ) {
	$result = wc_create_refund(
		array(
			'order_id'       => $order->get_id(),
			'amount'         => $amount,
			'reason'         => $reason,
			'refund_payment' => true,
		)
	);
	return is_wp_error( $result ) ? $result->get_error_message() : true;
};
$paid_onsite = function ( $method = 'ys_paynow_credit', $total = 1250 ) {
	$order   = make_order( $method, $total );
	$attempt = send_onsite( $order );
	YSPaynowMock::succeed( $attempt['intent'] );
	step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
	return $order;
};
$records = function ( $order ) {
	return array_values( wp_list_pluck( YSRefunds::all( fresh( $order ) ), 'state' ) );
};
$refunded = function ( $order ) {
	return (float) fresh( $order )->get_total_refunded();
};
YSPaynowMock::set( 'refund_status', 'success' );
YSPaynowMock::set( 'refund_reply', '' );

title( '站內付：部分退款、全額退款' );
$order = $paid_onsite();
ok( '可以退款', $gateways['ys_paynow_credit']->can_refund_order( fresh( $order ) ) );
same( '部分退款', true, $refund( $order, '250' ) );
same( '送出金額', 250, YSPaynowMock::last( 'refund' )['amount'] );
same( '已退', array( array( 'done' ), 250.0, 'processing' ), array( $records( $order ), $refunded( $order ), fresh( $order )->get_status() ) );
same( '退剩下的', true, $refund( $order, '1000' ) );
same( '全退', array( array( 'done', 'done' ), 1250.0, 'refunded' ), array( $records( $order ), $refunded( $order ), fresh( $order )->get_status() ) );

title( '站內付：小數金額不送出' );
$order = $paid_onsite();
$count = YSPaynowMock::count( 'refund' );
ok( '有說明', false !== strpos( (string) $refund( $order, '10.5' ), '整數' ) );
same( '沒送出', $count, YSPaynowMock::count( 'refund' ) );

title( '站內付：處理中' );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_status', 'processing' );
same( '收下', true, $refund( $order, '1250' ) );
$id = array_key_first( YSRefunds::all( fresh( $order ) ) );
ok( '排了追蹤', as_next_scheduled_action( YSRefunds::HOOK, array( $order->get_id(), $id, 0 ), YSRecheck::GROUP ) );
$row  = YSRefunds::all( fresh( $order ) )[ $id ];
$rows = YSPaynowMock::get( 'refunds' );
$rows[ $row['uuid'] ]['status'] = 'success';
YSPaynowMock::set( 'refunds', $rows );
YSRefunds::follow_up( $order->get_id(), $id, 0 );
same( '追到完成', array( array( 'done' ), 1 ), array( $records( $order ), notes( $order, '已完成退款 NT$1,250' ) ) );

title( '站內付：處理中最後失敗' );
$order = $paid_onsite();
$refund( $order, '1250' );
$id   = array_key_first( YSRefunds::all( fresh( $order ) ) );
$row  = YSRefunds::all( fresh( $order ) )[ $id ];
$rows = YSPaynowMock::get( 'refunds' );
$rows[ $row['uuid'] ]['status'] = 'failed';
YSPaynowMock::set( 'refunds', $rows );
$mails = mails_about( $order );
YSRefunds::follow_up( $order->get_id(), $id, 0 );
same( '通知店家', array( array( 'refused' ), $mails + 1 ), array( $records( $order ), mails_about( $order ) ) );
YSPaynowMock::set( 'refund_status', 'success' );

title( '站內付：被拒絕' );
$order = $paid_onsite();
YSPaynowMock::set( 'rules', array( 'refund' => array( 'http' => 400, 'body' => array( 'status' => 400, 'message' => '當日不可退款', 'result' => new stdClass() ) ) ) );
ok( '顯示原因', false !== strpos( (string) $refund( $order, '1250' ), '當日不可退款' ) );
same( 'WooCommerce 沒有登記退款', array( 0.0, 'processing' ), array( $refunded( $order ), fresh( $order )->get_status() ) );
YSPaynowMock::set( 'rules', array() );
same( '之後可以再退', true, $refund( $order, '1250' ) );

title( '站內付：送出後斷線' );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_reply', 'lost' );
ok( '請店家確認', false !== strpos( (string) $refund( $order, '1250' ), '沒有收到 PayNow 的回覆' ) );
same( '不知道結果', array( 'sent' ), $records( $order ) );
YSPaynowMock::set( 'refund_reply', '' );
$count = YSPaynowMock::count( 'refund' );
same( '再按一次：查到其實退了，不送第二次', array( true, $count, array( 'done' ) ), array( $refund( $order, '1250' ), YSPaynowMock::count( 'refund' ), $records( $order ) ) );

title( '站內付：斷線又查不到' );
$order = $paid_onsite();
YSPaynowMock::set( 'rules', array( 'refund' => 'down' ) );
$refund( $order, '500' );
YSPaynowMock::set( 'rules', array() );
$count = YSPaynowMock::count( 'refund' );
ok( '擋住第二次', false !== strpos( (string) $refund( $order, '500' ), '不知道有沒有成功' ) );
same( '沒有送出', $count, YSPaynowMock::count( 'refund' ) );

title( '站內付：斷線後按「向 PayNow 查詢」' );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_reply', 'lost' );
$refund( $order, '500' );
YSPaynowMock::set( 'refund_reply', '' );
$count = YSPaynowMock::count( 'refund' );
ok( '這時退別的金額先擋下', false !== strpos( (string) $refund( $order, '300' ), '還不知道有沒有成功' ) );
YSRefunds::recheck( $order->get_id() );
same( '查到有退，補登一次', array( array( 'done' ), 500.0, 1 ), array( $records( $order ), $refunded( $order ), notes( $order, '已經補登' ) ) );
same( '只送過一次', $count, YSPaynowMock::count( 'refund' ) );
YSRefunds::recheck( $order->get_id() );
same( '再查不重複補登', 500.0, $refunded( $order ) );
same( '之後可以退別的金額', array( true, 800.0 ), array( $refund( $order, '300' ), $refunded( $order ) ) );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_reply', 'lost' );
$refund( $order, '500' );
YSPaynowMock::set( 'refund_reply', '' );
wc_create_refund(
	array(
		'order_id' => $order->get_id(),
		'amount'   => '500',
	)
);
YSRefunds::recheck( $order->get_id() );
same( '店家已經自己登記過：只寫備註', array( 500.0, 1 ), array( $refunded( $order ), notes( $order, '有送到，不用再退一次' ) ) );

title( '收了兩筆：一筆待核對，一筆入帳' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::succeed( $first['intent'], array( 'amount' => 1000 ) );
same( '第一筆金額不符', 'review', YSRecheck::check( $order->get_id(), $first, 'webhook' ) );
fresh( $order )->update_status( 'pending' );
$second = send_onsite( $order );
YSPaynowMock::succeed( $second['intent'] );
$mails = mails_about( $order );
step( 'confirm', $order, array( 'attempt' => $second['key'] ) );
same( '第二筆入帳，提醒店家多收一筆', array( 'processing', 1, $mails + 1 ), array( fresh( $order )->get_status(), notes( $order, '收了兩筆錢' ), mails_about( $order ) ) );
same( '退款退到入帳的那一筆', array( true, $second['intent'] ), array( $refund( $order, '1250' ), array_values( YSRefunds::all( fresh( $order ) ) )[0]['intent'] ) );

title( '站內付虛擬帳號：要先填客人的帳戶' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '' ) );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
ok( '提醒', false !== strpos( (string) $refund( $order, '1250' ), '退款帳戶' ) );
$with_bank = fresh( $order );
$with_bank->update_meta_data( YSOrderMeta::REFUND_BANK, array( 'bank' => '007', 'branch' => '0123', 'account' => '12345678901' ) );
$with_bank->save();
same( '退款', true, $refund( $order, '1250' ) );
$sent = YSPaynowMock::last( 'refund' );
same( '帳戶', array( '007', '0123', '12345678901' ), array( $sent['bankCode'], $sent['bankBranchCode'], $sent['bankAccount'] ) );
same( '用完就刪', '', fresh( $order )->get_meta( YSOrderMeta::REFUND_BANK ) );

title( '跳轉付款退款' );
$paid_redirect = function ( $total = 1250 ) use ( $gateways ) {
	$order = make_order( 'paynow-credit', $total );
	YSOrderLock::run( $order->get_id(), array( $gateways['paynow-credit'], 'open_payment' ) );
	legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) );
	return $order;
};
$set_query = function ( $order, $text ) {
	$all                                = YSPaynowMock::get( 'legacy', array() );
	$all[ attempt( $order )['key'] ?? $order->get_order_number() ] = $text;
	YSPaynowMock::set( 'legacy', $all );
};
$order = $paid_redirect();
YSPaynowMock::set( 'legacy_refund', 'F_R011 當日交易不可退款' );
ok( '當天不能退', false !== strpos( (string) $refund( $order, '1250' ), 'R011' ) );
same( '沒有登記', 0.0, $refunded( $order ) );
YSPaynowMock::set( 'legacy_refund', 'S_OK,ABCDEF' );
same( '收下', array( true, array( 'refused', 'processing' ) ), array( $refund( $order, '1250' ), $records( $order ) ) );
$sent = YSPaynowMock::last( 'R_gp' );
same( '退款欄位', array( '2', '1', '1250', '8000001112240000001', YSPaynowMock::WEB_NO ), array( $sent['mem_type'], $sent['refundmode'], $sent['refundprice'], $sent['buysafeno'], $sent['mem_cid'] ) );
$set_query( $order, '3,1' );
$id = array_key_last( YSRefunds::all( fresh( $order ) ) );
YSRefunds::follow_up( $order->get_id(), $id, 0 );
same( '銀行還在處理', array( 'refused', 'processing' ), $records( $order ) );
$set_query( $order, '3,2' );
YSRefunds::follow_up( $order->get_id(), $id, 1 );
same( '銀行已退款', array( 'refused', 'done' ), $records( $order ) );

title( '跳轉付款退款：送出後斷線' );
$order = $paid_redirect();
YSPaynowMock::set( 'rules', array( 'R_gp' => 'down' ) );
ok( '請店家確認', false !== strpos( (string) $refund( $order, '1250' ), '沒有收到 PayNow 的回覆' ) );
YSPaynowMock::set( 'rules', array() );
$set_query( $order, '1,8000001112240000001_1111_1' );
$count = YSPaynowMock::count( 'R_gp' );
ok( '查不到時擋住', false !== strpos( (string) $refund( $order, '1250' ), '不知道有沒有成功' ) );
same( '沒有送出', $count, YSPaynowMock::count( 'R_gp' ) );
$set_query( $order, '3,0' );
same( '查到其實收下了', array( true, $count, array( 'processing' ) ), array( $refund( $order, '1250' ), YSPaynowMock::count( 'R_gp' ), $records( $order ) ) );

$order = $paid_redirect();
YSPaynowMock::set( 'rules', array( 'R_gp' => 'down' ) );
$refund( $order, '1250' );
YSPaynowMock::set( 'rules', array() );
$set_query( $order, '3,0' );
YSRefunds::recheck( $order->get_id() );
same( '按「向 PayNow 查詢」也會補登', array( array( 'processing' ), 1250.0, 'refunded' ), array( $records( $order ), $refunded( $order ), fresh( $order )->get_status() ) );

title( '跳轉付款退款：連不到 PayNow' );
$order = $paid_redirect();
YSPaynowMock::set( 'rules', array( 'GP' => 'down' ) );
ok( '沒有送出', false !== strpos( (string) $refund( $order, '1250' ), '沒有送出' ) );
YSPaynowMock::set( 'rules', array() );
same( '可以馬上再退', true, $refund( $order, '1250' ) );

title( '舊外掛收的款' );
$order = make_order( 'paynow-credit' );
$old   = fresh( $order );
$old->update_meta_data( '_paynow_tran_id', '8000001119990000001' );
$old->update_meta_data( '_paynow_tran_status', 'S' );
$old->set_transaction_id( '8000001119990000001' );
$old->set_date_paid( time() - 5 * DAY_IN_SECONDS );
$old->set_status( 'processing' );
$old->save();
ok( '可以退', $gateways['paynow-credit']->can_refund_order( fresh( $order ) ) );
same( '退款', true, $refund( $order, '1250' ) );
$sent = YSPaynowMock::last( 'R_gp' );
same( '用原本的單號', strtoupper( sha1( YSPaynowMock::WEB_NO . $order->get_order_number() . '1250' . YSPaynowMock::PASSWORD ) ), $sent['passcode'] );
same( '交易編號', '8000001119990000001', $sent['buysafeno'] );

title( '沒有 PayNow 付款的訂單' );
$order = make_order( 'paynow-credit' );
same( '不能從這裡退', false, $gateways['paynow-credit']->can_refund_order( fresh( $order ) ) );
