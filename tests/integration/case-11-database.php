<?php
// 資料庫寫入失敗（例如忙碌時互相等待而被拒絕）：WooCommerce 不會回報，外掛要自己確認有存到，沒有就不送出

use yangsheep\paynow\payment\admin\YSOrderMetaBox;
use yangsheep\paynow\payment\api\YSPaymentResult;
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

/** 客人付款，但入帳時符合的寫入失敗；之後補查 */
$pay_broken = function ( $title, $method, $pattern ) {
	title( $title );
	$order   = make_order( $method );
	$attempt = send_onsite( $order );
	$is_atm  = 'ys_paynow_atm' === $method;
	if ( $is_atm ) {
		YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'amount' => 1250, 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ) ) ) ) ) );
		step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
	}
	$before = fresh( $order )->get_status();
	same( '付款前', $is_atm ? 'on-hold' : 'pending', $before );
	YSPaynowMock::succeed( $attempt['intent'], array(), $is_atm ? array( 'lastFourDigitsOfCard' => '' ) : array() );
	$result = broken_db(
		$pattern,
		function () use ( $order, $attempt ) {
			return YSRecheck::check( $order->get_id(), attempt( $order, $attempt['key'] ), 'webhook' );
		}
	);
	same( '不會說已經付款', array( Applier::UNKNOWN, $before, YSAttempts::STATE_SENT, true ), array( $result, fresh( $order )->get_status(), attempt( $order, $attempt['key'] )['state'], '' !== (string) fresh( $order )->get_meta( YSOrderMeta::PENDING ) ) );
	same( '排了補查', 1, on_plan( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 0 ) ) );
	YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
	$attempt = attempt( $order, $attempt['key'] );
	same( '下一次查詢就入帳，不當成重複付款', array( 'processing', YSAttempts::STATE_PAID, '', true, $attempt['txn'] ), array( fresh( $order )->get_status(), $attempt['state'], $attempt['flag'], (bool) fresh( $order )->get_date_paid(), fresh( $order )->get_transaction_id() ) );
};
// 新版儲存：狀態在 wc_orders，付款日期在另一個資料表；舊版儲存：狀態在 posts，其他在 postmeta。
$status_row = '/INTO \w+wc_orders\b|_posts`? SET .*wc-processing/s';
$pay_broken( '入帳時訂單完全沒有存到', 'ys_paynow_credit', '/INTO \w+wc_order|_posts`? SET .*wc-processing|_date_paid|_paid_date|_transaction_id/s' );
$pay_broken( '入帳時只有狀態沒有存到', 'ys_paynow_credit', $status_row );
$pay_broken( '虛擬帳號入帳時只有狀態沒有存到', 'ys_paynow_atm', $status_row );

title( '補查到最後一次，訂單還是存不進去' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
no_plan( YSRecheck::HOOK, $order, $attempt['key'] );
$times = broken_db(
	$status_row,
	function () use ( $order, $attempt ) {
		YSRecheck::run( $order->get_id(), $attempt['key'], count( YSRecheck::STEPS ) - 1 );
		same( '先不打擾店家，自己再試一天', 0, mails_about( $order ) );
		$times = 0;
		while ( $times < 20 && tick( YSRecheck::CLAIM, $order, $attempt['key'] ) ) {
			++$times;
		}
		return $times;
	}
);
same( '告訴店家錢已經收到：備註與信各一則', array( 'pending', count( YSRecheck::CLAIM_STEPS ), 1, 1 ), array( fresh( $order )->get_status(), $times, notes( $order, '再到訂單頁按「向 PayNow 查詢」重新入帳' ), mails_about( $order ) ) );
same( '排除問題後按查詢就入帳，之後可以退款', array( Applier::PAID, 'processing', true ), array( YSOrderMetaBox::look_up( fresh( $order ) ), fresh( $order )->get_status(), $gateways['ys_paynow_credit']->can_refund_order( fresh( $order ) ) ) );

title( '網站本來就有別的查詢一直失敗，又有外掛把付清的虛擬帳號訂單改回「保留」' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
fresh( $order )->update_status( 'on-hold' );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '' ) );
$keep = function ( $id ) {
	global $wpdb;
	$quiet = $wpdb->suppress_errors( true );
	$wpdb->query( 'SELECT * FROM ys_pnp_broken' );
	$wpdb->suppress_errors( $quiet );
	wc_get_order( $id )->update_status( 'on-hold' );
};
add_action( 'woocommerce_payment_complete', $keep );
$results = array();
foreach ( array( 1, 2, 3 ) as $time ) {
	$results[] = YSRecheck::check( $order->get_id(), attempt( $order, $attempt['key'] ), 'webhook' );
}
remove_action( 'woocommerce_payment_complete', $keep );
same( '只入帳一次', array( array( Applier::PAID, Applier::PAID, Applier::PAID ), 1, 'on-hold', true ), array( $results, completed( $order ), fresh( $order )->get_status(), (bool) fresh( $order )->get_date_paid() ) );

title( '跳轉付款已經付了，客人再付一次時剛好存不進去' );
$order  = make_order( 'paynow-credit' );
$fields = $open( $order );
YSPaynowMock::set( 'legacy', array( $fields['OrderNo'] => '1,8000001112240000009_1111_1' ) );
same(
	'不讓他再付一次',
	'wait',
	broken_db(
		$status_row,
		function () use ( $order ) {
			return YSRecheck::settle( $order->get_id() );
		}
	)
);
same( '存得進去之後就入帳', array( 'done', 'processing' ), array( YSRecheck::settle( $order->get_id() ), fresh( $order )->get_status() ) );
YSPaynowMock::set( 'legacy', array() );

title( '店家用自訂狀態，別的外掛又改了交易編號' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
$custom = function ( $list ) {
	$list['wc-pnp-packing'] = '測試：備貨中';
	return $list;
};
$packing = function () {
	return 'pnp-packing';
};
$rename = function ( $id ) {
	$other = wc_get_order( $id );
	$other->set_transaction_id( 'ERP-1' );
	$other->save();
};
register_post_status( 'wc-pnp-packing' );
add_filter( 'wc_order_statuses', $custom );
add_filter( 'woocommerce_payment_complete_order_status', $packing, 9 );
add_action( 'woocommerce_payment_complete', $rename );
$results = array();
foreach ( array( 1, 2, 3 ) as $time ) {
	$results[] = YSRecheck::check( $order->get_id(), attempt( $order, $attempt['key'] ), 'webhook' );
}
same( '只入帳一次', array( array( Applier::PAID, Applier::PAID, Applier::PAID ), 1, 'pnp-packing', true ), array( $results, completed( $order ), fresh( $order )->get_status(), (bool) fresh( $order )->get_date_paid() ) );
remove_action( 'woocommerce_payment_complete', $rename );
remove_filter( 'woocommerce_payment_complete_order_status', $packing, 9 );
remove_filter( 'wc_order_statuses', $custom );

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
$twice = YSPaymentResult::make( YSPaymentResult::PAID, array( 'txn' => fresh( $order )->get_transaction_id(), 'amount' => 1250, 'confirmed' => true, 'count' => 2 ) );
same( '補記', Applier::PAID, Applier::apply( $order->get_id(), $attempt['key'], $twice, 'recheck' ) );
$attempt = attempt( $order, $attempt['key'] );
same( '不當成重複付款', array( YSAttempts::STATE_PAID, '', 0, 1 ), array( $attempt['state'], $attempt['flag'], notes( $order, '退掉其中一筆' ), completed( $order ) ) );
same( 'PayNow 說成功兩次：請店家核對', 1, notes( $order, '成功付款 2 次' ) );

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
