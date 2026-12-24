<?php
/**
 * 付款頁
 *
 * 已經付過的直接到感謝頁；還不確定的先查，不讓顧客付兩次；載入付款表單的程式與樣式。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\frontend;

use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\handlers\YSPaymentApplier;
use yangsheep\paynow\payment\settings\YSLegacyMigration;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSPayPage {

	const HANDLE  = 'ys-paynow-pay';
	const RESTART = 'ys_paynow_again';
	const CHOSEN  = 'ys_paynow_method';

	/** @var bool 顧客可不可以說前一次沒有做完，要重新付款 */
	private static $can_restart = false;

	/**
	 * 掛上付款頁
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'guard' ), 5 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'before_pay' ) );
		// 訂閱外掛在 10 更新購物車裡的續訂資料，在 100 刪掉原本的訂閱再重建：要排在兩者中間。
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'before_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'before_checkout' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'before_woocommerce_pay', array( __CLASS__, 'last_error' ) );
	}

	/**
	 * 訂單成立後要去的付款頁
	 *
	 * 區塊結帳送出訂單時，瀏覽器可能還有一個「存草稿」的請求沒跑完，WooCommerce 會用它把付款方式蓋回前一個選擇，
	 * 付款頁就沒有東西可以按。所以在網址帶著顧客真正選的方式與結帳時間，打開時再改回來。
	 *
	 * @param \WC_Order $order  訂單。
	 * @param string    $method 顧客選的付款方式。
	 */
	public static function url_for( $order, string $method ): string {
		$url = $order->get_checkout_payment_url( true );
		return 'store-api' === $order->get_created_via() ? add_query_arg( self::CHOSEN, $method . '.' . time(), $url ) : $url;
	}

	/**
	 * 付款方式被蓋掉時改回來，見 url_for()
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function restore_method( $order ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 訂單鑰匙已核對。
		$chosen = isset( $_GET[ self::CHOSEN ] ) && is_string( $_GET[ self::CHOSEN ] ) ? explode( '.', sanitize_text_field( wp_unslash( $_GET[ self::CHOSEN ] ) ) ) : array();
		if ( 2 !== count( $chosen ) || isset( $_GET['pay_for_order'] ) || $chosen[0] === $order->get_payment_method() || ! $order->needs_payment() ) {
			return;
		}
		// phpcs:enable

		// 這次結帳之後已經打開過付款頁：顧客是改選了別的方式，又按上一頁回到這個網址，不能再改回來。
		foreach ( YSAttempts::all( $order ) as $attempt ) {
			if ( $attempt['created'] >= (int) $chosen[1] ) {
				return;
			}
		}
		$gateway = WC()->payment_gateways()->get_available_payment_gateways()[ $chosen[0] ] ?? null;
		if ( $gateway instanceof YSOnsiteGateway || $gateway instanceof YSRedirectGateway ) {
			$order->set_payment_method( $gateway );
			$order->save();
		}
	}

	/**
	 * 顯示付款頁之前先看這張訂單的情況
	 */
	public static function guard() {
		$order = is_checkout_pay_page() ? self::order() : null;
		if ( ! $order ) {
			return;
		}
		self::restore_method( $order );

		$method      = $order->get_payment_method();
		$is_onsite   = isset( YSOnsiteGateway::types()[ $method ] );
		$is_redirect = YSRedirectGateway::knows( $method ) && ! YSLegacyMigration::old_plugin_active();
		if ( ! $is_onsite && ! $is_redirect && ! YSAttempts::all( $order ) ) {
			return;
		}

		// 網址裡有訂單鑰匙：不給快取，也不讓別的網站嵌入。
		nocache_headers();
		send_frame_options_header();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 訂單鑰匙已核對。
		$is_choosing = isset( $_GET['pay_for_order'] );
		$is_restart  = isset( $_GET[ self::RESTART ] );
		// phpcs:enable

		if ( $is_restart ) {
			try {
				self::restart( $order->get_id() );
			} catch ( YSLockBusyException $e ) {
				YSLogger::info( '訂單正在處理，請顧客再按一次', array( 'order' => $order->get_id() ) );
			}
			self::leave( remove_query_arg( self::RESTART ) );
		}
		if ( YSOnsiteGateway::SUBSCRIPTION === $method && ! $is_choosing && ! YSCustomers::is_owner( $order ) ) {
			self::leave( $order->get_checkout_payment_url() ); // 要記住會員的卡片：到付款連結頁，那一頁可以登入。
		}

		$state = $is_onsite && ! $is_choosing ? 'clear' : self::settle( $order->get_id() );
		$order = YSOrderLock::fresh( $order->get_id() );

		if ( 'done' === $state || ( ! $is_choosing && ( YSPaymentApplier::is_paid( $order ) || $order->has_status( 'on-hold' ) ) ) ) {
			self::leave( $order->get_checkout_order_received_url() );
		}
		if ( 'clear' === $state ) {
			return;
		}

		self::$can_restart = 'open' === $state;
		if ( $is_choosing ) {
			// 選付款方式的那一頁：先換成等待畫面，免得改用別家金流付了第二次。
			add_filter(
				'wc_get_template',
				function ( $file, $name ) {
					return 'checkout/form-pay.php' === $name ? YS_PAYNOW_PAYMENT_PLUGIN_DIR . 'templates/pay-waiting.php' : $file;
				},
				99,
				2
			);
			return;
		}

		// 付款方式載入時才會掛上付款頁，要先載入才換得掉。
		WC()->payment_gateways();
		remove_all_actions( 'woocommerce_receipt_' . $method );
		add_action( 'woocommerce_receipt_' . $method, array( __CLASS__, 'waiting' ) );
	}

	/**
	 * 付款連結頁按下付款時也要先看：頁面可能是前一次付款之前打開的
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function before_pay( $order ) {
		$state = self::state_of( $order );
		if ( 'clear' !== $state ) {
			self::leave( 'done' === $state ? $order->get_checkout_order_received_url() : $order->get_checkout_payment_url() );
		}
	}

	/**
	 * 結帳頁按下單時也要先看：WooCommerce 會沿用同一張還沒付款的訂單，客人可能改選了別家的付款方式
	 *
	 * 選 PayNow 的在付款頁會看，這裡不用重複。選了哪一種要看 WooCommerce 手上的訂單：前一次剛好入帳時，資料庫裡的已經改回 PayNow。
	 *
	 * @param int|\WC_Order  $order  區塊結帳給訂單，一般結帳給編號。
	 * @param array          $posted 一般結帳的表單。
	 * @param \WC_Order|null $loaded 一般結帳手上的訂單。
	 * @throws \Exception 先不要付；WooCommerce 會把說明顯示在結帳頁。
	 */
	public static function before_checkout( $order, $posted = array(), $loaded = null ) {
		$order = $loaded instanceof \WC_Order ? $loaded : $order;
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		$state = $order && ! YSPaymentApplier::is_ours( $order ) ? self::state_of( $order ) : 'clear';
		if ( 'clear' === $state ) {
			return;
		}

		// 有些佈景把提示裡的連結顯示得和文字一樣，所以加底線，句子也寫明可以按。
		$link = '<a href="%1$s" style="text-decoration:underline">%2$s</a>';
		if ( 'done' === $state ) {
			if ( WC()->cart ) {
				WC()->cart->empty_cart(); // 和到了感謝頁一樣，免得再按一次又成立一張訂單。
			}
			$link = sprintf( $link, esc_url( $order->get_checkout_order_received_url() ), esc_html__( '查看訂單', 'ys-paynow-payment' ) );
			/* translators: %s: link */
			$text = esc_html__( '這張訂單已經付款或取得繳費代碼，請不要重複付款。請按 %s。', 'ys-paynow-payment' );
		} elseif ( 'open' === $state ) {
			$link = sprintf( $link, esc_url( add_query_arg( self::RESTART, '1', $order->get_checkout_payment_url() ) ), esc_html__( '重新付款', 'ys-paynow-payment' ) );
			/* translators: %s: link */
			$text = esc_html__( '前一次付款還在確認結果，請先不要重複付款。剛才沒有完成付款的話，請按 %s。', 'ys-paynow-payment' );
		} else {
			$text = esc_html__( '前一次付款還在確認結果，請先不要重複付款。付款成功會寄信通知；沒有成功的話，過幾分鐘再按一次。', 'ys-paynow-payment' );
		}
		$text = sprintf( $text, $link );

		// 區塊結帳用一般的例外會變成伺服器錯誤（500）。
		$class = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		throw class_exists( $class ) ? new $class( 'ys_paynow_payment_wait', $text, 400 ) : new \Exception( $text );
	}

	/**
	 * 顧客說前一次沒有做完，要重新付款
	 *
	 * @param int $order_id 訂單編號。
	 * @throws YSLockBusyException 訂單正在處理。
	 */
	public static function restart( int $order_id ) {
		YSOrderLock::run(
			$order_id,
			function ( $order ) {
				YSAttempts::let_go( $order );
				$order->save();
			}
		);
	}

	/**
	 * 前一次付款還沒有結果：先不送出，過一會再看
	 *
	 * @param int $order_id 訂單編號。
	 */
	public static function waiting( $order_id ) {
		self::style();
		echo '<p class="ys-paynow-status is-busy" role="status">' . esc_html__( '前一次付款還在確認結果，請先不要重複付款。這一頁會自動更新。', 'ys-paynow-payment' ) . '</p>';
		if ( self::$can_restart ) {
			echo '<p><a class="button" rel="nofollow" href="' . esc_url( add_query_arg( self::RESTART, '1' ) ) . '">' . esc_html( self::restart_text() ) . '</a></p>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定畫面。
		if ( ! isset( $_GET['pay_for_order'] ) ) {
			self::switch_link( wc_get_order( $order_id ) );
		}
		wp_print_inline_script_tag( 'setTimeout(function(){location.reload();},15000);' );
	}

	/**
	 * 改用其他付款方式的連結
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function switch_link( $order ) {
		echo '<p class="ys-paynow-switch"><a href="' . esc_url( $order->get_checkout_payment_url() ) . '">' . esc_html__( '改用其他付款方式', 'ys-paynow-payment' ) . '</a></p>';
	}

	/**
	 * 上一次付款失敗的原因
	 */
	public static function last_error() {
		$order = self::order();
		$error = $order && ! YSPaymentApplier::is_paid( $order ) ? (string) $order->get_meta( YSOrderMeta::LAST_ERROR ) : '';
		if ( '' !== $error ) {
			/* translators: %s: reason */
			wc_print_notice( esc_html( sprintf( __( '上一次付款沒有成功：%s。可以再試一次，或改用其他付款方式。', 'ys-paynow-payment' ), $error ) ), 'error' );
		}
	}

	/**
	 * 載入付款表單的程式與樣式
	 */
	public static function assets() {
		if ( ! is_checkout() || is_order_received_page() || ! YSOptions::onsite_ready() ) {
			return;
		}

		self::style();
		wp_enqueue_script( self::HANDLE, YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/js/ys-paynow-pay.js', array( 'jquery' ), YS_PAYNOW_PAYMENT_VERSION, true );

		$color = sanitize_hex_color( (string) YSOptions::get( 'accent_color' ) );
		/** 付款表單的外觀，格式見 PayNow 元件文件的 appearance */
		$look   = apply_filters( 'ys_paynow_payment_appearance', $color ? array( 'variables' => array( 'colorPrimary' => $color ) ) : array() );
		$config = array(
			'ajax'       => \WC_AJAX::get_endpoint( '%%endpoint%%' ),
			'sdk'        => YSPaynowApi::SDK_URL,
			'locale'     => self::locale(),
			'appearance' => (object) $look,
			'member'     => is_user_logged_in(),
			'applePay'   => YSOnsiteGateway::APPLE_PAY,
			'text'       => array(
				'title'     => __( '付款', 'ys-paynow-payment' ),
				'close'     => __( '關閉', 'ys-paynow-payment' ),
				'loading'   => __( '正在載入付款表單…', 'ys-paynow-payment' ),
				'sending'   => __( '付款處理中，請不要關閉或重新整理頁面…', 'ys-paynow-payment' ),
				'done'      => __( '完成，正在前往訂單頁…', 'ys-paynow-payment' ),
				'fields'    => __( '請把付款資料填完整。', 'ys-paynow-payment' ),
				/* translators: %s: reason */
				'refused'   => __( '付款沒有成功：%s', 'ys-paynow-payment' ),
				'unpaid'    => __( '付款沒有成功，沒有扣款，請再試一次。', 'ys-paynow-payment' ),
				'cancelled' => __( '已取消，沒有扣款。', 'ys-paynow-payment' ),
				'offline'   => __( '連線中斷，請確認網路後再試一次。', 'ys-paynow-payment' ),
				'broken'    => __( '付款表單沒有載入成功，請再試一次。', 'ys-paynow-payment' ),
				'slow'      => __( '還在等 PayNow 的結果。你可以先離開，有結果會更新訂單並寄信通知；請不要重複付款。', 'ys-paynow-payment' ),
				'retry'     => __( '再試一次', 'ys-paynow-payment' ),
				'look'      => __( '再查一次', 'ys-paynow-payment' ),
				'again'     => self::restart_text(),
				'noApple'   => __( '這個裝置或瀏覽器不能使用 Apple Pay，請改用其他付款方式。', 'ys-paynow-payment' ),
			),
		);
		wp_add_inline_script( self::HANDLE, 'window.ysPaynowPay = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/** 樣式；感謝頁與我的帳號也會用到 */
	public static function style() {
		wp_enqueue_style( self::HANDLE, YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/css/ys-paynow-pay.css', array(), YS_PAYNOW_PAYMENT_VERSION );
	}

	/** 目前付款頁的訂單；鑰匙不對時沒有 */
	private static function order(): ?\WC_Order {
		$id = absint( get_query_var( 'order-pay' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 以訂單鑰匙核對。
		$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $id && '' !== $key ? wc_get_order( $id ) : false;
		return $order instanceof \WC_Order && hash_equals( (string) $order->get_order_key(), $key ) ? $order : null;
	}

	/**
	 * 按下付款時，前面送出的付款是什麼情況，見 YSRecheck::settle()
	 *
	 * 向 PayNow 查要花時間，這段時間可能剛好付清、收到錢但要店家核對，或收到付款成功的通知，所以查完再看一次。
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function state_of( $order ): string {
		if ( ! YSAttempts::all( $order ) ) {
			return 'clear';
		}
		$state = self::settle( $order->get_id() );
		$order = YSOrderLock::fresh( $order->get_id() );
		if ( 'clear' !== $state || ! $order ) {
			return $state;
		}
		if ( $order->is_paid() || ( $order->has_status( 'on-hold' ) && ! $order->needs_payment() ) ) {
			return 'done';
		}
		return YSRecheck::has_claim( $order ) ? 'wait' : 'clear';
	}

	/**
	 * 查前面送出的付款；同一張訂單正在處理時當成還不確定
	 *
	 * @param int $order_id 訂單編號。
	 */
	private static function settle( int $order_id ): string {
		try {
			return YSRecheck::settle( $order_id );
		} catch ( YSLockBusyException $e ) {
			return 'wait';
		}
	}

	/** 重新付款的按鈕 */
	private static function restart_text(): string {
		return __( '剛才沒有完成付款，重新付款', 'ys-paynow-payment' );
	}

	/**
	 * 轉址並結束
	 *
	 * @param string $url 網址。
	 */
	private static function leave( string $url ) {
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/** 付款表單的語言 */
	private static function locale(): string {
		$site = determine_locale();
		$map  = array(
			'zh_CN' => 'zh_cn',
			'ja'    => 'ja',
		);
		return $map[ $site ] ?? ( 0 === strpos( $site, 'zh' ) ? 'zh_tw' : 'en' );
	}
}
