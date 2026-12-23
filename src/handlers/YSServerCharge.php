<?php
/**
 * 由主機送出扣款：訂閱每期扣款、Apple Pay
 *
 * 用的是 PayNow「執行付款」API，要請 PayNow 開通。
 * 扣款的回應只當參考，成功與否以查到的付款內容為準。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

use yangsheep\paynow\payment\api\YSIntentReader;
use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSServerCharge {

	/**
	 * 送出扣款並套用結果；呼叫前要先把這一次付款記成「已送出」
	 *
	 * @param int    $order_id 訂單編號。
	 * @param array  $attempt  這一次付款。
	 * @param string $secret   這筆付款的 secret。
	 * @param string $type     PayNow 付款方式代碼。
	 * @param array  $data     付款資料。
	 * @param string $source   來源。
	 * @return array{outcome:string,message:string,http:int}
	 */
	public static function run( int $order_id, array $attempt, string $secret, string $type, array $data, string $source ): array {
		$answer = ( new YSPaynowApi( $attempt['env'] ) )->charge_intent(
			$attempt['intent'],
			array(
				'paymentNo'         => $attempt['key'],
				'usePayNowSdk'      => false,
				'key'               => YSOptions::public_key( $attempt['env'] ),
				'secret'            => $secret,
				'paymentMethodType' => $type,
				'paymentMethodData' => $data,
				'otpFlag'           => false,
			)
		);
		$result = self::judge( $answer, YSIntentReader::query( $attempt['intent'], $attempt['env'] ) );

		try {
			$outcome = YSPaymentApplier::apply( $order_id, $attempt['key'], $result, $source );
		} catch ( YSLockBusyException $e ) {
			$outcome = YSPaymentApplier::UNKNOWN;
		}

		return array(
			'outcome' => $outcome,
			'message' => $result->message,
			'http'    => $answer['http'],
		);
	}

	/**
	 * 合併扣款回應和查詢結果；以查到的為準
	 *
	 * @param array           $answer 扣款回應。
	 * @param YSPaymentResult $result 查詢結果。
	 */
	public static function judge( array $answer, YSPaymentResult $result ): YSPaymentResult {
		if ( $result->is( YSPaymentResult::PAID, YSPaymentResult::FAILED ) ) {
			return $result;
		}

		$verify = $answer['result']['meta']['threeDomainSecureUrl'] ?? '';
		if ( 'ok' === $answer['outcome'] && is_string( $verify ) && '' !== $verify ) {
			return YSPaymentResult::make( YSPaymentResult::FAILED, array( 'message' => __( '銀行要求持卡人本人驗證，不能自動扣款', 'ys-paynow-payment' ) ) );
		}
		if ( 'rejected' === $answer['outcome'] && $result->is( YSPaymentResult::UNPAID ) ) {
			return YSPaymentResult::make( YSPaymentResult::FAILED, array( 'message' => '' !== $answer['message'] ? $answer['message'] : __( 'PayNow 沒有接受扣款', 'ys-paynow-payment' ) ) );
		}

		// 送出了，但查不到結果：可能還在處理。
		return $result->is( YSPaymentResult::UNPAID ) ? YSPaymentResult::make( YSPaymentResult::UNKNOWN ) : $result;
	}
}
