<?php
// 背景補查：什麼時候查、查滿一天；通知說付款成功卻沒有入帳時自己接著查；設定頁的連線狀況

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\settings\YSSettingsTab;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSOrderLock;

$gateways = WC()->payment_gateways()->payment_gateways();
$doing    = array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) );
$declined = array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'meta' => array( 'respCode' => '51' ) ) );
$number   = array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'amount' => 1250, 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ) ) ) ) );
$last     = count( YSRecheck::STEPS ) - 1;
$orders   = '/^\s*(INSERT INTO|UPDATE)\s+`?\w*(posts|postmeta|wc_orders\w*)`?\s/i'; // 訂單的所有資料表

/** 顧客被送去 PayNow 的付款頁 */
$open = function ( $order ) use ( $gateways ) {
	YSOrderLock::run( $order->get_id(), array( $gateways[ $order->get_payment_method() ], 'open_payment' ) );
	return attempt( $order );
};
/** PayNow 送來站內付的通知；回傳狀態碼 */
$notice = function ( array $attempt, $status = 'Success', $key = YSPaynowMock::PRIVATE_KEY ) {
	$raw = wp_json_encode( array( 'PaymentNo' => $attempt['key'], 'PaymentIntentId' => $attempt['intent'], 'Status' => $status, 'Amount' => $attempt['amount'] ) );
	return YSOnsiteEndpoints::handle( $raw, strtoupper( hash_hmac( 'sha256', $raw, $key ) ) )[0];
};
$minutes = function ( $time, $from ) {
	return (int) round( ( $time - $from ) / 60 );
};
/** 把接著查一次一次跑完；回傳每一次的 tick() 結果 */
$claims = function ( $order, $key ) {
	$list = array();
	while ( count( $list ) < 20 && $next = tick( YSRecheck::CLAIM, $order, $key ) ) {
		$list[] = $next;
	}
	return $list;
};
/** 客人要再付一次時的答案，以及為此向 PayNow 查了幾次 */
$ask = function ( $order ) {
	$count = YSPaynowMock::count( 'query' );
	return array( YSRecheck::settle( $order->get_id() ), YSPaynowMock::count( 'query' ) - $count );
};

title( '送出後什麼時候查' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], $doing );
$times = array();
while ( count( $times ) < 20 && $next = tick( YSRecheck::HOOK, $order, $attempt['key'] ) ) {
	$times[] = $minutes( $next[1], $attempt['sent'] );
}
same( '5、15、30 分鐘，1、2、4、8、16、24 小時', array( 5, 15, 30, 60, 120, 240, 480, 960, 1440 ), $times );

title( '按了付款沒有付成，過了幾小時回來再付' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
age( $order, $attempt['key'], 3 * HOUR_IN_SECONDS );
foreach ( array( 0, 1, 2, 3, 4 ) as $n ) {
	tick( YSRecheck::HOOK, $order, $attempt['key'] );
}
$later = array( $order->get_id(), $attempt['key'], 5 );
same( '原本的下一次在一小時後', array( YSAttempts::STATE_NEW, 60 ), array( attempt( $order )['state'], $minutes( as_next_scheduled_action( YSRecheck::HOOK, $later, YSRecheck::GROUP ), time() ) ) );
$again = send_onsite( $order );
$next  = tick( YSRecheck::HOOK, $order, $attempt['key'] );
same( '同一筆再送出：從 5 分鐘後重新查起，不會有兩組', array( $attempt['key'], 0, 5, 0 ), array( $again['key'], $next[0], $minutes( $next[1], time() ), on_plan( YSRecheck::HOOK, $later ) ) );

title( '查到一半網站當掉' );
foreach ( array( YSRecheck::HOOK, YSRecheck::CLAIM ) as $hook ) {
	$order   = make_order( 'ys_paynow_credit' );
	$attempt = send_onsite( $order );
	YSPaynowMock::succeed( $attempt['intent'] );
	if ( YSRecheck::CLAIM === $hook ) {
		YSRecheck::claim( $order->get_id(), $attempt['key'] );
	}
	$next = other_plugin_breaks(
		function () use ( $hook, $order, $attempt ) {
			return tick( $hook, $order, $attempt['key'] );
		},
		'woocommerce_before_order_object_save'
	);
	same( $hook . '：這一次沒有查成', array( 0, 'failed', 'pending' ), array( $next[0], $next[2], fresh( $order )->get_status() ) );
	$next = tick( $hook, $order, $attempt['key'] );
	same( $hook . '：後面照樣有人接著查，入帳', array( 1, 'complete', 'processing' ), array( $next[0] ?? null, $next[2] ?? null, fresh( $order )->get_status() ) );
}

title( '取號之後什麼時候查' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], $number );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
tick( YSRecheck::HOOK, $order, $attempt['key'] );
$next = tick( YSRecheck::HOOK, $order, $attempt['key'] );
same( '第一天每小時', 60, $minutes( $next[1], time() ) );
age( $order, $attempt['key'], DAY_IN_SECONDS );
tick( YSRecheck::HOOK, $order, $attempt['key'] );
$next = tick( YSRecheck::HOOK, $order, $attempt['key'] );
same( '之後每 6 小時', 360, $minutes( $next[1], time() ) );

title( '客人停在 PayNow 的付款頁，過了十小時才付，通知沒有送到' );
$order   = make_order( 'paynow-credit' );
$attempt = $open( $order );
age( $order, $attempt['key'], HOUR_IN_SECONDS );
YSRecheck::run( $order->get_id(), $attempt['key'], 3 );
same( '一小時沒付：當作沒有付款', YSAttempts::STATE_UNPAID, attempt( $order )['state'] );
YSPaynowMock::set( 'legacy', array( $attempt['key'] => '1,8000001112240000021_1111_1' ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 7 );
same( '照樣查得到，入帳', 'processing', fresh( $order )->get_status() );
YSPaynowMock::set( 'legacy', array() );

title( '沒有付成的，查滿一天就停，不打擾店家' );
foreach ( array( 'ys_paynow_credit' => YSAttempts::STATE_FAILED, 'paynow-credit' => YSAttempts::STATE_UNPAID ) as $method => $state ) {
	$order   = make_order( $method );
	$is_mine = 'ys_paynow_credit' === $method;
	$attempt = $is_mine ? send_onsite( $order ) : $open( $order );
	if ( $is_mine ) {
		YSPaynowMock::intent( $attempt['intent'], $declined );
	}
	age( $order, $attempt['key'], DAY_IN_SECONDS );
	YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
	same( $method . '：狀態', $state, attempt( $order )['state'] );
	$op    = $is_mine ? 'query' : 'PQS_gp';
	$count = YSPaynowMock::count( $op );
	$notes = count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	YSRecheck::run( $order->get_id(), $attempt['key'], $last );
	same( $method . '：最後一次照樣查，不寫備註也不寄信', array( $count + 1, $notes, 0 ), array( YSPaynowMock::count( $op ), count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ), mails_about( $order ) ) );
}

title( '刷卡、LINE Pay 沒有繳費期限：PayNow 說過期，只是沒有付完' );
foreach ( array( 'ys_paynow_credit', 'ys_paynow_linepay' ) as $method ) {
	$order   = make_order( $method );
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], array( 'payment' => array( 'status' => 'Expired' ) ) );
	YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
	same( $method . '：不取消訂單，可以再付', array( 'pending', true ), array( fresh( $order )->get_status(), step( 'prepare', $order )['ok'] ?? null ) );
}
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], array( 'payment' => array( 'status' => 'Expired' ) ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '虛擬帳號：照設定取消', 'cancelled', fresh( $order )->get_status() );

title( '通知說付款成功，但是當下連不到 PayNow' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
same( '請 PayNow 再送，訂單不動', array( 503, 'pending' ), array( $notice( $attempt ), fresh( $order )->get_status() ) );
$notice( $attempt );
same( '自己也接著查，只排一次', 1, on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) );
YSPaynowMock::set( 'rules', array() );
$next = tick( YSRecheck::CLAIM, $order, $attempt['key'] );
same( '一分鐘後就入帳', array( 1, 'processing', 1 ), array( $minutes( $next[1], time() ), fresh( $order )->get_status(), completed( $order ) ) );
$count = YSPaynowMock::count( 'query' );
tick( YSRecheck::CLAIM, $order, $attempt['key'] );
same( '入帳後不再查', array( $count, null ), array( YSPaynowMock::count( 'query' ), tick( YSRecheck::CLAIM, $order, $attempt['key'] ) ) );

title( '入帳了的通知' );
same( '再送一次：收下，不用接著查', array( 200, 0 ), array( $notice( $attempt ), on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) ) );

title( '通知不是說付款成功' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
same( '等原本的補查就好', array( 503, 0 ), array( $notice( $attempt, 'Failed' ), on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) ) );
YSPaynowMock::set( 'rules', array() );

title( '通知是用另一個環境的私鑰簽的' );
YSPaynowMock::$override['ys_paynow_payment_production_private_key'] = 'live_private';
same( '測試環境的付款：不處理', array( 404, 0 ), array( $notice( $attempt, 'Success', 'live_private' ), on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) ) );
same( '私鑰對的照樣處理', 503, $notice( $attempt ) );
YSPaynowMock::$override = array();

title( '以為沒有付成的，後來通知說付款成功' );
$cases = array(
	'失敗' => array( 'ys_paynow_credit', $declined, YSAttempts::STATE_FAILED, array( 'processing', Applier::PAID ) ),
	'沒有付款' => array( 'ys_paynow_credit', array(), YSAttempts::STATE_UNPAID, array( 'processing', Applier::PAID ) ),
	'過期' => array( 'ys_paynow_atm', array( 'payment' => array( 'status' => 'Expired' ) ), YSAttempts::STATE_EXPIRED, array( 'on-hold', Applier::REVIEW ) ),
);
foreach ( $cases as $name => $case ) {
	$order   = make_order( $case[0] );
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], $case[1] );
	age( $order, $attempt['key'], HOUR_IN_SECONDS );
	YSRecheck::run( $order->get_id(), $attempt['key'], 3 );
	same( $name, $case[2], attempt( $order )['state'] );
	same( $name . '：當下還查不到，請 PayNow 再送', 503, $notice( $attempt ) );
	YSPaynowMock::succeed( $attempt['intent'] );
	tick( YSRecheck::CLAIM, $order, $attempt['key'] );
	$attempt = attempt( $order );
	same( $name . '：一分鐘後查到', array( $case[3][0], YSAttempts::STATE_PAID, Applier::REVIEW === $case[3][1] ? 'review' : '' ), array( fresh( $order )->get_status(), $attempt['state'], $attempt['flag'] ) );
}

title( '付款成功的通知來了，但是訂單早就取消、那一筆也判定沒有付款，又剛好存不進去' );
foreach ( array( 'ys_paynow_credit', 'paynow-credit' ) as $method ) {
	$order   = make_order( $method );
	$is_mine = 'ys_paynow_credit' === $method;
	$attempt = $is_mine ? send_onsite( $order ) : $open( $order );
	age( $order, $attempt['key'], DAY_IN_SECONDS );
	YSRecheck::run( $order->get_id(), $attempt['key'], $last );
	no_plan( YSRecheck::HOOK, $order, $attempt['key'] );
	fresh( $order )->update_status( 'cancelled' );
	same( $method . '：已經查完了', array( YSAttempts::STATE_UNPAID, 'cancelled' ), array( attempt( $order )['state'], fresh( $order )->get_status() ) );
	$is_mine ? YSPaynowMock::succeed( $attempt['intent'] ) : YSPaynowMock::set( 'legacy', array( $attempt['key'] => '1,8000001112240000041_1111_1' ) );
	$receive = function () use ( $is_mine, $notice, $order, $attempt ) {
		return $is_mine ? $notice( $attempt ) : legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) );
	};
	$mails   = mails_about( $order );
	$answer  = broken_db( $orders, $receive );
	broken_db( $orders, $receive );
	same( $method . '：請 PayNow 再送，自己也接著查', array( $is_mine ? 503 : Applier::UNKNOWN, 1 ), array( $answer, on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) ) );
	same( $method . '：PayNow 重送幾次都先不寄信', $mails, mails_about( $order ) );
	tick( YSRecheck::CLAIM, $order, $attempt['key'] );
	same( $method . '：存好才寄一封', $mails + 1, mails_about( $order ) );
	same( $method . '：一分鐘後存好，請店家核對', array( 'on-hold', YSAttempts::STATE_PAID, 'review' ), array( fresh( $order )->get_status(), attempt( $order )['state'], attempt( $order )['flag'] ) );
}
YSPaynowMock::set( 'legacy', array() );

title( '訂單已經付清，又收到一筆，剛好存不進去' );
$order = make_order( 'paynow-credit' );
$first = $open( $order );
$post  = legacy_post( $order, array( 'TranStatus' => 'S', 'BuysafeNo' => '8000001112240000051' ) );
$open( $order );
same( '第二筆先入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'BuysafeNo' => '8000001112240000052' ) ) ) );
$answer = broken_db(
	$orders,
	function () use ( $post ) {
		return legacy_receive( $post );
	}
);
same( '請 PayNow 再送，自己也接著查', array( Applier::UNKNOWN, 1 ), array( $answer, on_plan( YSRecheck::CLAIM, array( $order->get_id(), $first['key'], 0 ) ) ) );
YSPaynowMock::set( 'legacy', array( $first['key'] => '1,8000001112240000051_1111_1' ) );
tick( YSRecheck::CLAIM, $order, $first['key'] );
same( '一分鐘後記成重複付款', 'duplicate', attempt( $order, $first['key'] )['flag'] );
YSPaynowMock::set( 'legacy', array() );

title( '收到的錢和訂單金額不同，剛好存不進去，客人又要再付一次' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$now     = fresh( $order );
foreach ( $now->get_items( 'fee' ) as $item ) {
	$item->set_total( '1300' );
	$item->save();
}
$now->calculate_totals( false );
YSPaynowMock::succeed( $attempt['intent'] );
$settle = function () use ( $order ) {
	return YSRecheck::settle( $order->get_id() );
};
same( '不讓他再付一次', 'wait', broken_db( $orders, $settle ) );
same( '存得進去之後，請店家核對', array( 'done', 'review' ), array( $settle(), attempt( $order )['flag'] ) );

title( '送出過兩筆，現在連不到 PayNow，客人回來要再付一次' );
/** 第一筆 20 分鐘前、第二筆 $ago 分鐘前送出，都還沒有結果 */
$two = function ( $ago ) use ( $doing ) {
	YSPaynowMock::set( 'rules', array() );
	$order = make_order( 'ys_paynow_credit' );
	$first = send_onsite( $order );
	YSPaynowMock::intent( $first['intent'], $doing );
	age( $order, $first['key'], 20 * MINUTE_IN_SECONDS );
	$second = send_onsite( $order );
	age( $order, $second['key'], $ago * MINUTE_IN_SECONDS );
	YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
	return array( $order, $first, $second );
};
list( $order, $first, $second ) = $two( 0 );
same( '是兩筆不同的付款', true, $first['key'] !== $second['key'] );
same( '第二筆剛送出：先不要再付；只問一次，不讓他等兩次逾時', array( 'wait', 1 ), $ask( $order ) );
list( $order, , $second ) = $two( 16 );
same( '兩筆都超過 15 分鐘：可以再付，也只問一次', array( 'clear', 1 ), $ask( $order ) );
$notice( $second );
same( '通知說第二筆付款成功：不能再付', array( 'wait', 1 ), $ask( $order ) );
list( $order, $first ) = $two( 16 );
$notice( $first );
same( '通知說第一筆付款成功：不能再付', array( 'wait', 1 ), $ask( $order ) );
YSPaynowMock::set( 'rules', array() );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], $doing );
foreach ( array( 2, 3, 4 ) as $n ) {
	$next = send_onsite( $order, array( 'again' => '1' ) );
	YSPaynowMock::intent( $next['intent'], $doing );
	age( $order, $next['key'], 16 * MINUTE_IN_SECONDS );
}
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
same( '送出過四筆，剛送出的是最早建立的那一筆：不能再付', array( 'wait', 1 ), $ask( $order ) );
YSPaynowMock::set( 'rules', array() );

title( '通知說付款成功，還沒有確認以前客人要再付一次' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
age( $order, $attempt['key'], HOUR_IN_SECONDS );
YSRecheck::run( $order->get_id(), $attempt['key'], 3 );
$is_cancelled = function () use ( $order ) {
	return apply_filters( 'woocommerce_cancel_unpaid_order', true, fresh( $order ) );
};
same( '先前判成沒有付款：可以再付，逾時也會取消', array( YSAttempts::STATE_UNPAID, 'clear', true ), array( attempt( $order )['state'], $ask( $order )[0], $is_cancelled() ) );
$notice( $attempt );
same( '通知來了：WooCommerce 不能因為逾時取消訂單', false, $is_cancelled() );
same( '通知來了，PayNow 查到的還是沒有付款：不能再付', 'wait', $ask( $order )[0] );
YSPaynowMock::intent( $attempt['intent'], $doing );
same( 'PayNow 說還在處理：不能再付', 'wait', $ask( $order )[0] );
YSPaynowMock::succeed( $attempt['intent'] );
same( '查到了：入帳', array( 'done', 'processing' ), array( $ask( $order )[0], fresh( $order )->get_status() ) );

title( '其他外掛每次都在入帳前出錯' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
YSRecheck::claim( $order->get_id(), $attempt['key'] );
$mails = mails_about( $order );
$list  = other_plugin_breaks(
	function () use ( $claims, $order, $attempt ) {
		return $claims( $order, $attempt['key'] );
	},
	'woocommerce_before_order_object_save'
);
same( '前五次記成失敗，最後一次告訴店家錢已經收到', array( 'failed,failed,failed,failed,failed,complete', 1, $mails + 1 ), array( implode( ',', array_column( $list, 2 ) ), notes( $order, '再到訂單頁按「向 PayNow 查詢」重新入帳' ), mails_about( $order ) ) );

title( '訂單已經用第二筆付清，通知說第一筆也付款成功，過了一天還是查不到' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], $doing );
$second = send_onsite( $order, array( 'again' => '1' ) );
YSPaynowMock::succeed( $second['intent'] );
step( 'confirm', $order, array( 'attempt' => $second['key'] ) );
$notice( $first );
$claims( $order, $first['key'] );
same( '請店家核對客人有沒有付兩次，不叫他改訂單狀態', array( 1, 0 ), array( notes( $order, '客人有沒有付兩次' ), notes( $order, '把訂單改成「處理中」' ) ) );

title( '訂單已經用第二筆付清，通知說第一筆也付款成功' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], $doing );
$second = send_onsite( $order, array( 'again' => '1' ) );
YSPaynowMock::succeed( $second['intent'] );
step( 'confirm', $order, array( 'attempt' => $second['key'] ) );
same( '當下還查不到：不能說收到了', array( 'processing', 503 ), array( fresh( $order )->get_status(), $notice( $first ) ) );
YSPaynowMock::succeed( $first['intent'] );
tick( YSRecheck::CLAIM, $order, $first['key'] );
same( '一分鐘後查到，請店家退掉一筆', array( 'duplicate', 1 ), array( attempt( $order, $first['key'] )['flag'], notes( $order, '退掉其中一筆' ) ) );

title( '通知說付款成功，但是一直查不到' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$mails   = mails_about( $order );
same( '請 PayNow 再送', 503, $notice( $attempt ) );
YSRecheck::run( $order->get_id(), $attempt['key'], $last );
same( '原本的補查先查完：不寄信，等接著查的結果', $mails, mails_about( $order ) );
$times = array();
$sum   = 0;
foreach ( $claims( $order, $attempt['key'] ) as $next ) {
	$sum    += $minutes( $next[1], time() );
	$times[] = $sum;
}
same( '1、5、15 分鐘，1、6、24 小時', array( 1, 5, 15, 60, 360, 1440 ), $times );
same( '請店家核對：備註與信各一則，訂單不動', array( 1, $mails + 1, 'pending' ), array( notes( $order, 'PayNow 說過這筆付款成功了' ), mails_about( $order ), fresh( $order )->get_status() ) );

title( '虛擬帳號：通知說付款成功，PayNow 卻一直說還在等繳費' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], $number );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
no_plan( YSRecheck::HOOK, $order, $attempt['key'] );
$mails = mails_about( $order );
$notice( $attempt );
$times = count( $claims( $order, $attempt['key'] ) );
same( '不打擾店家，交回原本的補查', array( count( YSRecheck::CLAIM_STEPS ), $mails, 1 ), array( $times, mails_about( $order ), on_plan( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 0 ) ) ) );

title( '跳轉付款的成功通知，訂單剛好存不進去' );
$order   = make_order( 'paynow-credit' );
$attempt = $open( $order );
$post    = legacy_post( $order, array( 'TranStatus' => 'S' ) );
$result  = broken_db(
	'/INTO \w+wc_orders\b|_posts`? SET .*wc-processing/s',
	function () use ( $post ) {
		return legacy_receive( $post );
	}
);
same( '請 PayNow 再送，自己也接著查', array( Applier::UNKNOWN, 1 ), array( $result, on_plan( YSRecheck::CLAIM, array( $order->get_id(), $attempt['key'], 0 ) ) ) );
YSPaynowMock::set( 'legacy', array( $attempt['key'] => '1,8000001112240000001_1111_1' ) );
tick( YSRecheck::CLAIM, $order, $attempt['key'] );
same( '一分鐘後就入帳', array( 'processing', '' ), array( fresh( $order )->get_status(), attempt( $order )['flag'] ) );
YSPaynowMock::set( 'legacy', array() );

title( '舊外掛送出的訂單，成功通知來的時候正在忙，還沒有補付款紀錄' );
$order = make_order( 'paynow-credit' );
$key   = (string) $order->get_order_number();
YSPaynowMock::set( 'legacy', array( $key => '1,8000001112240000031_1111_1' ) );
YSRecheck::claim( $order->get_id(), $key );
tick( YSRecheck::CLAIM, $order, $key );
same( '補上紀錄再查；舊單號沒有金額，請店家核對', array( 'on-hold', 'review' ), array( fresh( $order )->get_status(), attempt( $order )['flag'] ?? null ) );
YSPaynowMock::set( 'legacy', array() );

/** 設定頁「付款確認」分頁的文字 */
$page = function () {
	$run = new ReflectionMethod( YSSettingsTab::class, 'tab_confirm' );
	if ( PHP_VERSION_ID < 80100 ) {
		$run->setAccessible( true );
	}
	ob_start();
	$run->invoke( YSSettingsTab::get_instance() );
	return wp_strip_all_tags( ob_get_clean() );
};
$sees = function ( ...$texts ) use ( $page ) {
	$html = $page();
	return array_map(
		function ( $text ) use ( $html ) {
			return substr_count( $html, $text );
		},
		$texts
	);
};
/** 直接指定最近一次的時間 */
$saw = function ( array $times ) {
	YSPaynowMock::$override = array();
	foreach ( $times as $name => $time ) {
		YSPaynowMock::$override[ 'ys_paynow_payment_last_' . $name ] = $time;
	}
};
$at = function ( $name ) {
	return YSPaynowMock::$override[ 'ys_paynow_payment_last_' . $name ] ?? 0;
};
$now = time();

title( '連線狀況：還沒有人付款' );
$saw( array() );
same( '兩條路線與查詢都還沒有', array( 1, 2, 1, 0, 0 ), $sees( '連線狀況', '還沒有收到過', '還沒有執行過', '私鑰，', '防火牆' ) );
YSPaynowMock::$override = array( 'ys_paynow_payment_sandbox_private_key' => '', 'ys_paynow_payment_redirect_password' => '' );
same( '還沒有設定的路線不列，都沒有設定就不顯示', array( 0, 0 ), $sees( '連線狀況', '還沒有收到過' ) );

title( '連線狀況：記下時間' );
$saw( array() );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$notice( $attempt, 'Failed' );
ok( '站內付的通知', $at( 'onsite_notice' ) >= $now );
same( '沒有簽章的請求不算', array( 401, 0 ), array( YSOnsiteEndpoints::handle( '{}', '' )[0], $at( 'onsite_refused' ) ) );
same( '簽章不對', array( 401, true ), array( YSOnsiteEndpoints::handle( '{}', str_repeat( 'a', 64 ) )[0], $at( 'onsite_refused' ) >= $now ) );
YSPaynowMock::succeed( $attempt['intent'] );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '補查執行過；沒有收到成功的通知，是查到才入帳', array( true, true, 0 ), array( $at( 'recheck' ) >= $now, $at( 'onsite_found' ) >= $now, $at( 'redirect_found' ) ) );
$saw( array( 'onsite_notice' => $now - 30 ) );
$notice( $attempt );
same( '一分鐘內不重複寫', $now - 30, $at( 'onsite_notice' ) );
$saw( array( 'onsite_notice' => $now - 90 ) );
$notice( $attempt );
ok( '超過一分鐘才更新', $at( 'onsite_notice' ) >= $now );

title( '連線狀況：跳轉付款' );
$saw( array() );
$order = make_order( 'paynow-credit' );
$open( $order );
$post                           = legacy_post( $order, array( 'TranStatus' => 'S' ) );
$_SERVER['HTTP_SEC_FETCH_MODE'] = 'navigate';
same( '客人的瀏覽器帶回來的，不算收到通知', array( Applier::PAID, 0 ), array( legacy_receive( $post ), $at( 'redirect_notice' ) ) );
unset( $_SERVER['HTTP_SEC_FETCH_MODE'] );
same( 'PayNow 主機送來的才算', array( Applier::PAID, true ), array( legacy_receive( $post ), $at( 'redirect_notice' ) >= $now ) );
same( '檢查碼不對', array( 'refused', true ), array( legacy_receive( array( 'PassCode' => str_repeat( 'B', 40 ) ) + $post ), $at( 'redirect_refused' ) >= $now ) );
$saw( array() );
same( '沒有檢查碼的請求不算', array( 'refused', 0 ), array( legacy_receive( array( 'PassCode' => '' ) + $post ), $at( 'redirect_refused' ) ) );

title( '連線狀況：說得出原因' );
$saw( array( 'onsite_notice' => $now - 7200, 'recheck' => $now - 60 ) );
same( '正常', array( 1, 1, 0, 0 ), $sees( '最近收到：' . YSDates::text( $now - 7200 ), '最近執行：' . YSDates::text( $now - 60 ), '換過私鑰', '防火牆' ) );
$saw( array( 'onsite_notice' => $now - 7200, 'onsite_refused' => $now - 60, 'redirect_refused' => $now - 120 ) );
same( '簽章、檢查碼不對', array( 1, 1, 1, 1 ), $sees( YSDates::text( $now - 60 ) . ' 收到簽章不對的通知', '換過私鑰', YSDates::text( $now - 120 ) . ' 收到檢查碼不對的結果', '改過交易密碼' ) );
$saw( array( 'onsite_notice' => $now - 60, 'onsite_refused' => $now - 7200, 'onsite_found' => $now - 7200 ) );
same( '之後又收到對的通知，就不再提醒', array( 0, 0 ), $sees( '換過私鑰', '防火牆' ) );
$saw( array( 'redirect_notice' => $now - 7200, 'redirect_found' => $now - 60 ) );
same( '最近的付款都是查到才入帳：請主機商檢查', array( 1, 1 ), $sees( YSDates::text( $now - 60 ) . ' 有一筆付款沒有收到通知', '防火牆' ) );
same( '跳轉付款：先確認 PayNow 那邊填的網址', 1, $sees( '請先確認 PayNow 商家專區' )[0] );

title( '連線狀況：網站的排程停了' );
$saw( array() );
same( '平常不提醒', array( false, 0 ), array( YSRecheck::is_stuck(), $sees( 'WP-Cron' )[0] ) );
as_schedule_single_action( time() - 3 * HOUR_IN_SECONDS, YSRecheck::HOOK, array( 0, 'pnp-stuck', 0 ), YSRecheck::GROUP );
same( '查詢過了時間一直沒有執行', array( true, 1 ), array( YSRecheck::is_stuck(), $sees( 'WP-Cron' )[0] ) );
as_unschedule_all_actions( YSRecheck::HOOK, array( 0, 'pnp-stuck', 0 ), YSRecheck::GROUP );
