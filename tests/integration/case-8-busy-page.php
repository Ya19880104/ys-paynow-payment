<?php
// 別人正在處理同一張訂單時，顧客打開跳轉付款頁（等 15 秒）

title( '訂單正在處理時打開跳轉付款頁' );
$order = make_order( 'paynow-credit' );
$other = hold_lock( $order );
ob_start();
WC()->payment_gateways()->payment_gateways()['paynow-credit']->receipt_page( $order->get_id() );
$page = ob_get_clean();
same( '請顧客等，不送去 PayNow', array( true, false ), array( false !== strpos( $page, '還在確認結果' ), strpos( $page, 'etopm.aspx' ) ) );
$other->close();
