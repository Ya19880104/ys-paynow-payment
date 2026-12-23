<?php
/**
 * 會員在 PayNow 的顧客資料
 *
 * PayNow 把卡片存在顧客底下。正式與測試環境分開記。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\customer;

use yangsheep\paynow\payment\api\YSPaynowApi;

defined( 'ABSPATH' ) || exit;

final class YSCustomers {

	/**
	 * 取得會員的 PayNow 顧客編號，沒有就建立；失敗回空字串
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $env   環境。
	 */
	public static function for_order( $order, string $env ): string {
		$user_id = (int) $order->get_user_id();
		$known   = self::of( $user_id, $env );
		if ( '' !== $known || ! $user_id ) {
			return $known;
		}

		$person = self::bill_to( $order );
		$answer = ( new YSPaynowApi( $env ) )->create_customer(
			array(
				'first_name'   => $person['firstName'],
				'last_name'    => $person['lastName'],
				'email'        => $person['email'],
				'phone_code'   => $person['phoneCode'],
				'phone_number' => $person['phoneNumber'],
				'address'      => array(
					'country'             => $person['country'],
					'locality'            => $person['locality'],
					'address1'            => $person['address1'],
					'address2'            => $person['address2'],
					'administrative_area' => $person['administrativeArea'],
					'postal_code'         => $person['postalCode'],
				),
			)
		);
		$uuid = $answer['result']['uuid'] ?? '';
		if ( 'ok' !== $answer['outcome'] || ! is_string( $uuid ) || '' === $uuid ) {
			return '';
		}

		update_user_meta( $user_id, self::meta_key( $env ), $uuid );
		return $uuid;
	}

	/**
	 * 現在登入的是不是這張訂單的會員；存過的卡片只給本人用
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function is_owner( $order ): bool {
		return $order->get_user_id() && get_current_user_id() === (int) $order->get_user_id();
	}

	/**
	 * 會員目前的 PayNow 顧客編號
	 *
	 * @param int    $user_id 會員編號。
	 * @param string $env     環境。
	 */
	public static function of( int $user_id, string $env ): string {
		return $user_id ? (string) get_user_meta( $user_id, self::meta_key( $env ), true ) : '';
	}

	/**
	 * 會員刪除卡片後換一個新的顧客編號
	 *
	 * PayNow 沒有刪卡的功能，不換編號的話，刪掉的卡下次還會出現在付款頁。
	 *
	 * @param int    $user_id 會員編號。
	 * @param string $env     環境。
	 */
	public static function forget( int $user_id, string $env ) {
		delete_user_meta( $user_id, self::meta_key( $env ) );
	}

	/**
	 * 訂單的付款人資料（PayNow billTo 的寫法）
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function bill_to( $order ): array {
		$country = $order->get_billing_country() ? $order->get_billing_country() : 'TW';
		$first   = trim( (string) $order->get_billing_first_name() );
		$last    = trim( (string) $order->get_billing_last_name() );
		$city    = (string) $order->get_billing_city();
		$state   = (string) $order->get_billing_state();
		$names   = WC()->countries ? WC()->countries->get_states( $country ) : array();
		$state   = is_array( $names ) && isset( $names[ $state ] ) ? $names[ $state ] : $state;

		// 台灣地址：locality 是縣市，administrativeArea 是鄉鎮市區（依官方範例）。
		$is_tw = 'TW' === $country && '' !== $state;

		return array(
			'firstName'          => '' !== $first ? $first : $last,
			'lastName'           => '' !== $last ? $last : $first,
			'email'              => (string) $order->get_billing_email(),
			'phoneCode'          => '886',
			'phoneNumber'        => self::phone( $order->get_billing_phone() ),
			'country'            => $country,
			'locality'           => $is_tw ? $state : $city,
			'address1'           => (string) $order->get_billing_address_1(),
			'address2'           => (string) $order->get_billing_address_2(),
			'administrativeArea' => $is_tw ? $city : $state,
			'postalCode'         => (string) $order->get_billing_postcode(),
		);
	}

	/**
	 * 電話寫成 0912345678（官方範例保留開頭的 0）；有國碼的改回 0 開頭
	 *
	 * @param string $phone 電話。
	 */
	public static function phone( $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', (string) $phone );
		$digits = (string) preg_replace( '/^(?:00)?8860?(?=[1-9]\d{7,8}$)/', '0', $digits );
		return preg_match( '/^9\d{8}$/D', $digits ) ? '0' . $digits : $digits;
	}

	/**
	 * 會員資料的欄位名稱
	 *
	 * @param string $env 環境。
	 */
	private static function meta_key( string $env ): string {
		return '_ys_pnp_customer_' . $env;
	}
}
