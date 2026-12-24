<?php
/**
 * PayNow 舊版介面：跳轉付款頁、檢查碼、交易狀態查詢、退款
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSRedirectApi {

	const HOSTS = array(
		YSOptions::PRODUCTION => 'https://www.paynow.com.tw',
		YSOptions::SANDBOX    => 'https://test.paynow.com.tw',
	);

	/** 付款方式代碼 */
	const CREDIT      = '01';
	const WEB_ATM     = '02';
	const ATM         = '03';
	const STORE_CODE  = '05';
	const UNION       = '09';
	const BARCODE     = '10';
	const INSTALLMENT = '11';

	/** 先取號、之後才繳費的付款方式 */
	const OFFLINE = array( self::ATM, self::STORE_CODE, self::BARCODE );

	/**
	 * 付款頁網址
	 *
	 * @param string $env 環境。
	 */
	public static function pay_url( $env ): string {
		return self::host( $env ) . '/service/etopm.aspx';
	}

	/**
	 * 超商條碼頁網址
	 *
	 * @param string $env 環境。
	 * @param string $txn PayNow 交易編號。
	 */
	public static function barcode_url( $env, $txn ): string {
		return self::host( $env ) . '/service/return_BarCode.aspx?BNO=' . rawurlencode( $txn );
	}

	/**
	 * 送出付款的檢查碼
	 *
	 * @param string $order_no 單號。
	 * @param int    $amount   金額。
	 */
	public static function request_code( string $order_no, int $amount ): string {
		return strtoupper( sha1( YSOptions::web_no() . $order_no . $amount . YSOptions::trans_password() ) );
	}

	/**
	 * 核對回傳的檢查碼
	 *
	 * 取號時（還沒繳費）的檢查碼不含結果，而且會經過顧客的瀏覽器，
	 * 所以「成功」只接受含結果的那一種。
	 *
	 * @param array  $post     PayNow 送來的欄位。
	 * @param string $web_no   商家代號。
	 * @param string $password 交易密碼。
	 */
	public static function verify( array $post, string $web_no, string $password ): bool {
		$code  = strtolower( $post['PassCode'] ?? '' );
		$state = $post['TranStatus'] ?? '';
		if ( 40 !== strlen( $code ) || '' === $web_no || '' === $password || ! in_array( $state, array( 'S', 'F' ), true ) ) {
			return false;
		}

		$base = $web_no . ( $post['OrderNo'] ?? '' ) . ( $post['TotalPrice'] ?? '' ) . $password;

		if ( hash_equals( sha1( $base . $state ), $code ) ) {
			return true;
		}
		return 'F' === $state && hash_equals( sha1( $base ), $code );
	}

	/**
	 * 這個商家能不能用背景 API（查詢、退款）
	 *
	 * 檢核碼要由商家代號取 9 位數字：統編或身分證字號都可以，其他格式官方沒有定義。
	 */
	public static function can_query(): bool {
		return YSOptions::redirect_ready() && preg_match( '/^(?:\d{8,9}|[A-Z]\d{9})$/D', YSOptions::web_no() );
	}

	/**
	 * 向 PayNow 查一個單號的交易狀態
	 *
	 * @param string $order_no 單號。
	 * @param string $env      環境。
	 */
	public static function query( string $order_no, $env ): YSPaymentResult {
		if ( ! self::can_query() ) {
			return YSPaymentResult::make(
				YSPaymentResult::UNKNOWN,
				array( 'message' => __( '這個商家代號不能使用 PayNow 的狀態查詢。', 'ys-paynow-payment' ) )
			);
		}

		$text   = self::ask( $order_no, $env );
		$result = '' === $text
			? YSPaymentResult::make( YSPaymentResult::UNKNOWN, array( 'message' => __( 'PayNow 沒有回應查詢。', 'ys-paynow-payment' ) ) )
			: self::parse_answer( $text );

		YSLogger::info(
			'PayNow 狀態查詢',
			array(
				'attempt' => $order_no,
				'env'     => $env,
				'state'   => $result->state,
				'txn'     => $result->txn,
				'reason'  => $result->message,
			)
		);
		return $result;
	}

	/**
	 * 查退款進度
	 *
	 * 官方的退貨狀態：0 買家申請、1 買賣家確認、2 銀行退款、3 賣家申請。
	 *
	 * @param string $order_no 單號。
	 * @param string $env      環境。
	 * @return string done＝銀行已退款；processing＝退款處理中；none＝沒有看到退款。
	 */
	public static function refund_state( string $order_no, $env ): string {
		$text = self::can_query() ? self::ask( $order_no, $env ) : '';
		if ( ! preg_match( '/^3,(\d)/', $text, $match ) ) {
			return 'none';
		}
		return '2' === $match[1] ? 'done' : 'processing';
	}

	/**
	 * 退款（官方退款文件 V1.6）；回傳的結構和 YSPaynowApi 相同
	 *
	 * @param array  $attempt 要退的那一次付款。
	 * @param int    $amount  金額。
	 * @param string $reason  原因（最多 20 字）。
	 */
	public static function refund( array $attempt, int $amount, string $reason ): array {
		$account = YSOptions::web_no();
		$text    = ! self::can_query() ? null : self::call(
			$attempt['env'],
			'R_gp',
			array(
				'mem_type'        => '2', // 賣家發起。
				'buysafeno'       => $attempt['txn'],
				'mem_cid'         => $account,
				'passcode'        => strtoupper( sha1( $account . $attempt['key'] . $amount . YSOptions::trans_password() ) ),
				'mem_bankaccno'   => '',
				'accountbankno'   => '',
				'mem_bankaccount' => '',
				'refundvalue'     => mb_substr( $reason, 0, 20 ),
				'refundmode'      => '1', // 發起退款。
				'buyerid'         => '',
				'buyername'       => '',
				'buyeremail'      => '',
				'refundprice'     => (string) $amount,
			),
			45
		);
		$answer  = self::parse_refund( $text );

		YSLogger::{ 'unknown' === $answer['outcome'] ? 'warning' : 'info' }(
			'PayNow 退款',
			array(
				'attempt' => $attempt['key'],
				'env'     => $attempt['env'],
				'txn'     => $attempt['txn'],
				'amount'  => $amount,
				'outcome' => $answer['outcome'],
				'reason'  => $answer['message'],
			)
		);
		return $answer;
	}

	/**
	 * 解讀退款回應：S_說明,檢查碼 或 F_錯誤訊息
	 *
	 * @param string|null $text 回應；null 是還沒送出就失敗。
	 */
	public static function parse_refund( ?string $text ): array {
		$outcome = 'unknown';
		$message = '';
		if ( null === $text ) {
			$outcome = 'rejected';
			$message = __( '連不到 PayNow，退款沒有送出，請稍後再試。', 'ys-paynow-payment' );
		} elseif ( preg_match( '/^([SF])_(.*)$/s', $text, $match ) ) {
			$outcome = 'S' === $match[1] ? 'ok' : 'rejected';
			// 成功時最後面接著檢查碼，不留。
			$words   = 'S' === $match[1] ? preg_replace( '/,[^,]*$/', '', $match[2] ) : $match[2];
			$message = mb_substr( sanitize_text_field( $words ), 0, 120 );
		}
		return array(
			'outcome' => $outcome,
			'http'    => 0,
			'message' => $message,
			'result'  => 'ok' === $outcome ? array( 'status' => 'processing', 'rejectReason' => $message ) : array(),
		);
	}

	/**
	 * 解讀查詢結果
	 *
	 *   1,交易編號_末四碼_分期     成功一筆
	 *   02,…,…                    成功好幾筆
	 *   2,交易編號_末四碼_錯誤碼   失敗，或還沒完成
	 *   3,狀態                    退貨
	 *   4                         沒有這筆交易
	 *
	 * @param string $answer PayNow 的回應。
	 */
	public static function parse_answer( string $answer ): YSPaymentResult {
		$unknown = YSPaymentResult::make( YSPaymentResult::UNKNOWN, array( 'message' => __( '看不懂 PayNow 的查詢結果。', 'ys-paynow-payment' ) ) );

		if ( ! preg_match( '/^(\d{1,2})(?:,([0-9A-Za-z_,]*))?$/D', trim( $answer ), $match ) ) {
			return $unknown;
		}

		$head   = $match[1];
		$groups = array_values( array_filter( explode( ',', $match[2] ?? '' ), 'strlen' ) );
		$last   = $groups ? self::parse_group( $groups[0] ) : array();

		if ( '1' === $head || 2 === strlen( $head ) ) {
			if ( ! $last ) {
				return $unknown;
			}
			return YSPaymentResult::make(
				YSPaymentResult::PAID,
				array(
					'txn'       => $last['txn'],
					'card'      => 4 === strlen( $last['number'] ) ? array_filter(
						array(
							'last4'        => $last['number'],
							'installments' => (int) $last['code'] > 1 ? (int) $last['code'] : 0,
						)
					) : array(),
					'count'     => max( 1, (int) $head ),
					'confirmed' => true,
				)
			);
		}

		if ( '2' === $head ) {
			$last = $groups ? self::parse_group( end( $groups ) ) : array();
			$code = $last['code'] ?? '';
			return YSPaymentResult::make(
				'' === $code ? YSPaymentResult::UNPAID : YSPaymentResult::FAILED,
				array(
					'txn'       => $last['txn'] ?? '',
					/* translators: %s: bank response code */
					'message'   => '' === $code ? __( 'PayNow 顯示交易沒有完成', 'ys-paynow-payment' ) : sprintf( __( '銀行沒有核准（代碼 %s）', 'ys-paynow-payment' ), $code ),
					'confirmed' => true,
				)
			);
		}

		if ( '3' === $head ) {
			return YSPaymentResult::make(
				YSPaymentResult::FAILED,
				array(
					'message'   => __( 'PayNow 顯示這筆交易已退貨', 'ys-paynow-payment' ),
					'confirmed' => true,
				)
			);
		}

		if ( '4' === $head ) {
			return YSPaymentResult::make(
				YSPaymentResult::UNPAID,
				array(
					'message'   => __( 'PayNow 沒有這筆交易', 'ys-paynow-payment' ),
					'confirmed' => true,
				)
			);
		}

		return $unknown;
	}

	/**
	 * 拆開一組交易；官方範例有一種少了第一個底線
	 *
	 * @param string $group 一組。
	 */
	private static function parse_group( string $group ): array {
		if ( ! preg_match( '/^(\d{19})_?([0-9A-Za-z]*)(?:_([0-9A-Za-z]*))?$/D', $group, $match ) ) {
			return array();
		}
		return array(
			'txn'    => $match[1],
			'number' => $match[2],
			'code'   => $match[3] ?? '',
		);
	}

	/**
	 * 送出狀態查詢，回傳原文；問不到回空字串
	 *
	 * @param string $order_no 單號。
	 * @param string $env      環境。
	 */
	private static function ask( string $order_no, $env ): string {
		$account = YSOptions::web_no();
		return (string) self::call(
			$env,
			'PQS_gp',
			array(
				'mem_cid'  => $account,
				'OrderNO'  => $order_no,
				'passcode' => strtoupper( sha1( '2822' . $account . $order_no . YSOptions::trans_password() . '9955' ) ),
			)
		);
	}

	/**
	 * 呼叫背景 API：取檢查碼（GP）→ 取金鑰（GK）→ 送出加密的內容
	 *
	 * @param string $env     環境。
	 * @param string $op      服務代號。
	 * @param array  $data    內容。
	 * @param int    $timeout 秒。
	 * @return string|null 回應；空字串是送出後沒有回應，null 是還沒送出就失敗。
	 */
	private static function call( $env, string $op, array $data, int $timeout = 12 ): ?string {
		$account = YSOptions::web_no();
		$time    = YSRedirectCrypto::time_string( time() );

		$first  = self::handshake(
			$env,
			'GP',
			array(
				'mem_cid'  => $account,
				'PassCode' => YSRedirectCrypto::gp_code( $account, $time ),
				'TimeStr'  => $time,
			)
		);
		$number = (string) ( $first['CheckNum'] ?? '' );
		$second = '' === $number ? array() : self::handshake(
			$env,
			'GK',
			array(
				'mem_cid'  => $account,
				'PassCode' => YSRedirectCrypto::gk_code( $account, $time, $number ),
				'TimeStr'  => $time,
				'CheckNum' => $number,
			)
		);
		$key    = (string) ( $second['EncryptionKey'] ?? '' );
		$iv     = (string) ( $second['EncryptionIV'] ?? '' );
		if ( 32 !== strlen( $key ) || 16 !== strlen( $iv ) ) {
			return null;
		}

		$cipher = YSRedirectCrypto::encrypt( (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), $key, $iv );
		$half   = intdiv( strlen( $cipher ), 2 );
		$answer = self::post(
			$env,
			array(
				'OP'       => $op,
				'JStr1'    => substr( $cipher, 0, $half ),
				'JStr2'    => substr( $cipher, $half ),
				'mem_cid'  => $account,
				'TimeStr'  => $time,
				'CheckNum' => $number,
			),
			$timeout
		);
		return trim( urldecode( $answer ) );
	}

	/**
	 * 交換鑰匙的其中一步
	 *
	 * @param string $env  環境。
	 * @param string $op   GP 或 GK。
	 * @param array  $data 內容。
	 */
	private static function handshake( $env, string $op, array $data ): array {
		$answer = self::post(
			$env,
			array(
				'OP'   => $op,
				'JStr' => YSRedirectCrypto::encrypt( (string) wp_json_encode( $data ), YSRedirectCrypto::OPEN_KEY, YSRedirectCrypto::OPEN_IV ),
			),
			12
		);
		$plain = json_decode( YSRedirectCrypto::decrypt( $answer, YSRedirectCrypto::OPEN_KEY, YSRedirectCrypto::OPEN_IV ), true );
		return is_array( $plain ) ? $plain : array();
	}

	/**
	 * 送出表單，回傳原始內容；失敗回空字串
	 *
	 * @param string $env     環境。
	 * @param array  $body    欄位。
	 * @param int    $timeout 秒。
	 */
	private static function post( $env, array $body, int $timeout ): string {
		$response = wp_remote_post(
			self::host( $env ) . '/service/PayNowAPI_JS.aspx',
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'user-agent'  => 'YS-PayNow-Payment/' . YS_PAYNOW_PAYMENT_VERSION,
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		return trim( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * 主機網址
	 *
	 * @param string $env 環境。
	 */
	private static function host( $env ): string {
		return self::HOSTS[ $env ] ?? self::HOSTS[ YSOptions::PRODUCTION ];
	}
}
