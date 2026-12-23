<?php
/**
 * 後台「電商工具箱」選單（所有 YS 外掛共用）
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\admin;

defined( 'ABSPATH' ) || exit;

final class YSToolbox {

	const SLUG = 'ys-toolbox';

	/** 其他 YS 外掛的總覽頁；有啟用時用它們的，畫面才會一致 */
	const SHARED_PAGES = array(
		'\YangSheep\ShoplinePayment\Admin\YSAdminSettings',
		'\YangSheep\CheckoutOptimizer\Admin\YSCheckoutSettings',
	);

	/**
	 * 選單不存在時建立；已經由別的 YS 外掛建立時只校正名稱
	 */
	public static function ensure_menu() {
		global $menu;

		foreach ( (array) $menu as $key => $item ) {
			if ( isset( $item[2] ) && self::SLUG === $item[2] ) {
				// 舊版 Hub Client 可能先用別的名稱註冊同一個選單。
				$menu[ $key ][0] = __( '電商工具箱', 'ys-paynow-payment' );
				$menu[ $key ][3] = __( '電商工具箱', 'ys-paynow-payment' );
				return;
			}
		}

		$page = array( __CLASS__, 'render' );
		foreach ( self::SHARED_PAGES as $class ) {
			if ( method_exists( $class, 'render_toolbox_welcome' ) ) {
				$page = array( $class, 'render_toolbox_welcome' );
				break;
			}
		}
		$hook = add_menu_page( __( '電商工具箱', 'ys-paynow-payment' ), __( '電商工具箱', 'ys-paynow-payment' ), 'manage_options', self::SLUG, $page, 'dashicons-store', 56 );
		add_action( 'load-' . $hook, array( __CLASS__, 'style' ) );
		add_submenu_page( self::SLUG, __( '電商工具箱', 'ys-paynow-payment' ), __( '總覽', 'ys-paynow-payment' ), 'manage_options', self::SLUG, $page );
	}

	/** 後台樣式；設定頁、訂單頁、會員資料頁也用這一份 */
	public static function style() {
		wp_enqueue_style( 'ys-paynow-admin', YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/css/ys-paynow-admin.css', array(), YS_PAYNOW_PAYMENT_VERSION );
	}

	/** 總覽頁：列出已啟用的 YS 外掛 */
	public static function render() {
		/** 各 YS 外掛的工具箱卡片 */
		$plugins = apply_filters( 'ys_toolbox_plugins', array() );
		?>
		<div class="wrap ys-toolbox-welcome">
			<div class="ys-toolbox-header">
				<span class="dashicons dashicons-store" aria-hidden="true"></span>
				<h1><?php esc_html_e( '電商工具箱', 'ys-paynow-payment' ); ?></h1>
				<p><?php esc_html_e( 'WooCommerce 電商擴充套件，由 YANGSHEEP DESIGN 開發維護', 'ys-paynow-payment' ); ?></p>
			</div>
			<?php
			foreach ( (array) $plugins as $plugin ) :
				$plugin = wp_parse_args(
					$plugin,
					array(
						'name'    => '',
						'version' => '',
						'icon'    => 'dashicons-admin-plugins',
						'desc'    => '',
						'url'     => '',
					)
				);
				?>
				<a href="<?php echo esc_url( $plugin['url'] ); ?>" class="ys-toolbox-card">
					<span class="dashicons <?php echo esc_attr( $plugin['icon'] ); ?>" aria-hidden="true"></span>
					<span class="ys-toolbox-card-body">
						<strong><?php echo esc_html( $plugin['name'] ); ?></strong>
						<span class="ys-toolbox-card-version">v<?php echo esc_html( $plugin['version'] ); ?></span>
						<span class="ys-toolbox-card-desc"><?php echo esc_html( $plugin['desc'] ); ?></span>
					</span>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</a>
			<?php endforeach; ?>
			<p class="ys-toolbox-footer"><a href="https://yangsheep.com.tw" target="_blank" rel="noopener">yangsheep.com.tw</a></p>
		</div>
		<?php
	}
}
