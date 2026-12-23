<?php
/**
 * 舊版介面：官方檢核碼範例、檢查碼、狀態查詢解讀
 *
 * @package yangsheep\paynow\payment
 */

require __DIR__ . '/bootstrap.php';

use yangsheep\paynow\payment\api\YSPaymentResult as Result;
use yangsheep\paynow\payment\api\YSRedirectApi as Api;
use yangsheep\paynow\payment\api\YSRedirectCrypto as Crypto;

// 官方文件的範例。
same( 'GP 檢核碼', '0282293280050186', Crypto::check_code( '28229955', '9328005018', 'GP' ) );
same( 'GK 檢核碼', '2995593280050186', Crypto::check_code( '28229955', '9328005018', 'GK' ) );
same( 'GP 檢核碼 2', '0282242111606098', Crypto::check_code( '28229955', '4211160609', 'GP' ) );
same( 'GP 驗證碼', '24551CB46438C363FB54CB670B6005EB98815AF67CCC52742891CBB32562D885', Crypto::gp_code( '28229955', '4211160609' ) );
same( 'GK 驗證碼', '0E73D6728F413B52010C1A82B3040B9B82F878B9C8214E635840B475673CDB33', Crypto::gk_code( '28229955', '4211160609', '73333029' ) );
same( '時間戳', '9328005018', Crypto::time_string( ( new DateTimeImmutable( '2019-11-24 00:50:18', new DateTimeZone( 'Asia/Taipei' ) ) )->getTimestamp() ) );
same( '時間戳跨年', '6365235959', Crypto::time_string( ( new DateTimeImmutable( '2026-12-31 23:59:59', new DateTimeZone( 'Asia/Taipei' ) ) )->getTimestamp() ) );

// 加解密來回。
foreach ( array( '{"a":1}', str_repeat( 'x', 16 ), str_repeat( '中文', 30 ) ) as $plain ) {
	$cipher = Crypto::encrypt( $plain, Crypto::OPEN_KEY, Crypto::OPEN_IV );
	same( '解密', $plain, Crypto::decrypt( $cipher, Crypto::OPEN_KEY, Crypto::OPEN_IV ) );
	same( '解密（網址編碼）', $plain, Crypto::decrypt( rawurlencode( $cipher ), Crypto::OPEN_KEY, Crypto::OPEN_IV ) );
}
same( '亂碼解密', '', Crypto::decrypt( '<html>error</html>', Crypto::OPEN_KEY, Crypto::OPEN_IV ) );
same( '空字串解密', '', Crypto::decrypt( '', Crypto::OPEN_KEY, Crypto::OPEN_IV ) );

// 回傳檢查碼。
$base = array(
	'WebNo'      => '28229955',
	'OrderNo'    => '1001-1P',
	'TotalPrice' => '560',
);
$sign = function ( array $post, $tail ) {
	return strtoupper( sha1( '28229955' . $post['OrderNo'] . $post['TotalPrice'] . 'pw' . $tail ) );
};
$check = function ( array $post ) {
	return Api::verify( $post, '28229955', 'pw' );
};
same( '成功＋含結果的檢查碼', true, $check( $base + array( 'TranStatus' => 'S', 'PassCode' => $sign( $base, 'S' ) ) ) );
same( '小寫檢查碼也收', true, $check( $base + array( 'TranStatus' => 'S', 'PassCode' => strtolower( $sign( $base, 'S' ) ) ) ) );
same( '未繳費＋含結果的檢查碼', true, $check( $base + array( 'TranStatus' => 'F', 'PassCode' => $sign( $base, 'F' ) ) ) );
same( '未繳費＋取號檢查碼', true, $check( $base + array( 'TranStatus' => 'F', 'PassCode' => $sign( $base, '' ) ) ) );
same( '成功＋取號檢查碼要拒絕', false, $check( $base + array( 'TranStatus' => 'S', 'PassCode' => $sign( $base, '' ) ) ) );
same( '成功＋失敗的檢查碼要拒絕', false, $check( $base + array( 'TranStatus' => 'S', 'PassCode' => $sign( $base, 'F' ) ) ) );
same( '改金額要拒絕', false, $check( array( 'TotalPrice' => '1', 'TranStatus' => 'S', 'PassCode' => $sign( $base, 'S' ) ) + $base ) );
same( '沒有檢查碼要拒絕', false, $check( $base + array( 'TranStatus' => 'S' ) ) );
same( '沒有結果要拒絕', false, $check( $base + array( 'PassCode' => $sign( $base, '' ) ) ) );
same( '沒設定密碼要拒絕', false, Api::verify( $base + array( 'TranStatus' => 'S', 'PassCode' => strtoupper( sha1( '28229955' . '1001-1P' . '560' . '' . 'S' ) ) ), '28229955', '' ) );

// 狀態查詢（官方範例）。
$read = function ( $answer ) {
	$result = Api::parse_answer( $answer );
	return array( $result->state, $result->txn, $result->card, $result->count );
};
same( '成功，少一個底線', array( Result::PAID, '5000001111146998321', array( 'last4' => '3211' ), 1 ), $read( '1,50000011111469983213211_1' ) );
same( '成功，信用卡', array( Result::PAID, '5000001111146998321', array( 'last4' => '3211', 'installments' => 6 ), 1 ), $read( '1,5000001111146998321_3211_6' ) );
same( '成功，虛擬帳號', array( Result::PAID, '5000001111146998321', array(), 1 ), $read( '1,5000001111146998321_95533725300857' ) );
same( '失敗有代碼', Result::FAILED, $read( '2,5000001111146998321_3211_05' )[0] );
same( '沒完成', Result::UNPAID, $read( '2,5000001111146998321_3211_' )[0] );
same( '沒完成（虛擬帳號）', Result::UNPAID, $read( '2,5000001111146998321_95533725300857_' )[0] );
same( '退貨', Result::FAILED, $read( '3,1' )[0] );
same( '沒有交易', Result::UNPAID, $read( '4' )[0] );
same( '兩筆成功', array( Result::PAID, '5000001111146998321', array( 'last4' => '3211' ), 2 ), $read( '02,5000001111146998321_3211_1,5000001111146699323_4322_3' ) );
foreach ( array( '', '1', '1,', '1,123', '5,x', '<html>', '1,5000001111146998321_3211_1<script>', '0', '9' ) as $bad ) {
	same( '看不懂要回 unknown：' . $bad, Result::UNKNOWN, $read( $bad )[0] );
}

finish( 'redirect-api' );
