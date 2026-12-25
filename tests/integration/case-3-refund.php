<?php
// 退款：兩條路線、舊外掛收的款

use yangsheep\paynow\payment\admin\YSOrderMetaBox;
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
/** 把退款紀錄當作一段時間以前送出的 */
$age = function ( $order, $seconds = YSRefunds::ANSWER_AFTER ) {
	$order = fresh( $order );
	$list  = YSRefunds::all( $order );
	foreach ( array_keys( $list ) as $id ) {
		$list[ $id ]['time'] -= $seconds;
	}
	$order->update_meta_data( YSOrderMeta::REFUNDS, $list );
	$order->save();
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
$id = (string) array_key_first( YSRefunds::all( fresh( $order ) ) );
ok( '排了追蹤', as_next_scheduled_action( YSRefunds::HOOK, array( $order->get_id(), $id, 0 ), YSRecheck::GROUP ) );
$row  = YSRefunds::all( fresh( $order ) )[ $id ];
$rows = YSPaynowMock::get( 'refunds' );
$rows[ $row['uuid'] ]['status'] = 'success';
YSPaynowMock::set( 'refunds', $rows );
$next = other_plugin_breaks(
	function () use ( $order, $id ) {
		return tick( YSRefunds::HOOK, $order, $id );
	},
	'woocommerce_before_order_object_save'
);
same( '查到一半網站當掉：下一次照樣查', array( 0, 'failed', 1 ), array( $next[0], $next[2], on_plan( YSRefunds::HOOK, array( $order->get_id(), $id, 1 ) ) ) );
tick( YSRefunds::HOOK, $order, $id );
same( '追到完成', array( array( 'done' ), 1 ), array( $records( $order ), notes( $order, '已完成退款 NT$1,250' ) ) );

title( '站內付：退款編號剛好全是數字' );
// 編號是隨機的，偶爾會全是數字；PHP 會把這種陣列鍵變成數字。
$order  = $paid_onsite();
$refund( $order, '1250' );
$saved  = fresh( $order );
$record = array( 'id' => '4086991733' ) + current( YSRefunds::all( $saved ) );
$saved->update_meta_data( YSOrderMeta::REFUNDS, array( $record['id'] => $record ) );
$saved->save();
$rows = YSPaynowMock::get( 'refunds' );
$rows[ $record['uuid'] ]['status'] = 'success';
YSPaynowMock::set( 'refunds', $rows );
YSRefunds::follow_up( $order->get_id(), $record['id'], 0 );
same( '照樣追到完成', array( array( 'done' ), 1 ), array( $records( $order ), notes( $order, '已完成退款 NT$1,250' ) ) );

title( '站內付：處理中最後失敗' );
$order = $paid_onsite();
$refund( $order, '1250' );
$id   = (string) array_key_first( YSRefunds::all( fresh( $order ) ) );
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
ok( '再按一次退款：先請店家查詢', false !== strpos( (string) $refund( $order, '1250' ), '還沒有確定結果' ) );
YSRefunds::recheck( $order->get_id() );
same( '查到其實退了：補登，沒有送第二次', array( $count, array( 'done' ), 1250.0, 'refunded' ), array( YSPaynowMock::count( 'refund' ), $records( $order ), $refunded( $order ), fresh( $order )->get_status() ) );

title( '站內付：斷線又查不到' );
$order = $paid_onsite();
YSPaynowMock::set( 'rules', array( 'refund' => 'down' ) );
$refund( $order, '500' );
YSPaynowMock::set( 'rules', array() );
$count = YSPaynowMock::count( 'refund' );
YSRefunds::recheck( $order->get_id() );
ok( '擋住第二次', false !== strpos( (string) $refund( $order, '500' ), '還沒有確定結果' ) );
same( '沒有送出，也不當成沒退', array( $count, array( 'sent' ), 0.0 ), array( YSPaynowMock::count( 'refund' ), $records( $order ), $refunded( $order ) ) );

title( '站內付：斷線後按「向 PayNow 查詢」' );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_reply', 'lost' );
$refund( $order, '500' );
YSPaynowMock::set( 'refund_reply', '' );
$count = YSPaynowMock::count( 'refund' );
ok( '這時退別的金額先擋下', false !== strpos( (string) $refund( $order, '300' ), '還沒有確定結果' ) );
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
$age( $order );
YSRefunds::recheck( $order->get_id() );
same( '店家已經自己登記過：只寫備註', array( 500.0, 1 ), array( $refunded( $order ), notes( $order, '有送到，不用再退一次' ) ) );

title( '查到有退，但 WooCommerce 沒有登記成功' );
$lose = function ( $order, $amount ) use ( $refund ) {
	YSPaynowMock::set( 'refund_reply', 'lost' );
	$refund( $order, $amount );
	YSPaynowMock::set( 'refund_reply', '' );
};
$fail = function () {
	throw new Exception( '測試：不能登記' );
};
$order = $paid_onsite();
$lose( $order, '500' );
add_action( 'woocommerce_create_refund', $fail );
YSRefunds::recheck( $order->get_id() );
remove_action( 'woocommerce_create_refund', $fail );
same( '告訴店家怎麼補登', array( array( 'done' ), 0.0, 1 ), array( $records( $order ), $refunded( $order ), notes( $order, '沒有登記成功' ) ) );
ob_start();
YSOrderMetaBox::render( fresh( $order ) );
ok( '訂單區塊有提醒', false !== strpos( ob_get_clean(), '還沒有登記' ) );
$count = YSPaynowMock::count( 'refund' );
$block = '還沒有確定結果';
same( '再退同樣或別的金額都先擋下，不會退兩次', array( true, true, $count ), array( false !== strpos( (string) $refund( $order, '500' ), $block ), false !== strpos( (string) $refund( $order, '300' ), $block ), YSPaynowMock::count( 'refund' ) ) );
YSRefunds::recheck( $order->get_id() );
same( '再按一次查詢就補上', array( 500.0, 1, $count ), array( $refunded( $order ), notes( $order, '已經補登' ), YSPaynowMock::count( 'refund' ) ) );
same( '之後可以退別的金額', array( true, 800.0 ), array( $refund( $order, '300' ), $refunded( $order ) ) );

title( '訂單上另外有不經 PayNow 的退款' );
$by_hand = function ( $order, $amount ) {
	return wc_create_refund(
		array(
			'order_id' => $order->get_id(),
			'amount'   => $amount,
		)
	);
};
$order = $paid_onsite();
$by_hand( $order, '300' );
$lose( $order, '300' );
YSRefunds::recheck( $order->get_id() );
same( '先前退過同樣的金額：照樣補登這一筆', array( 600.0, 1 ), array( $refunded( $order ), notes( $order, '已經補登' ) ) );
YSRefunds::recheck( $order->get_id() );
same( '再查不重複補登', 600.0, $refunded( $order ) );
$order = $paid_onsite();
$lose( $order, '300' );
$by_hand( $order, '500' );
YSRefunds::recheck( $order->get_id() );
same( '等結果時又退了別的金額：照樣補登', 800.0, $refunded( $order ) );
$order = $paid_onsite();
$lose( $order, '1000' );
$by_hand( $order, '500' );
YSRefunds::recheck( $order->get_id() );
same( '剩下的金額不夠補登：請店家核對', array( 500.0, 1 ), array( $refunded( $order ), notes( $order, '請核對總共退了多少' ) ) );
same( '不再擋住之後的退款', true, $refund( $order, '100' ) );

title( '退款逾時，WooCommerce 還沒刪掉那筆退款紀錄時，別人先查到有退' );
$order = $paid_onsite();
$lose( $order, '300' );
$doomed = $by_hand( $order, '300' ); // 當作正要被刪掉的那一筆
YSRefunds::recheck( $order->get_id() );
$doomed->delete( true );
$count = YSPaynowMock::count( 'refund' );
same( '不會當成已經登記，仍然擋住下一筆', array( array( 'done' ), true, $count ), array( $records( $order ), false !== strpos( (string) $refund( $order, '300' ), $block ), YSPaynowMock::count( 'refund' ) ) );
YSRefunds::recheck( $order->get_id() );
same( '刪掉之後再查：補登', array( 300.0, 1 ), array( $refunded( $order ), notes( $order, '已經補登' ) ) );

title( '店家到 PayNow 後台看過，自己回答有沒有退' );
/** 不知道結果的那一筆；當作已經送出一段時間 */
$open = function ( $order, $seconds = YSRefunds::ANSWER_AFTER ) use ( $age ) {
	$age( $order, $seconds );
	return YSRefunds::unresolved( fresh( $order ) )['id'];
};
/** 退款送出後斷線，PayNow 也沒有收到 */
$miss = function ( $order, $amount ) use ( $refund ) {
	YSPaynowMock::set( 'rules', array( 'refund' => 'down' ) );
	$refund( $order, $amount );
	YSPaynowMock::set( 'rules', array() );
};
/** 訂單區塊上有沒有這幾段文字 */
$box = function ( $order, ...$texts ) {
	ob_start();
	YSOrderMetaBox::render( fresh( $order ) );
	$html = ob_get_clean();
	return array_map(
		function ( $text ) use ( $html ) {
			return false !== strpos( $html, $text );
		},
		$texts
	);
};
$order = $paid_onsite();
$lose( $order, '300' );
$id = $open( $order, 0 );
same( '剛送出：可能還在等回應，先不給按鈕', array( true, false, false ), $box( $order, '過三分鐘', 'PayNow 已經退款', 'PayNow 沒有退款' ) );
YSRefunds::settle( $order->get_id(), $id, false );
same( '剛送出：不接受回答', array( 'sent' ), $records( $order ) );
$open( $order );
same( '之後有兩個按鈕，指明是哪一筆', array( true, true, true ), $box( $order, 'PayNow 已經退款', 'PayNow 沒有退款', 'refund=' . $id ) );
YSRefunds::settle( $order->get_id(), $id, true );
same( '有退：補登', array( array( 'done' ), 300.0, 1 ), array( $records( $order ), $refunded( $order ), notes( $order, '確認 PayNow 已經退款 NT$300' ) ) );
$miss( $order, '300' );
YSRefunds::recheck( $order->get_id() );
same( '下一筆同金額：前一筆的紀錄不能當成答案', array( 'done', 'sent' ), $records( $order ) );
YSRefunds::settle( $order->get_id(), $open( $order ), false );
same( '沒有退：可以再退', array( array( 'done', 'refused' ), 300.0, true ), array( $records( $order ), $refunded( $order ), $refund( $order, '300' ) ) );

title( '從舊的分頁回答，或查到結果之後才回答' );
$order = $paid_onsite();
$miss( $order, '300' );
$id = $open( $order );
YSRefunds::settle( $order->get_id(), $id, false );
$miss( $order, '200' );
$open( $order );
YSRefunds::settle( $order->get_id(), $id, false );
$count = YSPaynowMock::count( 'refund' );
same( '舊分頁的回答不會算到下一筆，仍然擋住', array( array( 'refused', 'sent' ), true, $count ), array( $records( $order ), false !== strpos( (string) $refund( $order, '200' ), $block ), YSPaynowMock::count( 'refund' ) ) );
$order = $paid_onsite();
$lose( $order, '300' );
$id = $open( $order );
YSRefunds::recheck( $order->get_id() );
YSRefunds::settle( $order->get_id(), $id, false );
same( '已經查到有退：不會改成沒有退', array( array( 'done' ), 300.0, 0 ), array( $records( $order ), $refunded( $order ), notes( $order, '確認 PayNow 沒有退款' ) ) );
YSRefunds::settle( $order->get_id(), $id, true );
same( '重複回答有退：不再登記', array( array( 'done' ), 300.0 ), array( $records( $order ), $refunded( $order ) ) );
$order = $paid_onsite();
$rows  = YSPaynowMock::get( 'refunds', array() );
$rows['rf_oldfailed'] = array( 'uuid' => 'rf_oldfailed', 'paymentIntentId' => attempt( $order )['intent'], 'amount' => 300, 'status' => 'failed' );
YSPaynowMock::set( 'refunds', $rows );
$miss( $order, '300' );
$id = $open( $order );
YSPaynowMock::$before['refund_list'] = function () use ( $order, $id ) {
	unset( YSPaynowMock::$before['refund_list'] );
	YSRefunds::settle( $order->get_id(), $id, true );
};
YSRefunds::recheck( $order->get_id() );
same( '查詢還沒回來時，別人先回答有退：不會被改成沒有退', array( array( 'done' ), 300.0 ), array( $records( $order ), $refunded( $order ) ) );

title( '兩個人同時查同一筆處理中的退款' );
$order = $paid_onsite();
YSPaynowMock::set( 'refund_status', 'processing' );
$refund( $order, '300' );
YSPaynowMock::set( 'refund_status', 'success' );
$id   = (string) array_key_first( YSRefunds::all( fresh( $order ) ) );
$rows = YSPaynowMock::get( 'refunds' );
$rows[ YSRefunds::all( fresh( $order ) )[ $id ]['uuid'] ]['status'] = 'success';
YSPaynowMock::set( 'refunds', $rows );
YSPaynowMock::$before['refund_query'] = function () use ( $order ) {
	unset( YSPaynowMock::$before['refund_query'] );
	YSRefunds::recheck( $order->get_id() );
};
YSRefunds::recheck( $order->get_id() );
same( '只寫一次備註', array( array( 'done' ), 1 ), array( $records( $order ), notes( $order, '已完成退款 NT$300' ) ) );

title( '已付款訂單按「向 PayNow 查詢」' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'amount' => 1250 ) ) );
step( 'confirm', $order, array( 'attempt' => $first['key'], 'ended' => 'sure' ) );
$second = send_onsite( $order );
YSPaynowMock::succeed( $second['intent'] );
step( 'confirm', $order, array( 'attempt' => $second['key'] ) );
same( '沒有新的結果', 'none', YSOrderMetaBox::look_up( fresh( $order ) ) );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
same( '連不到 PayNow：不說沒有需要更新', 'unknown', YSOrderMetaBox::look_up( fresh( $order ) ) );
YSPaynowMock::set( 'rules', array() );
$lose( $order, '300' );
YSPaynowMock::set( 'rules', array( 'refund_list' => 'down' ) );
same( '查不到退款結果：說明不知道', 'unknown', YSOrderMetaBox::look_up( fresh( $order ) ) );
YSPaynowMock::set( 'rules', array() );
same( '之前刷卡失敗過，仍然說明退款有更新', array( 'refund', 300.0 ), array( YSOrderMetaBox::look_up( fresh( $order ) ), $refunded( $order ) ) );

title( '退款列表裡有以前沒退成的同金額紀錄' );
$add_row = function ( $order, $status ) {
	$rows          = YSPaynowMock::get( 'refunds', array() );
	$uuid          = 'rf_old' . bin2hex( random_bytes( 4 ) );
	$rows[ $uuid ] = array( 'uuid' => $uuid, 'paymentIntentId' => attempt( $order )['intent'], 'amount' => 500, 'status' => $status );
	YSPaynowMock::set( 'refunds', $rows );
};
$order = $paid_onsite();
$add_row( $order, 'failed' );
$lose( $order, '500' );
YSRefunds::recheck( $order->get_id() );
same( '以有收下的那一筆為準', array( array( 'done' ), 500.0 ), array( $records( $order ), $refunded( $order ) ) );
$order = $paid_onsite();
$add_row( $order, 'failed' );
YSPaynowMock::set( 'rules', array( 'refund' => 'down' ) );
$refund( $order, '500' );
YSPaynowMock::set( 'rules', array() );
YSRefunds::recheck( $order->get_id() );
same( '只有一筆沒退成的：可以再退', array( array( 'refused' ), true ), array( $records( $order ), $refund( $order, '500' ) ) );
$order = $paid_onsite();
YSPaynowMock::set( 'rules', array( 'refund' => array( 'http' => 400, 'body' => array( 'status' => 400, 'message' => '餘額不足', 'result' => new stdClass() ) ) ) );
$refund( $order, '500' );
$add_row( $order, 'failed' );
YSPaynowMock::set( 'rules', array( 'refund' => 'down' ) );
$refund( $order, '500' );
YSPaynowMock::set( 'rules', array() );
YSRefunds::recheck( $order->get_id() );
same( '分不清是哪一筆：維持不知道', array( 'refused', 'sent' ), $records( $order ) );

title( '站內付：PayNow 只給拒絕代碼' );
YSPaynowMock::set( 'refund_status', 'rejected' );
$order = $paid_onsite();
same( '沒有給原因：照實說', 'PayNow 沒有退款：PayNow 沒有說明原因', $refund( $order, '1250' ) );
YSPaynowMock::set( 'refund_reason', '退款失敗：R011' );
$order = $paid_onsite();
$said  = (string) $refund( $order, '1250' );
same( '換成店家看得懂的話，保留代碼', array( true, true ), array( false !== strpos( $said, '當天不能退' ), false !== strpos( $said, 'R011' ) ) );
YSPaynowMock::set( 'refund_reason', '退款失敗：R037' );
$order = $paid_onsite();
same( '撥款超過 180 天：錢會退，要多等幾天', array( true, array( 'processing' ), 1250.0, 1 ), array( $refund( $order, '1250' ), $records( $order ), $refunded( $order ), notes( $order, '工作天' ) ) );
YSRefunds::follow_up( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ), 0 );
same( '再查還是同一個代碼：繼續等，不說沒退成', array( array( 'processing' ), 0 ), array( $records( $order ), notes( $order, '沒有退成功' ) ) );
$rows = array_map(
	function ( $row ) {
		return array( 'rejectReason' => '' ) + $row;
	},
	YSPaynowMock::get( 'refunds' )
);
YSPaynowMock::set( 'refunds', $rows );
YSRefunds::follow_up( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ), 1 );
same( '再查只說拒絕、沒有原因：繼續等，不請店家再退一次', array( array( 'processing' ), 0 ), array( $records( $order ), notes( $order, '沒有退成功' ) ) );
YSPaynowMock::set( 'refund_reason', '退款失敗：R017' );
$whole = '取消了整筆';
$order = $paid_onsite();
$mails = mails_with( $whole );
$lose( $order, '300' );
YSRefunds::recheck( $order->get_id() );
same( '斷線後才查到整筆被取消：補登，並寄信告訴店家剩下的也會退', array( array( 'processing' ), 300.0, 1, $mails + 1 ), array( $records( $order ), $refunded( $order ), notes( $order, $whole ), mails_with( $whole ) ) );
YSPaynowMock::set( 'refund_reason', '' );
YSPaynowMock::set( 'refund_status', 'success' );
$order = $paid_onsite();
YSPaynowMock::set( 'rules', array( 'refund' => array( 'http' => 400, 'body' => array( 'status' => 400, 'message' => 'Bad Request', 'result' => array( 'rejectReason' => '退款失敗：R037' ) ) ) ) );
same( '代碼放在 HTTP 400 的內容裡，也一樣', array( true, array( 'processing' ), 1250.0 ), array( $refund( $order, '1250' ), $records( $order ), $refunded( $order ) ) );
YSPaynowMock::set( 'rules', array() );

title( '站內付：店家已經在 PayNow 後台退過，WooCommerce 還沒有登記' );
$elsewhere = '用「手動退款」登記';
$order     = $paid_onsite();
$add_row( $order, 'success' );
$count = YSPaynowMock::count( 'refund' );
$said  = (string) $refund( $order, '500' );
same( '不送出，說明怎麼做', array( true, $count, 0.0, array() ), array( false !== strpos( $said, $elsewhere ), YSPaynowMock::count( 'refund' ), $refunded( $order ), $records( $order ) ) );
ok( '全額登記後不能再按，所以也說明還沒退的要到 PayNow 後台退', false !== strpos( $said, '還沒退的，請直接在 PayNow 後台退' ) );
$by_hand( $order, '500' );
same( '登記之後還可以再退', array( true, 800.0 ), array( $refund( $order, '300' ), $refunded( $order ) ) );
$order = $paid_onsite();
$add_row( $order, 'success' );
// 這四筆加起來是 500，直接用浮點數加會變成 499.99…。
foreach ( array( '181.42', '76.63', '195.92', '46.03' ) as $part ) {
	$by_hand( $order, $part );
}
same( '分成幾筆、有小數的登記也算', true, $refund( $order, '300' ) );
$order = $paid_onsite();
$add_row( $order, 'success' );
YSPaynowMock::set( 'rules', array( 'refund_list' => 'down' ) );
same( '查不到退款列表：照常送出', true, $refund( $order, '500' ) );
YSPaynowMock::set( 'rules', array() );
$order = $paid_onsite();
$refund( $order, '500' );
same( '別的外掛先退款、之後才登記：不會誤認', true, $gateways['ys_paynow_credit']->process_refund( $order->get_id(), 300, '' ) );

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
YSPaynowMock::set( 'refund_status', 'rejected' );
YSPaynowMock::set( 'refund_reason', '退款失敗：R014' );
same( '帳戶填錯：說明要改哪裡，填過的還在', array( true, '12345678901' ), array( false !== strpos( (string) $refund( $order, '1250' ), '退款帳戶不對' ), fresh( $order )->get_meta( YSOrderMeta::REFUND_BANK )['account'] ) );
YSPaynowMock::set( 'refund_reason', '' );
YSPaynowMock::set( 'refund_status', 'success' );
same( '退款', true, $refund( $order, '1250' ) );
$sent = YSPaynowMock::last( 'refund' );
same( '帳戶', array( '007', '0123', '12345678901' ), array( $sent['bankCode'], $sent['bankBranchCode'], $sent['bankAccount'] ) );
same( '用完就刪', '', fresh( $order )->get_meta( YSOrderMeta::REFUND_BANK ) );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '' ) );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
same( '填錯：WooCommerce 的提示和 PayNow 區塊都說明原因', array( true, true, true ), save_bank( $order, array( 'bank' => '7', 'branch' => '0015', 'account' => '123456789012' ), '銀行代碼要 3 碼' ) );
same( '沒有存', '', fresh( $order )->get_meta( YSOrderMeta::REFUND_BANK ) );
same( '原本沒有帳戶：不說還是原來的', array( false, false, false ), save_bank( $order, array( 'bank' => '7', 'branch' => '0015', 'account' => '123456789012' ), '原來填的帳戶' ) );
same( '填對：不再說沒有儲存', array( false, false, false ), save_bank( $order, array( 'bank' => '007', 'branch' => '0015', 'account' => '1234-5678-9012' ), '沒有儲存' ) );
same( '存好了', array( 'bank' => '007', 'branch' => '0015', 'account' => '123456789012' ), fresh( $order )->get_meta( YSOrderMeta::REFUND_BANK ) );
same( '改填時填錯：說明目前還是原來的帳戶', array( false, true, true ), save_bank( $order, array( 'bank' => '007', 'branch' => '0015', 'account' => '1234' ), '目前還是原來填的帳戶' ) );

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
$id = (string) array_key_last( YSRefunds::all( fresh( $order ) ) );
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
YSRefunds::recheck( $order->get_id() );
ok( '查不到時擋住', false !== strpos( (string) $refund( $order, '1250' ), '還沒有確定結果' ) );
same( '沒有送出，也不當成沒退', array( $count, array( 'sent' ) ), array( YSPaynowMock::count( 'R_gp' ), $records( $order ) ) );
$set_query( $order, '3,0' );
YSRefunds::recheck( $order->get_id() );
same( '查到其實收下了：補登', array( $count, array( 'processing' ), 1250.0, 'refunded' ), array( YSPaynowMock::count( 'R_gp' ), $records( $order ), $refunded( $order ), fresh( $order )->get_status() ) );

title( '跳轉付款退款：退過一筆之後，下一筆送出後斷線' );
$order = $paid_redirect();
$refund( $order, '500' );
YSPaynowMock::set( 'rules', array( 'R_gp' => 'down' ) );
$refund( $order, '300' );
YSPaynowMock::set( 'rules', array() );
$set_query( $order, '3,0' );
YSRefunds::recheck( $order->get_id() );
same( '分不出是哪一筆：維持不知道', array( array( 'processing', 'sent' ), 500.0 ), array( $records( $order ), $refunded( $order ) ) );
YSRefunds::settle( $order->get_id(), $open( $order ), true );
same( '店家回答有退：補登', array( array( 'processing', 'done' ), 800.0 ), array( $records( $order ), $refunded( $order ) ) );

title( '跳轉付款退款：連不到 PayNow' );
$order = $paid_redirect();
YSPaynowMock::set( 'rules', array( 'GP' => 'down' ) );
ok( '沒有送出', false !== strpos( (string) $refund( $order, '1250' ), '沒有送出' ) );
YSPaynowMock::set( 'rules', array() );
same( '可以馬上再退', true, $refund( $order, '1250' ) );

title( '跳轉付款退款：列在錯誤代碼裡，但錢會退' );
YSPaynowMock::set( 'legacy_refund', 'F_R037' );
$order = $paid_redirect();
same( '撥款超過 180 天：要多等幾天', array( true, array( 'processing' ), 1250.0, 1 ), array( $refund( $order, '1250' ), $records( $order ), $refunded( $order ), notes( $order, '工作天' ) ) );
$set_query( $order, '3,2' );
YSRefunds::follow_up( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ), 0 );
same( '之後追到完成', array( 'done' ), $records( $order ) );
YSPaynowMock::set( 'legacy_refund', 'F_R017' );
$whole = '取消了整筆';
$order = $paid_redirect();
$mails = mails_with( $whole );
same( '整筆取消、退全額：照樣登記，不用另外處理', array( true, 1250.0, 1, $mails ), array( $refund( $order, '1250' ), $refunded( $order ), notes( $order, $whole ), mails_with( $whole ) ) );
$order = $paid_redirect();
same( '整筆取消、只退一部分：寄信告訴店家', array( true, 300.0, 1, $mails + 1 ), array( $refund( $order, '300' ), $refunded( $order ), notes( $order, $whole ), mails_with( $whole ) ) );
YSPaynowMock::set( 'legacy_refund', 'S_R017,ABCDEF' );
$order = $paid_redirect();
$mails = mails_with( $whole );
same( '代碼寫在收下的回應裡，也一樣', array( true, 300.0, 1, $mails + 1 ), array( $refund( $order, '300' ), $refunded( $order ), notes( $order, $whole ), mails_with( $whole ) ) );
YSPaynowMock::set( 'legacy_refund', 'F_R017' );
$no_mail = function ( $pre, $mail ) {
	if ( false !== strpos( $mail['subject'], '需要核對' ) ) {
		throw new Exception( '測試：寄信的外掛出錯' );
	}
	return $pre;
};
$order   = $paid_redirect();
add_filter( 'pre_wp_mail', $no_mail, 0, 2 );
same( '信寄不出去：退款照樣登記，備註也在', array( true, 300.0, 1 ), array( $refund( $order, '300' ), $refunded( $order ), notes( $order, $whole ) ) );
remove_filter( 'pre_wp_mail', $no_mail, 0 );

title( '跳轉付款退款：PayNow 系統出錯' );
YSPaynowMock::set( 'legacy_refund', 'F_R000' );
$order = $paid_redirect();
$said  = (string) $refund( $order, '1250' );
same( '不知道有沒有退，請先不要再退', array( true, true, array( 'sent' ), 0.0 ), array( false !== strpos( $said, '系統出錯' ), false !== strpos( $said, '先不要再退一次' ), $records( $order ), $refunded( $order ) ) );
YSPaynowMock::set( 'legacy_refund', 'S_OK,ABCDEF' );
ok( '下一次先擋住', false !== strpos( (string) $refund( $order, '1250' ), '還沒有確定結果' ) );

title( '跳轉付款：店家已經在 PayNow 後台退過，WooCommerce 還沒有登記' );
$order = $paid_redirect();
$set_query( $order, '3,2' );
$count = YSPaynowMock::count( 'R_gp' );
same( '不送出，說明怎麼做', array( true, $count, 0.0 ), array( false !== strpos( (string) $refund( $order, '500' ), $elsewhere ), YSPaynowMock::count( 'R_gp' ), $refunded( $order ) ) );
$by_hand( $order, '300' );
same( '登記之後還可以再退', array( true, $count + 1 ), array( $refund( $order, '500' ), YSPaynowMock::count( 'R_gp' ) ) );
same( '從這裡退過之後，照樣可以再退', true, $refund( $order, '100' ) );
$order = $paid_redirect();
YSPaynowMock::set( 'rules', array( 'PQS_gp' => 'down' ) );
same( '查不到狀態：照常送出', true, $refund( $order, '500' ) );
YSPaynowMock::set( 'rules', array() );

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
same( '提醒以前在 PayNow 後台退過的要先登記；自己收的款不用', array( array( true ), array( false ) ), array( $box( $order, '舊外掛收的' ), $box( $paid_redirect(), '舊外掛收的' ) ) );
$set_query( $order, '3,2' );
ok( '以前在 PayNow 後台退過、沒有登記的：不送出', false !== strpos( (string) $refund( $order, '500' ), $elsewhere ) );
$set_query( $order, '1,8000001119990000001_1111_1' );
same( '退款', true, $refund( $order, '1250' ) );
$sent = YSPaynowMock::last( 'R_gp' );
same( '登記過退款之後，不再提醒', array( false ), $box( $order, '舊外掛收的' ) );
same( '用原本的單號', strtoupper( sha1( YSPaynowMock::WEB_NO . $order->get_order_number() . '1250' . YSPaynowMock::PASSWORD ) ), $sent['passcode'] );
same( '交易編號', '8000001119990000001', $sent['buysafeno'] );

title( 'PayNow 退款之後別的外掛出錯，WooCommerce 刪掉剛登記的退款' );
foreach ( array( 'ys_paynow_credit' => 'refund', 'paynow-credit' => 'R_gp' ) as $method => $op ) {
	$order = 'refund' === $op ? $paid_onsite() : $paid_redirect();
	add_action( 'woocommerce_order_refunded', $fail );
	$refund( $order, '500' );
	remove_action( 'woocommerce_order_refunded', $fail );
	$count = YSPaynowMock::count( $op );
	same( $method . '：訂單上沒有退款', array( 0.0, 1 ), array( $refunded( $order ), notes( $order, 'NT$500' ) ) );
	YSRefunds::check_booked( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ) ); // 請求結束時執行
	same( $method . '：訂單區塊有提醒', array( true ), $box( $order, '還沒有登記' ) );
	same( $method . '：再退一次先擋下', array( true, $count ), array( false !== strpos( (string) $refund( $order, '500' ), $block ), YSPaynowMock::count( $op ) ) );
	YSRefunds::recheck( $order->get_id() );
	same( $method . '：按查詢就補上，之後可以再退', array( 500.0, true, 800.0 ), array( $refunded( $order ), $refund( $order, '300' ), $refunded( $order ) ) );
}
$order = $paid_onsite();
$refund( $order, '500' );
YSRefunds::check_booked( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ) );
same( '正常登記的不受影響', array( array( false ), true ), array( $box( $order, '還沒有登記' ), $refund( $order, '300' ) ) );
$order        = $paid_onsite();
$count_before = YSPaynowMock::count( 'refund' );
add_action( 'woocommerce_order_refunded', $fail );
$refund( $order, '1250' );
YSRefunds::check_booked( $order->get_id(), (string) array_key_first( YSRefunds::all( fresh( $order ) ) ) );
YSRefunds::recheck( $order->get_id() );
remove_action( 'woocommerce_order_refunded', $fail );
same( '補登時還是出錯：維持還沒登記，說明怎麼補、是什麼出錯', array( array( true ), 1, 1, 0 ), array( $box( $order, '還沒有登記' ), notes( $order, '沒有登記成功' ), notes( $order, '測試：不能登記' ), notes( $order, '金額不夠' ) ) );
YSRefunds::recheck( $order->get_id() );
same( '那個外掛修好之後，再按一次就補上', array( array( false ), 1, 1 ), array( $box( $order, '還沒有登記' ), notes( $order, '已經補登' ), YSPaynowMock::count( 'refund' ) - $count_before ) );

$waiting = function () {
	return count( $GLOBALS['wp_filter']['shutdown']->callbacks[10] ?? array() );
};
YSPaynowMock::set( 'refund_status', 'processing' );
$order  = $paid_onsite();
$hooked = $waiting();
add_filter( 'pre_as_schedule_single_action', $fail );
$refund( $order, '500' );
remove_filter( 'pre_as_schedule_single_action', $fail );
same( '排程時出錯，也會在請求結束前確認', array( array( 'processing' ), 1 ), array( $records( $order ), $waiting() - $hooked ) );

title( '之前版本留下的退款紀錄，沒有記代碼' );
$order = $paid_onsite();
$refund( $order, '500' );
$saved = fresh( $order );
$list  = YSRefunds::all( $saved );
$id    = (string) array_key_first( $list );
unset( $list[ $id ]['code'] );
$list[ $id ]['booked'] = false;
$list[ $id ]['time']  -= YSRefunds::ANSWER_AFTER;
$saved->update_meta_data( YSOrderMeta::REFUNDS, $list );
$saved->save();
$rows = YSPaynowMock::get( 'refunds' );
$rows[ $list[ $id ]['uuid'] ]['status'] = 'success';
YSPaynowMock::set( 'refunds', $rows );
YSRefunds::recheck( $order->get_id() );
same( '照樣查到完成、補上登記', array( array( 'done' ), 1 ), array( $records( $order ), notes( $order, '確定有送到' ) ) );
YSPaynowMock::set( 'refund_status', 'success' );

title( '兩個人同時按同一筆退款' );
$memory = new ReflectionProperty( YSRefunds::class, 'before' );
if ( PHP_VERSION_ID < 80100 ) {
	$memory->setAccessible( true );
}
foreach ( array( '站內付' => 'refund', '跳轉' => 'R_gp' ) as $route => $op ) {
	$order = 'refund' === $op ? $paid_onsite() : $paid_redirect();
	$count = YSPaynowMock::count( $op );
	$first = null;
	$other = function ( $new ) use ( &$other, &$first, $refund, $order, $memory ) {
		if ( ! $new->get_id() ) {
			remove_action( 'woocommerce_before_order_refund_object_save', $other, 20 );
			$mine  = $memory->getValue();
			$first = $refund( $order, '300' );
			$memory->setValue( null, $mine ); // 真的是兩個人時，各自的請求各記各的
		}
	};
	add_action( 'woocommerce_before_order_refund_object_save', $other, 20 ); // 後按的人已經通過 WooCommerce 的檢查，先按的人剛好退完
	$second = $refund( $order, '300' );
	same( $route . '：先按的退出去，後按的請他重新整理', array( true, true ), array( $first, false !== strpos( (string) $second, '重新整理' ) ) );
	same( $route . '：只送一次、只登記一筆', array( $count + 1, 300.0, 1 ), array( YSPaynowMock::count( $op ), $refunded( $order ), count( $records( $order ) ) ) );
	same( $route . '：重新整理後要再退，照樣可以', array( true, $count + 2, 600.0 ), array( $refund( $order, '300' ), YSPaynowMock::count( $op ), $refunded( $order ) ) );
}

title( '沒有 PayNow 付款的訂單' );
$order = make_order( 'paynow-credit' );
same( '不能從這裡退', false, $gateways['paynow-credit']->can_refund_order( fresh( $order ) ) );
