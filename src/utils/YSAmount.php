<?php
/**
 * 金額換算
 *
 * PayNow 只收整數新台幣。整個外掛的金額比對都用整數，不用小數。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSAmount {

	/**
	 * 訂單應付金額（整數元；有小數時四捨五入）
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 */
	public static function of_order( $order ): int {
		return (int) round( (float) $order->get_total() );
	}

	/** 目前付款頁的訂單或購物車金額；兩者都沒有時（例如後台）回 0 */
	public static function at_checkout(): float {
		$order_id = absint( get_query_var( 'order-pay' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order ) {
			return (float) $order->get_total();
		}
		return WC()->cart ? (float) WC()->cart->total : 0.0;
	}

	/**
	 * 解讀外部送來的金額
	 *
	 * 只收整數，或小數位全為 0 的寫法；其他一律當成看不懂。
	 *
	 * @param mixed $value 外部的值。
	 * @return int|null
	 */
	public static function parse( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( is_float( $value ) ) {
			return ( $value >= 0 && $value < 1e10 && floor( $value ) === $value ) ? (int) $value : null;
		}

		if ( is_string( $value ) && preg_match( '/^(\d{1,10})(?:\.0{1,4})?$/D', $value, $match ) ) {
			return (int) $match[1];
		}

		return null;
	}
}
