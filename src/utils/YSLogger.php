<?php
/**
 * 紀錄
 *
 * 只寫允許的欄位，避免姓名、電話、信箱、鑰匙或卡片代碼進到紀錄檔。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSLogger {

	const SOURCE = 'ys-paynow-payment';

	/** 可以寫進紀錄的欄位 */
	const ALLOWED = array(
		'order', 'subscription', 'attempt', 'gateway', 'env', 'state', 'source', 'outcome', 'reason',
		'amount', 'expected', 'txn', 'intent', 'refund', 'op', 'http', 'type', 'code', 'request_id', 'ms',
	);

	/**
	 * 一般紀錄；設定頁開啟「除錯紀錄」才寫
	 *
	 * @param string $event   事件。
	 * @param array  $context 欄位。
	 */
	public static function info( $event, array $context = array() ) {
		if ( YSOptions::is_yes( 'debug_log' ) ) {
			self::write( 'info', $event, $context );
		}
	}

	/**
	 * 需要注意的事；一律寫
	 *
	 * @param string $event   事件。
	 * @param array  $context 欄位。
	 */
	public static function warning( $event, array $context = array() ) {
		self::write( 'warning', $event, $context );
	}

	/**
	 * 寫入 WooCommerce 紀錄
	 *
	 * @param string $level   等級。
	 * @param string $event   事件。
	 * @param array  $context 欄位。
	 */
	private static function write( $level, $event, array $context ) {
		$safe = array();
		foreach ( $context as $key => $value ) {
			if ( in_array( $key, self::ALLOWED, true ) && ( is_scalar( $value ) || null === $value ) ) {
				$safe[ $key ] = is_string( $value ) ? mb_substr( $value, 0, 160 ) : $value;
			}
		}

		wc_get_logger()->log(
			$level,
			$event . ( $safe ? ' ' . wp_json_encode( $safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' ),
			array( 'source' => self::SOURCE )
		);
	}
}
