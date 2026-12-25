<?php
/**
 * YS PayNow Payment for WooCommerce
 *
 * PayNow 金流：站內付（信用卡、分期、虛擬帳號、超商代碼、LINE Pay、Apple Pay、訂閱扣款）與跳轉付款頁。
 *
 * @link              https://yangsheep.com.tw
 * @since             1.0BETA
 * @package           yangsheep\paynow\payment
 *
 * @wordpress-plugin
 * Plugin Name:       YS PAYNOW PAYMENT VIA WOOCOMMERCE
 * Plugin URI:        https://yangsheep.com.tw/wordpress-plugins/ys-paynow-payment/
 * Description:       整合 PayNow 金流至 WooCommerce，支援站內付信用卡、分期、虛擬帳號、超商代碼、LINE Pay、Apple Pay、訂閱扣款、退款與跳轉付款頁，並自動帶入舊版 PayNow Payment 的設定。目前為測試版，正式收款前請先用自己的 PayNow 帳號測試付款與退款。
 * Version:           1.0BETA2
 * Author:            YANGSHEEP DESIGN
 * Author URI:        https://yangsheep.com.tw
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Requires Plugins:  woocommerce
 * Text Domain:       ys-paynow-payment
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * WC requires at least: 7.1
 */

namespace yangsheep\paynow\payment;

// 防止直接存取
if ( ! defined( 'WPINC' ) ) {
	die;
}

/*
|--------------------------------------------------------------------------
| 外掛常數定義
|--------------------------------------------------------------------------
*/
define( 'YS_PAYNOW_PAYMENT_VERSION', '1.0BETA2' );
define( 'YS_PAYNOW_PAYMENT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_PAYNOW_PAYMENT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_PAYNOW_PAYMENT_BASENAME', plugin_basename( __FILE__ ) );

/*
|--------------------------------------------------------------------------
| Composer autoloader（載入 hub-client 等 vendor 套件）
|--------------------------------------------------------------------------
*/
if ( file_exists( YS_PAYNOW_PAYMENT_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	require_once YS_PAYNOW_PAYMENT_PLUGIN_DIR . 'vendor/autoload.php';
}

/*
|--------------------------------------------------------------------------
| PSR-4 Autoloader
|--------------------------------------------------------------------------
*/
spl_autoload_register(
	function ( $class ) {
		$prefix = 'yangsheep\\paynow\\payment\\';
		$len    = strlen( $prefix );

		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		$file = YS_PAYNOW_PAYMENT_PLUGIN_DIR . 'src/' . str_replace( '\\', '/', substr( $class, $len ) ) . '.php';

		if ( file_exists( $file ) ) {
			require $file;
		}
	}
);

/*
|--------------------------------------------------------------------------
| WooCommerce 相容性宣告（HPOS、區塊結帳）
|--------------------------------------------------------------------------
*/
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/*
|--------------------------------------------------------------------------
| 啟用與停用
|--------------------------------------------------------------------------
| 啟用時把舊版 PayNow Payment 的設定複製過來，並接回停用前的補查；停用時清掉補查排程。
*/
register_activation_hook( __FILE__, array( settings\YSLegacyMigration::class, 'on_activation' ) );
register_deactivation_hook( __FILE__, array( cron\YSRecheck::class, 'pause' ) );

/**
 * WooCommerce 未啟用時的提示
 */
function ys_paynow_payment_needs_woocommerce() {
	echo '<div class="notice notice-error"><p>' . esc_html__( 'YS PayNow Payment 需要 WooCommerce 才能運作，請先安裝並啟用 WooCommerce。', 'ys-paynow-payment' ) . '</p></div>';
}

/*
|--------------------------------------------------------------------------
| YS Plugin Hub Client 註冊
|--------------------------------------------------------------------------
*/
add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( '\YangSheep\PluginHubClient\YSPluginHubClient' ) ) {
			\YangSheep\PluginHubClient\YSPluginHubClient::register(
				array(
					'slug'        => 'ys-paynow-payment',
					'version'     => YS_PAYNOW_PAYMENT_VERSION,
					'plugin_file' => __FILE__,
					'name'        => 'YS PAYNOW PAYMENT VIA WOOCOMMERCE',
				)
			);
		}
	},
	5
);

/*
|--------------------------------------------------------------------------
| 外掛初始化
|--------------------------------------------------------------------------
*/
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', __NAMESPACE__ . '\\ys_paynow_payment_needs_woocommerce' );
			return;
		}

		YSPaynowPayment::init();
	}
);

/*
|--------------------------------------------------------------------------
| 外掛動作連結
|--------------------------------------------------------------------------
*/
add_filter(
	'plugin_action_links_' . YS_PAYNOW_PAYMENT_BASENAME,
	function ( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=ys-paynow-payment' ) ) . '">' . esc_html__( '設定', 'ys-paynow-payment' ) . '</a>'
		);
		return $links;
	}
);
