<?php
// 停用再啟用外掛：排程要接得回來（會動到全部排程，所以最後單獨跑）

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\utils\YSOptions;

title( '停用再啟用' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$args    = array( $order->get_id(), $attempt['key'], 0 );
$plans   = function () use ( $args ) {
	return array( on_plan( YSRecheck::HOOK, $args ), on_plan( YSRecheck::CLAIM, $args ) );
};
YSRecheck::claim( $order->get_id(), $attempt['key'] );
same( '原本有排程', array( 1, 1 ), $plans() );
YSRecheck::pause();
same( '停用後沒有排程', array( 0, 0 ), $plans() );
YSRecheck::resume();
same( '啟用後接回來', array( array( 1, 1 ), array() ), array( $plans(), YSOptions::get( YSRecheck::PAUSED ) ) );
YSRecheck::resume();
same( '再啟用一次不重複', array( 1, 1 ), $plans() );
