<?php
// 訂閱：綁卡、續扣、換卡

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderMeta;

$gateways = WC()->payment_gateways()->payment_gateways();
$gateway  = $gateways['ys_paynow_credit_subscription'];

$subscribe = function ( $user, $total = 300 ) use ( $gateway ) {
	$order        = make_order( 'ys_paynow_credit_subscription', $total, $user );
	$subscription = wcs_create_subscription(
		array(
			'order_id'         => $order->get_id(),
			'customer_id'      => $user,
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'start_date'       => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
		)
	);
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '每月訂閱' );
	$fee->set_total( '300' );
	$fee->set_tax_status( 'none' );
	$subscription->add_item( $fee );
	$subscription->set_billing_address( $order->get_address( 'billing' ) ); // 不用 set_address()：它會另外寫一份舊式欄位
	$subscription->calculate_totals( false );
	$subscription->set_payment_method( $gateway );
	$subscription->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + MONTH_IN_SECONDS ) ) );
	$subscription->save();
	$GLOBALS['pnp']['orders'][] = $subscription->get_id();
	return array( $order, $subscription );
};
$renew = function ( $subscription ) {
	static $second = 0;
	$order = wcs_create_renewal_order( wcs_get_subscription( $subscription->get_id() ) );
	$GLOBALS['pnp']['orders'][] = $order->get_id();
	// 訂閱外掛用建立時間找最後一期；測試會在同一秒建立好幾期，所以錯開。
	$order->set_date_created( time() - 1000 + ++$second );
	$order->set_payment_method( WC()->payment_gateways()->payment_gateways()['ys_paynow_credit_subscription'] );
	$order->save();
	return $order;
};
$charge = function ( $order ) {
	WC_Subscriptions_Payment_Gateways::trigger_gateway_renewal_payment_hook( wc_get_order( $order->get_id() ) );
};
$status = function ( $subscription ) {
	return wcs_get_subscription( $subscription->get_id() )->get_status();
};

title( '首次付款並綁卡' );
$user = make_user();
wp_set_current_user( $user );
list( $order, $subscription ) = $subscribe( $user );
$attempt = send_onsite( $order );
$create  = YSPaynowMock::last( 'create' );
$person  = YSPaynowMock::last( 'customer' );
ok( '帶顧客編號', ! empty( $create['customer'] ) );
same( '顧客資料', array( '測試', '王', '0912345678', '886' ), array( $person['first_name'], $person['last_name'], $person['phone_number'], $person['phone_code'] ) );
YSPaynowMock::set( 'cards', array( array( 'token' => 'card-token-A', 'suffix' => '4242', 'card_type' => 'VISA' ) ) );
YSPaynowMock::succeed( $attempt['intent'] );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
same( '訂單入帳、訂閱啟用', array( 'processing', 'active' ), array( fresh( $order )->get_status(), $status( $subscription ) ) );
$cards = YSCards::of_user( $user );
same( '存了一張卡', 1, count( $cards ) );
$card = reset( $cards );
same( '卡片內容', array( 'card-token-A', '4242', 'ys_paynow_credit_subscription', true ), array( $card->get_token(), $card->get_last4(), $card->get_gateway_id(), $card->is_default() ) );
same( '訂閱綁到卡片', 'card-token-A', wcs_get_subscription( $subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) );
same( '訂閱上沒有付款紀錄', array(), YSAttempts::all( wcs_get_subscription( $subscription->get_id() ) ) );
same( '訂閱外掛認得這張卡在使用', 1, count( WCS_Payment_Tokens::get_subscriptions_from_token( $card ) ) );

title( '續訂單要帶哪些欄位' );
// 好用版擴充的物流、發票欄位也是 _paynow_ 開頭，要跟著每一期走；舊外掛的付款紀錄只屬於原來那張訂單。
$others = array( '_paynow_shipping_logistic_service_id' => '01', '_paynow_ei_carrier_num' => '/ABC1234', '_ys_paynow_store_id' => '123456' );
$old    = array_fill_keys( array( '_paynow_tran_id', '_paynow_tran_status', '_paynow_pan_no4', '_paynow_atm_no', '_paynow_bank_code', '_paynow_ibon_no', '_paynow_new_date', '_paynow_due_date', '_paynow_errdesc', '_paynow_errdes', '_paynow_pay_status', '_paynow_passcode2', 'barcode1', 'barcode2', 'barcode3' ), 'old' );
$parent = wcs_get_subscription( $subscription->get_id() );
foreach ( $others + $old as $name => $value ) {
	$parent->update_meta_data( $name, $value );
}
$parent->save();
$renewal = $renew( $subscription );
$copied  = function ( array $names ) use ( $renewal ) {
	return array_filter( array_combine( $names, array_map( array( fresh( $renewal ), 'get_meta' ), $names ) ) );
};
same( '物流與發票的資料帶到下一期', $others, $copied( array_keys( $others ) ) );
same( '舊外掛的付款紀錄不帶', array(), $copied( array_keys( $old ) ) );
foreach ( $others + $old as $name => $value ) {
	$parent->delete_meta_data( $name ); // 留著的話，好用版擴充會在下面每一期去建立物流單
}
$parent->save();

title( '續扣成功' );
$renewal = $renew( $subscription );
same( '下一期沒有帶到舊的付款紀錄', array( array(), '', '' ), array( YSAttempts::all( $renewal ), (string) $renewal->get_meta( YSOrderMeta::CARD ), (string) $renewal->get_transaction_id() ) );
YSPaynowMock::set( 'charge', array( 'success' ) );
$charge( $renewal );
$body = YSPaynowMock::last( 'charge' );
same( '用綁定的卡扣款', array( 'CreditCard', 'token', 'card-token-A' ), array( $body['paymentMethodType'], $body['paymentMethodData']['card']['cardMode'], $body['paymentMethodData']['card']['cardToken'] ) );
same( '入帳', array( 'processing', 'active', 1 ), array( fresh( $renewal )->get_status(), $status( $subscription ), completed( $renewal ) ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '同一期再觸發不會再扣', $count, YSPaynowMock::count( 'charge' ) );

title( '續扣：資料庫沒有存到付款紀錄（WooCommerce 不會回報）' );
foreach ( array( '建立付款時' => '/' . YSOrderMeta::ATTEMPTS . '/', '送出扣款前' => '/^\s*UPDATE\b.*' . YSOrderMeta::ATTEMPTS . '/is' ) as $when => $pattern ) {
	$renewal = $renew( $subscription );
	$count   = YSPaynowMock::count( 'charge' );
	broken_db(
		$pattern,
		function () use ( $charge, $renewal ) {
			$charge( $renewal );
		}
	);
	same( $when . '：不扣款，晚點再扣', array( $count, 'pending', 1 ), array( YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status(), on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) ) );
	YSPaynowMock::set( 'charge', array( 'success' ) );
	YSSubscriptions::charge_later( $renewal->get_id() );
	same( $when . '：後來扣到', array( $count + 1, 'processing' ), array( YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status() ) );
}

title( '續扣：扣到了但沒有收到回應' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'paid_but_timeout' ) );
$charge( $renewal );
same( '查到就入帳', 'processing', fresh( $renewal )->get_status() );

title( '續扣：結果不明' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'timeout' ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '保留訂單', 'on-hold', fresh( $renewal )->get_status() );
$charge( $renewal );
same( '再觸發也不扣第二次', $count + 1, YSPaynowMock::count( 'charge' ) );
$attempt = attempt( $renewal );
ok( '排了補查', as_next_scheduled_action( YSRecheck::HOOK, array( $renewal->get_id(), $attempt['key'], 0 ), YSRecheck::GROUP ) );
YSPaynowMock::succeed( $attempt['intent'] );
YSRecheck::run( $renewal->get_id(), $attempt['key'], 0 );
same( '補查入帳', array( 'processing', 'active' ), array( fresh( $renewal )->get_status(), $status( $subscription ) ) );

title( '續扣：結果不明，後來確定失敗' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'timeout' ) );
$charge( $renewal );
$attempt = attempt( $renewal );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'failed', 'payment' => array( 'status' => 'Failed' ) ) );
YSRecheck::run( $renewal->get_id(), $attempt['key'], 0 );
same( '改成失敗', 'failed', fresh( $renewal )->get_status() );
ok( '訂閱暫停', in_array( $status( $subscription ), array( 'on-hold', 'active' ), true ) );
echo '    （訂閱狀態：', $status( $subscription ), "）\n";
YSPaynowMock::set( 'charge', array( 'success' ) );
$charge( $renewal );
same( '重試成功', array( 'processing', 'active' ), array( fresh( $renewal )->get_status(), $status( $subscription ) ) );

title( '續扣：結果不明，後來 PayNow 說過期' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'timeout' ) );
$charge( $renewal );
$attempt = attempt( $renewal );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'failed', 'payment' => array( 'status' => 'Expired' ) ) );
YSRecheck::run( $renewal->get_id(), $attempt['key'], 0 );
same( '改成失敗，不是取消，才會照訂閱外掛的規則重試', array( 'failed', true ), array( fresh( $renewal )->get_status(), fresh( $renewal )->needs_payment() ) );
YSPaynowMock::set( 'charge', array( 'success' ) );
$charge( $renewal );
same( '重試成功', array( 'processing', 'active' ), array( fresh( $renewal )->get_status(), $status( $subscription ) ) );

title( '續扣：以為沒有扣到，後來通知說扣到了，但是還查不到' );
foreach ( array( '後來查到了' => true, '過了一天還是查不到' => false ) as $when => $is_found ) {
	$renewal = $renew( $subscription );
	YSPaynowMock::set( 'charge', array( 'timeout' ) );
	$charge( $renewal );
	$attempt = attempt( $renewal );
	YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'failed', 'payment' => array( 'status' => 'Failed' ) ) );
	YSRecheck::run( $renewal->get_id(), $attempt['key'], 0 );
	same( $when . '：先改成失敗', 'failed', fresh( $renewal )->get_status() );
	YSRecheck::claim( $renewal->get_id(), $attempt['key'] ); // 收到付款成功的通知
	YSPaynowMock::set( 'charge', array( 'success' ) );
	$count = YSPaynowMock::count( 'charge' );
	$charge( $renewal );
	same( $when . '：訂閱外掛重試時不再扣，先保留訂單', array( $count, 'on-hold' ), array( YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status() ) );
	if ( $is_found ) {
		YSPaynowMock::succeed( $attempt['intent'] );
	}
	$times = 0;
	while ( $times < 20 && tick( YSRecheck::CLAIM, $renewal, $attempt['key'] ) ) {
		++$times;
	}
	same( $when . '：沒有排晚點再扣，只扣過一次', array( 0, $count ), array( on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ), YSPaynowMock::count( 'charge' ) ) );
	same( $when . '：結果', array( $is_found ? 'processing' : 'on-hold', $is_found ? 0 : 1 ), array( fresh( $renewal )->get_status(), notes( $renewal, '沒有收到，把訂單改成「失敗」，就能重新扣款或請客人付款' ) ) );
}
fresh( $renewal )->update_status( 'failed' );
$charge( $renewal );
same( '店家確認沒有收到、改成失敗後，可以重新扣款', array( 'processing', 'active', $count + 1 ), array( fresh( $renewal )->get_status(), $status( $subscription ), YSPaynowMock::count( 'charge' ) ) );

title( '續扣：客人自己付的那一筆，通知說付款成功，過了一天還是查不到' );
$renewal = $renew( $subscription );
$attempt = send_onsite( fresh( $renewal ) );
YSRecheck::claim( $renewal->get_id(), $attempt['key'] );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
$times = 0;
while ( $times < 20 && tick( YSRecheck::CLAIM, $renewal, $attempt['key'] ) ) {
	++$times;
}
same( '不扣款，先保留訂單，告訴店家沒收到時怎麼做', array( $count, 'on-hold', 1 ), array( YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status(), notes( $renewal, '沒有收到，把訂單改成「失敗」，就能重新扣款或請客人付款' ) ) );

title( '續扣：綁定的卡被拒，改用預設卡' );
$second = new \yangsheep\paynow\payment\customer\YSCardToken();
$second->set_token( 'card-token-B' );
$second->set_gateway_id( 'ys_paynow_credit_subscription' );
$second->set_user_id( $user );
$second->set_last4( '5555' );
$second->set_card_type( 'MASTERCARD' );
$second->set_customer( YSCustomers::of( $user, 'sandbox' ) );
$second->set_env( 'sandbox' );
$second->save();
WC_Payment_Tokens::set_users_default( $user, $second->get_id() );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'declined', 'success' ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '試兩張', $count + 2, YSPaynowMock::count( 'charge' ) );
same( '第二張是預設卡', 'card-token-B', YSPaynowMock::last( 'charge' )['paymentMethodData']['card']['cardToken'] );
same( '入帳', 'processing', fresh( $renewal )->get_status() );
same( '備註有原因', 1, notes( $renewal, '自動扣款沒有成功' ) );

title( '續扣：兩張都被拒' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'declined' ) );
$charge( $renewal );
same( '失敗', array( 'failed', true ), array( fresh( $renewal )->get_status(), fresh( $renewal )->needs_payment() ) );
echo '    （訂閱狀態：', $status( $subscription ), "）\n";

title( '續扣失敗後顧客自己付' );
$attempt = send_onsite( fresh( $renewal ) );
ok( '重新綁卡', '' !== $attempt['customer'] );
YSPaynowMock::set( 'cards', array( array( 'token' => 'card-token-C', 'suffix' => '9999', 'card_type' => 'JCB' ), array( 'token' => 'card-token-A', 'suffix' => '4242', 'card_type' => 'VISA' ) ) );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '9999', 'cardType' => 'JCB' ) );
step( 'confirm', $renewal, array( 'attempt' => $attempt['key'] ) );
same( '入帳並恢復', array( 'processing', 'active' ), array( fresh( $renewal )->get_status(), $status( $subscription ) ) );
same( '訂閱改綁新卡', 'card-token-C', wcs_get_subscription( $subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) );

title( '續扣：PayNow 沒有開通' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'forbidden' ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '只試一次', $count + 1, YSPaynowMock::count( 'charge' ) );
same( '失敗並說明', array( 'failed', 1 ), array( fresh( $renewal )->get_status(), notes( $renewal, '還沒有開通主機扣款' ) ) );

title( '續扣：連不到 PayNow，還沒有扣款' );
$renewal = $renew( $subscription );
$plan    = array( $renewal->get_id() );
YSPaynowMock::set( 'rules', array( 'create' => 'down' ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '訂單不動，排了晚點再扣', array( 'pending', $count, 1 ), array( fresh( $renewal )->get_status(), YSPaynowMock::count( 'charge' ), on_plan( YSSubscriptions::RETRY, $plan ) ) );
ok( '一小時後', abs( as_next_scheduled_action( YSSubscriptions::RETRY, $plan, YSRecheck::GROUP ) - time() - HOUR_IN_SECONDS ) < 60 );
YSPaynowMock::set( 'rules', array() );
YSPaynowMock::set( 'charge', array( 'success' ) );
YSSubscriptions::charge_later( $renewal->get_id() );
same( '恢復後扣款成功', array( 'processing', $count + 1 ), array( fresh( $renewal )->get_status(), YSPaynowMock::count( 'charge' ) ) );
$renewal = $renew( $subscription );
$old     = fresh( $renewal );
$old->set_date_created( time() - DAY_IN_SECONDS - 60 );
$old->save();
YSPaynowMock::set( 'rules', array( 'create' => 'down' ) );
$charge( $renewal );
same( '超過一天還是連不到：改成失敗，照訂閱外掛的重試', array( 'failed', 0 ), array( fresh( $renewal )->get_status(), on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) ) );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'rules', array( 'create' => array( 'http' => 400, 'body' => array( 'status' => 400, 'message' => '金額不正確', 'result' => new stdClass() ) ) ) );
$charge( $renewal );
same( 'PayNow 明確不收：馬上失敗', array( 'failed', 0 ), array( fresh( $renewal )->get_status(), on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) ) );
YSPaynowMock::set( 'rules', array() );

title( '自動扣款過了一天還在處理中' );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'timeout' ) );
$charge( $renewal );
$attempt = attempt( $renewal );
$mails   = mails_about( $renewal );
YSRecheck::run( $renewal->get_id(), $attempt['key'], count( YSRecheck::STEPS ) - 1 );
same( '寫備註並寄信請店家核對', array( 'on-hold', 1, $mails + 1 ), array( fresh( $renewal )->get_status(), notes( $renewal, '自動扣款送出後 24 小時' ), mails_about( $renewal ) ) );
age( $renewal, $attempt['key'], DAY_IN_SECONDS + 10 );
fresh( $renewal )->update_status( 'failed' );
YSPaynowMock::set( 'charge', array( 'success' ) );
$charge( $renewal );
same( '店家確認沒扣到、改成失敗後，可以重新扣款', array( 'processing', 'active' ), array( fresh( $renewal )->get_status(), $status( $subscription ) ) );

title( '續扣時客人正在自己付' );
$renewal = $renew( $subscription );
$attempt = send_onsite( fresh( $renewal ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '訂單不動，也不扣款', array( 'pending', $count ), array( fresh( $renewal )->get_status(), YSPaynowMock::count( 'charge' ) ) );
$charge( $renewal );
same( '排了晚點再扣，只排一次', 1, on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) );
age( $renewal, $attempt['key'], 1000 );
YSPaynowMock::set( 'charge', array( 'success' ) );
YSSubscriptions::charge_later( $renewal->get_id() );
same( '客人沒有做完：晚點扣款成功', array( 'processing', $count + 1 ), array( fresh( $renewal )->get_status(), YSPaynowMock::count( 'charge' ) ) );
YSSubscriptions::charge_later( $renewal->get_id() );
same( '已經付清就不再扣', $count + 1, YSPaynowMock::count( 'charge' ) );

title( '續扣時才查到，客人先前自己取過虛擬帳號' );
$renewal = $renew( $subscription );
$renewal->set_payment_method( $gateways['ys_paynow_atm'] );
$renewal->save();
$attempt = send_onsite( $renewal );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'amount' => 300, 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS ) ) ) ) ) );
$renewal = fresh( $renewal );
$renewal->set_payment_method( $gateway );
$renewal->save();
$count = YSPaynowMock::count( 'charge' );
$was   = $status( $subscription );
$charge( $renewal );
same( '不扣款，等客人繳費', array( $count, 'on-hold', 'ys_paynow_atm' ), array( YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status(), fresh( $renewal )->get_payment_method() ) );
YSPaynowMock::intent( $attempt['intent'], array( 'payment' => array( 'status' => 'Expired' ) ) );
YSRecheck::run( $renewal->get_id(), $attempt['key'] );
$saved = wcs_get_subscription( $subscription->get_id() );
same( '過期沒有繳：只取消這一期的訂單，訂閱照舊自動扣款', array( 'cancelled', $was, 'ys_paynow_credit_subscription', false ), array( fresh( $renewal )->get_status(), $saved->get_status(), $saved->get_payment_method(), $saved->is_manual() ) );

title( '建立扣款的同時客人按了付款' );
$renewal = $renew( $subscription );
$ready   = step( 'prepare', $renewal );
$inside  = null;
YSPaynowMock::$before['create'] = function () use ( $renewal, $ready, &$inside ) {
	YSPaynowMock::$before = array();
	$inside               = step( 'check', $renewal, array( 'attempt' => $ready['attempt'] ) );
};
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '讓客人付，不自動扣款', array( array( 'ok' => true ), $count, 'pending', 1 ), array( $inside, YSPaynowMock::count( 'charge' ), fresh( $renewal )->get_status(), on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) ) );
YSPaynowMock::succeed( attempt( $renewal, $ready['attempt'] )['intent'] );
YSSubscriptions::charge_later( $renewal->get_id() );
same( '客人付成功：入帳，不再扣款', array( 'processing', $count ), array( fresh( $renewal )->get_status(), YSPaynowMock::count( 'charge' ) ) );

title( '建立扣款的同時，通知說客人先前自己付的那一筆付款成功' );
$renewal = $renew( $subscription );
$attempt = send_onsite( fresh( $renewal ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'meta' => array( 'respCode' => '51' ) ) ) );
step( 'confirm', $renewal, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
YSPaynowMock::$before['create'] = function () use ( $renewal, $attempt ) {
	YSPaynowMock::$before = array();
	YSRecheck::claim( $renewal->get_id(), $attempt['key'] );
};
$count = YSPaynowMock::count( 'charge' );
$charge( $renewal );
same( '不扣款，晚點再看', array( $count, 1 ), array( YSPaynowMock::count( 'charge' ), on_plan( YSSubscriptions::RETRY, array( $renewal->get_id() ) ) ) );

title( '等著晚點再扣時，客人取消了訂閱' );
list( , $other ) = $subscribe( $user );
$other->update_status( 'active' );
$renewal = $renew( $other );
wcs_get_subscription( $other->get_id() )->update_status( 'cancelled' );
$count = YSPaynowMock::count( 'charge' );
YSSubscriptions::charge_later( $renewal->get_id() );
same( '不扣款', $count, YSPaynowMock::count( 'charge' ) );

title( '首期 0 元、換卡' );
$_POST = array( 'ys_paynow_card' => (string) $second->get_id() );
list( $free, $free_subscription ) = $subscribe( $user, 0 );
$result = $gateway->process_payment( $free->get_id() );
same( '不用刷卡', array( 'success', 'card-token-B' ), array( $result['result'], wcs_get_subscription( $free_subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) ) );
$result = $gateway->process_payment( $subscription->get_id() );
same( '換卡', array( 'success', 'card-token-B' ), array( $result['result'], wcs_get_subscription( $subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) ) );
$stranger = make_user();
$foreign  = new \yangsheep\paynow\payment\customer\YSCardToken();
$foreign->set_token( 'card-token-X' );
$foreign->set_gateway_id( 'ys_paynow_credit_subscription' );
$foreign->set_user_id( $stranger );
$foreign->set_last4( '0000' );
$foreign->set_customer( 'cus-x' );
$foreign->set_env( 'sandbox' );
$foreign->save();
$_POST   = array( 'ys_paynow_card' => (string) $foreign->get_id() );
$refused = false;
try {
	$gateway->process_payment( $subscription->get_id() );
} catch ( \Exception $e ) {
	$refused = true;
}
same( '不能用別人的卡', array( true, 'card-token-B' ), array( $refused, wcs_get_subscription( $subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) ) );
$_POST = array();

title( '區塊結帳不列出 PayNow 的卡' );
$listed = function () use ( $user ) {
	$ours = array();
	foreach ( wc_get_customer_saved_methods_list( $user ) as $items ) {
		foreach ( $items as $item ) {
			$ours[] = $item['method']['gateway'];
		}
	}
	return in_array( 'ys_paynow_credit_subscription', $ours, true );
};
same( '結帳時不列', false, $listed() );
add_filter( 'woocommerce_is_account_page', '__return_true' );
same( '我的帳號照樣列', true, $listed() );
remove_filter( 'woocommerce_is_account_page', '__return_true' );

title( '同步卡片、刪卡' );
$known = count( YSCards::of_user( $user ) );
YSPaynowMock::set( 'cards', array( array( 'token' => 'card-token-D', 'suffix' => '1234', 'card_type' => 'VISA' ), array( 'token' => 'card-token-A', 'suffix' => '4242', 'card_type' => 'VISA' ) ) );
same( '補上本站沒有的', array( 1, $known + 1 ), array( YSCards::sync( $user ), count( YSCards::of_user( $user ) ) ) );
same( '再同步沒有新的', 0, YSCards::sync( $user ) );
YSPaynowMock::set( 'rules', array( 'cards' => 'down' ) );
same( '問不到', null, YSCards::sync( $user ) );
YSPaynowMock::set( 'rules', array() );
$second->delete();
same( '刪卡後換顧客編號', '', YSCustomers::of( $user, 'sandbox' ) );

title( '定期扣款一定要記得住卡片' );
$newcomer = make_user();
wp_set_current_user( $newcomer );
list( $order ) = $subscribe( $newcomer );
YSPaynowMock::set( 'rules', array( 'customer' => 'down' ) );
$creates = YSPaynowMock::count( 'create' );
ok( '建立不了會員資料：不讓顧客付', isset( step( 'prepare', $order )['error'] ) );
same( '有備註，沒有建立付款', array( 1, $creates ), array( notes( $order, '存不了卡片' ), YSPaynowMock::count( 'create' ) ) );
YSPaynowMock::set( 'rules', array() );
same( '恢復後可以付', true, step( 'prepare', $order )['ok'] ?? null );
wp_set_current_user( 0 );
ok( '沒有登入不能付', false !== strpos( step( 'prepare', $order )['error'] ?? '', '登入' ) );
wp_set_current_user( $user );
ok( '別的會員也不能付', false !== strpos( step( 'prepare', $order )['error'] ?? '', '登入' ) );

title( 'PayNow 沒有開通存卡' );
YSPaynowMock::set( 'card_token_open', false );
list( $order ) = $subscribe( $user );
ok( '不讓顧客付', isset( step( 'prepare', $order )['error'] ) );
same( '告訴店家', 1, notes( $order, '開通存卡' ) );
YSPaynowMock::set( 'card_token_open', true );

title( '會員記住卡片（一次付清）' );
$order  = make_order( 'ys_paynow_credit', 800, $user );
$_POST  = array( 'ys_paynow_save_card' => '1' );
$gateways['ys_paynow_credit']->process_payment( $order->get_id() );
$_POST  = array();
$attempt = send_onsite( $order );
ok( '帶顧客編號', '' !== $attempt['customer'] );
$order  = make_order( 'ys_paynow_credit', 800, $user );
$gateways['ys_paynow_credit']->process_payment( $order->get_id() );
$attempt = send_onsite( $order );
same( '沒勾就不帶', '', $attempt['customer'] );
$new_user = make_user();
wp_set_current_user( $new_user );
$order = make_order( 'ys_paynow_credit', 800, $new_user );
$_POST = array( 'ys_paynow_save_card' => '1' );
$gateways['ys_paynow_credit']->process_payment( $order->get_id() );
$_POST = array();
YSPaynowMock::set( 'rules', array( 'customer' => 'down' ) );
$ready = step( 'prepare', $order );
same( '會員資料建不起來：照樣可以付，重新整理也沿用同一筆', array( true, $ready['attempt'] ?? '' ), array( $ready['ok'] ?? null, step( 'prepare', $order )['attempt'] ?? null ) );
YSPaynowMock::set( 'rules', array() );
ok( '恢復後換成會記住卡片的一筆', '' !== attempt( $order, step( 'prepare', $order )['attempt'] )['customer'] );
wp_set_current_user( 0 );

title( '入帳後，別的外掛發生程式錯誤' );
$member = make_user();
wp_set_current_user( $member );
list( $order, $subscription ) = $subscribe( $member );
YSPaynowMock::set( 'cards', array( array( 'token' => 'card-token-E', 'suffix' => '4242', 'card_type' => 'VISA' ) ) );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
$answer = other_plugin_breaks(
	function () use ( $order, $attempt ) {
		return step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
	}
);
same( '首次付款：卡片照樣綁到訂閱', array( true, 'card-token-E' ), array( isset( $answer['redirect'] ), wcs_get_subscription( $subscription->get_id() )->get_meta( YSOrderMeta::CARD_TOKEN ) ) );
$renewal = $renew( $subscription );
YSPaynowMock::set( 'charge', array( 'success' ) );
other_plugin_breaks(
	function () use ( $charge, $renewal ) {
		$charge( $renewal );
	}
);
same( '續扣：入帳，並請店家檢查', array( 'processing', 1 ), array( fresh( $renewal )->get_status(), notes( $renewal, '別的外掛壞了' ) ) );
