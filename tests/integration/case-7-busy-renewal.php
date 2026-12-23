<?php
// 別人正在處理同一張續訂訂單時，剛好到了扣款時間（等 15 秒）

use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAttempts;

title( '訂單正在處理時到了扣款時間' );
$order = make_order( 'ys_paynow_credit_subscription', 300, make_user() );
YSAttempts::add( $order, array( 'key' => 'YP' . $order->get_id() . 'T0123456789AB', 'gateway' => 'ys_paynow_credit_subscription', 'env' => 'sandbox', 'intent' => 'pp_none', 'amount' => 300, 'state' => YSAttempts::STATE_SENT, 'sent' => time() - 2 * HOUR_IN_SECONDS ) );
$order->save();
$other = hold_lock( $order );
YSSubscriptions::charge_renewal( 300, fresh( $order ) );
same( '訂單不動，晚點再扣', array( 'pending', 1, 0 ), array( fresh( $order )->get_status(), on_plan( YSSubscriptions::RETRY, array( $order->get_id() ) ), YSPaynowMock::count( 'charge' ) ) );
$other->close();
