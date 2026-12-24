<?php
// 別人正在處理同一張訂單時，PayNow 的通知剛好送到（等 15 秒）

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\handlers\YSPaymentApplier as Applier;
use yangsheep\paynow\payment\handlers\YSRedirectEndpoints;
use yangsheep\paynow\payment\utils\YSOrderLock;

title( '訂單正在處理時收到通知' );
$order = make_order( 'paynow-credit' );
YSOrderLock::run( $order->get_id(), array( WC()->payment_gateways()->payment_gateways()['paynow-credit'], 'open_payment' ) );
$post  = array_diff_key( legacy_post( $order, array( 'TranStatus' => 'S' ) ), array( 'Note1' => 1 ) );
$other = hold_lock( $order );
list( $code, $outcome, $found ) = YSRedirectEndpoints::handle( $post );
same( '請 PayNow 再送，瀏覽器也找得到訂單', array( 200, Applier::UNKNOWN, $order->get_id() ), array( $code, $outcome, $found ? $found->get_id() : 0 ) );
same( '自己也會接著查，不只等 PayNow', 1, on_plan( YSRecheck::CLAIM, array( $order->get_id(), $post['OrderNo'], 0 ) ) );
$other->close();
same( '再送一次就入帳', array( Applier::PAID, 'processing' ), array( legacy_receive( $post ), fresh( $order )->get_status() ) );
