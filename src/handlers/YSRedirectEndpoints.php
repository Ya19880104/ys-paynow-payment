<?php
/**
 * 跳轉付款頁的結果接收
 *
 * 網址和舊外掛相同（/wc-api/paynow_payment、/wc-api/paynow_payment_offline），商家不用改 PayNow 後台。
 * PayNow 主機和顧客的瀏覽器都會送到這裡，所以先核對、先處理，最後才決定回「1」還是轉址。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\api\YSRedirectApi;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\settings\YSLegacyMigration;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSRedirectEndpoints {

	const ONLINE  = 'paynow_payment';
	const OFFLINE = 'paynow_payment_offline';

	/** 會用到的欄位，其他一律不看 */
	const FIELDS = array(
		'method', 'WebNo', 'BuysafeNo', 'PassCode', 'OrderNo', 'TotalPrice', 'TranStatus', 'ErrDesc', 'PayType',
		'Note1', 'pan_no4', 'Pan_no4', 'installment', 'ATMNo', 'BankCode', 'NewDate', 'DueDate', 'CodeType',
		'IBONNO', 'FamiPortNo', 'icashpayno', 'icashpayurl', 'BarCode1', 'BarCode2', 'BarCode3',
	);

	/**
	 * 掛上入口；舊外掛還在運作時由它接收
	 */
	public static function init() {
		if ( YSLegacyMigration::old_plugin_active() || has_action( 'woocommerce_api_' . self::ONLINE ) ) {
			return;
		}
		add_action( 'woocommerce_api_' . self::ONLINE, array( __CLASS__, 'receive' ) );
		add_action( 'woocommerce_api_' . self::OFFLINE, array( __CLASS__, 'receive' ) );
	}

	/**
	 * 接收一個結果
	 */
	public static function receive() {
		$post = self::fields();

		if ( ! YSRedirectApi::verify( $post, YSOptions::web_no(), YSOptions::trans_password() )
			|| ( ! empty( $post['WebNo'] ) && strtoupper( $post['WebNo'] ) !== YSOptions::web_no() ) ) {
			YSLogger::warning( 'PayNow 付款結果的檢查碼不符，沒有處理', array( 'attempt' => $post['OrderNo'] ?? '' ) );
			self::refuse( 400 );
		}

		$result = self::read( $post );
		try {
			$order = null === $result->amount ? false : self::find_order( $post );
			if ( ! $order ) {
				YSLogger::warning( 'PayNow 付款結果找不到對應的訂單', array( 'attempt' => $post['OrderNo'], 'state' => $result->state ) );
				self::refuse( 404 );
			}
			$outcome = YSPaymentApplier::apply( $order->get_id(), $post['OrderNo'], $result, 'notice' );
			YSRecheck::start( $order->get_id(), $post['OrderNo'] );
		} catch ( YSLockBusyException $e ) {
			$outcome = YSPaymentApplier::UNKNOWN;
			$order   = wc_get_order( (int) $post['Note1'] );
		}

		if ( self::is_server( $post ) ) {
			// 沒處理完時不回 1，PayNow 才會再送。
			self::reply( YSPaymentApplier::UNKNOWN === $outcome ? 503 : 200, YSPaymentApplier::UNKNOWN === $outcome ? '0' : '1' );
		}

		$failed = in_array( $outcome, array( YSPaymentApplier::FAILED, YSPaymentApplier::UNPAID, YSPaymentApplier::EXPIRED ), true );
		self::leave( $failed ? $order->get_checkout_payment_url() : $order->get_checkout_order_received_url() );
	}

	/**
	 * 整理 PayNow 送來的欄位
	 *
	 * @param array $post 已核對檢查碼的欄位。
	 */
	public static function read( array $post ): YSPaymentResult {
		$type   = str_pad( $post['PayType'] ?? '', 2, '0', STR_PAD_LEFT );
		$last4  = $post['pan_no4'] ?? ( $post['Pan_no4'] ?? '' );
		$result = YSPaymentResult::make(
			YSPaymentResult::PAID,
			array(
				'amount' => YSAmount::parse( $post['TotalPrice'] ?? '' ),
				'txn'    => preg_match( '/^\d{10,25}$/D', $post['BuysafeNo'] ?? '' ) ? $post['BuysafeNo'] : '',
				'card'   => array_filter(
					array(
						'last4'        => preg_match( '/^\d{4}$/D', $last4 ) ? $last4 : '',
						'installments' => (int) ( $post['installment'] ?? 0 ) > 1 ? (int) $post['installment'] : 0,
					)
				),
			)
		);

		if ( 'S' === $post['TranStatus'] ) {
			return $result;
		}

		// 先取號的付款方式，F 是「還沒繳費」，不是失敗。
		if ( in_array( $type, YSRedirectApi::OFFLINE, true ) ) {
			$result->state = YSPaymentResult::WAITING;
			$result->codes = self::codes( $type, $post, $result->txn );
			return $result;
		}

		$reason          = $post['ErrDesc'] ?? '';
		$result->state   = YSPaymentResult::FAILED;
		$result->message = '' !== $reason ? mb_substr( $reason, 0, 120 ) : __( 'PayNow 回報付款失敗', 'ys-paynow-payment' );
		return $result;
	}

	/**
	 * 繳費資訊
	 *
	 * @param string $type 付款方式代碼。
	 * @param array  $post 欄位。
	 * @param string $txn  交易編號。
	 */
	private static function codes( string $type, array $post, string $txn ): array {
		$due   = $post['DueDate'] ?? '';
		$codes = array(
			'due'         => YSDates::parse( $due ),
			'due_text'    => $due,
			'issued_text' => $post['NewDate'] ?? '',
		);

		if ( YSRedirectApi::ATM === $type ) {
			$codes += array(
				'type'   => 'atm',
				'bank'   => $post['BankCode'] ?? '',
				'number' => $post['ATMNo'] ?? '',
			);
		} elseif ( YSRedirectApi::BARCODE === $type ) {
			$codes += array(
				'type'   => 'barcode',
				'number' => $txn,
				'bars'   => array( $post['BarCode1'] ?? '', $post['BarCode2'] ?? '', $post['BarCode3'] ?? '' ),
			);
		} else {
			foreach ( array( 'ibon' => 'IBONNO', 'famiport' => 'FamiPortNo', 'icash' => 'icashpayno' ) as $name => $field ) {
				if ( ! empty( $post[ $field ] ) ) {
					$codes += array(
						'type'   => $name,
						'number' => $post[ $field ],
						'url'    => 'icash' === $name ? ( $post['icashpayurl'] ?? '' ) : '',
					);
					break;
				}
			}
		}

		return empty( $codes['number'] ) ? array() : $codes;
	}

	/**
	 * 找到這個單號的訂單
	 *
	 * 新外掛送出的付款一定有紀錄。舊外掛送出的沒有，單號就是訂單編號，在這裡補一筆紀錄。
	 *
	 * @param array $post 欄位。
	 * @return \WC_Order|false
	 */
	private static function find_order( array $post ) {
		$id    = ctype_digit( $post['Note1'] ?? '' ) ? (int) $post['Note1'] : 0;
		$order = $id ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$key     = $post['OrderNo'];
		$attempt = YSAttempts::get( $order, $key );
		if ( $attempt ) {
			return YSAttempts::REDIRECT === $attempt['route'] ? $order : false;
		}

		return (string) $order->get_order_number() === $key && YSRedirectGateway::knows( $order->get_payment_method() ) ? YSAttempts::adopt( $order ) : false;
	}

	/**
	 * 送來的是不是 PayNow 的主機
	 *
	 * 條碼與虛擬帳號的通知沒有帶 method，所以再看有沒有瀏覽器一定會帶的標頭。
	 *
	 * @param array $post 欄位。
	 */
	private static function is_server( array $post ): bool {
		if ( 'paynow_return' === ( $post['method'] ?? '' ) ) {
			return true;
		}
		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) ) : '';
		return empty( $_SERVER['HTTP_SEC_FETCH_MODE'] ) && false === strpos( $accept, 'text/html' );
	}

	/** 只取用得到的欄位 */
	private static function fields(): array {
		$fields = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- PayNow 送來的，以檢查碼核對。
		foreach ( self::FIELDS as $name ) {
			if ( isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) {
				// 說明文字有時會多編碼一次，先解開再清理。
				$fields[ $name ] = 'icashpayurl' === $name
					? esc_url_raw( wp_unslash( $_POST[ $name ] ), array( 'https' ) )
					: sanitize_text_field( urldecode( wp_unslash( $_POST[ $name ] ) ) );
			}
		}
		// phpcs:enable
		return $fields;
	}

	/**
	 * 不能處理：主機回 0，瀏覽器回商店並說明
	 *
	 * @param int $code 狀態碼。
	 */
	private static function refuse( int $code ) {
		if ( self::is_server( self::fields() ) ) {
			self::reply( $code, '0' );
		}
		wp_die(
			esc_html__( '目前無法確認這次的付款結果。如果你已經付款，不用再付一次，店家會向 PayNow 核對；有疑問請聯絡店家。', 'ys-paynow-payment' ),
			esc_html__( '付款結果確認中', 'ys-paynow-payment' ),
			array(
				'response'  => (int) $code,
				'link_url'  => esc_url( wc_get_page_permalink( 'shop' ) ),
				'link_text' => esc_html__( '回到商店', 'ys-paynow-payment' ),
			)
		);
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

	/**
	 * 回覆 PayNow 主機並結束
	 *
	 * @param int    $code 狀態碼。
	 * @param string $text 內容。
	 */
	private static function reply( int $code, string $text ) {
		status_header( $code );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $text );
		exit;
	}
}
