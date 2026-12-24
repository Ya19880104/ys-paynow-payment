<?php
// 跳轉付款頁：送出、結果、補查、接手舊外掛的訂單

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSOrderDisplay;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

$gateways = WC()->payment_gateways()->payment_gateways();
$open     = function ( $order ) use ( $gateways ) {
	return YSOrderLock::run( $order->get_id(), array( $gateways[ $order->get_payment_method() ], 'open_payment' ) );
};
$answer_query = function ( $key, $text ) {
	$all         = YSPaynowMock::get( 'legacy', array() );
	$all[ $key ] = $text;
	YSPaynowMock::set( 'legacy', $all );
};

title( '跳轉信用卡成功' );
$order  = make_order( 'paynow-credit' );
$fields = $open( $order );
same( '欄位', array( YSPaynowMock::WEB_NO, '1250', '01', (string) $order->get_id(), '1' ), array( $fields['WebNo'], $fields['TotalPrice'], $fields['PayType'], $fields['Note1'], $fields['EPT'] ) );
same( '檢查碼', strtoupper( sha1( YSPaynowMock::WEB_NO . $fields['OrderNo'] . '1250' . YSPaynowMock::PASSWORD ) ), $fields['PassCode'] );
ok( '單號格式', preg_match( '/^' . preg_quote( $order->get_order_number(), '/' ) . '-[0-9A-F]{5}P$/', $fields['OrderNo'] ) );
$post = legacy_post( $order, array( 'TranStatus' => 'S', 'pan_no4' => '1111' ) );
same( '成功', Applier::PAID, legacy_receive( $post ) );
same( '入帳', array( 'processing', 1, '8000001112240000001' ), array( fresh( $order )->get_status(), completed( $order ), fresh( $order )->get_transaction_id() ) );
same( '舊欄位照寫', array( 'S', '1111' ), array( fresh( $order )->get_meta( '_paynow_tran_status' ), fresh( $order )->get_meta( '_paynow_pan_no4' ) ) );
same( '同一通知再來', array( Applier::PAID, 1 ), array( legacy_receive( $post ), completed( $order ) ) );
same( '還沒向 PayNow 確認過', 0, attempt( $order )['confirmed'] );
$answer_query( $fields['OrderNo'], '1,8000001112240000009_1111_1' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
ok( '補查確認', attempt( $order )['confirmed'] );
same( '交易編號以查到的為準', '8000001112240000009', fresh( $order )->get_transaction_id() );

title( '沿用舊外掛的過濾器' );
$change = function ( $fields, $order ) {
	return array( 'OrderInfo' => '訂單 ' . $order->get_id(), 'TotalPrice' => '1', 'OrderNo' => 'X' ) + $fields;
};
$order = make_order( 'paynow-credit' );
add_filter( 'paynow_transaction_args_paynow-credit', $change, 10, 2 );
$fields = $open( $order );
remove_filter( 'paynow_transaction_args_paynow-credit', $change, 10 );
same( '可以改商品說明，不能改金額與單號', array( '訂單 ' . $order->get_id(), '1250', attempt( $order )['key'] ), array( $fields['OrderInfo'], $fields['TotalPrice'], $fields['OrderNo'] ) );
same( '照樣入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) ) );

title( '假的成功' );
$order = make_order( 'paynow-credit' );
$open( $order );
$post             = legacy_post( $order, array( 'TranStatus' => 'S' ) );
$bad              = $post;
$bad['PassCode']  = str_repeat( 'A', 40 );
same( '檢查碼不對', 'refused', legacy_receive( $bad ) );
$short = legacy_post( $order, array( 'TranStatus' => 'S' ), false );
same( '成功不接受不含結果的檢查碼', 'refused', legacy_receive( $short ) );
$other          = legacy_post( $order, array( 'TranStatus' => 'S', 'OrderNo' => $order->get_order_number() . '-ZZZZZP' ) );
same( '沒有送出過的單號', 'not_found', legacy_receive( $other ) );
same( '訂單沒變', 'pending', fresh( $order )->get_status() );

title( '成功但金額不同' );
$order = make_order( 'paynow-credit' );
$open( $order );
same( '待核對', Applier::REVIEW, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'TotalPrice' => '100' ) ) ) );
same( '保留', 'on-hold', fresh( $order )->get_status() );

title( '刷卡失敗再付' );
$order = make_order( 'paynow-credit' );
$first = $open( $order );
same( '失敗', Applier::FAILED, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'F', 'ErrDesc' => '餘額不足' ) ) ) );
same( '訂單失敗、可以再付', array( 'failed', true ), array( fresh( $order )->get_status(), fresh( $order )->needs_payment() ) );
$second = $open( fresh( $order ) );
ok( '換新單號', $first['OrderNo'] !== $second['OrderNo'] );
same( '第二次成功', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) ) );
same( '處理中', 'processing', fresh( $order )->get_status() );

title( '舊版虛擬帳號' );
$order  = make_order( 'paynow-virtual-account' );
$fields = $open( $order );
same( '要求回傳帳號', '1', $fields['AtmRespost'] ?? null );
$due = wp_date( 'Y/m/d', time() + 3 * DAY_IN_SECONDS );
same( '取號不是失敗', Applier::WAITING, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'F', 'PayType' => '03', 'BankCode' => '007', 'ATMNo' => '96100000000001', 'DueDate' => $due, 'NewDate' => wp_date( 'Y/m/d' ) ), false ) ) );
same( '保留', 'on-hold', fresh( $order )->get_status() );
same( '顯示帳號', '96100000000001', YSOrderDisplay::how_to_pay( fresh( $order ) )['rows']['轉帳帳號'] ?? null );
same( '舊欄位', array( '007', '96100000000001', $due ), array( fresh( $order )->get_meta( '_paynow_bank_code' ), fresh( $order )->get_meta( '_paynow_atm_no' ), fresh( $order )->get_meta( '_paynow_due_date' ) ) );
$answer_query( $fields['OrderNo'], '2,8000001112240000001__' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '還沒繳不會變失敗', array( 'on-hold', YSAttempts::STATE_WAITING ), array( fresh( $order )->get_status(), attempt( $order )['state'] ) );
same( '繳費後入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'PayType' => '03' ) ) ) );

title( '超商條碼過期' );
$order  = make_order( 'paynow-barcode' );
$fields = $open( $order );
legacy_receive( legacy_post( $order, array( 'TranStatus' => 'F', 'PayType' => '10', 'BarCode1' => 'A1', 'BarCode2' => 'B2', 'BarCode3' => 'C3', 'DueDate' => $due ), false ) );
ok( '有條碼連結', false !== strpos( YSOrderDisplay::how_to_pay( fresh( $order ) )['url'] ?? '', 'return_BarCode.aspx?BNO=8000001112240000001' ) );
$answer_query( $fields['OrderNo'], '2,8000001112240000001__' );
age( $order, $fields['OrderNo'], 0, time() - 2 * DAY_IN_SECONDS );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '條碼多等三天', 'on-hold', fresh( $order )->get_status() );
age( $order, $fields['OrderNo'], 0, time() - 4 * DAY_IN_SECONDS );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '過期取消', 'cancelled', fresh( $order )->get_status() );
$count = notes( $order, 'PayNow 顯示客人已經取號' );
same( '店家再查一次：維持過期', array( Applier::EXPIRED, YSAttempts::STATE_EXPIRED, 'cancelled', $count ), array( \yangsheep\paynow\payment\admin\YSOrderMetaBox::look_up( fresh( $order ) ), attempt( $order )['state'], fresh( $order )->get_status(), notes( $order, 'PayNow 顯示客人已經取號' ) ) );
same( '過期後才繳進來：保留給店家核對', array( Applier::REVIEW, 'on-hold' ), array( legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'PayType' => '10' ) ) ), fresh( $order )->get_status() ) );

title( '繳費資訊沒有傳回本站' );
$order  = make_order( 'paynow-virtual-account' );
$fields = $open( $order );
$answer_query( $fields['OrderNo'], '2,5000001111146998321_95533725300857_' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '知道取過號，訂單仍可付款', array( YSAttempts::STATE_WAITING, 'pending', true ), array( attempt( $order )['state'], fresh( $order )->get_status(), fresh( $order )->needs_payment() ) );
same( '告訴店家一次', 1, notes( $order, '繳費資訊沒有傳回本站' ) );
same( '不會被自動取消', false, apply_filters( 'woocommerce_cancel_unpaid_order', true, fresh( $order ) ) );
$answer_query( $fields['OrderNo'], '1,5000001111146998321__' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '客人照 PayNow 頁面繳費後入帳', array( 'processing', '5000001111146998321' ), array( fresh( $order )->get_status(), fresh( $order )->get_transaction_id() ) );
$order  = make_order( 'paynow-virtual-account' );
$fields = $open( $order );
$answer_query( $fields['OrderNo'], '2,5000001111146998321_95533725300857_' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
age( $order, $fields['OrderNo'], 16 * DAY_IN_SECONDS );
same( '過了查詢期限，可以自動取消', true, apply_filters( 'woocommerce_cancel_unpaid_order', true, fresh( $order ) ) );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '一直沒繳就取消', array( YSAttempts::STATE_EXPIRED, 'cancelled' ), array( attempt( $order )['state'], fresh( $order )->get_status() ) );

title( '超商條碼的通知沒有 Note1' );
$barcode = function ( array $change, array $drop = array( 'Note1' ) ) use ( $open ) {
	$order = make_order( 'paynow-barcode' );
	$open( $order );
	$post = legacy_post( $order, array( 'TranStatus' => 'S', 'PayType' => '10' ) + $change );
	return array( $order, array_diff_key( $post, array_flip( $drop ) ) );
};
list( $order, $post ) = $barcode( array() );
same( '用單號裡的訂單編號找', array( Applier::PAID, 'processing' ), array( legacy_receive( $post ), fresh( $order )->get_status() ) );
list( $order, $post ) = $barcode( array( 'BuySafeNo' => '8000001119990000055' ), array( 'Note1', 'BuysafeNo' ) );
same( '交易編號的另一種拼法', array( Applier::PAID, '8000001119990000055' ), array( legacy_receive( $post ), fresh( $order )->get_transaction_id() ) );
$numbers = function ( $number, $order ) {
	return 'PNPTEST-' . ( $order->get_id() + 1 );
};
$back    = function ( $number ) {
	return 0 === strpos( (string) $number, 'PNPTEST-' ) ? (int) substr( $number, 8 ) - 1 : $number;
};
add_filter( 'woocommerce_order_number', $numbers, 10, 2 );
add_filter( 'woocommerce_shortcode_order_tracking_order_id', $back, 5 ); // WooCommerce 在 10 會把文字清掉
list( $order, $post ) = $barcode( array() );
same( '換過訂單編號', array( 0, Applier::PAID ), array( strpos( $post['OrderNo'], 'PNPTEST-' ), legacy_receive( $post ) ) );
remove_filter( 'woocommerce_shortcode_order_tracking_order_id', $back, 5 );
list( $order, $post ) = $barcode( array() );
same( '換不回來時不處理', array( 'not_found', 'pending' ), array( legacy_receive( $post ), fresh( $order )->get_status() ) );
remove_filter( 'woocommerce_order_number', $numbers, 10 );

title( '各種代碼' );
foreach ( array( 'paynow-ibon' => array( '0', 'IBONNO', 'ibon 繳費代碼' ), 'paynow-famiport' => array( '1', 'FamiPortNo', 'FamiPort 繳費代碼' ), 'paynow-icash' => array( '2', 'icashpayno', 'icash Pay 付款代碼' ) ) as $id => $case ) {
	$order  = make_order( $id );
	$fields = $open( $order );
	same( $id . ' 種類', array( '05', $case[0] ), array( $fields['PayType'], $fields['CodeType'] ) );
	legacy_receive( legacy_post( $order, array( 'TranStatus' => 'F', 'PayType' => '05', $case[1] => 'CODE' . $case[0], 'icashpayurl' => 'https://icash.example/x?a=1&b=2' ), false ) );
	same( $id . ' 顯示', 'CODE' . $case[0], YSOrderDisplay::how_to_pay( fresh( $order ) )['rows'][ $case[2] ] ?? null );
}
$mail = function ( $plain ) use ( $order ) {
	ob_start();
	YSOrderDisplay::email( fresh( $order ), false, $plain );
	return ob_get_clean();
};
same( '純文字信的網址可以直接用', array( true, false ), array( false !== strpos( $mail( true ), 'https://icash.example/x?a=1&b=2' ), strpos( $mail( true ), '&#' ) ) );
ok( 'HTML 信有連結', false !== strpos( $mail( false ), 'href="https://icash.example/x?a=1&#038;b=2"' ) );

title( '沒有通知，也沒有回來' );
$order  = make_order( 'paynow-credit' );
$fields = $open( $order );
YSRecheck::start( $order->get_id(), $fields['OrderNo'] );
$answer_query( $fields['OrderNo'], '4' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '五分鐘時還不下結論', YSAttempts::STATE_SENT, attempt( $order )['state'] );
$answer_query( $fields['OrderNo'], '1,8000001112240000007_2222_1' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 1 );
same( '補查入帳', array( 'processing', '8000001112240000007' ), array( fresh( $order )->get_status(), fresh( $order )->get_transaction_id() ) );

title( '顧客真的沒付' );
$order  = make_order( 'paynow-credit' );
$fields = $open( $order );
$answer_query( $fields['OrderNo'], '4' );
age( $order, $fields['OrderNo'], 3700 );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 2 );
same( '記為沒付', array( YSAttempts::STATE_UNPAID, 'pending' ), array( attempt( $order )['state'], fresh( $order )->get_status() ) );
same( '可以讓 WooCommerce 取消', true, apply_filters( 'woocommerce_cancel_unpaid_order', true, fresh( $order ) ) );

title( '查詢說同一單號成功兩次' );
$order  = make_order( 'paynow-credit' );
$fields = $open( $order );
$answer_query( $fields['OrderNo'], '02,8000001112240000007_2222_1,8000001112240000008_2222_1' );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
same( '入帳並提醒', array( 'processing', 1 ), array( fresh( $order )->get_status(), notes( $order, '成功付款 2 次' ) ) );

title( '兩件要提醒店家的事同時發生' );
$order = make_order( 'paynow-credit' );
$open( $order );
legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'TotalPrice' => '100' ) ) );
fresh( $order )->update_status( 'pending' );
$fields = $open( fresh( $order ) );
$answer_query( $fields['OrderNo'], '02,8000001112240000017_2222_1,8000001112240000018_2222_1' );
$mails = mails_about( $order );
YSRecheck::run( $order->get_id(), $fields['OrderNo'], 0 );
$text = end( YSPaynowMock::$mails )['message'];
same( '寄一封信，兩件都寫', array( $mails + 1, true, true ), array( mails_about( $order ), false !== strpos( $text, '成功付款 2 次' ), false !== strpos( $text, '收了兩筆錢' ) ) );

title( '改用別的付款方式後，前一次才成功' );
$order = make_order( 'paynow-credit' );
$open( $order );
$switched = fresh( $order );
$switched->set_payment_method( $gateways['bacs'] );
$switched->save();
same( '照樣入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S' ) ) ) );
same( '付款方式改回實際的', 'paynow-credit', fresh( $order )->get_payment_method() );

title( '舊外掛送出的訂單' );
$order = make_order( 'paynow-credit' );
$post  = legacy_post( $order, array( 'TranStatus' => 'S', 'pan_no4' => '3333' ) );
same( '單號就是訂單編號', (string) $order->get_order_number(), $post['OrderNo'] );
same( '接手處理', Applier::PAID, legacy_receive( $post ) );
same( '入帳', array( 'processing', 1 ), array( fresh( $order )->get_status(), completed( $order ) ) );
$order = make_order( 'paynow-virtual-account' );
$old   = fresh( $order );
foreach ( array( '_paynow_tran_status' => 'F', '_paynow_atm_no' => '96100000000099', '_paynow_bank_code' => '007', '_paynow_due_date' => $due ) as $name => $value ) {
	$old->update_meta_data( $name, $value );
}
$old->set_status( 'on-hold' );
$old->save();
same( '舊訂單的帳號看得到', '96100000000099', YSOrderDisplay::how_to_pay( fresh( $order ) )['rows']['轉帳帳號'] ?? null );
same( '舊訂單繳費後入帳', Applier::PAID, legacy_receive( legacy_post( $order, array( 'TranStatus' => 'S', 'PayType' => '03' ) ) ) );
