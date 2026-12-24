<?php
/**
 * PayNow 新版 API（站內付）
 *
 * 每個方法都回同一種結構：
 *   outcome  ok＝成功；rejected＝PayNow 明確拒絕，沒有動作；unknown＝問不到或看不懂，可能已經處理。
 *   http     狀態碼
 *   message  PayNow 的說明
 *   result   回應內容
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSPaynowApi {

	const HOSTS = array(
		YSOptions::PRODUCTION => 'https://api.paynow.com.tw',
		YSOptions::SANDBOX    => 'https://sandboxapi.paynow.com.tw',
	);

	const SDK_URL = 'https://js.paynow.com.tw/sdk/v2/index.js';

	/** @var string */
	private $env;

	/** @var string */
	private $key;

	/**
	 * 建構函式
	 *
	 * @param string $env 環境；空白為目前環境。
	 * @param string $key 私鑰；空白為設定裡的。
	 */
	public function __construct( $env = '', string $key = '' ) {
		$this->env = isset( self::HOSTS[ $env ] ) ? $env : YSOptions::onsite_env();
		$this->key = '' !== $key ? $key : YSOptions::private_key( $this->env );
	}

	/**
	 * 建立付款
	 *
	 * @param array $body 內容。
	 */
	public function create_intent( array $body ): array {
		return $this->request( 'create_intent', 'POST', '/api/v1/payment-intents', $body );
	}

	/**
	 * 查詢付款
	 *
	 * @param string $intent 付款編號。
	 */
	public function get_intent( $intent ): array {
		return $this->request( 'get_intent', 'GET', '/api/v1/payment-intents/' . self::id( $intent ) );
	}

	/**
	 * 由主機扣款（訂閱續扣、Apple Pay 用；要請 PayNow 開通）
	 *
	 * @param string $intent 付款編號。
	 * @param array  $body   內容。
	 */
	public function charge_intent( $intent, array $body ): array {
		return $this->request( 'charge_intent', 'POST', '/api/v1/payment-intents/' . self::id( $intent ) . '/checkout', $body, 45 );
	}

	/**
	 * 退款
	 *
	 * @param string $intent 付款編號。
	 * @param array  $body   內容。
	 */
	public function refund_intent( $intent, array $body ): array {
		return $this->request( 'refund_intent', 'POST', '/api/v1/payment-intents/' . self::id( $intent ) . '/refunds', $body, 45 );
	}

	/**
	 * 查詢退款
	 *
	 * @param string $refund 退款編號（rf_…）。
	 */
	public function get_refund( $refund ): array {
		return $this->request( 'get_refund', 'GET', '/api/v1/refunds/' . self::id( $refund ) );
	}

	/**
	 * 退款列表
	 *
	 * @param int $page  第幾頁。
	 * @param int $limit 每頁幾筆。
	 */
	public function list_refunds( int $page, int $limit ): array {
		return $this->request( 'list_refunds', 'GET', '/api/v1/refunds?Page=' . $page . '&Limit=' . $limit );
	}

	/**
	 * 建立顧客
	 *
	 * @param array $body 內容。
	 */
	public function create_customer( array $body ): array {
		return $this->request( 'create_customer', 'POST', '/api/v1/customers', $body );
	}

	/**
	 * 顧客存過的卡
	 *
	 * @param string $customer 顧客編號。
	 */
	public function card_tokens( $customer ): array {
		return $this->request( 'card_tokens', 'GET', '/api/v1/customers/' . self::id( $customer ) . '/card-tokens' );
	}

	/**
	 * Apple Pay 商家驗證；失敗回空陣列
	 *
	 * 用 v2，不必把瀏覽器給的網址轉送出去。官方沒有寫回應格式，所以只找 Apple 一定會給的欄位。
	 *
	 * @param string $merchant Apple Merchant ID。
	 * @param string $name     顯示的店名。
	 * @param string $domain   付款頁的網域。
	 */
	public function apple_session( string $merchant, string $name, string $domain ): array {
		$result = $this->request(
			'apple_session',
			'POST',
			'/api/v2/apple-pay-session',
			array(
				'merchant_identifier' => $merchant,
				'display_name'        => $name,
				'initiative'          => 'web',
				'initiative_context'  => $domain,
			)
		)['result'];

		foreach ( array_merge( array( $result ), array_values( $result ) ) as $part ) {
			$part = is_string( $part ) ? json_decode( $part, true ) : $part;
			if ( is_array( $part ) && ! empty( $part['merchantSessionIdentifier'] ) ) {
				return $part;
			}
		}
		return array();
	}

	/**
	 * 送出請求
	 *
	 * @param string     $op      動作名稱（寫紀錄用）。
	 * @param string     $method  GET 或 POST。
	 * @param string     $path    路徑。
	 * @param array|null $body    內容。
	 * @param int        $timeout 秒。
	 */
	private function request( string $op, string $method, string $path, ?array $body = null, int $timeout = 20 ): array {
		if ( '' === $this->key ) {
			return self::answer( 'rejected', 0, __( '尚未填寫 PayNow 私鑰。', 'ys-paynow-payment' ) );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'YS-PayNow-Payment/' . YS_PAYNOW_PAYMENT_VERSION,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		$started  = microtime( true );
		$response = wp_remote_request( self::HOSTS[ $this->env ] . $path, $args );
		$answer   = self::interpret( $response );

		YSLogger::{ 'unknown' === $answer['outcome'] ? 'warning' : 'info' }(
			'PayNow API',
			array(
				'op'         => $op,
				'env'        => $this->env,
				'http'       => $answer['http'],
				'outcome'    => $answer['outcome'],
				'reason'     => 'ok' === $answer['outcome'] ? '' : $answer['message'],
				'request_id' => $answer['request_id'],
				'ms'         => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);

		return $answer;
	}

	/**
	 * 解讀回應
	 *
	 * @param array|\WP_Error $response WordPress 的回應。
	 */
	public static function interpret( $response ): array {
		if ( is_wp_error( $response ) ) {
			return self::answer( 'unknown', 0, __( '連不到 PayNow，或 PayNow 沒有在時間內回應。', 'ys-paynow-payment' ) );
		}

		$http = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		$text = isset( $data['message'] ) && is_scalar( $data['message'] ) ? (string) $data['message'] : '';
		$id   = isset( $data['requestId'] ) && is_scalar( $data['requestId'] ) ? (string) $data['requestId'] : '';

		// 內容裡的 status 比 HTTP 狀態碼更準：HTTP 200 也可能包著 400。
		$code = $http;
		if ( $http >= 200 && $http < 300 && isset( $data['status'] ) && is_numeric( $data['status'] ) ) {
			$code = (int) $data['status'];
		}

		// Apple Pay 商家驗證的內容可能沒有包在 result 裡，或是一段 JSON 文字。
		$result = isset( $data['merchantSessionIdentifier'] ) ? $data : ( $data['result'] ?? null );
		$result = is_string( $result ) ? json_decode( $result, true ) : $result;
		if ( $code >= 200 && $code < 300 && is_array( $result ) ) {
			return self::answer( 'ok', $code, $text, $result, $id );
		}

		// 4xx 是 PayNow 明確不收；408、409 例外，可能前一個請求還在處理。
		if ( $code >= 400 && $code < 500 && ! in_array( $code, array( 408, 409 ), true ) ) {
			if ( 401 === $code || 403 === $code ) {
				$text = __( 'PayNow 不接受這把私鑰，或這個功能還沒有開通。', 'ys-paynow-payment' );
			} elseif ( isset( $result['rejectReason'] ) && is_string( $result['rejectReason'] ) ) {
				$text = trim( $text . ' ' . $result['rejectReason'] );
			}
			return self::answer( 'rejected', $code, $text, array(), $id );
		}

		return self::answer( 'unknown', $code, $text, array(), $id );
	}

	/**
	 * 組成固定的回傳結構
	 *
	 * @param string $outcome    結果。
	 * @param int    $http       狀態碼。
	 * @param string $message    說明。
	 * @param array  $result     內容。
	 * @param string $request_id PayNow 請求編號。
	 */
	private static function answer( string $outcome, int $http, string $message, array $result = array(), string $request_id = '' ): array {
		return compact( 'outcome', 'http', 'message', 'result', 'request_id' );
	}

	/**
	 * 放進網址的編號只留安全的字
	 *
	 * @param mixed $id 編號。
	 */
	private static function id( $id ): string {
		return rawurlencode( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id ) );
	}
}
