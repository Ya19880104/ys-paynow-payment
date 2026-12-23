<?php
/**
 * 「我的帳號 → 付款方式」：標出預設的卡片、同步按鈕
 *
 * 不覆蓋 WooCommerce 的範本，也不接管欄位，佈景主題、YS Shopline 或其他金流的卡片都能一起用。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\frontend;

use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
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
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
		add_action( 'woocommerce_after_account_payment_methods', array( __CLASS__, 'actions' ) );
		add_filter( 'woocommerce_saved_payment_methods_list', array( __CLASS__, 'only_in_account' ), 99 );
	}

	/**
	 * PayNow 的卡片只列在「我的帳號」
	 *
	 * 區塊結帳會把會員存過的卡片都列成付款方式，買一般商品時也會列出定期扣款的卡，選了卻不能付。
	 * 付款時一律在 PayNow 的表單裡選卡，首期 0 元則在付款方式的說明裡選，所以結帳時不列。
	 *
	 * @param array $list 依種類分組的卡片。
	 */
	public static function only_in_account( $list ) {
		if ( is_account_page() || ! is_array( $list ) ) {
			return $list;
		}
		foreach ( $list as $type => $items ) {
			$list[ $type ] = array_values(
				array_filter(
					(array) $items,
					function ( $item ) {
						return ! isset( YSOnsiteGateway::types()[ $item['method']['gateway'] ?? '' ] );
					}
				)
			);
		}
		return array_filter( $list );
	}

	/** 預設的卡片後面加上「預設」；WooCommerce 只有給那一列一個類別，沒有寫出來 */
	public static function style() {
		if ( is_wc_endpoint_url( 'payment-methods' ) ) {
			YSPayPage::style();
			wp_add_inline_style( YSPayPage::HANDLE, '.account-payment-methods-table .default-payment-method .woocommerce-PaymentMethod--method::after{content:' . wp_json_encode( __( '預設', 'ys-paynow-payment' ), JSON_UNESCAPED_UNICODE ) . '}' );
		}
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
