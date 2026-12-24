<?php
/**
 * 新版 API：金額、日期、回應解讀、付款狀態
 *
 * @package yangsheep\paynow\payment
 */

require __DIR__ . '/bootstrap.php';

use yangsheep\paynow\payment\api\YSIntentReader as Reader;
use yangsheep\paynow\payment\api\YSPaymentResult as Result;
use yangsheep\paynow\payment\api\YSPaynowApi as Api;
use yangsheep\paynow\payment\utils\YSAmount as Amount;
use yangsheep\paynow\payment\utils\YSDates as Dates;

foreach ( array( array( '560', 560 ), array( '560.00', 560 ), array( 560, 560 ), array( 560.0, 560 ), array( '560.5', null ), array( 560.5, null ), array( '-5', null ), array( '1e3', null ), array( "560\n", null ), array( '', null ), array( null, null ), array( array(), null ), array( true, null ), array( ' 560', null ), array( '1,000', null ), array( INF, null ), array( NAN, null ) ) as $case ) {
	same( '金額 ' . var_export( $case[0], true ), $case[1], Amount::parse( $case[0] ) );
}

$taipei = function ( $text ) {
	return ( new DateTimeImmutable( $text, new DateTimeZone( 'Asia/Taipei' ) ) )->getTimestamp();
};
same( '日期只有日', $taipei( '2026-12-31 23:59:59' ), Dates::parse( '2026/12/31' ) );
same( '日期有時間', $taipei( '2026-12-31 10:00:00' ), Dates::parse( '2026-12-31T10:00:00' ) );
same( '日期有時區', $taipei( '2026-12-31 18:00:00' ), Dates::parse( '2026-12-31T10:00:00Z' ) );
same( '看不懂的日期', 0, Dates::parse( 'tomorrow' ) );
same( '空日期', 0, Dates::parse( null ) );

// 回應解讀。
$answer = function ( $http, $body ) {
	$result = Api::interpret( array( 'response' => array( 'code' => $http ), 'body' => is_string( $body ) ? $body : json_encode( $body ) ) );
	return $result['outcome'];
};
same( '成功', 'ok', $answer( 200, array( 'status' => 200, 'result' => array( 'id' => 'pp_1' ) ) ) );
same( '200 包 400', 'rejected', $answer( 200, array( 'status' => 400, 'message' => 'x' ) ) );
same( '200 包 500', 'unknown', $answer( 200, array( 'status' => 500, 'message' => 'x' ) ) );
same( '200 沒有內容', 'unknown', $answer( 200, array( 'status' => 200 ) ) );
same( '200 是網頁', 'unknown', $answer( 200, '<html>' ) );
same( '400', 'rejected', $answer( 400, array( 'message' => 'x' ) ) );
same( '401', 'rejected', $answer( 401, '' ) );
same( '408', 'unknown', $answer( 408, '' ) );
same( '409', 'unknown', $answer( 409, '' ) );
same( '422', 'rejected', $answer( 422, '' ) );
same( '502', 'unknown', $answer( 502, '' ) );
same( '轉址', 'unknown', $answer( 302, '' ) );
same( '連不到', 'unknown', Api::interpret( new WP_Error() )['outcome'] );
$refused = array( 'response' => array( 'code' => 400 ), 'body' => json_encode( array( 'status' => 400, 'message' => 'Bad Request', 'result' => array( 'rejectReason' => '退款失敗：R037' ) ) ) );
same( '拒絕時，內容裡的原因也留下來', 'Bad Request 退款失敗：R037', Api::interpret( $refused )['message'] );

// 付款狀態。
$state = function ( $outer, $inner, $meta = array(), $top = array() ) {
	return Reader::read( array( 'id' => 'pp_1', 'status' => $outer, 'amount' => 560, 'currency' => 'TWD', 'meta' => $top, 'payment' => array( 'status' => $inner, 'amount' => '560', 'meta' => $meta ) ) );
};
same( '剛建立', Result::UNPAID, Reader::read( array( 'status' => 'draft', 'amount' => 560, 'payment' => null ) )->state );
same( '草稿', Result::UNPAID, $state( 'draft', 'Draft' )->state );
same( '刷卡失敗可以再刷', array( Result::FAILED, false ), array( $state( 'draft', 'Failed' )->state, $state( 'draft', 'Failed' )->closed ) );
same( '付款關閉', array( Result::FAILED, true ), array( $state( 'failed', 'Failed' )->state, $state( 'failed', 'Failed' )->closed ) );
same( '取消', Result::FAILED, $state( 'canceled', '' )->state );
same( '成功', Result::PAID, $state( 'success', 'Success' )->state );
same( '兩層互相矛盾', Result::UNKNOWN, $state( 'success', 'Failed' )->state );
same( '處理中', Result::PROCESSING, $state( 'processing', 'Processing' )->state );
same( '沒看過的狀態', Result::UNKNOWN, $state( 'something', 'Success' )->state );
same( '過期', Result::EXPIRED, $state( 'pending_review', 'Expired' )->state );
same( '等審核但沒有繳費資訊', Result::PROCESSING, $state( 'pending_review', 'Pending' )->state );

$paid = $state( 'success', 'Success', array( 'lastFourDigitsOfCard' => '4242', 'cardType' => 'visa', 'approvalCode' => '123456', 'installments' => 6, 'cardToken' => 'tok_1' ) );
same( '卡片資訊', array( 'last4' => '4242', 'brand' => 'visa', 'approval' => '123456', 'installments' => 6 ), $paid->card );
same( '存卡代碼', 'tok_1', $paid->token );
same( '金額', array( 560, 'TWD' ), array( $paid->amount, $paid->currency ) );

$atm = $state( 'pending_review', 'Pending', array(), array( 'atmInfo' => array( 'bankCode' => '007', 'bankName' => '第一銀行', 'virtualAccountNo' => '12345678901234', 'expiredAt' => '2026-12-31' ) ) );
same( '虛擬帳號', array( Result::WAITING, 'atm', '007', '12345678901234', $taipei( '2026-12-31 23:59:59' ) ), array( $atm->state, $atm->codes['type'], $atm->codes['bank'], $atm->codes['number'], $atm->codes['due'] ) );

$cvs = $state( 'pending_review', 'Pending', array( 'convenienceStoreInfo' => json_encode( array( 'CodeType' => 'ibon', 'PayCodeNo' => 'ABC123', 'ExpiredAt' => '2026-12-31T12:00:00' ) ) ) );
same( '超商代碼（JSON 字串）', array( Result::WAITING, 'ibon', 'ABC123' ), array( $cvs->state, $cvs->codes['type'], $cvs->codes['number'] ) );

$zero = Reader::read( array( 'status' => 'success', 'amount' => 560, 'currency' => 'TWD', 'payment' => array( 'status' => 'Success', 'amount' => 0 ) ) );
same( '付款金額 0 時用付款意圖金額', 560, $zero->amount );

finish( 'onsite-api' );
