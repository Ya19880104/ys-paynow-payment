<?php
/**
 * 外掛主程式：把各部分接上 WooCommerce
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment;

use yangsheep\paynow\payment\admin\YSOrderMetaBox;
use yangsheep\paynow\payment\admin\YSUserCards;
use yangsheep\paynow\payment\blocks\YSBlocksMethod;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\customer\YSCardToken;
use yangsheep\paynow\payment\frontend\YSAccountCards;
use yangsheep\paynow\payment\frontend\YSOrderDisplay;
use yangsheep\paynow\payment\frontend\YSPayPage;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\gateways\YSSubscriptionGateway;
use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
use yangsheep\paynow\payment\handlers\YSRedirectEndpoints;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\settings\YSLegacyMigration;
use yangsheep\paynow\payment\settings\YSSettingsTab;
use yangsheep\paynow\payment\subscription\YSSubscriptions;

defined( 'ABSPATH' ) || exit;

final class YSPaynowPayment {

	/**
	 * 啟動
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'gateways' ), 50 );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( YSBlocksMethod::class, 'register' ) );

		YSLegacyMigration::init();
		YSOnsiteEndpoints::init();
		YSRecheck::init();
		YSRefunds::init();
		YSCardToken::init();
		YSPayPage::init();
		YSOrderDisplay::init();
		YSAccountCards::init();

		// 其他外掛都載入之後才知道舊外掛、訂閱外掛在不在。
		add_action( 'init', array( YSSubscriptions::class, 'init' ), 1 );
		add_action( 'wp_loaded', array( YSRedirectEndpoints::class, 'init' ) );

		if ( is_admin() ) {
			YSSettingsTab::get_instance();
			YSOrderMetaBox::init();
			YSUserCards::init();
		}
	}

	/**
	 * 加入付款方式
	 *
	 * 路線關閉時仍然加入（結帳頁不顯示），退款和訂閱扣款才能繼續。
	 *
	 * @param array $list WooCommerce 的付款方式。
	 */
	public static function gateways( $list ): array {
		$list = (array) $list;

		foreach ( array_keys( YSOnsiteGateway::types() ) as $id ) {
			if ( YSOnsiteGateway::SUBSCRIPTION !== $id ) {
				$list[] = new YSOnsiteGateway( $id );
			} elseif ( YSSubscriptions::is_active() ) {
				$list[] = new YSSubscriptionGateway();
			}
		}

		if ( ! YSLegacyMigration::old_plugin_active() ) {
			foreach ( array_keys( YSRedirectGateway::types() ) as $id ) {
				$list[] = new YSRedirectGateway( $id );
			}
		}
		return $list;
	}
}
