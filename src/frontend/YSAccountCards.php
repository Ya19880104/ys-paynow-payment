<?php
/**
 * 「我的帳號 → 付款方式」：卡片樣式、同步按鈕
 *
 * 不覆蓋 WooCommerce 的範本，佈景主題或 YS Shopline 換過範本時也能一起用。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\frontend;

use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSAccountCards {

	const SYNC = 'ys_paynow_sync';

	/**
	 * 掛上付款方式頁
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'sync' ) );
		add_action( 'woocommerce_account_payment_methods_column_method', array( __CLASS__, 'card' ) );
		add_action( 'woocommerce_after_account_payment_methods', array( __CLASS__, 'actions' ) );
	}

	/**
	 * 一張卡
	 *
	 * @param array $method WooCommerce 整理好的一列。
	 */
	public static function card( $method ) {
		YSPayPage::style();
		$brand = wc_get_credit_card_type_label( (string) ( $method['method']['brand'] ?? '' ) );
		$last4 = (string) ( $method['method']['last4'] ?? '' );
		echo '<span class="ys-paynow-card"><strong>' . esc_html( trim( $brand . ( '' !== $last4 ? ' •••• ' . $last4 : '' ) ) ) . '</strong>';
		if ( ! empty( $method['is_default'] ) ) {
			echo ' <span class="ys-paynow-default">' . esc_html__( '預設', 'ys-paynow-payment' ) . '</span>';
		}
		echo '</span>';
	}

	/** 列表下方的說明與同步按鈕 */
	public static function actions() {
		$user_id = get_current_user_id();
		if ( '' === YSCustomers::of( $user_id, YSOptions::onsite_env() ) ) {
			return;
		}
		if ( YSSubscriptions::is_active() ) {
			echo '<p class="ys-paynow-hint">' . esc_html__( 'PayNow 定期扣款會用訂閱綁定的卡片；扣不到款時，改用「預設」的卡片。', 'ys-paynow-payment' ) . '</p>';
		}
		$url = wp_nonce_url( add_query_arg( self::SYNC, '1', wc_get_account_endpoint_url( 'payment-methods' ) ), self::SYNC );
		echo '<p><a class="button" rel="nofollow" href="' . esc_url( $url ) . '">' . esc_html__( '同步 PayNow 卡片', 'ys-paynow-payment' ) . '</a></p>';
	}

	/** 會員按了同步；一分鐘一次 */
	public static function sync() {
		if ( ! isset( $_GET[ self::SYNC ], $_GET['_wpnonce'] ) || ! is_user_logged_in() || ! is_wc_endpoint_url( 'payment-methods' ) ) {
			return;
		}
		if ( wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), self::SYNC ) ) {
			$user_id = get_current_user_id();
			if ( get_transient( self::SYNC . '_' . $user_id ) ) {
				wc_add_notice( __( '剛剛才同步過，請一分鐘後再試。', 'ys-paynow-payment' ), 'notice' );
			} else {
				set_transient( self::SYNC . '_' . $user_id, 1, MINUTE_IN_SECONDS );
				$added = YSCards::sync( $user_id );
				wc_add_notice( YSCards::sync_text( $added ), null === $added ? 'error' : 'success' );
			}
		}
		wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
		exit;
	}
}
