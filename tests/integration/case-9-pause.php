<?php
// 停用再啟用外掛：排程要接得回來（會動到全部排程，所以最後單獨跑）

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\utils\YSOptions;

title( '停用再啟用' );
$order   = make_order( 'ys_paynow_credit' );
$attempt = send_onsite( $order );
$args    = array( $order->get_id(), $attempt['key'], 0 );
same( '原本有排程', 1, on_plan( YSRecheck::HOOK, $args ) );
YSRecheck::pause();
same( '停用後沒有排程', 0, on_plan( YSRecheck::HOOK, $args ) );
YSRecheck::resume();
same( '啟用後接回來', array( 1, array() ), array( on_plan( YSRecheck::HOOK, $args ), YSOptions::get( YSRecheck::PAUSED ) ) );
YSRecheck::resume();
same( '再啟用一次不重複', 1, on_plan( YSRecheck::HOOK, $args ) );
