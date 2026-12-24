<?php
// 站內付：信用卡、分期、虛擬帳號、超商、LINE Pay、Apple Pay

use yangsheep\paynow\payment\admin\YSOrderMetaBox;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSOrderDisplay;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderMeta;

title( '信用卡付款成功' );
$order   = make_order( 'ys_paynow_credit' );
$result  = WC()->payment_gateways()->payment_gateways()['ys_paynow_credit']->process_payment( $order->get_id() );
same( '結帳回傳訂單', array( 'success', $order->get_id(), $order->get_order_key(), false ), array( $result['result'], $result['ys_paynow_order'], $result['ys_paynow_key'], $result['ys_paynow_member'] ) );
$attempt = send_onsite( $order );
$body    = YSPaynowMock::last( 'create' );
same( '送出的金額是整數', 1250, $body['amount'] );
same( '付款方式', array( 'CreditCard' ), $body['allowedPaymentMethods'] );
same( '訪客不帶顧客編號', false, isset( $body['customer'] ) );
same( '信用卡不能關掉帳單欄位', false, isset( $body['isBillToRequiredMethods'] ) );
ok( '通知網址', false !== strpos( $body['webhookUrl'], '/wc-api/ys_paynow_payment_webhook' ) );
ok( '回跳網址不帶訂單鑰匙', false === strpos( $body['resultUrl'], $order->get_order_key() ) );
same( '狀態是已送出', YSAttempts::STATE_SENT, $attempt['state'] );
ok( '有未完成記號', fresh( $order )->get_meta( YSOrderMeta::PENDING ) );
ok( '排了補查', as_next_scheduled_action( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 0 ), YSRecheck::GROUP ) );
YSPaynowMock::succeed( $attempt['intent'] );
$answer = step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
ok( '到感謝頁', isset( $answer['redirect'] ) && false !== strpos( $answer['redirect'], 'order-received' ) );
$saved = fresh( $order );
same( '訂單處理中', 'processing', $saved->get_status() );
same( '入帳一次', 1, completed( $order ) );
same( '交易編號', attempt( $order )['txn'], $saved->get_transaction_id() );
same( '記號清掉', '', (string) $saved->get_meta( YSOrderMeta::PENDING ) );
same( '卡片末四碼', '4242', $saved->get_meta( YSOrderMeta::CARD )['last4'] );
ok( '訂單明細有末四碼', false !== strpos( $saved->get_order_item_totals()['payment_method']['value'], '4242' ) );

title( '付款後的重複與亂序通知' );
same( '重複成功', Applier::PAID, YSRecheck::check( $order->get_id(), attempt( $order ), 'webhook' ) );
same( '沒有第二次入帳', 1, completed( $order ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'failed', 'payment' => array( 'status' => 'Failed' ) ) );
same( '後到的失敗不算', Applier::PAID, YSRecheck::check( $order->get_id(), attempt( $order ), 'webhook' ) );
same( '仍是處理中', 'processing', fresh( $order )->get_status() );
ok( '已付款的訂單不能再準備付款', isset( step( 'prepare', $order )['redirect'] ) );

title( '入帳後，別的外掛發生程式錯誤' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'] );
$mails  = mails_with( '別的外掛壞了' );
$answer = other_plugin_breaks(
	function () use ( $order, $attempt ) {
		return step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
	}
);
ok( '客人照樣到感謝頁', isset( $answer['redirect'] ) && false !== strpos( $answer['redirect'], 'order-received' ) );
same( '照樣入帳', array( 'processing', YSAttempts::STATE_PAID ), array( fresh( $order )->get_status(), attempt( $order )['state'] ) );
same( '請店家檢查：備註與信各一則', array( 1, $mails + 1 ), array( notes( $order, '別的外掛壞了' ), mails_with( '別的外掛壞了' ) ) );
same( '再通知一次：不重複提醒', array( Applier::PAID, 1 ), array( YSRecheck::check( $order->get_id(), attempt( $order ), 'webhook' ), notes( $order, '別的外掛壞了' ) ) );

title( '刷卡失敗後再刷一次' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'amount' => 1250, 'meta' => '{"RespCode":"51"}' ) ) );
$answer = step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
ok( '請顧客再試', ! empty( $answer['reload'] ) && '' !== $answer['message'] );
same( '訂單仍待付款', 'pending', fresh( $order )->get_status() );
same( '備註一則', 1, notes( $order, '代碼 51' ) );
same( '再查一次不重複記', 1, ( YSRecheck::check( $order->get_id(), attempt( $order ), 'recheck' ) ? notes( $order, '代碼 51' ) : 0 ) );
$creates = YSPaynowMock::count( 'create' );
$again   = send_onsite( $order );
same( '換新的一筆，兩次的結果不會混在一起', array( true, $creates + 1 ), array( $again['key'] !== $attempt['key'], YSPaynowMock::count( 'create' ) ) );
YSPaynowMock::succeed( $again['intent'] );
ok( '第二次成功', isset( step( 'confirm', $order, array( 'attempt' => $again['key'] ) )['redirect'] ) );
same( '處理中', 'processing', fresh( $order )->get_status() );
same( '失敗原因清掉', '', (string) fresh( $order )->get_meta( YSOrderMeta::LAST_ERROR ) );
same( '第一次的失敗再通知一次：訂單不變', array( Applier::PAID, 'processing' ), array( YSRecheck::check( $order->get_id(), attempt( $order, $attempt['key'] ), 'webhook' ), fresh( $order )->get_status() ) );

title( '一個付款單號只能送出一次' );
$order  = make_order( 'ys_paynow_credit' );
$first  = step( 'prepare', $order );
$second = step( 'prepare', $order );
same( '還沒按付款的可以沿用', $first['attempt'], $second['attempt'] );
same( '第一個分頁送出', array( 'ok' => true ), step( 'check', $order, array( 'attempt' => $first['attempt'] ) ) );
ok( '第二個分頁要等', ! empty( step( 'check', $order, array( 'attempt' => $second['attempt'] ) )['wait'] ) );
age( $order, $first['attempt'], 120 );
ok( '過一會再送同一個單號：重新載入', ! empty( step( 'check', $order, array( 'attempt' => $second['attempt'] ) )['reload'] ) );
$third = step( 'prepare', $order );
ok( '拿到新的單號', $third['attempt'] !== $first['attempt'] );
$credit = WC()->payment_gateways()->payment_gateways()['ys_paynow_credit'];
$other  = $credit->create_payment( fresh( $order ) );
$inside = null;
YSPaynowMock::$before['query'] = function () use ( $order, $other, &$inside ) {
	YSPaynowMock::$before = array();
	$inside               = step( 'check', $order, array( 'attempt' => $other['key'] ) );
};
$outside = step( 'check', $order, array( 'attempt' => $third['attempt'] ) );
same( '兩個分頁同一瞬間送出不同單號，只放行一個', array( array( 'ok' => true ), true ), array( $inside, ! empty( $outside['wait'] ) ) );

title( '表單沒有送出（例如欄位沒填）' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
same( '沒有付款', array( 'unpaid' => true ), step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) ) );
same( '退回未送出', YSAttempts::STATE_NEW, attempt( $order )['state'] );
same( '可以馬上再付', true, step( 'prepare', $order )['ok'] ?? null );

title( '元件出錯，不知道有沒有送出' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$maybe   = array( 'attempt' => $attempt['key'], 'ended' => 'maybe' );
same( '剛送出：先請顧客等，不讓他馬上再付', array( true, YSAttempts::STATE_SENT ), array( step( 'confirm', $order, $maybe )['wait'] ?? null, attempt( $order )['state'] ) );
age( $order, $attempt['key'], 61 );
same( '一分鐘後還是沒有這筆交易：可以再按', array( array( 'unpaid' => true ), YSAttempts::STATE_NEW ), array( step( 'confirm', $order, $maybe ), attempt( $order )['state'] ) );
$creates = YSPaynowMock::count( 'create' );
same( '沿用同一筆', array( $attempt['key'], $creates ), array( step( 'prepare', $order )['attempt'] ?? null, YSPaynowMock::count( 'create' ) ) );
YSPaynowMock::succeed( $attempt['intent'] );
ok( 'PayNow 晚一點才出現那筆交易：再按付款時直接到感謝頁', isset( step( 'check', $order, array( 'attempt' => $attempt['key'] ) )['redirect'] ) );
same( '入帳一次', array( 'processing', 1 ), array( fresh( $order )->get_status(), completed( $order ) ) );

$ended = function ( $order ) {
	$attempt = send_onsite( $order );
	step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) );
	return $attempt;
};
$order   = make_order( 'ys_paynow_credit' );
$attempt = $ended( $order );
YSPaynowMock::succeed( $attempt['intent'] );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '顧客離開了，排程也查得到', array( 'processing', 1 ), array( fresh( $order )->get_status(), completed( $order ) ) );

$order   = make_order( 'ys_paynow_credit' );
$attempt = $ended( $order );
ob_start();
YSOrderMetaBox::render( fresh( $order ) );
$box = ob_get_clean();
same( '後台寫送出過、沒有付成', array( true, false ), array( false !== strpos( $box, '沒有付成' ), strpos( $box, '沒有按下付款' ) ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
$answer = step( 'prepare', $order );
same( '其實送到了、還在處理：請顧客等，可以說沒有完成', array( true, true, YSAttempts::STATE_SENT ), array( $answer['wait'] ?? null, $answer['again'] ?? null, attempt( $order )['state'] ) );
ok( '回到「還在等結果的訂單」', fresh( $order )->get_meta( YSOrderMeta::PENDING ) );
same( '說沒有完成就能重新付款', true, step( 'prepare', $order, array( 'again' => '1' ) )['ok'] ?? null );

$order   = make_order( 'ys_paynow_credit' );
$attempt = $ended( $order );
age( $order, $attempt['key'], 3600 );
$count = YSPaynowMock::count( 'query' );
YSRecheck::run( $order->get_id(), $attempt['key'], 2 );
same( '一小時那次照樣查', $count + 1, YSPaynowMock::count( 'query' ) );
age( $order, $attempt['key'], 3600 );
YSRecheck::run( $order->get_id(), $attempt['key'], 3 );
same( '兩小時後不再查，也不寄信', array( $count + 1, 0 ), array( YSPaynowMock::count( 'query' ), mails_about( $order ) ) );

title( '沿用還沒按過付款的那一筆' );
$order  = make_order( 'ys_paynow_credit' );
$first  = step( 'prepare', $order )['attempt'];
$intent = attempt( $order )['intent'];
YSPaynowMock::intent( $intent, array( 'payment' => array( 'status' => 'Draft', 'amount' => 1250 ) ) );
same( 'PayNow 帶著狀態是 Draft 的付款內容，也沿用', $first, step( 'prepare', $order )['attempt'] ?? null );
YSPaynowMock::intent( $intent, array( 'payment' => array( 'status' => 'Failed' ) ) );
ok( '刷過卡的不沿用', $first !== ( step( 'prepare', $order )['attempt'] ?? $first ) );

title( '區塊結帳的付款頁網址帶著顧客選的方式' );
foreach ( array( 'ys_paynow_credit', 'paynow-credit' ) as $id ) {
	$order   = make_order( $id );
	$gateway = WC()->payment_gateways()->payment_gateways()[ $id ];
	same( $id . '：一般結帳不帶', false, strpos( $gateway->process_payment( $order->get_id() )['redirect'], 'ys_paynow_method' ) );
	$order->set_created_via( 'store-api' );
	$order->save();
	ok( $id . '：區塊結帳有帶方式與時間', preg_match( '/[?&]ys_paynow_method=' . $id . '\.\d{10}(&|$)/', $gateway->process_payment( $order->get_id() )['redirect'] ) );
}

title( 'PayNow 沒有回應' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
ok( '請顧客等', ! empty( step( 'confirm', $order, array( 'attempt' => $attempt['key'], 'ended' => 'sure' ) )['wait'] ) );
ok( '還不確定時不能再付', ! empty( step( 'prepare', $order )['wait'] ) );
$answer = step( 'prepare', $order, array( 'again' => '1' ) );
same( '說沒完成也不能，也不顯示重新付款（問不到答案）', array( true, false ), array( $answer['wait'] ?? null, $answer['again'] ?? null ) );
same( '訂單不動', 'pending', fresh( $order )->get_status() );
same( '逾時取消先擋下', false, apply_filters( 'woocommerce_cancel_unpaid_order', true, fresh( $order ) ) );
YSPaynowMock::set( 'rules', array( 'query' => 'html' ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '錯誤頁也不動', 'pending', fresh( $order )->get_status() );
ok( '排下一次', as_next_scheduled_action( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 1 ), YSRecheck::GROUP ) );
YSPaynowMock::set( 'rules', array() );
YSPaynowMock::succeed( $attempt['intent'] );
YSRecheck::run( $order->get_id(), $attempt['key'], 1 );
same( '補查入帳', 'processing', fresh( $order )->get_status() );

title( '銀行驗證做到一半離開' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
$answer = step( 'prepare', $order );
same( '先請顧客等，可以說沒有完成', array( true, true ), array( $answer['wait'] ?? null, $answer['again'] ?? null ) );
$left = send_onsite( $order, array( 'again' => '1' ) );
ok( '重新付款用新的一筆', $left['key'] !== $first['key'] );
ok( '記在前一筆上', attempt( $order, $first['key'] )['let_go'] );
same( '新的一筆沒有這個記號', 0, attempt( $order, $left['key'] )['let_go'] );
YSPaynowMock::intent( $left['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
ok( '新的一筆也做到一半：要再問一次', ! empty( step( 'prepare', $order )['wait'] ) );
$second = send_onsite( $order, array( 'again' => '1' ) );
YSPaynowMock::succeed( $second['intent'] );
ok( '第三筆成功', isset( step( 'confirm', $order, array( 'attempt' => $second['key'] ) )['redirect'] ) );
YSPaynowMock::succeed( $first['intent'], array(), array( 'lastFourDigitsOfCard' => '9999' ) );
$mails = mails_about( $order );
same( '第一筆後來也成功：記為重複', Applier::DUPLICATE, YSRecheck::check( $order->get_id(), attempt( $order, $first['key'] ), 'webhook' ) );
same( '訂單不變', array( 'processing', 1 ), array( fresh( $order )->get_status(), completed( $order ) ) );
same( '卡片資料不變', '4242', fresh( $order )->get_meta( YSOrderMeta::CARD )['last4'] );
same( '寄信給店家', $mails + 1, mails_about( $order ) );
same( '重複的再通知一次不重寄', array( Applier::DUPLICATE, $mails + 1 ), array( YSRecheck::check( $order->get_id(), attempt( $order, $first['key'] ), 'webhook' ), mails_about( $order ) ) );

title( '查完一天還沒有結果' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
$mails = mails_about( $order );
YSRecheck::run( $order->get_id(), $attempt['key'], 4 );
same( '停在銀行驗證：只寫備註，不寄信', array( 1, $mails ), array( notes( $order, '通常是沒有做完銀行驗證' ), mails_about( $order ) ) );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 4 );
same( '問不到：備註加寄信', array( 1, $mails + 1, 'pending' ), array( notes( $order, '還是查不到結果' ), mails_about( $order ), fresh( $order )->get_status() ) );
YSPaynowMock::set( 'rules', array() );

title( '金額不符' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'], array( 'amount' => 1000 ) );
same( '待核對', Applier::REVIEW, YSRecheck::check( $order->get_id(), $attempt, 'webhook' ) );
$saved = fresh( $order );
same( '保留、沒有入帳', array( 'on-hold', 0 ), array( $saved->get_status(), completed( $order ) ) );
ok( '有原因', $saved->get_meta( YSOrderMeta::REVIEW ) );
ok( '寄信給店家', mails_about( $order ) );
ok( '顧客到感謝頁，不會再付', isset( step( 'prepare', $order )['redirect'] ) );

title( '付款後店家改過金額' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$changed = fresh( $order );
foreach ( $changed->get_items( 'fee' ) as $item ) {
	$item->set_total( '2000' );
	$item->save();
}
$changed->calculate_totals( false );
YSPaynowMock::succeed( $attempt['intent'] );
same( '待核對', Applier::REVIEW, YSRecheck::check( $order->get_id(), $attempt, 'webhook' ) );

title( '付款前金額變了' );
$order = make_order( 'ys_paynow_credit' );
$ready = step( 'prepare', $order );
$changed = fresh( $order );
foreach ( $changed->get_items( 'fee' ) as $item ) {
	$item->set_total( '999' );
	$item->save();
}
$changed->calculate_totals( false );
ok( '要重新載入', ! empty( step( 'check', $order, array( 'attempt' => $ready['attempt'] ) )['reload'] ) );
$new = step( 'prepare', $order );
ok( '換新的一筆', $new['attempt'] !== $ready['attempt'] );
same( '新金額', 999, YSPaynowMock::last( 'create' )['amount'] );

title( '取消後才收到錢' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
fresh( $order )->update_status( 'cancelled' );
YSPaynowMock::succeed( $attempt['intent'] );
same( '待核對', Applier::REVIEW, YSRecheck::check( $order->get_id(), $attempt, 'webhook' ) );
same( '改成保留', 'on-hold', fresh( $order )->get_status() );

title( '店家先手動改成已付款' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
fresh( $order )->payment_complete( 'MANUAL-1' );
YSPaynowMock::succeed( $attempt['intent'] );
same( '記為重複', Applier::DUPLICATE, YSRecheck::check( $order->get_id(), $attempt, 'webhook' ) );
same( '交易編號不覆蓋', 'MANUAL-1', fresh( $order )->get_transaction_id() );

title( '改用貨到付款的訂單，後來又收到 PayNow 的錢' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$changed = fresh( $order );
$changed->set_payment_method( 'cod' );
$changed->set_status( 'processing' );
$changed->save();
YSPaynowMock::succeed( $attempt['intent'] );
same( '重複付款', Applier::DUPLICATE, YSRecheck::check( $order->get_id(), $attempt, 'webhook' ) );
$saved = fresh( $order );
same( '交易編號只寫在備註，不寫到別家付款方式的訂單', array( '', 1 ), array( $saved->get_transaction_id(), notes( $order, attempt( $order )['txn'] ) ) );
$saved->update_meta_data( YSOrderMeta::CARD, array( 'last4' => '4242' ) );
$rows = array( 'payment_method' => array( 'value' => '貨到付款' ) );
same( '不會顯示「貨到付款（末四碼）」', $rows, YSOrderDisplay::totals( $rows, $saved ) );

title( '分期' );
$order   = make_order( 'ys_paynow_installment', 6000 );
$attempt = send_onsite( $order );
same( '期數', array( 3, 6 ), YSPaynowMock::last( 'create' )['allowInstallments'] );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'installments' => 6 ) );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
ok( '明細有期數', false !== strpos( fresh( $order )->get_order_item_totals()['payment_method']['value'], '分 6 期' ) );

title( '虛擬帳號' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
$body    = YSPaynowMock::last( 'create' );
same( '期限與免填帳單', array( 3, array( 'ATM' => false ) ), array( $body['expireDays'], $body['isBillToRequiredMethods'] ) );
$due = time() + 3 * DAY_IN_SECONDS;
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'amount' => 1250, 'transactionNo' => '8000001100000000001', 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'bankName' => '第一銀行', 'bankBranchName' => '營業部', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', $due ) ) ) ) ) );
ok( '到感謝頁', isset( step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) )['redirect'] ) );
same( '保留等繳費', array( 'on-hold', YSAttempts::STATE_WAITING ), array( fresh( $order )->get_status(), attempt( $order )['state'] ) );
$info = YSOrderDisplay::how_to_pay( fresh( $order ) );
same( '顯示帳號', '96123456789012', $info['rows']['轉帳帳號'] ?? null );
same( '顯示銀行', '007 第一銀行 營業部', $info['rows']['銀行代碼'] ?? null );
same( '顯示金額', 'NT$1,250', $info['rows']['繳費金額'] ?? null );
same( '同一結果再來不重複備註', 1, ( YSRecheck::check( $order->get_id(), attempt( $order ), 'webhook' ) ? notes( $order, '已取號' ) : 0 ) );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '' ) );
same( '繳費後入帳', Applier::PAID, YSRecheck::check( $order->get_id(), attempt( $order ), 'webhook' ) );
same( '繳費資訊收起來', array(), YSOrderDisplay::how_to_pay( fresh( $order ) ) );

title( '虛擬帳號過期' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', $due ) ) ) ) ) );
YSRecheck::check( $order->get_id(), $attempt, 'browser' );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Expired' ) ) );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '取消訂單', array( 'cancelled', YSAttempts::STATE_EXPIRED ), array( fresh( $order )->get_status(), attempt( $order )['state'] ) );
fresh( $order )->update_status( 'on-hold' );
same( '店家重新打開後按查詢：說明已過期，不會再取消一次', array( Applier::EXPIRED, 'on-hold' ), array( YSOrderMetaBox::look_up( fresh( $order ) ), fresh( $order )->get_status() ) );
YSPaynowMock::succeed( $attempt['intent'], array(), array( 'lastFourDigitsOfCard' => '' ) );
same( '其實有繳費：照樣入帳', array( Applier::PAID, 'processing' ), array( YSOrderMetaBox::look_up( fresh( $order ) ), fresh( $order )->get_status() ) );

title( '「向 PayNow 查詢」以最新的一筆說明' );
$order = make_order( 'ys_paynow_credit' );
$first = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'amount' => 1250 ) ) );
step( 'confirm', $order, array( 'attempt' => $first['key'], 'ended' => 'sure' ) );
$second = send_onsite( $order );
YSPaynowMock::intent( $second['intent'], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
same( '最新的還在處理，較早的失敗', Applier::PROCESSING, YSOrderMetaBox::look_up( fresh( $order ) ) );
YSPaynowMock::succeed( $first['intent'] );
same( '較早的其實有收到', array( Applier::PAID, 'processing' ), array( YSOrderMetaBox::look_up( fresh( $order ) ), fresh( $order )->get_status() ) );
YSPaynowMock::succeed( $second['intent'] );
same( '兩筆都收到', Applier::DUPLICATE, YSOrderMetaBox::look_up( fresh( $order ) ) );
same( '都查完了', 'none', YSOrderMetaBox::look_up( fresh( $order ) ) );
$order  = make_order( 'ys_paynow_credit' );
$failed = array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'amount' => 1250 ) );
$first  = send_onsite( $order );
YSPaynowMock::intent( $first['intent'], $failed );
step( 'confirm', $order, array( 'attempt' => $first['key'], 'ended' => 'sure' ) );
$second = send_onsite( $order );
YSPaynowMock::intent( $second['intent'], $failed );
step( 'confirm', $order, array( 'attempt' => $second['key'], 'ended' => 'sure' ) );
YSPaynowMock::succeed( $first['intent'], array( 'amount' => 1000 ) );
same( '前一筆收到錢但金額不符', Applier::REVIEW, YSRecheck::check( $order->get_id(), attempt( $order, $first['key'] ), 'webhook' ) );
same( '有一筆待核對時，不說沒有付款', array( 'none', 'on-hold' ), array( YSOrderMetaBox::look_up( fresh( $order ) ), fresh( $order )->get_status() ) );

title( '虛擬帳號過期，但客人換了付款方式或已付別筆' );
$wait_atm = function ( $order ) use ( $due ) {
	$attempt = send_onsite( $order );
	YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', $due ) ) ) ) ) );
	YSRecheck::check( $order->get_id(), $attempt, 'browser' );
	return $attempt;
};
$expire = function ( $order, $attempt ) {
	YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Expired' ) ) );
	YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
	return array( fresh( $order )->get_status(), attempt( $order, $attempt['key'] )['state'] );
};
$order    = make_order( 'ys_paynow_atm' );
$attempt  = $wait_atm( $order );
$switched = fresh( $order );
$switched->set_payment_method( WC()->payment_gateways()->payment_gateways()['bacs'] );
$switched->save();
same( '改用別的方式：不取消', array( 'on-hold', YSAttempts::STATE_EXPIRED ), $expire( $order, $attempt ) );
$order    = make_order( 'ys_paynow_credit' );
$card     = send_onsite( $order );
age( $order, $card['key'], 120 );
$switched = fresh( $order );
$switched->set_payment_method( WC()->payment_gateways()->payment_gateways()['ys_paynow_atm'] );
$switched->save();
$attempt = $wait_atm( $order );
YSPaynowMock::succeed( $card['intent'], array( 'amount' => 1000 ) );
same( '前一次刷卡其實有收到，金額不符', Applier::REVIEW, YSRecheck::check( $order->get_id(), attempt( $order, $card['key'] ), 'webhook' ) );
same( '有一筆待核對：不取消', array( 'on-hold', YSAttempts::STATE_EXPIRED ), $expire( $order, $attempt ) );

title( '訂單轉成保留時，別的外掛發生程式錯誤' );
$review  = '請核對後再出貨或退款';
$mails   = mails_with( $review );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'], array( 'amount' => 1000 ) );
$check = function () use ( &$order, &$attempt ) {
	return YSRecheck::check( $order->get_id(), $attempt, 'webhook' );
};
$stopped = false;
try {
	other_plugin_breaks( $check, 'woocommerce_before_order_object_save' );
} catch ( \TypeError $e ) {
	$stopped = true;
}
same( '連訂單都存不了：不當成處理過', array( true, 'pending', YSAttempts::STATE_SENT ), array( $stopped, fresh( $order )->get_status(), attempt( $order )['state'] ) );
$outcome = other_plugin_breaks( $check, 'woocommerce_order_status_on-hold' );
same( '金額不符：照樣保留並寄信給店家', array( Applier::REVIEW, 'on-hold', $mails + 1 ), array( $outcome, fresh( $order )->get_status(), mails_with( $review ) ) );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
YSPaynowMock::succeed( $attempt['intent'], array( 'amount' => 1000 ) );
$outcome = other_plugin_breaks( $check, 'pre_post_update' );
$is_new  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
same( '舊版訂單儲存停在寫狀態之前：請店家手動修改', array( Applier::REVIEW ) + ( $is_new ? array( 1 => 'on-hold', 2 => 0 ) : array( 1 => 'pending', 2 => 1 ) ), array( $outcome, fresh( $order )->get_status(), notes( $order, '訂單狀態沒有存成「保留」' ) ) );
$order   = make_order( 'ys_paynow_atm' );
$attempt = send_onsite( $order );
$plans   = on_plan( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 0 ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'meta' => array( 'atmInfo' => array( 'bankCode' => '007', 'virtualAccountNo' => '96123456789012', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', $due ) ) ) ) ) );
other_plugin_breaks(
	function () use ( $order, $attempt ) {
		YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
	},
	'woocommerce_order_status_on-hold'
);
same( '取號：照樣排下一次補查', array( 'on-hold', YSAttempts::STATE_WAITING, $plans + 1 ), array( fresh( $order )->get_status(), attempt( $order )['state'], on_plan( YSRecheck::HOOK, array( $order->get_id(), $attempt['key'], 0 ) ) ) );

title( '過了繳費期限，一直問不到 PayNow' );
$order   = make_order( 'ys_paynow_atm' );
$attempt = $wait_atm( $order );
$late    = fresh( $order );
$late->update_meta_data( YSOrderMeta::CODES, array( 'due' => time() - 60 ) + $late->get_meta( YSOrderMeta::CODES ) );
$late->save();
$info = YSOrderDisplay::how_to_pay( fresh( $order ) );
same( '過期後不再顯示帳號', array( '繳費期限已過', array( '繳費期限' ) ), array( $info['title'], array_keys( $info['rows'] ) ) );
age( $order, $attempt['key'], 0, time() - 5 * DAY_IN_SECONDS );
YSPaynowMock::set( 'rules', array( 'query' => 'down' ) );
$mails = mails_about( $order );
YSRecheck::run( $order->get_id(), $attempt['key'], 0 );
same( '訂單保留，請店家核對', array( 'on-hold', 1, $mails + 1 ), array( fresh( $order )->get_status(), notes( $order, '還是問不到 PayNow' ), mails_about( $order ) ) );
YSPaynowMock::set( 'rules', array() );

title( '超商代碼' );
$order   = make_order( 'ys_paynow_cvs' );
$attempt = send_onsite( $order );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending', 'meta' => array( 'convenienceStoreInfo' => array( 'codeType' => 'ibon', 'payCodeNo' => 'LLL12345678901', 'expiredAt' => gmdate( 'Y-m-d\TH:i:s\Z', $due ) ) ) ) ) );
step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) );
same( '顯示代碼', 'LLL12345678901', YSOrderDisplay::how_to_pay( fresh( $order ) )['rows']['ibon 繳費代碼'] ?? null );

title( 'LINE Pay' );
$order   = make_order( 'ys_paynow_linepay' );
$attempt = send_onsite( $order );
$line    = YSPaynowMock::last( 'create' )['linePayOnlineInfo'];
same( '商品金額合計', array( '1234567890', 1250, 1250 ), array( $line['channelId'], $line['packages'][0]['amount'], $line['packages'][0]['products'][0]['price'] ) );
YSPaynowMock::intent( $attempt['intent'], array( 'status' => 'pending_review', 'payment' => array( 'status' => 'Pending' ) ) );
ok( '還沒確認', ! empty( step( 'confirm', $order, array( 'attempt' => $attempt['key'] ) )['wait'] ) );
same( '訂單待付款', 'pending', fresh( $order )->get_status() );
YSPaynowMock::succeed( $attempt['intent'] );
same( '入帳', Applier::PAID, YSRecheck::check( $order->get_id(), $attempt, 'return' ) );

title( 'Apple Pay' );
$order   = make_order( 'ys_paynow_applepay' );
$ready   = step( 'prepare', $order );
same( 'Apple Pay 請款資料', array( 'TWD', '1250' ), array( $ready['apple']['currencyCode'], $ready['apple']['total']['amount'] ) );
same( '商家驗證', 'mock-session', step( 'apple_session', $order, array( 'attempt' => $ready['attempt'] ) )['session']['merchantSessionIdentifier'] ?? null );
same( '網域', wp_parse_url( home_url(), PHP_URL_HOST ), YSPaynowMock::last( 'apple_session' )['initiative_context'] );
ok( '壞掉的付款資料不送出', isset( step( 'apple_pay', $order, array( 'attempt' => $ready['attempt'], 'token' => 'xx' ) )['error'] ) );
same( '沒有扣款', 0, YSPaynowMock::count( 'charge' ) );
YSPaynowMock::set( 'charge', array( 'success' ) );
$token  = wp_json_encode( array( 'paymentData' => array( 'data' => 'abc' ) ) );
$answer = step( 'apple_pay', $order, array( 'attempt' => $ready['attempt'], 'token' => base64_encode( $token ) ) );
ok( '到感謝頁', isset( $answer['redirect'] ) );
$body = YSPaynowMock::last( 'charge' );
same( '扣款內容', array( 'ApplePay', 'merchant.test.mock', $token, false ), array( $body['paymentMethodType'], $body['paymentMethodData']['applePayPayload']['merchantIdentifier'], $body['paymentMethodData']['applePayPayload']['paymentToken'], $body['usePayNowSdk'] ) );
same( '處理中', 'processing', fresh( $order )->get_status() );

title( 'Apple Pay 被拒後再試' );
$order = make_order( 'ys_paynow_applepay' );
$ready = step( 'prepare', $order );
YSPaynowMock::set( 'charge', array( 'declined' ) );
ok( '請顧客再試', ! empty( step( 'apple_pay', $order, array( 'attempt' => $ready['attempt'], 'token' => base64_encode( $token ) ) )['reload'] ) );
$again = step( 'prepare', $order );
ok( '第二次用新的一筆', $again['attempt'] !== $ready['attempt'] );
YSPaynowMock::set( 'charge', array( 'success' ) );
ok( '第二次成功', isset( step( 'apple_pay', $order, array( 'attempt' => $again['attempt'], 'token' => base64_encode( $token ) ) )['redirect'] ) );

title( 'Apple Pay 送出後斷線' );
$order = make_order( 'ys_paynow_applepay' );
$ready = step( 'prepare', $order );
YSPaynowMock::set( 'rules', array( 'charge' => 'down' ) );
ok( '先請顧客等', ! empty( step( 'apple_pay', $order, array( 'attempt' => $ready['attempt'], 'token' => base64_encode( $token ) ) )['wait'] ) );
YSPaynowMock::set( 'rules', array() );
same( '還是已送出，會繼續查', YSAttempts::STATE_SENT, attempt( $order )['state'] );

title( '會員的訂單' );
$owner = make_user();
$order = make_order( 'ys_paynow_credit', 500, $owner );
$saved = fresh( $order );
$saved->update_meta_data( YSOrderMeta::SAVE_CARD, 'yes' );
$saved->save();
same( '沒登入也能付（和 WooCommerce 結帳後的付款頁相同）', true, step( 'prepare', $order )['ok'] ?? null );
same( '但是不會帶出會員存過的卡', false, isset( YSPaynowMock::last( 'create' )['customer'] ) );
wp_set_current_user( $owner );
same( '本人登入', true, step( 'prepare', $order )['ok'] ?? null );
same( '會帶出存過的卡', true, isset( YSPaynowMock::last( 'create' )['customer'] ) );
wp_set_current_user( 0 );
$_POST = array( 'order_id' => (string) $order->get_id(), 'order_key' => 'wc_order_wrong' );
$find  = new ReflectionMethod( \yangsheep\paynow\payment\handlers\YSOnsiteEndpoints::class, 'requested_order' );
if ( PHP_VERSION_ID < 80100 ) {
	$find->setAccessible( true );
}
ok( '鑰匙不對', is_array( $find->invoke( null ) ) );
$_POST = array();
