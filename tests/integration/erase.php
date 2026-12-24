<?php
/**
 * 刪掉一張測試訂單或訂閱，連同 WooCommerce 刪除時會留下的備註與品項
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

/**
 * 刪除
 *
 * @param WC_Order $order 訂單或訂閱。
 */
function ys_pnp_erase( $order ) {
	global $wpdb;
	// 訂閱外掛會在刪訂單時自己刪掉訂閱，但留下品項，所以先刪訂閱。
	if ( 'shop_order' === $order->get_type() && function_exists( 'wcs_get_subscriptions_for_order' ) ) {
		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) as $subscription ) {
			ys_pnp_erase( $subscription );
		}
	}
	$id = $order->get_id();
	$order->remove_order_items();
	$order->delete( true );
	$wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->commentmeta} m JOIN {$wpdb->comments} c ON c.comment_ID=m.comment_id WHERE c.comment_post_ID=%d AND c.comment_type='order_note'", $id ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID=%d AND comment_type='order_note'", $id ) );
}
