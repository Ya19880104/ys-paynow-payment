<?php
/**
 * 付款連結頁：前一次付款還在確認時，代替付款方式的選單
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

\yangsheep\paynow\payment\frontend\YSPayPage::waiting( $order->get_id() );
