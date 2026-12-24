<?php
/**
 * 退款、主機扣款、電話格式、舊設定轉移的判斷
 *
 * @package yangsheep\paynow\payment
 */

require __DIR__ . '/bootstrap.php';

use yangsheep\paynow\payment\api\YSPaymentResult as Result;
use yangsheep\paynow\payment\api\YSRedirectApi as Api;
use yangsheep\paynow\payment\api\YSRedirectCrypto as Crypto;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\handlers\YSRefunds as Refunds;
use yangsheep\paynow\payment\handlers\YSServerCharge as Charge;
use yangsheep\paynow\payment\settings\YSLegacyMigration as Migration;
use yangsheep\paynow\payment\utils\YSOptions as Options;

function wc_get_logger() {
	return new class() {
		public function __call( $name, $args ) {}
	};
}

// 官方退款文件 V1.6 的檢核碼範例。
same( 'GP 檢核碼（退款文件）', 'D35792712EBE651B297B4CD543086D47A68CCBB1338F19B19AD0EE8AA49F1355', Crypto::gp_code( '28229955', '2321163000' ) );
same( 'GK 檢核碼（退款文件）', 'CCE089C41567EFB631A3E82AA20D54B3F3D1BE841806C748AA9E39B57F301D73', Crypto::gk_code( '28229955', '2321163000', '65813612' ) );

// 電話。
foreach ( array(
	'0912345678'        => '0912345678',
	'0912-345-678'      => '0912345678',
	'+886 912-345-678'  => '0912345678',
	'886912345678'      => '0912345678',
	'00886912345678'    => '0912345678',
	'+8860912345678'    => '0912345678',
	'912345678'         => '0912345678',
	'02-2521-5088'      => '0225215088',
	'+886 2 2521 5088'  => '0225215088',
	'+886 37 123456'    => '037123456',
	''                  => '',
) as $phone => $expected ) {
	same( '電話 ' . $phone, $expected, YSCustomers::phone( (string) $phone ) );
}

// 退款回應（新版 API）。
$answer = function ( $outcome, array $result = array() ) {
	return array(
		'outcome' => $outcome,
		'http'    => 200,
		'message' => '',
		'result'  => $result,
	);
};
same( '退款完成', Refunds::DONE, Refunds::state_of( $answer( 'ok', array( 'status' => 'success' ) ) ) );
same( '退款完成（大寫）', Refunds::DONE, Refunds::state_of( $answer( 'ok', array( 'status' => 'Success' ) ) ) );
same( '退款處理中', Refunds::PROCESSING, Refunds::state_of( $answer( 'ok', array( 'status' => 'processing' ) ) ) );
same( '退款失敗', Refunds::REFUSED, Refunds::state_of( $answer( 'ok', array( 'status' => 'failed' ) ) ) );
same( '退款被拒', Refunds::REFUSED, Refunds::state_of( $answer( 'rejected' ) ) );
same( '沒有回應不能當成失敗', Refunds::SENT, Refunds::state_of( $answer( 'unknown' ) ) );
same( '沒有狀態不能當成失敗', Refunds::SENT, Refunds::state_of( $answer( 'ok' ) ) );
same( '看不懂的狀態不能當成失敗', Refunds::SENT, Refunds::state_of( $answer( 'ok', array( 'status' => array() ) ) ) );
// 官方把這三種也列在退款的錯誤代碼裡。
$coded = function ( $code ) use ( $answer ) {
	return Refunds::state_of( $answer( 'ok', array( 'status' => 'rejected', 'rejectReason' => '退款失敗：' . $code ) ) );
};
same( '整筆取消：錢會退', Refunds::PROCESSING, $coded( 'R017' ) );
same( '要多等幾天：錢會退', Refunds::PROCESSING, $coded( 'R037' ) );
same( 'PayNow 系統出錯：不知道', Refunds::SENT, $coded( 'R000' ) );
same( '其他代碼：沒有退', Refunds::REFUSED, $coded( 'R018' ) );
// 官方文件把代碼寫在 rejectReason；萬一只寫在外層的 message 也要認得，否則店家會再退一次。
$outer = function ( $message, $reason = null ) {
	return Refunds::state_of(
		array(
			'outcome' => 'ok',
			'http'    => 200,
			'message' => $message,
			'result'  => array( 'status' => 'rejected', 'rejectReason' => $reason ),
		)
	);
};
same( '代碼只在外層：錢會退', Refunds::PROCESSING, $outer( '退款失敗：R037' ) );
same( '代碼只在外層：不知道', Refunds::SENT, $outer( '退款失敗：R000', '系統忙碌' ) );
same( '外層是「成功」，說的是這次請求', Refunds::REFUSED, $outer( '成功' ) );

// 退款回應（跳轉付款）。
$read = function ( $text ) {
	$parsed = Api::parse_refund( $text );
	return array( $parsed['outcome'], $parsed['message'], Refunds::state_of( $parsed ) );
};
same( '收下退款', array( 'ok', '退款成功', Refunds::PROCESSING ), $read( 'S_退款成功,ABCDEF' ) );
same( '收下退款（只有檢查碼）', array( 'ok', '', Refunds::PROCESSING ), $read( 'S_,ABCDEF' ) );
same( '拒絕退款', array( 'rejected', 'R011 當日不可退款', Refunds::REFUSED ), $read( 'F_R011 當日不可退款' ) );
same( '要多等幾天的退款', array( 'rejected', 'R037此為已撥款超過180天交易', Refunds::PROCESSING ), $read( 'F_R037此為已撥款超過180天交易' ) );
same( 'PayNow 系統出錯', array( 'rejected', 'R000', Refunds::SENT ), $read( 'F_R000' ) );
same( '送出後沒有回應', array( 'unknown', '', Refunds::SENT ), $read( '' ) );
same( '回應是錯誤頁', array( 'unknown', '', Refunds::SENT ), $read( '<html>502</html>' ) );
same( '沒有送出', Refunds::REFUSED, Refunds::state_of( Api::parse_refund( null ) ) );

// 主機扣款：以查到的為準，不確定時不能當成失敗。
$judge = function ( $outcome, $found, array $result = array(), $message = '' ) {
	$judged = Charge::judge(
		array(
			'outcome' => $outcome,
			'http'    => 200,
			'message' => $message,
			'result'  => $result,
		),
		Result::make( $found )
	);
	return array( $judged->state, $judged->message );
};
same( '扣款成功', array( Result::PAID, '' ), $judge( 'ok', Result::PAID ) );
same( '扣款沒回應但查到成功', array( Result::PAID, '' ), $judge( 'unknown', Result::PAID ) );
same( '扣款被拒但查到成功', array( Result::PAID, '' ), $judge( 'rejected', Result::PAID, array(), '重複' ) );
same( '扣款被拒也查不到', array( Result::FAILED, '餘額不足' ), $judge( 'rejected', Result::UNPAID, array(), '餘額不足' ) );
same( '扣款被拒但問不到', array( Result::UNKNOWN, '' ), $judge( 'rejected', Result::UNKNOWN, array(), '餘額不足' ) );
same( '扣款沒回應、還查不到', array( Result::UNKNOWN, '' ), $judge( 'unknown', Result::UNPAID ) );
same( '扣款處理中', array( Result::PROCESSING, '' ), $judge( 'ok', Result::PROCESSING ) );
same( '銀行要本人驗證', Result::FAILED, $judge( 'ok', Result::PROCESSING, array( 'meta' => array( 'threeDomainSecureUrl' => 'https://bank.example/3d' ) ) )[0] );

// 背景 API：用假的 PayNow 走完取碼、取金鑰、加密送出。
$GLOBALS['ys_test_paynow'] = array();
function wp_remote_post( $url, $args ) {
	$body  = $args['body'];
	$reply = $GLOBALS['ys_test_paynow'][ $body['OP'] ] ?? '';
	if ( 'GP' === $body['OP'] || 'GK' === $body['OP'] ) {
		$GLOBALS['ys_test_sent'][ $body['OP'] ] = json_decode( Crypto::decrypt( $body['JStr'], Crypto::OPEN_KEY, Crypto::OPEN_IV ), true );
		$reply                                  = '' === $reply ? '' : Crypto::encrypt( json_encode( $reply ), Crypto::OPEN_KEY, Crypto::OPEN_IV );
	} else {
		$GLOBALS['ys_test_sent'][ $body['OP'] ] = json_decode( Crypto::decrypt( $body['JStr1'] . $body['JStr2'], str_repeat( 'k', 32 ), str_repeat( 'v', 16 ) ), true );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => $reply,
	);
}
$paynow = function ( $op, $reply ) {
	$GLOBALS['ys_test_sent']   = array();
	$GLOBALS['ys_test_paynow'] = array(
		'GP' => array( 'CheckNum' => '12345678' ),
		'GK' => array(
			'EncryptionKey' => str_repeat( 'k', 32 ),
			'EncryptionIV'  => str_repeat( 'v', 16 ),
		),
		$op  => $reply,
	);
};
Options::set( 'redirect_web_no', '28229955' );
Options::set( 'redirect_password', 'pw' );

$paynow( 'PQS_gp', '3,2' );
same( '退款進度：銀行已退款', 'done', Api::refund_state( '1001-abcdeP', 'production' ) );
same( '查詢的檢查碼', strtoupper( sha1( '2822' . '28229955' . '1001-abcdeP' . 'pw' . '9955' ) ), $GLOBALS['ys_test_sent']['PQS_gp']['passcode'] );
$paynow( 'PQS_gp', '3,1' );
same( '退款進度：處理中', 'processing', Api::refund_state( '1001-abcdeP', 'production' ) );
$paynow( 'PQS_gp', '1,5000001111146998321_3211_1' );
same( '退款進度：看不到退款', 'none', Api::refund_state( '1001-abcdeP', 'production' ) );

$paid = array(
	'env' => 'production',
	'key' => '1001-abcdeP',
	'txn' => '5000001111146998321',
);
$paynow( 'R_gp', 'S_OK,1234' );
same( '退款送出', 'ok', Api::refund( $paid, 500, '客人改變心意，想要換成另一個尺寸的商品，所以退款' )['outcome'] );
$sent = $GLOBALS['ys_test_sent']['R_gp'];
same( '退款內容', array( '2', '1', '5000001111146998321', '500', strtoupper( sha1( '28229955' . '1001-abcdeP' . '500' . 'pw' ) ) ), array( $sent['mem_type'], $sent['refundmode'], $sent['buysafeno'], $sent['refundprice'], $sent['passcode'] ) );
same( '退款原因最多 20 字', 20, mb_strlen( $sent['refundvalue'] ) );
$paynow( 'R_gp', '' );
same( '退款送出後沒有回應', 'unknown', Api::refund( $paid, 500, '' )['outcome'] );
$paynow( 'R_gp', 'S_OK,1' );
$GLOBALS['ys_test_paynow']['GK'] = '';
same( '取不到金鑰時沒有送出', array( 'rejected', false ), array( Api::refund( $paid, 500, '' )['outcome'], isset( $GLOBALS['ys_test_sent']['R_gp'] ) ) );

// 身分證字號的商家也能查詢；格式不對的不送出。
foreach ( array( 'A123456789' => true, '28229955' => true, '128229955' => true, 'AB12345678' => false, '1234567' => false ) as $web_no => $expected ) {
	Options::set( 'redirect_web_no', (string) $web_no );
	same( '可否查詢 ' . $web_no, $expected, (bool) Api::can_query() );
}

// 舊設定轉移。
$fill = function ( array $options ) {
	$GLOBALS['ys_test_options'] = $options;
};
$got  = function () {
	return array( Options::web_no(), Options::trans_password(), Options::redirect_env(), Options::get( 'debug_log' ), Options::redirect_enabled() );
};
$old  = array(
	'paynow_payment_web_no'            => ' a123456789 ',
	'paynow_payment_trans_pwd'         => 'p%41 w&d',
	'paynow_payment_testmode_enabled'  => 'yes',
	'paynow_payment_debug_log_enabled' => 'no',
);
$fill( $old );
same( '帶入四項', 4, Migration::run() );
same( '帶入的內容', array( 'A123456789', 'p%41 w&d', 'sandbox', 'no', true ), $got() );
Migration::run();
same( '再跑一次內容不變', array( 'A123456789', 'p%41 w&d', 'sandbox', 'no', true ), $got() );

// 第一次帶入之後，店家又改了舊外掛（它還在收款）：接手時以現在的為準。
$later = array(
	'paynow_payment_trans_pwd'         => 'changed',
	'paynow_payment_testmode_enabled'  => 'no',
	'paynow_payment_debug_log_enabled' => 'yes',
);
$fill( $later + $GLOBALS['ys_test_options'] );
Migration::run();
same( '沒有自己改過就跟著更新，紀錄開關不動', array( 'A123456789', 'changed', 'production', 'no', true ), $got() );

// 帶入之後，店家在新外掛改了其中一項：之後都照店家的。
$fill( $old );
Migration::run();
Options::set( 'redirect_testmode', 'no' );
$fill( $later + $GLOBALS['ys_test_options'] );
Migration::run();
same( '自己改過的不蓋掉', array( 'A123456789', 'p%41 w&d', 'production', 'no', true ), $got() );
Migration::run( true );
same( '重新帶入會覆蓋', array( 'A123456789', 'changed', 'production', 'yes', true ), $got() );

$own = array(
	'ys_paynow_payment_redirect_web_no'   => '28229955',
	'ys_paynow_payment_redirect_password' => 'mine',
);
$fill( $own + $old );
Migration::run();
same( '自己填好的不蓋掉', array( '28229955', 'mine' ), array( Options::web_no(), Options::trans_password() ) );

$fill( array( 'ys_paynow_payment_redirect_web_no' => '28229955' ) + $old );
Migration::run();
same( '只填一半時整組用舊的，不混在一起', array( 'A123456789', 'p%41 w&d' ), array( Options::web_no(), Options::trans_password() ) );

// 先裝新外掛、存過一次設定（沒有商家代號），舊外掛的設定後來才有。
$fill( array( 'ys_paynow_payment_redirect_testmode' => 'yes', 'paynow_payment_testmode_enabled' => 'no' ) + $old );
Migration::run();
same( '還沒填商家代號時，環境跟著舊外掛', 'production', Options::redirect_env() );

$fill( array( 'ys_paynow_payment_redirect_enabled' => 'no' ) + $old );
Migration::run();
same( '店家關掉的開關不會被打開', false, Options::redirect_enabled() );

unset( $old['paynow_payment_testmode_enabled'] );
$fill( $old );
Migration::run();
same( '舊外掛沒存過測試模式＝正式環境', 'production', Options::redirect_env() );

$fill( array() );
same( '沒有舊設定', array( 0, false ), array( Migration::run(), Options::redirect_enabled() ) );
same( '沒有舊設定時維持測試環境', 'sandbox', Options::redirect_env() );

// 舊設定不完整時不帶入：代號、密碼、環境來自不同時候，會變成送不出去或送錯地方的一組。
$whole = array(
	'paynow_payment_web_no'           => 'A123456789',
	'paynow_payment_trans_pwd'        => 'first',
	'paynow_payment_testmode_enabled' => 'no',
);
foreach ( array(
	'密碼被清空'     => array( 'paynow_payment_web_no' => 'B123456789', 'paynow_payment_trans_pwd' => '' ),
	'商家代號被清空' => array( 'paynow_payment_web_no' => ' ', 'paynow_payment_testmode_enabled' => 'yes' ),
) as $name => $broken ) {
	foreach ( array( '跟著更新' => false, '重新帶入' => true ) as $how => $overwrite ) {
		$fill( $whole );
		Migration::run();
		$fill( $broken + $GLOBALS['ys_test_options'] );
		Migration::run( $overwrite );
		same( '舊的' . $name . '，' . $how . '：維持原本完整的那一組', array( 'A123456789', 'first', 'production' ), array_slice( $got(), 0, 3 ) );
	}
}

// 舊的還在用時，後台每次打開都對一次；沒有變就不寫入。
$fill( $whole );
Migration::run();
Options::set( Migration::DONE, '123' );
$fill( array( 'paynow_payment_web_no' => 'B123456789', 'paynow_payment_trans_pwd' => 'second' ) + $GLOBALS['ys_test_options'] );
Migration::follow();
same( '舊的已經停用：不再跟著它的設定', 'A123456789', Options::web_no() );
define( 'PAYNOW_PLUGIN_URL', 'https://example.com/' );
Migration::follow();
same( '舊的還在用：跟著它現在的設定', array( 'B123456789', 'second', 'production' ), array_slice( $got(), 0, 3 ) );
Options::set( Migration::DONE, '123' );
$writes = $GLOBALS['ys_test_writes'];
Migration::follow();
same( '沒有變：不寫入', array( $writes, '123' ), array( $GLOBALS['ys_test_writes'], Options::get( Migration::DONE ) ) );
Options::set( 'redirect_enabled', 'no' );
Migration::follow();
same( '店家關掉的跳轉付款不會被打開', false, Options::redirect_enabled() );
Options::set( 'redirect_testmode', 'yes' );
$fill( array( 'paynow_payment_trans_pwd' => 'third' ) + $GLOBALS['ys_test_options'] );
Migration::follow();
same( '店家自己改過的不蓋掉', array( 'B123456789', 'second', 'sandbox' ), array_slice( $got(), 0, 3 ) );

finish( 'logic' );
