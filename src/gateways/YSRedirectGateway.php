<?php
/**
 * 跳轉付款頁的付款方式
 *
 * 前六種的代號與設定都和舊版 PayNow Payment 相同，所以換外掛之後，開關、名稱、說明都不變。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\gateways;

use yangsheep\paynow\payment\api\YSRedirectApi;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSPayPage;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSRedirectGateway extends \WC_Payment_Gateway {

	/** PayNow 規定的最低交易金額 */
	const MINIMUM = 30;

	/** 前一次付款還沒有弄清楚，先不要送出 */
	const WAIT = 'wait';

	/** 各付款方式的 PayNow 代碼、後台名稱、結帳名稱、代碼繳費的種類 */
	public static function types(): array {
		return array(
			'paynow-credit'             => array( YSRedirectApi::CREDIT, __( 'PayNow 信用卡（跳轉）', 'ys-paynow-payment' ), __( '信用卡', 'ys-paynow-payment' ) ),
			'paynow-virtual-account'    => array( YSRedirectApi::ATM, __( 'PayNow 虛擬帳號（跳轉）', 'ys-paynow-payment' ), __( 'ATM 虛擬帳號', 'ys-paynow-payment' ) ),
			'paynow-webatm'             => array( YSRedirectApi::WEB_ATM, __( 'PayNow WebATM（跳轉）', 'ys-paynow-payment' ), __( 'WebATM', 'ys-paynow-payment' ) ),
			'paynow-ibon'               => array( YSRedirectApi::STORE_CODE, __( 'PayNow ibon 代碼（跳轉）', 'ys-paynow-payment' ), __( 'ibon 代碼繳費', 'ys-paynow-payment' ), '0' ),
			'paynow-barcode'            => array( YSRedirectApi::BARCODE, __( 'PayNow 超商條碼（跳轉）', 'ys-paynow-payment' ), __( '超商條碼繳費', 'ys-paynow-payment' ) ),
			'paynow-credit-installment' => array( YSRedirectApi::INSTALLMENT, __( 'PayNow 信用卡分期（跳轉）', 'ys-paynow-payment' ), __( '信用卡分期', 'ys-paynow-payment' ) ),
			'paynow-famiport'           => array( YSRedirectApi::STORE_CODE, __( 'PayNow 全家 FamiPort 代碼（跳轉）', 'ys-paynow-payment' ), __( '全家 FamiPort 代碼繳費', 'ys-paynow-payment' ), '1' ),
			'paynow-icash'              => array( YSRedirectApi::STORE_CODE, __( 'PayNow icash Pay（跳轉）', 'ys-paynow-payment' ), __( 'icash Pay', 'ys-paynow-payment' ), '2' ),
			'paynow-unionpay'           => array( YSRedirectApi::UNION, __( 'PayNow 銀聯卡（跳轉）', 'ys-paynow-payment' ), __( '銀聯卡', 'ys-paynow-payment' ) ),
		);
	}

	/**
	 * 是不是跳轉付款的代號
	 *
	 * @param string $id 付款方式代號。
	 */
	public static function knows( $id ): bool {
		return isset( self::types()[ $id ] );
	}

	/**
	 * 是不是先取號、之後才繳費
	 *
	 * @param string $id 付款方式代號。
	 */
	public static function is_offline( $id ): bool {
		return in_array( self::types()[ $id ][0] ?? '', YSRedirectApi::OFFLINE, true );
	}

	/** @var string PayNow 的付款方式代碼 */
	private $pay_type;

	/**
	 * 建構函式
	 *
	 * @param string $id 付款方式代號。
	 */
	public function __construct( string $id ) {
		list( $type, $name, $title ) = self::types()[ $id ];

		$this->id                 = $id;
		$this->pay_type           = $type;
		$this->method_title       = $name;
		$this->method_description = __( '顧客到 PayNow 的付款頁付款，完成後回到本站。', 'ys-paynow-payment' );
		$this->has_fields         = false;
		$this->icon               = YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/images/paynow-logo.png';
		$this->supports           = array( 'products', 'refunds' );

		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( '啟用', 'ys-paynow-payment' ),
				'type'    => 'checkbox',
				/* translators: %s: payment method name */
				'label'   => sprintf( __( '啟用 %s', 'ys-paynow-payment' ), $name ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( '名稱', 'ys-paynow-payment' ),
				'type'        => 'text',
				'description' => __( '顧客在結帳頁看到的名稱。', 'ys-paynow-payment' ),
				'default'     => $title,
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( '說明', 'ys-paynow-payment' ),
				'type'        => 'textarea',
				'description' => __( '顧客選擇這個付款方式時看到的說明。', 'ys-paynow-payment' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			// 欄位名稱沿用舊外掛，店家原本寫的提醒會繼續顯示。
			'incomplete_payment_message' => array(
				'title'       => __( '未完成付款的提醒', 'ys-paynow-payment' ),
				'type'        => 'textarea',
				'description' => __( '訂單成立但還沒收到付款時，感謝頁顯示的文字。', 'ys-paynow-payment' ),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
		$this->init_settings();
		$this->title       = $this->get_option( 'title', $title );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $id, array( $this, 'receipt_page' ) );
	}

	/** 還沒填商家代號時，WooCommerce 會顯示「完成設定」 */
	public function needs_setup() {
		return ! YSOptions::redirect_ready();
	}

	/** 結帳頁是否顯示 */
	public function is_available() {
		if ( ! parent::is_available() || ! YSOptions::redirect_enabled() || ! YSOptions::redirect_ready() || 'TWD' !== get_woocommerce_currency() ) {
			return false;
		}
		$total = YSAmount::at_checkout();
		return $total <= 0 || round( $total ) >= self::MINIMUM;
	}

	/**
	 * 結帳：到付款頁，由那一頁送往 PayNow
	 *
	 * @param int $order_id 訂單編號。
	 */
	public function process_payment( $order_id ) {
		return array(
			'result'   => 'success',
			'redirect' => YSPayPage::url_for( wc_get_order( $order_id ), $this->id ),
		);
	}

	/**
	 * 付款頁：建立這一次付款並自動送出
	 *
	 * @param int $order_id 訂單編號。
	 */
	public function receipt_page( $order_id ) {
		try {
			$fields = YSOrderLock::run( (int) $order_id, array( $this, 'open_payment' ) );
		} catch ( YSLockBusyException $e ) {
			$fields = new \WP_Error( self::WAIT );
		}
		if ( is_wp_error( $fields ) ) {
			if ( self::WAIT === $fields->get_error_code() ) {
				YSPayPage::waiting( $order_id );
			} else {
				wc_print_notice( $fields->get_error_message(), 'error' );
			}
			return;
		}
		YSRecheck::start( (int) $order_id, $fields['OrderNo'] );

		echo '<p role="status">' . esc_html__( '正在前往 PayNow 付款頁…', 'ys-paynow-payment' ) . '</p>';
		echo '<form id="ys-paynow-redirect" method="post" action="' . esc_url( YSRedirectApi::pay_url( YSOptions::redirect_env() ) ) . '" accept-charset="UTF-8">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		echo '<button type="submit" class="button alt">' . esc_html__( '前往 PayNow 付款', 'ys-paynow-payment' ) . '</button></form>';
		YSPayPage::switch_link( wc_get_order( $order_id ) );
		// 顧客從 PayNow 按上一頁回來時不自動送出，讓他可以改用別的付款方式。屬性是請快取外掛不要延後執行。
		wp_print_inline_script_tag(
			'(function(){var n=performance.getEntriesByType("navigation")[0];if(!n||"back_forward"!==n.type){document.getElementById("ys-paynow-redirect").submit();}})();',
			array(
				'data-no-optimize' => '1',
				'data-no-defer'    => '1',
				'data-cfasync'     => 'false',
			)
		);
	}

	/**
	 * 記下這一次付款，回傳要送給 PayNow 的欄位（在訂單鎖裡執行）
	 *
	 * @param \WC_Order $order 訂單。
	 * @return array|\WP_Error
	 */
	public function open_payment( $order ) {
		// 打開這一頁時已經看過前一次的結果；拿到訂單鎖以前，可能剛好付清，或收到付款成功的通知。
		if ( ! $order->needs_payment() || YSRecheck::has_claim( $order ) ) {
			return new \WP_Error( self::WAIT );
		}
		if ( YSAttempts::too_many( $order ) ) {
			return new \WP_Error( 'too_many', __( '這張訂單今天嘗試付款的次數太多，請明天再試，或聯絡店家。', 'ys-paynow-payment' ) );
		}

		$amount  = YSAmount::of_order( $order );
		$attempt = YSAttempts::add(
			$order,
			array(
				'key'     => self::new_key( $order ),
				'route'   => YSAttempts::REDIRECT,
				'gateway' => $this->id,
				'env'     => YSOptions::redirect_env(),
				'amount'  => $amount,
			)
		);
		YSAttempts::mark_sent( $order, $attempt );
		if ( ! YSOrderLock::save_sent( $order, YSOrderMeta::ATTEMPTS, $attempt['key'] ) ) {
			return new \WP_Error( 'not_saved', __( '網站忙碌中，還沒有送出付款，請重新整理再試一次。', 'ys-paynow-payment' ) );
		}

		$fields = array(
			'WebNo'         => YSOptions::web_no(),
			'PassCode'      => YSRedirectApi::request_code( $attempt['key'], $amount ),
			'TotalPrice'    => (string) $amount,
			'OrderInfo'     => self::order_info( $order ),
			'ReceiverName'  => mb_substr( $order->get_billing_last_name() . $order->get_billing_first_name(), 0, 20 ),
			'ReceiverID'    => mb_substr( $order->get_billing_email(), 0, 50 ),
			'ReceiverTel'   => mb_substr( $order->get_billing_phone(), 0, 20 ),
			'ReceiverEmail' => $order->get_billing_email(),
			'OrderNo'       => $attempt['key'],
			'ECPlatform'    => 'paynowwoocommerce',
			'PayType'       => $this->pay_type,
			'Note1'         => (string) $order->get_id(),
			'EPT'           => '1',
		);
		if ( self::is_offline( $this->id ) ) {
			$fields['AtmRespost'] = '1';
		}
		if ( YSRedirectApi::STORE_CODE === $this->pay_type ) {
			$fields['CodeType'] = self::types()[ $this->id ][3];
		}

		/** 沿用舊外掛的過濾器名稱，網站原有的調整繼續有效 */
		$filtered = apply_filters( 'paynow_transaction_args_' . $this->id, $fields, $order );

		// 檢查碼綁定的欄位不能被改，否則回來時對不上。
		$locked = array_intersect_key( $fields, array_flip( array( 'WebNo', 'PassCode', 'TotalPrice', 'OrderNo', 'PayType', 'Note1' ) ) );
		return array_merge( is_array( $filtered ) ? $filtered : $fields, $locked );
	}

	/**
	 * 能不能從訂單頁直接退款；舊外掛收的款也可以
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public function can_refund_order( $order ) {
		return parent::can_refund_order( $order ) && $order && YSRedirectApi::can_query() && null !== YSRefunds::payment_of( $order );
	}

	/**
	 * 退款
	 *
	 * @param int        $order_id 訂單編號。
	 * @param float|null $amount   金額。
	 * @param string     $reason   原因。
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return YSRefunds::refund( (int) $order_id, $amount, (string) $reason );
	}

	/**
	 * 這一次付款的單號：訂單編號-五個隨機字母數字P
	 *
	 * 結尾固定是字母，檢查碼串接金額時才不會有兩種讀法。
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function new_key( $order ): string {
		$number = (string) $order->get_order_number();
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,40}$/D', $number ) ) {
			$number = (string) $order->get_id();
		}
		return $number . '-' . strtoupper( substr( bin2hex( random_bytes( 4 ) ), 0, 5 ) ) . 'P';
	}

	/**
	 * 商品名稱（PayNow 規定 5 到 200 字）
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function order_info( $order ): string {
		$names = array();
		foreach ( $order->get_items() as $item ) {
			$names[] = wp_strip_all_tags( $item->get_name() ) . 'x' . $item->get_quantity();
		}
		$text = preg_replace( '/[<>"\'&\r\n]+/u', ' ', implode( ',', $names ) );
		if ( mb_strlen( (string) $text ) < 5 ) {
			/* translators: %s: order number */
			$text = sprintf( __( '網路訂單 %s', 'ys-paynow-payment' ), $order->get_order_number() );
		}
		return mb_substr( $text, 0, 200 );
	}
}
