<?php
/**
 * 需要店家處理的事，寄信通知
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

defined( 'ABSPATH' ) || exit;

final class YSNotifier {

	/**
	 * 寄給店家（收件人同 WooCommerce「新訂單」通知）
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $message  內容。
	 */
	public static function shop( int $order_id, string $message ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$settings = get_option( 'woocommerce_new_order_settings', array() );
		$to       = is_array( $settings ) && ! empty( $settings['recipient'] ) ? $settings['recipient'] : get_option( 'admin_email' );
		/* translators: %s: order number */
		$title    = sprintf( __( 'PayNow 付款需要核對：訂單 #%s', 'ys-paynow-payment' ), $order->get_order_number() );
		$body     = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( '打開訂單', 'ys-paynow-payment' ) . '</a></p>';

		$mailer = WC()->mailer();
		$mailer->send( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $title, $mailer->wrap_message( $title, $body ) );
	}
}
