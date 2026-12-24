<?php
/**
 * WooCommerce Subscriptions 整合：綁卡、每期自動扣款、換卡
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\subscription;

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCardToken;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\handlers\YSPaymentApplier;
use yangsheep\paynow\payment\handlers\YSServerCharge;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSSubscriptions {

	const GATEWAY = YSOnsiteGateway::SUBSCRIPTION;

	/** 晚一點再扣：客人正在自己付款，或訂單正在處理 */
	const RETRY = 'ys_paynow_payment_renewal_retry';

	/** 是否有安裝 WooCommerce Subscriptions */
	public static function is_active(): bool {
		return class_exists( 'WC_Subscriptions' ) && function_exists( 'wcs_get_subscriptions_for_order' );
	}

	/**
	 * 掛上訂閱外掛
	 */
	public static function init() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'woocommerce_scheduled_subscription_payment_' . self::GATEWAY, array( __CLASS__, 'charge_renewal' ), 10, 2 );
		add_action( self::RETRY, array( __CLASS__, 'charge_later' ) );
		add_filter( 'wc_subscriptions_object_data', array( __CLASS__, 'keep_order_data_apart' ) );
		add_filter( 'woocommerce_subscription_payment_meta', array( __CLASS__, 'payment_meta' ), 10, 2 );
		add_action( 'woocommerce_subscription_validate_payment_meta_' . self::GATEWAY, array( __CLASS__, 'validate_payment_meta' ), 10, 2 );
		add_filter( 'woocommerce_my_subscriptions_payment_method', array( __CLASS__, 'payment_method_text' ), 10, 2 );
	}

	/** 目前的購物車或付款頁有沒有訂閱 */
	public static function in_context(): bool {
		if ( ! self::is_active() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷畫面。
		if ( isset( $_GET['change_payment_method'] ) ) {
			return true;
		}

		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( $order_id ) {
			return wcs_is_subscription( $order_id ) || wcs_order_contains_subscription( $order_id, 'any' );
		}

		return WC()->cart && ( \WC_Subscriptions_Cart::cart_contains_subscription()
			|| ( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() )
			|| ( function_exists( 'wcs_cart_contains_resubscribe' ) && wcs_cart_contains_resubscribe() ) );
	}

	/*
	|----------------------------------------------------------------------
	| 綁卡
	|----------------------------------------------------------------------
	*/

	/**
	 * 把卡片綁到這張訂單的每一個訂閱
	 *
	 * @param \WC_Order   $order 訂單。
	 * @param YSCardToken $card  卡片。
	 */
	public static function bind_order( $order, YSCardToken $card ) {
		if ( ! self::is_active() ) {
			return;
		}
		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) ) as $subscription ) {
			if ( (int) $subscription->get_user_id() === (int) $order->get_user_id() ) {
				self::bind( $subscription, $card );
			}
		}
	}

	/**
	 * 把卡片綁到訂閱
	 *
	 * @param \WC_Subscription $subscription 訂閱。
	 * @param YSCardToken      $card         卡片。
	 */
	public static function bind( $subscription, YSCardToken $card ) {
		$changed = $subscription->get_meta( YSOrderMeta::CARD_TOKEN ) !== $card->get_token();

		// 安裝訂閱外掛以前存的卡：改記在定期扣款底下，訂閱外掛才知道這張卡正在使用。
		if ( self::GATEWAY !== $card->get_gateway_id() ) {
			$card->set_gateway_id( self::GATEWAY );
			$card->save();
		}

		$subscription->update_meta_data( YSOrderMeta::CARD_TOKEN, $card->get_token() );
		if ( $subscription->get_payment_method() !== self::GATEWAY ) {
			$subscription->set_payment_method( self::gateway() );
		}
		if ( $changed ) {
			/* translators: %s: card name */
			$subscription->add_order_note( sprintf( __( '之後每期由 PayNow 扣款：%s', 'ys-paynow-payment' ), $card->get_display_name() ) );
		}
		$subscription->save();
	}

	/*
	|----------------------------------------------------------------------
	| 每期扣款
	|----------------------------------------------------------------------
	*/

	/**
	 * 到期自動扣款
	 *
	 * @param float     $amount 金額。
	 * @param \WC_Order $order  續訂訂單。
	 */
	public static function charge_renewal( $amount, $order ) {
		try {
			self::renew( $order->get_id() );
		} catch ( YSLockBusyException $e ) {
			self::later( $order->get_id() );
		}
	}

	/**
	 * 晚一點再扣（排程）；這段時間客人已經付了、取消訂閱或改了付款方式，就不扣
	 *
	 * @param int $order_id 訂單編號。
	 */
	public static function charge_later( $order_id ) {
		$order = YSOrderLock::fresh( (int) $order_id );
		if ( ! $order || ! $order->needs_payment() || self::GATEWAY !== $order->get_payment_method() ) {
			return;
		}
		foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			if ( $subscription->has_status( array( 'active', 'on-hold' ) ) && ! $subscription->is_manual() ) {
				self::charge_renewal( $order->get_total(), $order );
				return;
			}
		}
	}

	/**
	 * 扣一期
	 *
	 * 先弄清楚這張訂單之前送出的付款，再用綁定的卡；PayNow 明確說沒扣成，才改用會員的預設卡。
	 * 結果不明時先保留訂單並補查，不扣第二次。
	 *
	 * @param int $order_id 訂單編號。
	 * @throws YSLockBusyException 訂單正在處理。
	 */
	private static function renew( int $order_id ) {
		$since = time();
		$state = YSRecheck::settle( $order_id );
		if ( 'done' === $state ) {
			return;
		}
		if ( 'clear' !== $state ) {
			// 前一次扣款還沒有結果，或 PayNow 說已經付過款：保留訂單，不再扣。客人正在自己付款：訂單不動，晚一點再看。
			if ( self::is_charging( $order_id ) ) {
				self::hold( $order_id );
			} else {
				self::later( $order_id );
			}
			return;
		}

		$order = YSOrderLock::fresh( $order_id );
		if ( ! $order || YSPaymentApplier::is_paid( $order ) ) {
			return;
		}

		$cards = self::cards_for( $order );
		if ( ! $cards ) {
			self::fail( $order_id, __( '沒有可以扣款的卡片，請客人用付款連結付款，並重新綁卡。', 'ys-paynow-payment' ) );
			return;
		}

		foreach ( $cards as $card ) {
			list( $outcome, $message ) = self::charge( $order, $card, $since );

			if ( in_array( $outcome, YSPaymentApplier::MONEY_IN, true ) ) {
				return;
			}
			if ( 'busy' === $outcome ) {
				self::later( $order_id );
				return;
			}
			$created = $order->get_date_created();
			if ( 'offline' === $outcome && $created && $created->getTimestamp() > time() - DAY_IN_SECONDS ) {
				self::later( $order_id, HOUR_IN_SECONDS );
				return;
			}
			if ( 'stop' === $outcome || 'offline' === $outcome ) {
				self::fail( $order_id, $message );
				return;
			}
			if ( YSPaymentApplier::FAILED !== $outcome ) {
				self::hold( $order_id );
				return;
			}

			/* translators: 1: card name, 2: reason */
			$order->add_order_note( sprintf( __( '自動扣款沒有成功：%1$s（%2$s）', 'ys-paynow-payment' ), $card->get_display_name(), $message ) );
		}

		self::fail( $order_id, __( '所有可以用的卡片都沒有扣款成功。', 'ys-paynow-payment' ) );
	}

	/**
	 * 用一張卡扣款
	 *
	 * @param \WC_Order   $order 續訂訂單。
	 * @param YSCardToken $card  卡片。
	 * @param int         $since 開始處理這一期的時間。
	 * @return array{0:string,1:string} 結果、原因；stop＝不是卡片的問題，不用試下一張；offline＝連不到 PayNow，還沒有扣款；busy＝別人先送出了付款，或紀錄沒有存到。
	 */
	private static function charge( $order, YSCardToken $card, int $since ): array {
		$opened = self::gateway()->create_payment( $order, $card->get_customer(), true );
		if ( is_wp_error( $opened ) ) {
			return array( YSOnsiteGateway::OFFLINE === $opened->get_error_code() ? 'offline' : 'stop', __( '無法建立 PayNow 付款。', 'ys-paynow-payment' ) );
		}

		// 先記「已送出」再扣款。程式中途停掉也會補查，不會漏掉。
		$order_id = $order->get_id();
		$attempt  = YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $opened, $since ) {
				// 建立付款要花時間，這段時間客人可能自己付了，或另一個排程也在扣，或剛收到前一筆付款成功的通知；紀錄沒有存到資料庫也不能扣。
				$attempt = YSAttempts::get( $order, $opened['key'] );
				if ( ! $attempt || YSPaymentApplier::is_paid( $order ) || YSAttempts::sent_since( $order, $since ) || YSRecheck::has_claim( $order ) ) {
					return null;
				}
				$attempt = YSAttempts::mark_sent( $order, $attempt );
				return YSOrderLock::save_sent( $order, YSOrderMeta::ATTEMPTS, $attempt['key'] ) ? $attempt : null;
			}
		);
		if ( ! $attempt ) {
			return array( 'busy', '' );
		}
		YSRecheck::start( $order_id, $attempt['key'] );

		$done = YSServerCharge::run(
			$order_id,
			$attempt,
			$opened['secret'],
			'CreditCard',
			array(
				'billTo' => YSCustomers::bill_to( $order ),
				'card'   => array(
					'cardMode'  => 'token',
					'cardToken' => $card->get_token(),
				),
			),
			'renewal'
		);

		// 沒有開通或鑰匙不對，換一張卡也沒有用。
		if ( YSPaymentApplier::FAILED === $done['outcome'] && in_array( $done['http'], array( 401, 403 ), true ) ) {
			return array( 'stop', __( 'PayNow 還沒有開通主機扣款，或私鑰不正確，請聯絡 PayNow。', 'ys-paynow-payment' ) );
		}
		return array( $done['outcome'], $done['message'] );
	}

	/**
	 * 這張續訂訂單可以用的卡：綁定的在前，會員預設卡在後
	 *
	 * @param \WC_Order $order 續訂訂單。
	 * @return YSCardToken[]
	 */
	private static function cards_for( $order ): array {
		$cards = YSCards::of_user( (int) $order->get_user_id() );
		$bound = '';
		foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			$bound = (string) $subscription->get_meta( YSOrderMeta::CARD_TOKEN );
			break;
		}

		$first  = array();
		$second = array();
		foreach ( $cards as $card ) {
			if ( '' !== $bound && $card->get_token() === $bound ) {
				$first[] = $card;
			} elseif ( $card->is_default() ) {
				$second[] = $card;
			}
		}
		return array_merge( $first, $second );
	}

	/**
	 * 有沒有自動扣款還在等結果，或 PayNow 說付過款、這裡還沒有記好的付款
	 *
	 * @param int $order_id 訂單編號。
	 */
	private static function is_charging( int $order_id ): bool {
		foreach ( YSAttempts::all( YSOrderLock::fresh( $order_id ) ) as $attempt ) {
			if ( ( $attempt['auto'] && YSAttempts::STATE_SENT === $attempt['state'] ) || YSRecheck::is_claimed( $order_id, $attempt ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 晚一點再扣；已經排了就不重複
	 *
	 * @param int $order_id 訂單編號。
	 * @param int $delay    幾秒後。
	 */
	private static function later( int $order_id, int $delay = YSRecheck::HOLD_SECONDS ) {
		$next = array(
			'hook'     => self::RETRY,
			'args'     => array( $order_id ),
			'group'    => YSRecheck::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);
		if ( ! as_get_scheduled_actions( $next, 'ids' ) ) {
			as_schedule_single_action( time() + $delay, self::RETRY, array( $order_id ), YSRecheck::GROUP );
		}
	}

	/**
	 * 結果不明：保留訂單，等補查
	 *
	 * @param int $order_id 訂單編號。
	 */
	private static function hold( int $order_id ) {
		YSOrderLock::run(
			$order_id,
			function ( $order ) {
				if ( ! YSPaymentApplier::is_paid( $order ) && $order->has_status( array( 'pending', 'failed' ) ) ) {
					$order->update_status( 'on-hold', __( '已送出扣款，還在等 PayNow 的結果，不會重複扣款。', 'ys-paynow-payment' ) );
				}
			}
		);
	}

	/**
	 * 這一期沒有扣成；訂閱外掛會暫停訂閱，並依設定重試
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $reason   原因。
	 */
	private static function fail( int $order_id, string $reason ) {
		YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $reason ) {
				if ( YSPaymentApplier::is_paid( $order ) ) {
					return;
				}
				if ( $order->has_status( 'failed' ) ) {
					$order->add_order_note( $reason );
				} else {
					$order->update_status( 'failed', $reason );
				}
			}
		);
	}

	/*
	|----------------------------------------------------------------------
	| 訂閱外掛的其他接點
	|----------------------------------------------------------------------
	*/

	/**
	 * 訂單上的付款紀錄只屬於那一張訂單，不帶到訂閱或下一期
	 *
	 * @param array $data 要複製的欄位。
	 */
	public static function keep_order_data_apart( $data ) {
		foreach ( array_keys( (array) $data ) as $name ) {
			$is_ours = 0 === strpos( $name, YSOrderMeta::PREFIX ) && YSOrderMeta::CARD_TOKEN !== $name;
			if ( $is_ours || in_array( $name, YSOrderMeta::OLD_PAYMENT, true ) ) {
				unset( $data[ $name ] );
			}
		}
		return $data;
	}

	/**
	 * 後台換付款方式時的欄位
	 *
	 * @param array            $meta         各付款方式的欄位。
	 * @param \WC_Subscription $subscription 訂閱。
	 */
	public static function payment_meta( $meta, $subscription ) {
		$meta[ self::GATEWAY ] = array(
			'post_meta' => array(
				YSOrderMeta::CARD_TOKEN => array(
					'value' => (string) $subscription->get_meta( YSOrderMeta::CARD_TOKEN ),
					'label' => __( 'PayNow 卡片代碼', 'ys-paynow-payment' ),
				),
			),
		);
		return $meta;
	}

	/**
	 * 後台填的卡片代碼要是這位會員存過的卡
	 *
	 * @param array            $meta         欄位。
	 * @param \WC_Subscription $subscription 訂閱。
	 * @throws \Exception 不是這位會員的卡。
	 */
	public static function validate_payment_meta( $meta, $subscription ) {
		$code = (string) ( $meta['post_meta'][ YSOrderMeta::CARD_TOKEN ]['value'] ?? '' );
		foreach ( YSCards::of_user( (int) $subscription->get_user_id() ) as $card ) {
			if ( $card->get_token() === $code ) {
				return;
			}
		}
		throw new \Exception( esc_html__( '這位會員沒有這張 PayNow 卡片。', 'ys-paynow-payment' ) );
	}

	/**
	 * 訂閱頁顯示的付款方式
	 *
	 * @param string           $text         原本的文字。
	 * @param \WC_Subscription $subscription 訂閱。
	 */
	public static function payment_method_text( $text, $subscription ) {
		if ( self::GATEWAY !== $subscription->get_payment_method() ) {
			return $text;
		}
		$bound = (string) $subscription->get_meta( YSOrderMeta::CARD_TOKEN );
		foreach ( YSCards::of_user( (int) $subscription->get_user_id() ) as $card ) {
			if ( $card->get_token() === $bound ) {
				return $card->get_display_name();
			}
		}
		return $text;
	}

	/** 定期扣款的付款方式物件 */
	private static function gateway(): YSOnsiteGateway {
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( ! isset( $gateways[ self::GATEWAY ] ) ) {
			YSLogger::warning( '定期扣款的付款方式沒有載入' );
			return new \yangsheep\paynow\payment\gateways\YSSubscriptionGateway();
		}
		return $gateways[ self::GATEWAY ];
	}
}
