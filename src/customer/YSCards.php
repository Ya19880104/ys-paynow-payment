<?php
/**
 * 會員存過的卡片
 *
 * PayNow 沒有「只綁卡、不扣款」的功能，所以卡片都在付款時記住。
 * 本站只存代碼、卡別、末四碼。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\customer;

use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSCards {

	/**
	 * 會員在目前環境可以用的卡
	 *
	 * @param int $user_id 會員編號。
	 * @return array<int,YSCardToken>
	 */
	public static function of_user( int $user_id ): array {
		$env = YSOptions::onsite_env();
		return array_filter(
			self::all( $user_id ),
			function ( $card ) use ( $env ) {
				return $card->get_env() === $env;
			}
		);
	}

	/**
	 * 付款成功後存卡；訂閱訂單同時綁到訂閱
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	public static function after_payment( $order, array $attempt, YSPaymentResult $result ) {
		$user_id = (int) $order->get_user_id();
		if ( $attempt['auto'] || '' === $attempt['customer'] || ! $user_id ) {
			return;
		}

		$card = self::from_payment( $user_id, $attempt, $result );

		if ( YSOnsiteGateway::SUBSCRIPTION !== $attempt['gateway'] ) {
			return;
		}
		if ( $card ) {
			YSSubscriptions::bind_order( $order, $card );
		} else {
			$order->add_order_note( __( 'PayNow 付款成功，但沒有回傳可以定期扣款的卡片。下一期會請客人用付款連結付款；也可以到會員資料頁按「同步卡片」再試一次。', 'ys-paynow-payment' ) );
		}
	}

	/**
	 * 向 PayNow 取回這位會員存過的卡，補上本站沒有的
	 *
	 * @param int $user_id 會員編號。
	 * @return int|null 新增幾張；問不到回 null。
	 */
	public static function sync( int $user_id ): ?int {
		$env      = YSOptions::onsite_env();
		$customer = YSCustomers::of( $user_id, $env );
		$cards    = '' === $customer ? null : self::at_paynow( $customer, $env );
		if ( null === $cards ) {
			return null;
		}

		$known = array_map(
			function ( $card ) {
				return $card->get_token();
			},
			self::all( $user_id )
		);
		$added = 0;
		foreach ( $cards as $code => $card ) {
			if ( ! in_array( (string) $code, $known, true ) ) {
				self::add( $user_id, (string) $code, $card['last4'], $card['brand'], $customer, $env );
				++$added;
			}
		}
		return $added;
	}

	/**
	 * 同步結果的說明
	 *
	 * @param int|null $added sync() 的結果。
	 */
	public static function sync_text( ?int $added ): string {
		if ( null === $added ) {
			return __( '目前問不到 PayNow，請稍後再試。', 'ys-paynow-payment' );
		}
		/* translators: %d: number of cards */
		return $added ? sprintf( __( '同步完成，新增 %d 張卡片。', 'ys-paynow-payment' ), $added ) : __( '同步完成，沒有新的卡片。', 'ys-paynow-payment' );
	}

	/**
	 * 由付款結果取得卡片；已經存過就用原本的
	 *
	 * @param int             $user_id 會員編號。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function from_payment( int $user_id, array $attempt, YSPaymentResult $result ): ?YSCardToken {
		$code  = $result->token;
		$last4 = (string) ( $result->card['last4'] ?? '' );
		$brand = (string) ( $result->card['brand'] ?? '' );

		// 付款結果沒有代碼時，到 PayNow 的存卡列表找；末四碼要剛好只有一張相同才用。
		if ( '' === $code && '' !== $last4 ) {
			$same = array_filter(
				(array) self::at_paynow( $attempt['customer'], $attempt['env'] ),
				function ( $card ) use ( $last4 ) {
					return $card['last4'] === $last4;
				}
			);
			$code = 1 === count( $same ) ? (string) key( $same ) : '';
		}
		if ( '' === $code || '' === $last4 ) {
			return null;
		}

		foreach ( self::all( $user_id ) as $card ) {
			if ( $card->get_token() === $code ) {
				return $card;
			}
		}
		return self::add( $user_id, $code, $last4, $brand, $attempt['customer'], $attempt['env'] );
	}

	/**
	 * PayNow 記住的卡：代碼 ⇒ 末四碼、卡別；問不到回 null
	 *
	 * @param string $customer PayNow 顧客編號。
	 * @param string $env      環境。
	 */
	private static function at_paynow( string $customer, string $env ): ?array {
		$answer = ( new YSPaynowApi( $env ) )->card_tokens( $customer );
		if ( 'ok' !== $answer['outcome'] ) {
			return null;
		}

		$cards = array();
		foreach ( $answer['result'] as $row ) {
			$code  = is_array( $row ) && isset( $row['token'] ) && is_string( $row['token'] ) ? $row['token'] : '';
			$last4 = is_array( $row ) && isset( $row['suffix'] ) && is_scalar( $row['suffix'] ) ? (string) $row['suffix'] : '';
			if ( '' !== $code && preg_match( '/^\d{4}$/D', $last4 ) ) {
				$cards[ $code ] = array(
					'last4' => $last4,
					'brand' => isset( $row['card_type'] ) && is_string( $row['card_type'] ) ? sanitize_text_field( $row['card_type'] ) : '',
				);
			}
		}
		return $cards;
	}

	/**
	 * 會員的全部 PayNow 卡片
	 *
	 * 有訂閱外掛時存在「定期扣款」底下，訂閱外掛才認得出正在使用的卡；沒有時存在「信用卡」底下。
	 *
	 * @param int $user_id 會員編號。
	 * @return array<int,YSCardToken>
	 */
	private static function all( int $user_id ): array {
		if ( ! $user_id ) {
			return array();
		}
		$cards = \WC_Payment_Tokens::get_customer_tokens( $user_id, YSOnsiteGateway::SUBSCRIPTION )
			+ \WC_Payment_Tokens::get_customer_tokens( $user_id, YSOnsiteGateway::CREDIT );
		return array_filter(
			$cards,
			function ( $card ) {
				return $card instanceof YSCardToken;
			}
		);
	}

	/**
	 * 新增一張卡
	 *
	 * @param int    $user_id  會員編號。
	 * @param string $code     代碼。
	 * @param string $last4    末四碼。
	 * @param string $brand    卡別。
	 * @param string $customer PayNow 顧客編號。
	 * @param string $env      環境。
	 */
	private static function add( int $user_id, string $code, string $last4, string $brand, string $customer, string $env ): YSCardToken {
		$card = new YSCardToken();
		$card->set_token( $code );
		$card->set_gateway_id( YSSubscriptions::is_active() ? YSOnsiteGateway::SUBSCRIPTION : YSOnsiteGateway::CREDIT );
		$card->set_user_id( $user_id );
		$card->set_last4( $last4 );
		$card->set_card_type( $brand );
		$card->set_customer( $customer );
		$card->set_env( $env );
		$card->set_default( ! \WC_Payment_Tokens::get_customer_default_token( $user_id ) );
		$card->save();
		return $card;
	}
}
