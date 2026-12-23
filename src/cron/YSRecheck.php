<?php
/**
 * 主動向 PayNow 補查付款結果
 *
 * PayNow 的通知可能沒送到、顧客可能沒回到網站，所以每一次送出付款都排查詢，直到有結果。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\cron;

use yangsheep\paynow\payment\api\YSIntentReader;
use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\api\YSRedirectApi;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\handlers\YSNotifier;
use yangsheep\paynow\payment\handlers\YSPaymentApplier;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;

defined( 'ABSPATH' ) || exit;

final class YSRecheck {

	const HOOK  = 'ys_paynow_payment_recheck';
	const GROUP = 'ys-paynow-payment';

	/** 送出後幾秒查：5 分、15 分、1 小時、6 小時、24 小時 */
	const STEPS = array( 300, 900, 3600, 21600, 86400 );

	/** 送出後多久內沒有答案，就先不讓顧客再付一次；自動扣款沒有顧客在場，等一天 */
	const HOLD_SECONDS = 900;

	/**
	 * 掛上排程與取消保護
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'hold_cancel' ), 20, 2 );
	}

	/**
	 * 送出付款後開始排查詢；已經排了就不重複
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	public static function start( int $order_id, string $key ) {
		if ( ! self::has_schedule( $order_id, $key ) ) {
			self::schedule( $order_id, $key, 0, time() + self::STEPS[0] );
		}
	}

	/**
	 * 排程執行：查一次，沒有結果就排下一次
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param int    $step     第幾次。
	 */
	public static function run( $order_id, $key, $step = 0 ) {
		$order   = wc_get_order( (int) $order_id );
		$attempt = $order ? YSAttempts::get( $order, (string) $key ) : null;

		if ( ! $attempt || self::is_settled( $attempt ) ) {
			return;
		}

		$step = (int) $step;
		try {
			$answer = self::query( $attempt );

			// 期限過了很久，PayNow 也說沒有付款，才當作過期。
			if ( YSAttempts::STATE_WAITING === $attempt['state'] && $answer->is( YSPaymentResult::UNPAID ) && time() > self::last_check( $attempt ) ) {
				$answer = YSPaymentResult::make( YSPaymentResult::EXPIRED );
			}
			YSPaymentApplier::apply( (int) $order_id, $key, $answer, 'recheck' );
		} catch ( YSLockBusyException $e ) {
			self::schedule( (int) $order_id, $key, $step, time() + 120 );
			return;
		}

		$order   = wc_get_order( (int) $order_id );
		$attempt = $order ? YSAttempts::get( $order, (string) $key ) : null;
		if ( ! $attempt || self::is_settled( $attempt ) ) {
			return;
		}

		if ( YSAttempts::STATE_WAITING === $attempt['state'] ) {
			if ( time() <= self::last_check( $attempt ) + DAY_IN_SECONDS * 3 ) {
				self::schedule( (int) $order_id, $key, $step, time() + DAY_IN_SECONDS );
			}
			return;
		}

		if ( isset( self::STEPS[ $step + 1 ] ) ) {
			self::schedule( (int) $order_id, $key, $step + 1, max( time() + 60, (int) $attempt['sent'] + self::STEPS[ $step + 1 ] ) );
			return;
		}

		self::give_up( (int) $order_id, $attempt, $answer );
	}

	/**
	 * 立刻查一次並處理
	 *
	 * @param int    $order_id 訂單編號。
	 * @param array  $attempt  這一次付款。
	 * @param string $source   來源。
	 */
	public static function check( int $order_id, array $attempt, string $source ): string {
		return YSPaymentApplier::apply( $order_id, $attempt['key'], self::query( $attempt ), $source );
	}

	/**
	 * 讓顧客再付一次之前，先弄清楚前面送出的有沒有付成
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $except   這一次的單號。
	 * @param bool   $again    顧客說前一次沒有完成（例如銀行驗證按了上一頁）。
	 * @return string done＝已付款或已取號；wait＝還不確定，先不要再付；clear＝可以付。
	 */
	public static function settle( int $order_id, string $except = '', bool $again = false ): string {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return 'wait';
		}

		// 更早的已經由排程處理，只看最近三次；PayNow 沒有回應時也不再問下一次，避免顧客等太久。
		$silent = array();
		foreach ( array_slice( YSAttempts::in_state( $order, YSAttempts::STATE_SENT ), -3, null, true ) as $key => $attempt ) {
			if ( $key === $except || isset( $silent[ $attempt['route'] ] ) ) {
				continue;
			}

			$age     = time() - (int) $attempt['sent'];
			$outcome = self::check( $order_id, $attempt, 'before_pay' );

			if ( in_array( $outcome, array_merge( YSPaymentApplier::MONEY_IN, array( YSPaymentApplier::WAITING ) ), true ) ) {
				return 'done';
			}
			// 跳轉付款頁的顧客按上一頁回來時，PayNow 還沒有交易，不需要擋。
			if ( YSAttempts::ONSITE === $attempt['route'] ) {
				$is_open = YSPaymentApplier::UNKNOWN === $outcome
					|| ( YSPaymentApplier::PROCESSING === $outcome && ( ! $again || $attempt['auto'] ) );
				if ( ( $is_open && $age < ( $attempt['auto'] ? DAY_IN_SECONDS : self::HOLD_SECONDS ) )
					|| ( YSPaymentApplier::UNPAID === $outcome && $age < 60 ) ) {
					return 'wait';
				}
			}
			if ( YSPaymentApplier::UNKNOWN === $outcome ) {
				$silent[ $attempt['route'] ] = true;
			}
		}

		return 'clear';
	}

	/**
	 * 還不確定有沒有付款時，先不讓 WooCommerce 自動取消訂單
	 *
	 * @param bool      $cancel 是否取消。
	 * @param \WC_Order $order  訂單。
	 */
	public static function hold_cancel( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof \WC_Order ) {
			return $cancel;
		}

		foreach ( YSAttempts::in_state( $order, YSAttempts::STATE_SENT ) as $key => $attempt ) {
			if ( time() - (int) $attempt['sent'] < DAY_IN_SECONDS ) {
				if ( ! self::has_schedule( $order->get_id(), $key ) ) {
					self::schedule( $order->get_id(), $key, 2, time() + 30 );
				}
				return false;
			}
		}
		return $cancel;
	}

	/**
	 * 停用外掛時清掉排程
	 */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * 向 PayNow 查
	 *
	 * @param array $attempt 這一次付款。
	 */
	private static function query( array $attempt ): YSPaymentResult {
		if ( YSAttempts::ONSITE === $attempt['route'] ) {
			return YSIntentReader::query( $attempt['intent'], $attempt['env'] );
		}

		$result = YSRedirectApi::query( $attempt['key'], $attempt['env'] );

		// 先取號的付款方式，「沒有完成」是還沒繳費，不是失敗。
		if ( $result->is( YSPaymentResult::FAILED ) && YSRedirectGateway::is_offline( $attempt['gateway'] ) ) {
			$result->state = YSPaymentResult::UNPAID;
		}
		return $result;
	}

	/**
	 * 不用再查了
	 *
	 * @param array $attempt 這一次付款。
	 */
	private static function is_settled( array $attempt ): bool {
		switch ( $attempt['state'] ) {
			case YSAttempts::STATE_PAID:
				return (bool) $attempt['confirmed'];
			case YSAttempts::STATE_FAILED:
				// 顧客可能在 PayNow 頁面按上一頁再刷一次，一小時內繼續看。
				return time() - (int) $attempt['sent'] >= HOUR_IN_SECONDS;
			case YSAttempts::STATE_SENT:
			case YSAttempts::STATE_WAITING:
				return false;
		}
		return true;
	}

	/**
	 * 等繳費的付款查到什麼時候為止（超商條碼要好幾天才會回報）
	 *
	 * @param array $attempt 這一次付款。
	 */
	private static function last_check( array $attempt ): int {
		$due   = (int) $attempt['due'];
		$due   = $due ? $due : (int) $attempt['sent'] + 14 * DAY_IN_SECONDS;
		$grace = 'paynow-barcode' === $attempt['gateway'] ? 3 : 1;
		return $due + $grace * DAY_IN_SECONDS;
	}

	/**
	 * 查完所有次數還是沒有答案
	 *
	 * @param int             $order_id 訂單編號。
	 * @param array           $attempt  這一次付款。
	 * @param YSPaymentResult $answer   最後一次的答案。
	 */
	private static function give_up( int $order_id, array $attempt, YSPaymentResult $answer ) {
		$message = '';

		if ( YSAttempts::STATE_PAID === $attempt['state'] ) {
			if ( $answer->is( YSPaymentResult::UNPAID, YSPaymentResult::FAILED ) ) {
				/* translators: %s: payment number */
				$message = sprintf( __( '訂單收到付款成功的通知（單號 %s），但是向 PayNow 查詢時沒有這筆成功的付款。出貨前請到 PayNow 核對。', 'ys-paynow-payment' ), $attempt['key'] );
			}
		} elseif ( YSAttempts::ONSITE === $attempt['route'] || YSRedirectApi::can_query() ) {
			/* translators: %s: payment number */
			$message = sprintf( __( '顧客送出付款後 24 小時，還是查不到結果（單號 %s）。請到 PayNow 核對有沒有扣款。', 'ys-paynow-payment' ), $attempt['key'] );
		}

		if ( '' !== $message ) {
			$order = wc_get_order( $order_id );
			$order->add_order_note( $message );
			YSNotifier::shop( $order_id, $message );
		}
	}

	/**
	 * 排一次查詢
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param int    $step     第幾次。
	 * @param int    $when     時間。
	 */
	private static function schedule( int $order_id, string $key, int $step, int $when ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, self::HOOK, array( $order_id, $key, $step ), self::GROUP );
		}
	}

	/**
	 * 這一次付款是否已經排了查詢
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	private static function has_schedule( int $order_id, string $key ): bool {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}
		foreach ( array_keys( self::STEPS ) as $step ) {
			if ( as_next_scheduled_action( self::HOOK, array( $order_id, $key, $step ), self::GROUP ) ) {
				return true;
			}
		}
		return false;
	}
}
