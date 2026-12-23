<?php
/**
 * 把 PayNow 新版 API 的付款內容整理成 YSPaymentResult
 *
 * 官方有兩層狀態：付款意圖（draft、pending_review、processing、success、canceled、failed）
 * 和裡面的付款（Draft、Success、Failed、Pending、Processing、Expired）。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSDates;

defined( 'ABSPATH' ) || exit;

final class YSIntentReader {

	/**
	 * 查詢並整理
	 *
	 * @param string $intent 付款編號。
	 * @param string $env    環境。
	 */
	public static function query( $intent, $env ): YSPaymentResult {
		$answer = ( new YSPaynowApi( $env ) )->get_intent( $intent );

		if ( 'ok' !== $answer['outcome'] || (string) ( $answer['result']['id'] ?? '' ) !== (string) $intent ) {
			return YSPaymentResult::make( YSPaymentResult::UNKNOWN, array( 'message' => $answer['message'] ) );
		}

		return self::read( $answer['result'] );
	}

	/**
	 * 整理一筆付款
	 *
	 * @param array $intent PayNow 回傳的付款內容。
	 */
	public static function read( array $intent ): YSPaymentResult {
		$payment = isset( $intent['payment'] ) && is_array( $intent['payment'] ) ? $intent['payment'] : array();
		$card    = self::meta( $payment['meta'] ?? null );
		$meta    = $card + self::meta( $intent['meta'] ?? null );
		$outer   = strtolower( self::text( $intent['status'] ?? '' ) );
		$inner   = strtolower( self::text( $payment['status'] ?? '' ) );
		$codes   = self::codes( $meta );
		$paid    = YSAmount::parse( $payment['amount'] ?? null );

		$result            = new YSPaymentResult();
		$result->confirmed = true;
		$result->amount    = $paid ? $paid : YSAmount::parse( $intent['amount'] ?? null );
		$result->currency  = strtoupper( self::text( $payment['currency'] ?? '' ) );
		$result->currency  = '' !== $result->currency ? $result->currency : strtoupper( self::text( $intent['currency'] ?? '' ) );
		$result->txn       = self::text( $payment['transactionNo'] ?? '' );
		$result->codes     = $codes;
		$result->token     = self::text( $card['cardtoken'] ?? '' );
		$result->customer  = self::text( $intent['customer']['uuid'] ?? '' );
		$result->card      = array_filter(
			array(
				'last4'        => self::text( $card['lastfourdigitsofcard'] ?? '' ),
				'brand'        => self::text( $card['cardtype'] ?? '' ),
				'approval'     => self::text( $card['approvalcode'] ?? '' ),
				'installments' => (int) self::text( $card['installments'] ?? '' ),
			)
		);

		$result->state = self::state( $outer, $inner, $codes );

		if ( $result->is( YSPaymentResult::FAILED ) ) {
			$result->closed  = 'draft' !== $outer;
			$code            = self::text( $card['respcode'] ?? '' );
			$result->message = '' !== $code
				/* translators: %s: bank response code */
				? sprintf( __( '銀行沒有核准（代碼 %s）', 'ys-paynow-payment' ), $code )
				: __( 'PayNow 回報付款失敗', 'ys-paynow-payment' );
		}

		return $result;
	}

	/**
	 * 兩層狀態合成一個
	 *
	 * @param string $outer 付款意圖狀態。
	 * @param string $inner 付款狀態。
	 * @param array  $codes 繳費資訊。
	 */
	private static function state( string $outer, string $inner, array $codes ): string {
		switch ( $outer ) {
			case 'success':
				return in_array( $inner, array( '', 'success' ), true ) ? YSPaymentResult::PAID : YSPaymentResult::UNKNOWN;

			case 'pending_review':
				if ( 'expired' === $inner ) {
					return YSPaymentResult::EXPIRED;
				}
				return $codes ? YSPaymentResult::WAITING : YSPaymentResult::PROCESSING;

			case 'processing':
				return YSPaymentResult::PROCESSING;

			case 'draft':
				// 刷卡失敗後 PayNow 會退回 draft，可以用同一筆再刷。
				if ( 'failed' === $inner ) {
					return YSPaymentResult::FAILED;
				}
				if ( 'expired' === $inner ) {
					return YSPaymentResult::EXPIRED;
				}
				if ( in_array( $inner, array( '', 'draft' ), true ) ) {
					return YSPaymentResult::UNPAID;
				}
				return in_array( $inner, array( 'pending', 'processing' ), true ) ? YSPaymentResult::PROCESSING : YSPaymentResult::UNKNOWN;

			case 'failed':
			case 'canceled':
				return 'expired' === $inner ? YSPaymentResult::EXPIRED : YSPaymentResult::FAILED;
		}

		return YSPaymentResult::UNKNOWN;
	}

	/**
	 * 取出繳費資訊
	 *
	 * @param array $meta 小寫欄位名的補充資料。
	 */
	private static function codes( array $meta ): array {
		$atm = self::meta( $meta['atminfo'] ?? null );
		if ( '' !== self::text( $atm['virtualaccountno'] ?? '' ) ) {
			return array(
				'type'      => 'atm',
				'bank'      => self::text( $atm['bankcode'] ?? '' ),
				'bank_name' => trim( self::text( $atm['bankname'] ?? '' ) . ' ' . self::text( $atm['bankbranchname'] ?? '' ) ),
				'number'    => self::text( $atm['virtualaccountno'] ),
				'due'       => YSDates::parse( $atm['expiredat'] ?? '' ),
			);
		}

		$cvs = self::meta( $meta['conveniencestoreinfo'] ?? null );
		if ( '' !== self::text( $cvs['paycodeno'] ?? '' ) ) {
			return array(
				'type'   => 'ibon' === strtolower( self::text( $cvs['codetype'] ?? '' ) ) ? 'ibon' : 'famiport',
				'number' => self::text( $cvs['paycodeno'] ),
				'due'    => YSDates::parse( $cvs['expiredat'] ?? '' ),
			);
		}

		return array();
	}

	/**
	 * 補充資料可能是物件，也可能是 JSON 字串；欄位名一律轉小寫
	 *
	 * @param mixed $value 外部的值。
	 */
	private static function meta( $value ): array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		return is_array( $value ) ? array_change_key_case( $value, CASE_LOWER ) : array();
	}

	/**
	 * 純文字
	 *
	 * @param mixed $value 外部的值。
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}
}
