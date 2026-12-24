<?php
// 設定頁儲存：金鑰、付款方式開關、顏色（只改記憶體，不寫進資料庫）

use yangsheep\paynow\payment\settings\YSSettingsTab;
use yangsheep\paynow\payment\utils\YSOptions;

$save = function ( array $change = array() ) {
	$form = array(
		'onsite_enabled'        => 'yes',
		'redirect_enabled'      => 'yes',
		'cancel_expired'        => 'yes',
		'onsite_testmode'       => 'yes',
		'redirect_testmode'     => 'yes',
		'accent_color'          => '',
		'production_public_key' => YSOptions::public_key( 'production' ),
		'sandbox_public_key'    => YSOptions::public_key( 'sandbox' ),
		'redirect_web_no'       => YSPaynowMock::WEB_NO,
	);
	$run  = new ReflectionMethod( YSSettingsTab::class, 'save' );
	if ( PHP_VERSION_ID < 80100 ) {
		$run->setAccessible( true );
	}
	return $run->invoke( YSSettingsTab::get_instance(), array_merge( $form, $change ) );
};
$is_on = function ( $id ) {
	return get_option( 'woocommerce_' . $id . '_settings' )['enabled'] ?? null;
};

title( '沒有改東西' );
same( '儲存成功', 'saved', $save() );
same( '密碼欄位留白代表不改', array( YSPaynowMock::PRIVATE_KEY, YSPaynowMock::PASSWORD ), array( YSOptions::private_key(), YSOptions::trans_password() ) );

title( '私鑰' );
same( 'PayNow 不認得', 'bad_key', $save( array( 'sandbox_private_key' => 'wrong%41key' ) ) );
same( '照原樣儲存', 'wrong%41key', YSOptions::private_key( 'sandbox' ) );
same( '改回來', 'saved', $save( array( 'sandbox_private_key' => YSPaynowMock::PRIVATE_KEY ) ) );
YSPaynowMock::set( 'rules', array( 'refund_list' => array( 'http' => 403, 'body' => array( 'status' => 403, 'message' => 'Forbidden', 'result' => new stdClass() ) ) ) );
same( 'PayNow 說沒有權限', 'bad_key', $save() );
YSPaynowMock::set( 'rules', array() );

title( '公鑰' );
same( '新的公鑰', array( 'saved', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'new_public' ) ), YSOptions::public_key() ) );
same( '貼成存過的私鑰', array( 'same_key', 'new_public' ), array( $save( array( 'sandbox_public_key' => YSPaynowMock::PRIVATE_KEY ) ), YSOptions::public_key() ) );
same( '貼到另一個環境的欄位也一樣', array( 'same_key', '' ), array( $save( array( 'production_public_key' => YSPaynowMock::PRIVATE_KEY ) ), YSOptions::public_key( 'production' ) ) );
YSPaynowMock::set( 'more_keys', array( 'other_private' ) );
same( 'PayNow 把它當私鑰收下', array( 'same_key', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'other_private' ) ), YSOptions::public_key() ) );
same( '私鑰改成和公鑰一樣', array( 'same_key', '' ), array( $save( array( 'sandbox_private_key' => 'new_public' ) ), YSOptions::public_key() ) );
$save( array( 'sandbox_private_key' => YSPaynowMock::PRIVATE_KEY, 'sandbox_public_key' => YSPaynowMock::PUBLIC_KEY ) );
YSPaynowMock::set( 'rules', array( 'refund_list' => 'down' ) );
same( '連不到 PayNow：不存，請再存一次', array( 'not_checked', YSPaynowMock::PUBLIC_KEY ), array( $save( array( 'sandbox_public_key' => 'other_private' ) ), YSOptions::public_key() ) );
same( '連不到時，沒改鑰匙仍可儲存', 'saved', $save() );
YSPaynowMock::set( 'rules', array() );

title( '公鑰：PayNow 不是用 401 拒絕' );
YSPaynowMock::set( 'key_answers', array( 'new_public' => 400 ) );
same( '同一個環境的私鑰可以用：貼的就不是私鑰，儲存', array( 'saved', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'new_public' ) ), YSOptions::public_key() ) );
YSPaynowMock::set( 'key_answers', array( 'other_private' => 403, YSPaynowMock::PRIVATE_KEY => 403 ) );
same( '私鑰也不能查：分不出貼的是哪一種，不存', array( 'not_sure', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'other_private' ) ), YSOptions::public_key() ) );
YSPaynowMock::set( 'key_answers', array( 'other_private' => 403 ) );
same( '那個環境還沒有私鑰：不存', array( 'not_sure', '' ), array( $save( array( 'production_public_key' => 'other_private' ) ), YSOptions::public_key( 'production' ) ) );
foreach ( array( 429, 503 ) as $busy ) {
	YSPaynowMock::set( 'key_answers', array( 'other_private' => 403, YSPaynowMock::PRIVATE_KEY => $busy ) );
	same( '查私鑰時 PayNow 剛好忙碌（' . $busy . '）：請過幾分鐘再存', array( 'not_checked', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'other_private' ) ), YSOptions::public_key() ) );
}
YSPaynowMock::set( 'key_answers', array() );

title( '公鑰：貼成另一個環境的私鑰，而且從來沒有存過' );
YSPaynowMock::set( 'production_keys', array( 'live_private' ) );
same( '正式私鑰貼到測試公鑰：不存', array( 'same_key', 'new_public' ), array( $save( array( 'sandbox_public_key' => 'live_private' ) ), YSOptions::public_key() ) );
YSPaynowMock::set( 'production_keys', array() );

title( '付款方式開關' );
$save();
same( '表單沒有列出的不動', array( 'yes', 'yes' ), array( $is_on( 'ys_paynow_credit' ), $is_on( 'paynow-credit' ) ) );
$save( array( 'ys_paynow_before' => array( 'ys_paynow_credit' => 'yes', 'ys_paynow_atm' => 'yes' ), 'ys_paynow_gateways' => array( 'ys_paynow_atm' => 'yes' ) ) );
same( '關掉的才關', array( 'no', 'yes', 'yes' ), array( $is_on( 'ys_paynow_credit' ), $is_on( 'ys_paynow_atm' ), $is_on( 'ys_paynow_cvs' ) ) );
$save( array( 'ys_paynow_before' => array( 'ys_paynow_credit' => 'yes' ), 'ys_paynow_gateways' => array( 'ys_paynow_credit' => 'yes' ) ) );
same( '頁面打開後才在別處關掉的，不會被打開', 'no', $is_on( 'ys_paynow_credit' ) );

title( '其他欄位' );
$save( array( 'accent_color' => '#abc', 'redirect_web_no' => ' a123456789 ', 'redirect_password' => 'p%20w d' ) );
same( '三碼色碼、代號轉大寫、密碼照原樣', array( '#abc', 'A123456789', 'p%20w d' ), array( YSOptions::get( 'accent_color' ), YSOptions::web_no(), YSOptions::trans_password() ) );
$save( array( 'accent_color' => 'red;}' ) );
same( '不是色碼就清空', '', YSOptions::get( 'accent_color' ) );
