<?php
/**
 * 站內付的對外入口
 *
 * 付款頁用的 AJAX（準備、付款前檢查、確認結果、Apple Pay 兩步）、3D 驗證回跳、PayNow 通知。
 * 瀏覽器送來的結果一律不算數，都由主機向 PayNow 查。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSPayPage;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;
use yangsheep\paynow\payment\utils\YSSignals;

defined( 'ABSPATH' ) || exit;

final class YSOnsiteEndpoints {

	const WEBHOOK = 'ys_paynow_payment_webhook';
	const BACK    = 'ys_paynow_payment_return';

	/** Apple 規定的網域驗證檔位置 */
	const APPLE_FILE = '/.well-known/apple-developer-merchantid-domain-association';

	/**
	 * 掛上入口
	 */
	public static function init() {
		add_action( 'woocommerce_api_' . self::WEBHOOK, array( __CLASS__, 'webhook' ) );
		add_action( 'woocommerce_api_' . self::BACK, array( __CLASS__, 'back' ) );
		add_action( 'parse_request', array( __CLASS__, 'apple_file' ), 1 );

		foreach ( array( 'prepare', 'check', 'confirm', 'apple_session', 'apple_pay' ) as $step ) {
			add_action(
				'wc_ajax_ys_paynow_' . $step,
				function () use ( $step ) {
					self::ajax( $step );
				}
			);
		}
	}

	/** 給 PayNow 的通知網址 */
	public static function webhook_url(): string {
		return WC()->api_request_url( self::WEBHOOK );
	}

	/**
	 * 3D 驗證後的回跳網址；帶專用代碼，不帶訂單鑰匙
	 *
	 * @param string $key 付款單號。
	 */
	public static function back_url( string $key ): string {
		return add_query_arg(
			array(
				'pay'  => $key,
				'code' => self::back_code( $key ),
			),
			WC()->api_request_url( self::BACK )
		);
	}

	/*
	|----------------------------------------------------------------------
	| 付款頁
	|----------------------------------------------------------------------
	*/

	/**
	 * 執行其中一支並回 JSON
	 *
	 * @param string $step 哪一支。
	 */
	private static function ajax( string $step ) {
		try {
			$order  = self::requested_order();
			$answer = is_array( $order ) ? $order : self::$step( $order );
		} catch ( YSLockBusyException $e ) {
			$answer = self::wait();
		} catch ( \Throwable $e ) {
			YSLogger::warning( '付款頁發生錯誤', array( 'op' => $step, 'reason' => $e->getMessage() ) );
			$answer = self::error( __( '付款頁發生錯誤，請重新整理再試。', 'ys-paynow-payment' ) );
		}
		wp_send_json( $answer );
	}

	/**
	 * 取得並核對訂單；不合格時回傳錯誤內容
	 *
	 * 規則和 WooCommerce 結帳後的付款頁相同：以訂單鑰匙核對，不必登入（從 LINE Pay 跳回來時常常換了瀏覽器）。
	 * 存過的卡片只給登入的本人用，見 YSOnsiteGateway::open_payment()。
	 *
	 * @return \WC_Order|array
	 */
	private static function requested_order() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- 以訂單鑰匙核對；結帳時剛建立帳號的顧客，nonce 會失效。
		$id    = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key   = isset( $_POST['order_key'] ) && is_string( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
		$order = $id ? wc_get_order( $id ) : false;
		// phpcs:enable

		if ( ! $order instanceof \WC_Order || ! hash_equals( (string) $order->get_order_key(), $key ) || '' === $key ) {
			return self::error( __( '付款連結無效，請回到訂單重新付款。', 'ys-paynow-payment' ) );
		}
		return $order;
	}

	/**
	 * 準備付款：回傳刷卡元件需要的資料
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function prepare( $order ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 訂單鑰匙已核對。
		if ( ! empty( $_POST['again'] ) ) {
			YSPayPage::restart( $order->get_id() );
		}
		$state = YSRecheck::settle( $order->get_id() );
		$order = YSOrderLock::fresh( $order->get_id() );

		if ( 'done' === $state || YSPaymentApplier::is_paid( $order ) || $order->has_status( 'on-hold' ) ) {
			return self::go( $order->get_checkout_order_received_url() );
		}
		if ( 'clear' !== $state ) {
			return self::wait( 'open' === $state );
		}

		$gateway = self::gateway_of( $order );
		if ( ! $gateway || ! $order->needs_payment() ) {
			return self::error( __( '這張訂單目前不能付款，請聯絡店家。', 'ys-paynow-payment' ) );
		}

		$opened = $gateway->open_payment( $order );
		if ( is_wp_error( $opened ) ) {
			return self::error( $opened->get_error_message() );
		}

		return array(
			'ok'        => true,
			'attempt'   => $opened['key'],
			'secret'    => $opened['secret'],
			'publicKey' => YSOptions::public_key( $opened['env'] ),
			'env'       => $opened['env'],
			'methods'   => $gateway->api_methods(),
			/* translators: %s: amount */
			'total'     => sprintf( __( '應付金額 NT$%s', 'ys-paynow-payment' ), number_format( YSAmount::of_order( $order ) ) ),
			'button'    => $gateway->button_text(),
			'apple'     => YSOnsiteGateway::APPLE_PAY === $gateway->id ? array(
				'countryCode'          => 'TW',
				'currencyCode'         => 'TWD',
				'supportedNetworks'    => array( 'visa', 'masterCard', 'jcb' ),
				'merchantCapabilities' => array( 'supports3DS' ),
				'total'                => array(
					'label'  => $gateway->apple_name(),
					'amount' => (string) YSAmount::of_order( $order ),
				),
			) : null,
		);
	}

	/**
	 * 按下付款時、真的送出之前再確認一次；一個付款單號只能送出一次
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function check( $order ): array {
		$key   = self::requested_key();
		$since = time();
		$state = YSRecheck::settle( $order->get_id() );

		$state = 'clear' !== $state ? $state : YSOrderLock::run(
			$order->get_id(),
			function ( $order ) use ( $key, $since ) {
				if ( YSPaymentApplier::is_paid( $order ) ) {
					return 'done';
				}
				if ( YSAttempts::sent_since( $order, $since ) ) {
					return 'wait'; // 另一個分頁剛好也按下付款。
				}

				$attempt = YSAttempts::get( $order, $key );
				if ( ! $attempt || ! $order->needs_payment()
					|| YSAttempts::ONSITE !== $attempt['route']
					|| $attempt['gateway'] !== $order->get_payment_method()
					|| (int) $attempt['amount'] !== YSAmount::of_order( $order )
					|| YSAttempts::STATE_NEW !== $attempt['state'] ) {
					return 'reload';
				}

				YSAttempts::mark_sent( $order, $attempt );
				return YSOrderLock::save_sent( $order, YSOrderMeta::ATTEMPTS, $key ) ? 'ok' : 'reload';
			}
		);

		if ( 'done' === $state ) {
			return self::go( $order->get_checkout_order_received_url() );
		}
		if ( 'reload' === $state ) {
			return array(
				'reload'  => true,
				'message' => __( '付款資料已經更新，請確認金額後再付一次。', 'ys-paynow-payment' ),
			);
		}
		if ( 'ok' !== $state ) {
			return self::wait( 'open' === $state );
		}

		YSRecheck::start( $order->get_id(), $key );
		return array( 'ok' => true );
	}

	/**
	 * 刷卡元件有回應之後，由主機向 PayNow 確認
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function confirm( $order ): array {
		$attempt = YSAttempts::get( $order, self::requested_key() );
		if ( ! $attempt || YSAttempts::ONSITE !== $attempt['route'] ) {
			return self::error( __( '找不到這次付款，請重新整理再試。', 'ys-paynow-payment' ) );
		}

		// sure＝欄位沒填好或 PayNow 明確拒絕；maybe＝元件出錯（例如斷線），不確定有沒有送出。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 訂單鑰匙已核對。
		$ended   = isset( $_POST['ended'] ) && is_string( $_POST['ended'] ) ? sanitize_key( $_POST['ended'] ) : '';
		$outcome = YSRecheck::check( $order->get_id(), $attempt, 'browser' );
		if ( YSPaymentApplier::UNPAID === $outcome && 'maybe' === $ended && time() - (int) $attempt['sent'] < YSRecheck::START_SECONDS ) {
			return self::wait();
		}
		return self::answer_for( $order, $attempt, $outcome, '' !== $ended );
	}

	/**
	 * Apple Pay 第一步：商家驗證
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function apple_session( $order ): array {
		$gateway = self::gateway_of( $order );
		$attempt = YSAttempts::get( $order, self::requested_key() );
		$session = $attempt && $gateway && YSOnsiteGateway::APPLE_PAY === $gateway->id
			? ( new YSPaynowApi( $attempt['env'] ) )->apple_session( trim( (string) $gateway->get_option( 'merchant_identifier' ) ), $gateway->apple_name(), (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
			: array();
		return $session
			? array(
				'ok'      => true,
				'session' => $session,
			)
			: self::error( __( 'Apple Pay 目前無法使用，請改用其他付款方式。', 'ys-paynow-payment' ) );
	}

	/**
	 * Apple Pay 第二步：顧客確認之後，由主機送出扣款
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function apple_pay( $order ): array {
		$gateway = self::gateway_of( $order );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 訂單鑰匙已核對。
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? (string) base64_decode( wp_unslash( $_POST['token'] ), true ) : '';
		if ( ! $gateway || YSOnsiteGateway::APPLE_PAY !== $gateway->id || strlen( $token ) > 20000 || ! is_array( json_decode( $token, true ) ) ) {
			return self::error( __( 'Apple Pay 的付款資料不完整，請再試一次。', 'ys-paynow-payment' ) );
		}

		$ready = self::check( $order );
		if ( empty( $ready['ok'] ) ) {
			return $ready;
		}

		$attempt = YSAttempts::get( YSOrderLock::fresh( $order->get_id() ), self::requested_key() );
		$intent  = ( new YSPaynowApi( $attempt['env'] ) )->get_intent( $attempt['intent'] );
		$secret  = $intent['result']['secret'] ?? '';
		if ( ! is_string( $secret ) || '' === $secret ) {
			YSPaymentApplier::reopen( $order->get_id(), $attempt['key'] );
			return self::error( __( '連不到 PayNow，沒有扣款，請再試一次。', 'ys-paynow-payment' ) );
		}

		$done = YSServerCharge::run(
			$order->get_id(),
			$attempt,
			$secret,
			'ApplePay',
			array(
				'applePayPayload' => array(
					'merchantIdentifier' => trim( (string) $gateway->get_option( 'merchant_identifier' ) ),
					'paymentToken'       => $token,
				),
			),
			'apple_pay'
		);
		return self::answer_for( $order, $attempt, $done['outcome'], true );
	}

	/**
	 * 把付款結果換成給付款頁的回答
	 *
	 * @param \WC_Order $order   訂單。
	 * @param array     $attempt 這一次付款。
	 * @param string    $outcome 結果。
	 * @param bool      $ended   付款表單已經結束，沒有還在進行的付款。
	 */
	private static function answer_for( $order, array $attempt, string $outcome, bool $ended ): array {
		if ( self::is_done( $outcome ) ) {
			return self::go( $order->get_checkout_order_received_url() );
		}
		if ( YSPaymentApplier::FAILED === $outcome || YSPaymentApplier::EXPIRED === $outcome ) {
			return array(
				'reload'  => true,
				'message' => self::failed_text( $attempt['gateway'] ),
			);
		}
		if ( YSPaymentApplier::UNPAID === $outcome ) {
			if ( $ended ) {
				YSPaymentApplier::reopen( $order->get_id(), $attempt['key'] );
			}
			return array( 'unpaid' => true );
		}
		return self::wait();
	}

	/*
	|----------------------------------------------------------------------
	| PayNow 送回來的
	|----------------------------------------------------------------------
	*/

	/**
	 * 3D 驗證後，顧客的瀏覽器回到這裡
	 */
	public static function back() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 以專用代碼核對。
		$key  = isset( $_GET['pay'] ) && is_string( $_GET['pay'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $_GET['pay'] ) : '';
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? preg_replace( '/[^a-f0-9]/', '', $_GET['code'] ) : '';
		// phpcs:enable

		$order   = hash_equals( self::back_code( $key ), $code ) ? self::order_of( $key ) : false;
		$attempt = $order ? YSAttempts::get( $order, $key ) : null;
		if ( ! $attempt ) {
			self::leave( wc_get_page_permalink( 'shop' ) );
		}

		try {
			$outcome = YSRecheck::check( $order->get_id(), $attempt, 'return' );
		} catch ( YSLockBusyException $e ) {
			$outcome = YSPaymentApplier::PROCESSING;
		}

		// 還沒有結果時回付款頁，那一頁會繼續等，也可以再付一次。
		self::leave( self::is_done( $outcome ) ? $order->get_checkout_order_received_url() : $order->get_checkout_payment_url( true ) );
	}

	/**
	 * PayNow 主機送來的通知
	 */
	public static function webhook() {
		$raw = (string) file_get_contents( 'php://input', false, null, 0, 65536 );
		$sig = isset( $_SERVER['HTTP_X_PAYMENT_CENTER_HMAC_SHA256'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PAYMENT_CENTER_HMAC_SHA256'] ) ) : '';

		list( $code, $text ) = self::handle( $raw, $sig );
		self::reply( $code, $text );
	}

	/**
	 * 核對並處理一則通知；內容只用來找到是哪一筆付款，結果一律向 PayNow 查
	 *
	 * @param string $raw 原文。
	 * @param string $sig 簽章。
	 * @return array{0:int,1:string} 狀態碼、內容。
	 */
	public static function handle( string $raw, string $sig ): array {
		if ( '' === $raw || ! self::is_signed( $raw, $sig ) ) {
			YSLogger::warning( 'PayNow 通知的簽章不符，沒有處理' );
			if ( '' !== $sig ) {
				YSSignals::saw( YSSignals::REFUSED, YSAttempts::ONSITE );
			}
			return array( 401, 'invalid signature' );
		}
		YSSignals::saw( YSSignals::NOTICE, YSAttempts::ONSITE );

		$data    = json_decode( $raw, true );
		$data    = is_array( $data ) ? array_change_key_case( $data, CASE_LOWER ) : array();
		$key     = isset( $data['paymentno'] ) && is_string( $data['paymentno'] ) ? $data['paymentno'] : '';
		$intent  = isset( $data['paymentintentid'] ) && is_string( $data['paymentintentid'] ) ? $data['paymentintentid'] : '';
		$order   = self::order_of( $key );
		$attempt = $order ? YSAttempts::get( $order, $key ) : null;

		// 簽章要是這筆付款那個環境的私鑰簽的：測試私鑰常常會給別人用，不能拿來通知正式的訂單。
		if ( ! $attempt || $attempt['intent'] !== $intent || ! self::is_signed( $raw, $sig, $attempt['env'] ) ) {
			YSLogger::warning( 'PayNow 通知找不到對應的訂單', array( 'attempt' => $key, 'intent' => $intent ) );
			return array( 404, 'unknown payment' );
		}

		try {
			$outcome = YSRecheck::check( $order->get_id(), $attempt, 'webhook' );
		} catch ( YSLockBusyException $e ) {
			$outcome = YSPaymentApplier::UNKNOWN;
		}

		// 通知說成功，這一筆卻還沒有記成已付款：自己接著查，也請 PayNow 再送一次。
		if ( isset( $data['status'] ) && is_string( $data['status'] ) && 'success' === strtolower( $data['status'] ) ) {
			$saved = YSOrderLock::fresh( $order->get_id() );
			$saved = $saved ? YSAttempts::get( $saved, $key ) : null;
			if ( ! $saved || YSAttempts::STATE_PAID !== $saved['state'] ) {
				YSRecheck::claim( $order->get_id(), $key );
				$outcome = YSPaymentApplier::UNKNOWN;
			}
		}
		return YSPaymentApplier::UNKNOWN === $outcome ? array( 503, 'try again' ) : array( 200, 'OK' );
	}

	/**
	 * Apple 來拿網域驗證檔
	 */
	public static function apple_file() {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		if ( ! in_array( $path, array( self::APPLE_FILE, self::APPLE_FILE . '.txt' ), true ) ) {
			return;
		}
		$settings = get_option( 'woocommerce_' . YSOnsiteGateway::APPLE_PAY . '_settings' );
		$text     = is_array( $settings ) ? trim( (string) ( $settings['domain_file'] ?? '' ) ) : '';
		if ( '' !== $text ) {
			self::reply( 200, $text );
		}
	}

	/**
	 * 核對通知的簽章
	 *
	 * @param string $raw 原文。
	 * @param string $sig 簽章。
	 * @param string $env 要是哪個環境的私鑰簽的；空白時正式與測試都試。
	 */
	public static function is_signed( string $raw, string $sig, string $env = '' ): bool {
		$sig = strtolower( trim( $sig ) );
		foreach ( '' !== $env ? array( $env ) : array( YSOptions::PRODUCTION, YSOptions::SANDBOX ) as $one ) {
			$key = YSOptions::private_key( $one );
			if ( '' !== $key && hash_equals( hash_hmac( 'sha256', $raw, $key ), $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/*
	|----------------------------------------------------------------------
	| 共用
	|----------------------------------------------------------------------
	*/

	/**
	 * 給顧客看的失敗說明
	 *
	 * @param string $gateway 付款方式代號。
	 */
	public static function failed_text( string $gateway = '' ): string {
		return in_array( $gateway, array( YSOnsiteGateway::CREDIT, YSOnsiteGateway::INSTALLMENT, YSOnsiteGateway::SUBSCRIPTION ), true )
			? __( '付款沒有成功，沒有扣款。請確認卡片資料，或換一張卡再試。', 'ys-paynow-payment' )
			: __( '付款沒有成功，沒有扣款。請再試一次，或改用其他付款方式。', 'ys-paynow-payment' );
	}

	/**
	 * 這個結果之後是否該到感謝頁
	 *
	 * @param string $outcome 結果。
	 */
	private static function is_done( string $outcome ): bool {
		return YSPaymentApplier::WAITING === $outcome || in_array( $outcome, YSPaymentApplier::MONEY_IN, true );
	}

	/**
	 * 由付款單號找訂單
	 *
	 * @param string $key 付款單號。
	 * @return \WC_Order|false
	 */
	private static function order_of( string $key ) {
		if ( ! preg_match( '/^YP(\d{1,18})T[A-F0-9]{12}$/D', $key, $match ) ) {
			return false;
		}
		$order = wc_get_order( (int) $match[1] );
		return $order instanceof \WC_Order ? $order : false;
	}

	/**
	 * 訂單使用的站內付付款方式
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function gateway_of( $order ): ?YSOnsiteGateway {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ $order->get_payment_method() ] ?? null;
		return $gateway instanceof YSOnsiteGateway ? $gateway : null;
	}

	/** 瀏覽器送來的付款單號 */
	private static function requested_key(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 訂單鑰匙已核對。
		return isset( $_POST['attempt'] ) && is_string( $_POST['attempt'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $_POST['attempt'] ) : '';
	}

	/**
	 * 回跳網址的專用代碼
	 *
	 * @param string $key 付款單號。
	 */
	private static function back_code( string $key ): string {
		return substr( hash_hmac( 'sha256', 'ys_paynow_payment_return|' . $key, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * 前往網址
	 *
	 * @param string $url 網址。
	 */
	private static function go( string $url ): array {
		return array( 'redirect' => $url );
	}

	/**
	 * 請瀏覽器等一下再問
	 *
	 * @param bool $can_restart 顧客可不可以說前一次沒有做完，要重新付款。
	 */
	private static function wait( bool $can_restart = false ): array {
		return array(
			'wait'    => true,
			'again'   => $can_restart,
			'message' => __( '正在向 PayNow 確認付款結果，請不要關閉頁面，也不要重複付款。', 'ys-paynow-payment' ),
		);
	}

	/**
	 * 錯誤
	 *
	 * @param string $message 說明。
	 */
	private static function error( string $message ): array {
		return array( 'error' => $message );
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
	 * 回覆 PayNow 並結束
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
