<?php
/**
 * 同一張訂單正在被另一個請求處理
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSLockBusyException extends \RuntimeException {}
