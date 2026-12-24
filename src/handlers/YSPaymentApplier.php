<?php
/**
 * 把付款結果套用到訂單
 *
 * 整個外掛只有這裡會因為 PayNow 的結果改訂單狀態。通知、回跳、補查、後台按鈕、續扣都呼叫 apply()。
 * 處理時鎖住訂單，並且重新讀一次。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSPaymentApplier {

	const PAID       = 'paid';        // 訂單已付款
	const DUPLICATE  = 'duplicate';   // 已付款的訂單又收到一筆
	const REVIEW     = 'review';      // 收到錢，但要店家核對
	const WAITING    = 'waiting';     // 已取號，等顧客繳費
	const PROCESSING = 'processing';  // PayNow 還在處理
	const FAILED     = 'failed';      // 沒付成
	const UNPAID     = 'unpaid';      // 沒有付款
	const EXPIRED    = 'expired';     // 過了繳費期限
	const UNKNOWN    = 'unknown';     // 不確定

	/** 已經收到錢的結果 */
	const MONEY_IN = array( self::PAID, self::DUPLICATE, self::REVIEW );

	/** @var string 要寄給店家的話；離開訂單鎖之後才寄 */
	private static $alert = '';

	/**
	 * 套用一個結果
	 *
	 * @param int             $order_id 訂單編號。
	 * @param string          $key      付款單號。
	 * @param YSPaymentResult $result   結果。
	 * @param string          $source   來源（寫紀錄用）。
	 * @return string 上面的其中一種。
	 */
	public static function apply( int $order_id, string $key, YSPaymentResult $result, string $source ): string {
		self::$alert = '';

		$outcome = self::UNKNOWN;
		try {
			$outcome = YSOrderLock::run(
				$order_id,
				function ( $order ) use ( $key, $result, $source ) {
					$attempt = YSAttempts::get( $order, $key );
					return $attempt ? self::decide( $order, $attempt, $result, $source ) : self::UNKNOWN;
				}
			);
		} finally {
			// 收到錢就一定要記到。訂單正在處理、資料庫拒絕寫入或其他外掛出錯而沒有記到的，自己接著查，不靠別人再通知。
			if ( $result->is( YSPaymentResult::PAID ) && ! self::is_booked( $order_id, $key ) ) {
				YSRecheck::claim( $order_id, $key );
				if ( self::PAID !== $outcome ) { // 訂單已經入帳、只差付款紀錄的，照樣算已付款。
					$outcome     = self::UNKNOWN;
					self::$alert = ''; // 存好的時候再寄；現在寄的話，PayNow 每重送一次店家就收到一封。
				}
			}
		}

		YSLogger::info(
			'套用付款結果',
			array(
				'order'   => $order_id,
				'attempt' => $key,
				'source'  => $source,
				'state'   => $result->state,
				'outcome' => $outcome,
				'amount'  => $result->amount,
				'txn'     => $result->txn,
			)
		);

		if ( '' !== self::$alert ) {
			YSNotifier::shop( $order_id, self::$alert );
			self::$alert = '';
		}

		return $outcome;
	}

	/**
	 * 刷卡元件說沒有送出、PayNow 也說沒有付款時，讓這一次付款可以重來
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	public static function reopen( int $order_id, string $key ) {
		YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $key ) {
				$attempt = YSAttempts::get( $order, $key );
				if ( $attempt && YSAttempts::STATE_SENT === $attempt['state'] ) {
					$attempt['state'] = YSAttempts::STATE_NEW;
					self::save( $order, $attempt );
				}
			}
		);
	}

	/**
	 * 資料庫裡，這一筆付款是不是已經記成已付款
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	public static function is_booked( int $order_id, string $key ): bool {
		$order   = YSOrderLock::fresh( $order_id );
		$attempt = $order ? YSAttempts::get( $order, $key ) : null;
		return $attempt && YSAttempts::STATE_PAID === $attempt['state'];
	}

	/**
	 * 訂單是否已經付過款（店家會用自訂狀態，所以付款日期也算）
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function is_paid( $order ): bool {
		return $order->is_paid() || (bool) $order->get_date_paid();
	}

	/**
	 * 訂單現在選的是不是 PayNow 的付款方式（付款紀錄還在，但客人可能已經改用別家的）
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function is_ours( $order ): bool {
		$method = $order->get_payment_method();
		return isset( YSOnsiteGateway::types()[ $method ] ) || YSRedirectGateway::knows( $method );
	}

	/**
	 * 依結果分派
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 * @param string          $source  來源。
	 */
	private static function decide( $order, array $attempt, YSPaymentResult $result, string $source ): string {
		if ( $result->is( YSPaymentResult::PAID ) ) {
			return self::paid( $order, $attempt, $result );
		}

		// 已經付款成功的，後面才到的其他結果一律不改。
		if ( YSAttempts::STATE_PAID === $attempt['state'] ) {
			return self::money_state( $attempt );
		}
		// 過了繳費期限的，只有收到錢才需要再改。
		if ( YSAttempts::STATE_EXPIRED === $attempt['state'] ) {
			return self::is_paid( $order ) ? self::PAID : self::EXPIRED;
		}

		switch ( $result->state ) {
			case YSPaymentResult::WAITING:
				return self::waiting( $order, $attempt, $result, $source );

			case YSPaymentResult::FAILED:
				return self::failed( $order, $attempt, $result, $source );

			case YSPaymentResult::EXPIRED:
				if ( self::has_deadline( $attempt['gateway'] ) ) {
					return self::expired( $order, $attempt );
				}
				// 刷卡、LINE Pay 沒有繳費期限，過期只是沒有付完：可以再付一次，不取消訂單。
				$result->message = __( '沒有在時間內完成付款', 'ys-paynow-payment' );
				return self::failed( $order, $attempt, $result, $source );

			case YSPaymentResult::UNPAID:
				// 送出不久時，顧客可能還在填卡號，過一小時才算沒付。
				if ( YSAttempts::STATE_SENT === $attempt['state'] && time() - (int) $attempt['sent'] >= HOUR_IN_SECONDS ) {
					$attempt['state'] = YSAttempts::STATE_UNPAID;
					if ( $attempt['auto'] && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
						$order->set_status( 'failed', __( 'PayNow 沒有扣到這一期的款項。', 'ys-paynow-payment' ) );
					}
					self::save( $order, $attempt );
				}
				return self::is_paid( $order ) ? self::PAID : self::UNPAID;

			case YSPaymentResult::PROCESSING:
				// 元件說沒有付成而改回「可以付款」的，其實有送到。
				if ( YSAttempts::STATE_NEW === $attempt['state'] && $attempt['sent'] ) {
					$attempt['state'] = YSAttempts::STATE_SENT;
					$order->update_meta_data( YSOrderMeta::PENDING, (string) $attempt['sent'] );
					self::save( $order, $attempt );
				}
		}

		return self::is_paid( $order ) ? self::PAID : $result->state;
	}

	/**
	 * 付款成功
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function paid( $order, array $attempt, YSPaymentResult $result ): string {
		if ( YSAttempts::STATE_PAID === $attempt['state'] ) {
			self::confirm_again( $order, $attempt, $result );
			return self::money_state( $attempt );
		}

		$before               = $attempt;
		$attempt['state']     = YSAttempts::STATE_PAID;
		$attempt['txn']       = $result->txn;
		$attempt['confirmed'] = $result->confirmed ? time() : 0;
		$attempt['message']   = '';

		// 訂單就是用這一筆入帳的，只是當時沒有記到這次付款上：補記，不是重複付款。
		if ( self::is_paid( $order ) && '' !== $result->txn && (string) $order->get_transaction_id() === $result->txn ) {
			self::warn_repeat( $order, $attempt, $result );
			self::save( $order, $attempt );
			return self::PAID;
		}

		// 付款以前訂單就已經是付清的。
		if ( self::is_paid( $order ) ) {
			$attempt['flag'] = 'duplicate';
			if ( self::is_ours( $order ) && '' === (string) $order->get_transaction_id() ) {
				// 店家自己改成已付款的訂單，補上這一筆的資料。改用別家付款方式的不寫，免得被當成那一家的交易編號。
				$order->set_transaction_id( $result->txn );
				self::store_card( $order, $attempt, $result );
			}
			self::raise(
				$order,
				sprintf(
					/* translators: 1: amount, 2: payment number, 3: transaction number, 4: order status */
					__( 'PayNow 收到付款 NT$%1$s（單號 %2$s，交易編號 %3$s），但這張訂單在這之前已經是「%4$s」。如果是你手動改成已付款，不用處理；如果客人付了兩次，請到 PayNow 後台退掉其中一筆。', 'ys-paynow-payment' ),
					number_format( $attempt['amount'] ),
					$attempt['key'],
					$result->txn,
					wc_get_order_status_name( $order->get_status() )
				)
			);
			self::save( $order, $attempt );
			return self::DUPLICATE;
		}

		self::store_card( $order, $attempt, $result );

		$problem = self::problem( $order, $attempt, $result );
		if ( '' !== $problem ) {
			$attempt['flag'] = 'review';
			$order->update_meta_data( YSOrderMeta::REVIEW, $problem );
			$order->set_transaction_id( $result->txn );
			$order->set_status( 'on-hold' );
			self::raise(
				$order,
				sprintf(
					/* translators: 1: reason, 2: payment number, 3: transaction number */
					__( 'PayNow 收到付款，但是%1$s。訂單先保留，請核對後再出貨或退款。（單號 %2$s，交易編號 %3$s）', 'ys-paynow-payment' ),
					$problem,
					$attempt['key'],
					$result->txn
				)
			);
			self::save( $order, $attempt );
			return self::REVIEW;
		}

		self::use_gateway( $order, $attempt['gateway'] );
		$order->delete_meta_data( YSOrderMeta::LAST_ERROR );
		$order->delete_meta_data( YSOrderMeta::REVIEW );
		self::put( $order, $attempt );

		if ( ! self::complete( $order, $result->txn ) ) {
			// 訂單沒有存到，但這次付款和付款日期可能已經寫進去：改回「還沒有結果」，接著查的時候再入帳。
			$saved = YSOrderLock::fresh( $order->get_id() );
			if ( $saved ) {
				$saved->set_date_paid( null );
				YSAttempts::mark_sent( $saved, $before );
				$saved->save();
			}
			return self::UNKNOWN;
		}
		self::warn_repeat( $order, $attempt, $result );
		self::warn_earlier( $order, $attempt['key'] );

		// 錢已經入帳，存卡失敗不能影響訂單。
		try {
			YSCards::after_payment( $order, $attempt, $result );
		} catch ( \Throwable $e ) {
			YSLogger::warning( '付款成功，但存卡失敗', array( 'order' => $order->get_id(), 'reason' => $e->getMessage() ) );
			$order->add_order_note( __( 'PayNow 付款成功，但卡片沒有存到訂閱，下一期可能無法自動扣款。', 'ys-paynow-payment' ) );
		}

		return self::PAID;
	}

	/**
	 * 同一次付款再收到成功：補上查證時間、更正交易編號、發現重複扣款
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function confirm_again( $order, array $attempt, YSPaymentResult $result ) {
		if ( ! $result->confirmed || $attempt['confirmed'] ) {
			return;
		}

		$old                  = $attempt['txn'];
		$attempt['confirmed'] = time();

		if ( '' !== $result->txn && $result->txn !== $old ) {
			$attempt['txn'] = $result->txn;
			if ( (string) $order->get_transaction_id() === (string) $old ) {
				$order->set_transaction_id( $result->txn );
			}
			/* translators: 1: old number, 2: new number */
			$order->add_order_note( sprintf( __( '向 PayNow 查詢後，交易編號由 %1$s 更正為 %2$s。', 'ys-paynow-payment' ), $old, $result->txn ) );
		}

		self::warn_repeat( $order, $attempt, $result );
		self::save( $order, $attempt );
	}

	/**
	 * PayNow 說同一個單號成功好幾次時，請店家核對
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function warn_repeat( $order, array $attempt, YSPaymentResult $result ) {
		if ( $result->count > 1 ) {
			/* translators: 1: payment number, 2: count */
			self::raise( $order, sprintf( __( 'PayNow 顯示單號 %1$s 成功付款 %2$d 次，請到 PayNow 核對，退掉多付的。', 'ys-paynow-payment' ), $attempt['key'], $result->count ) );
		}
	}

	/**
	 * 之前有一筆收到、還在等店家核對的付款時，提醒這張訂單收了兩筆
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $key   這一次的單號。
	 */
	private static function warn_earlier( $order, string $key ) {
		foreach ( YSAttempts::in_state( $order, YSAttempts::STATE_PAID ) as $other ) {
			if ( $other['key'] !== $key && self::REVIEW === $other['flag'] ) {
				/* translators: 1: amount, 2: payment number, 3: transaction number */
				self::raise( $order, sprintf( __( '這張訂單收了兩筆錢：這次的付款已經入帳，之前還有一筆待核對的 NT$%1$s（單號 %2$s，交易編號 %3$s）。請到 PayNow 後台退掉多收的那一筆。', 'ys-paynow-payment' ), number_format( $other['amount'] ), $other['key'], $other['txn'] ) );
			}
		}
	}

	/**
	 * 已取號，等顧客繳費
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 * @param string          $source  來源。
	 */
	private static function waiting( $order, array $attempt, YSPaymentResult $result, string $source ): string {
		if ( self::is_paid( $order ) ) {
			return self::PAID;
		}

		$first            = YSAttempts::STATE_WAITING !== $attempt['state'];
		$attempt['state'] = YSAttempts::STATE_WAITING;
		if ( '' !== $result->txn ) {
			$attempt['txn'] = $result->txn;
		}

		// 跳轉付款的繳費資訊由客人的瀏覽器帶回來。沒帶到時只查得出「取過號」：繼續查到繳費為止，訂單不改，客人仍然可以重新付款。
		if ( ! $result->codes ) {
			if ( $first ) {
				/* translators: 1: payment number, 2: transaction number */
				$order->add_order_note( sprintf( __( 'PayNow 顯示客人已經取號，但繳費資訊沒有傳回本站（單號 %1$s，交易編號 %2$s）。客人照 PayNow 頁面上的資訊繳費後會自動入帳；沒有記下來的話，可以用付款連結重新付款。', 'ys-paynow-payment' ), $attempt['key'], $attempt['txn'] ) );
			}
			self::save( $order, $attempt );
			return self::WAITING;
		}

		$known          = $order->get_meta( YSOrderMeta::CODES );
		$first          = ! is_array( $known ) || ( $known['key'] ?? '' ) !== $attempt['key'];
		$attempt['due'] = (int) ( $result->codes['due'] ?? 0 );
		$order->update_meta_data( YSOrderMeta::CODES, array_merge( $result->codes, array( 'key' => $attempt['key'], 'env' => $attempt['env'] ) ) );
		if ( YSAttempts::REDIRECT === $attempt['route'] ) {
			self::store_old_fields( $order, $attempt, $result, 'F' );
		}

		$order->delete_meta_data( YSOrderMeta::LAST_ERROR );

		if ( $first ) {
			/* translators: %s: payment deadline */
			$note = sprintf( __( 'PayNow 已取號，等顧客繳費。期限：%s', 'ys-paynow-payment' ), $attempt['due'] ? YSDates::text( $attempt['due'] ) : __( '依 PayNow 規定', 'ys-paynow-payment' ) );
			if ( $order->has_status( array( 'pending', 'failed' ) ) ) {
				// 客人正要改用別家付款時才查到，訂單已經存成那一家：改回來。排程查到的不改，他可能已經在別家付款。
				if ( 'before_pay' === $source ) {
					self::use_gateway( $order, $attempt['gateway'] );
				}
				$order->set_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
			}
		}

		self::save( $order, $attempt );
		return self::WAITING;
	}

	/**
	 * 明確失敗
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 * @param string          $source  來源。
	 */
	private static function failed( $order, array $attempt, YSPaymentResult $result, string $source ): string {
		$repeat             = YSAttempts::STATE_FAILED === $attempt['state'] && $attempt['message'] === $result->message;
		$attempt['state']   = YSAttempts::STATE_FAILED;
		$attempt['message'] = $result->message;

		if ( self::is_paid( $order ) ) {
			self::save( $order, $attempt );
			return self::PAID;
		}
		if ( $repeat ) {
			return self::FAILED;
		}

		/* translators: 1: reason, 2: payment number */
		$note = sprintf( __( 'PayNow 付款沒有成功：%1$s（單號 %2$s）', 'ys-paynow-payment' ), $result->message, $attempt['key'] );
		$order->update_meta_data( YSOrderMeta::LAST_ERROR, $result->message );

		if ( YSAttempts::REDIRECT === $attempt['route'] ) {
			self::store_old_fields( $order, $attempt, $result, 'F' );
		}

		// 站內付可以在同一頁再刷，所以訂單維持待付款；跳轉付款失敗後訂單改成失敗，顧客仍然可以再付。
		// 自動續扣當場失敗時還會試下一張卡，由續扣流程決定訂單狀態。
		$to_failed = $attempt['auto']
			? 'renewal' !== $source && $order->has_status( array( 'pending', 'on-hold' ) )
			: YSAttempts::REDIRECT === $attempt['route'] && $order->has_status( 'pending' ) && $order->get_payment_method() === $attempt['gateway'];
		if ( $to_failed ) {
			$order->set_status( 'failed', $note );
		} else {
			$order->add_order_note( $note );
		}

		self::save( $order, $attempt );
		return self::FAILED;
	}

	/**
	 * 是不是先取號、期限內再繳費的付款方式
	 *
	 * @param string $gateway 付款方式代號。
	 */
	private static function has_deadline( string $gateway ): bool {
		return in_array( $gateway, array( YSOnsiteGateway::ATM, YSOnsiteGateway::CVS ), true ) || YSRedirectGateway::is_offline( $gateway );
	}

	/**
	 * 過了繳費期限
	 *
	 * 客人已經改用別的付款方式、還有別筆在等結果，或已經收到錢待核對時，只記錄，不取消訂單。
	 *
	 * @param \WC_Order $order   訂單。
	 * @param array     $attempt 這一次付款。
	 */
	private static function expired( $order, array $attempt ): string {
		$attempt['state'] = YSAttempts::STATE_EXPIRED;
		YSAttempts::put( $order, $attempt );

		$others = YSAttempts::in_state( $order, YSAttempts::STATE_SENT, YSAttempts::STATE_WAITING, YSAttempts::STATE_PAID );
		if ( ! $others && $order->get_payment_method() === $attempt['gateway'] && ! self::is_paid( $order ) && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$note = __( 'PayNow 繳費期限已過，沒有收到付款。', 'ys-paynow-payment' );
			if ( YSOptions::is_yes( 'cancel_expired', 'yes' ) ) {
				$order->set_status( 'cancelled', $note );
			} else {
				$order->add_order_note( $note );
			}
		}

		self::save( $order, $attempt );
		return self::is_paid( $order ) ? self::PAID : self::EXPIRED;
	}

	/**
	 * 收到的錢和訂單對不對得起來；沒問題回空字串
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function problem( $order, array $attempt, YSPaymentResult $result ): string {
		// 跳轉付款的狀態查詢不提供金額。新外掛的單號和金額是綁死的；舊外掛的單號只有訂單編號，要店家自己核對。
		if ( null === $result->amount ) {
			if ( YSAttempts::ONSITE === $attempt['route'] || (string) $order->get_order_number() === $attempt['key'] ) {
				return __( '沒有提供金額', 'ys-paynow-payment' );
			}
		} elseif ( $result->amount !== (int) $attempt['amount'] ) {
			/* translators: 1: received amount, 2: expected amount */
			return sprintf( __( '金額 NT$%1$s 和送出的 NT$%2$s 不同', 'ys-paynow-payment' ), number_format( $result->amount ), number_format( $attempt['amount'] ) );
		}

		if ( ! in_array( $result->currency, array( '', 'TWD' ), true ) ) {
			return __( '幣別不是新台幣', 'ys-paynow-payment' );
		}

		$total = YSAmount::of_order( $order );
		if ( $total !== (int) $attempt['amount'] ) {
			/* translators: 1: paid amount, 2: current order total */
			return sprintf( __( '付款金額 NT$%1$s 和訂單現在的金額 NT$%2$s 不同', 'ys-paynow-payment' ), number_format( $attempt['amount'] ), number_format( $total ) );
		}

		if ( $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			/* translators: %s: order status */
			return sprintf( __( '訂單已經是「%s」', 'ys-paynow-payment' ), wc_get_order_status_name( $order->get_status() ) );
		}

		return '';
	}

	/**
	 * 交給 WooCommerce 入帳；回傳訂單是不是真的付清了
	 *
	 * 訂單存檔時遇到資料庫錯誤，WooCommerce 也會說成功，所以一律看資料庫裡的訂單。
	 * 狀態和付款日期分開寫入，可能只存到日期：資料庫拒絕過訂單的寫入、狀態又和付款前一樣，就是沒有存到。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $txn   交易編號。
	 */
	private static function complete( $order, string $txn ): bool {
		// 店家可能把待付款的訂單改成自訂狀態，WooCommerce 預設不讓這種狀態入帳。
		$allow = function ( $statuses, $target = null ) use ( $order ) {
			if ( $target instanceof \WC_Order && $target->get_id() === $order->get_id() ) {
				$statuses[] = $order->get_status();
			}
			return $statuses;
		};

		$before = $order->get_status();
		$errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() ); // WordPress 記下的資料庫錯誤
		$done   = false;
		$crash  = '';
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $allow, 99, 2 );
		try {
			$done = $order->payment_complete( $txn );
		} catch ( \Throwable $e ) {
			// WooCommerce 存好訂單才通知其他外掛，而且只接得住一般例外；其他外掛的程式錯誤（例如 TypeError）會一路中斷到這裡。
			$crash = self::crash( $e );
		}
		remove_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $allow, 99 );

		$saved   = YSOrderLock::fresh( $order->get_id() );
		$failed  = preg_grep( '/^\s*(INSERT INTO|UPDATE)\s+`?\w*(posts|wc_orders)\b/i', array_column( array_slice( $GLOBALS['EZSQL_ERROR'] ?? array(), $errors ), 'query' ) );
		$is_lost = $failed && $saved && $saved->get_status() === $before && $order->get_status() !== $before;
		$is_paid = $saved && ! $is_lost && self::is_paid( $saved );
		if ( ! $done || ! $is_paid ) {
			YSLogger::warning( 'WooCommerce 入帳時發生錯誤', array( 'order' => $order->get_id(), 'outcome' => $is_paid ? 'saved' : 'not_saved', 'reason' => $crash ) );
		}
		if ( $is_paid && '' !== $crash ) {
			/* translators: %s: error message */
			self::raise( $order, sprintf( __( 'PayNow 已經收到這筆付款，訂單也已經入帳。但是其他外掛接著處理這張訂單時發生錯誤，請檢查通知信、物流單、發票與訂閱有沒有完成。錯誤內容：%s', 'ys-paynow-payment' ), $crash ) );
		}
		return $is_paid;
	}

	/**
	 * 顧客中途換過付款方式時，改回實際付款的那一種
	 *
	 * @param \WC_Order $order   訂單。
	 * @param string    $gateway 付款方式代號。
	 */
	private static function use_gateway( $order, string $gateway ) {
		if ( '' === $gateway || $order->get_payment_method() === $gateway ) {
			return;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$order->set_payment_method( isset( $gateways[ $gateway ] ) ? $gateways[ $gateway ] : $gateway );
	}

	/**
	 * 存卡片資訊
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 */
	private static function store_card( $order, array $attempt, YSPaymentResult $result ) {
		if ( $result->card ) {
			$order->update_meta_data( YSOrderMeta::CARD, $result->card );
		}
		if ( YSAttempts::REDIRECT === $attempt['route'] ) {
			self::store_old_fields( $order, $attempt, $result, 'S' );
		}
	}

	/**
	 * 照寫舊外掛的欄位，退回舊外掛時訂單頁仍然看得到
	 *
	 * @param \WC_Order       $order   訂單。
	 * @param array           $attempt 這一次付款。
	 * @param YSPaymentResult $result  結果。
	 * @param string          $status  S 或 F。
	 */
	private static function store_old_fields( $order, array $attempt, YSPaymentResult $result, string $status ) {
		$codes  = $result->codes;
		$values = array(
			YSOrderMeta::OLD_TRAN_ID     => $attempt['txn'],
			YSOrderMeta::OLD_TRAN_STATUS => $status,
			YSOrderMeta::OLD_PAN_NO4     => $result->card['last4'] ?? '',
			YSOrderMeta::OLD_ERRDESC     => $result->is( YSPaymentResult::FAILED ) ? $result->message : '',
			YSOrderMeta::OLD_BANK_CODE   => $codes['bank'] ?? '',
			YSOrderMeta::OLD_ATM_NO      => 'atm' === ( $codes['type'] ?? '' ) ? $codes['number'] : '',
			YSOrderMeta::OLD_IBON_NO     => 'ibon' === ( $codes['type'] ?? '' ) ? $codes['number'] : '',
			YSOrderMeta::OLD_NEW_DATE    => $codes['issued_text'] ?? '',
			YSOrderMeta::OLD_DUE_DATE    => $codes['due_text'] ?? '',
			'barcode1'                   => $codes['bars'][0] ?? '',
			'barcode2'                   => $codes['bars'][1] ?? '',
			'barcode3'                   => $codes['bars'][2] ?? '',
		);
		foreach ( $values as $name => $value ) {
			if ( '' !== (string) $value ) {
				$order->update_meta_data( $name, $value );
			}
		}
	}

	/**
	 * 寫訂單備註，並且寄信給店家
	 *
	 * @param \WC_Order $order   訂單。
	 * @param string    $message 內容。
	 */
	private static function raise( $order, string $message ) {
		$order->add_order_note( $message );
		self::$alert = trim( self::$alert . "\n\n" . $message );
	}

	/**
	 * 已收到錢的付款現在是哪一種
	 *
	 * @param array $attempt 這一次付款。
	 */
	private static function money_state( array $attempt ): string {
		return in_array( $attempt['flag'], array( self::DUPLICATE, self::REVIEW ), true ) ? $attempt['flag'] : self::PAID;
	}

	/**
	 * 寫回這一次付款，並更新「還沒有結果」的記號
	 *
	 * @param \WC_Order $order   訂單。
	 * @param array     $attempt 這一次付款。
	 */
	private static function put( $order, array $attempt ) {
		YSAttempts::put( $order, $attempt );
		if ( ! YSAttempts::in_state( $order, YSAttempts::STATE_SENT ) ) {
			$order->delete_meta_data( YSOrderMeta::PENDING );
		}
	}

	/**
	 * 寫回並存檔
	 *
	 * WooCommerce 存好訂單才通知其他外掛；它們出錯時只留紀錄，否則給店家的信和後面的補查都會漏掉。真的沒有存到才往外丟。
	 *
	 * @param \WC_Order $order   訂單。
	 * @param array     $attempt 這一次付款。
	 * @throws \Throwable 沒有存到。
	 */
	private static function save( $order, array $attempt ) {
		self::put( $order, $attempt );
		try {
			$order->save();
		} catch ( \Throwable $e ) {
			$saved = YSOrderLock::fresh( $order->get_id() );
			if ( ! $saved || YSAttempts::get( $saved, $attempt['key'] ) !== $attempt ) {
				throw $e;
			}
			YSLogger::warning( '其他外掛處理訂單時發生錯誤', array( 'order' => $order->get_id(), 'attempt' => $attempt['key'], 'reason' => self::crash( $e ) ) );
			if ( $saved->get_status() !== $order->get_status() ) {
				// 舊版訂單儲存先寫付款紀錄，才寫訂單狀態，可能停在中間。
				/* translators: 1: order status, 2: error */
				self::raise( $order, sprintf( __( '其他外掛發生錯誤，訂單狀態沒有存成「%1$s」，請手動修改。錯誤內容：%2$s', 'ys-paynow-payment' ), wc_get_order_status_name( $order->get_status() ), self::crash( $e ) ) );
			}
		}
	}

	/**
	 * 其他外掛的錯誤內容與位置，看得出是哪一個外掛
	 *
	 * @param \Throwable $e 錯誤。
	 */
	public static function crash( \Throwable $e ): string {
		return $e->getMessage() . ' @ ' . str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $e->getFile() ) ) . ':' . $e->getLine();
	}
}
