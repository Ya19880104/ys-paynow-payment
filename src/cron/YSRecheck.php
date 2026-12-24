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
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;

defined( 'ABSPATH' ) || exit;

final class YSRecheck {

	const HOOK  = 'ys_paynow_payment_recheck';
	const GROUP = 'ys-paynow-payment';

	/** 送出後幾秒查：5 分、15 分、1 小時、6 小時、24 小時 */
	const STEPS = array( 300, 900, 3600, 21600, 86400 );

	/** 送出後多久內沒有答案，就先不讓顧客再付一次；自動扣款沒有顧客在場，等一天 */
	const HOLD_SECONDS = 900;

	/** 剛送出多久之內，PayNow 可能還沒有建立交易，查到「沒有付款」不能算數 */
	const START_SECONDS = 60;

	/** 停用外掛時，還沒做完的排程記在這個設定 */
	const PAUSED = 'paused_actions';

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

			// 期限過了很久，PayNow 還是說沒有付款，才當作過期。
			if ( YSAttempts::STATE_WAITING === $attempt['state'] && $answer->is( YSPaymentResult::UNPAID, YSPaymentResult::WAITING ) && time() > self::last_check( $attempt ) ) {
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
				return;
			}
		} elseif ( isset( self::STEPS[ $step + 1 ] ) ) {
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
	 * @param int $order_id 訂單編號。
	 * @return string done＝已付款或已取號；wait＝還不確定，先不要再付；
	 *                open＝PayNow 還在等前一次做完（例如銀行驗證按了上一頁），顧客可以說要重新付款；clear＝可以付。
	 */
	public static function settle( int $order_id ): string {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return 'wait';
		}

		// 更早的已經由排程處理，只看最近三次；PayNow 沒有回應時也不再問下一次，避免顧客等太久。
		$since  = time();
		$state  = 'clear';
		$silent = array();
		foreach ( array_slice( YSAttempts::unsettled( $order ), -3, null, true ) as $attempt ) {
			if ( isset( $silent[ $attempt['route'] ] ) ) {
				continue;
			}

			$age     = time() - (int) $attempt['sent'];
			$is_new  = $age < ( $attempt['auto'] ? DAY_IN_SECONDS : self::HOLD_SECONDS );
			$outcome = self::check( $order_id, $attempt, 'before_pay' );

			if ( in_array( $outcome, YSPaymentApplier::MONEY_IN, true ) ) {
				return 'done';
			}
			// 顧客從跳轉付款頁按上一頁回來，是要改用別的方式付，不需要擋。
			if ( YSAttempts::ONSITE === $attempt['route'] ) {
				if ( YSPaymentApplier::WAITING === $outcome ) {
					return 'done';
				}
				$is_starting = YSAttempts::STATE_SENT === $attempt['state'] && $age < self::START_SECONDS;
				if ( ( YSPaymentApplier::UNKNOWN === $outcome && $is_new ) || ( YSPaymentApplier::UNPAID === $outcome && $is_starting ) ) {
					return 'wait';
				}
				if ( YSPaymentApplier::PROCESSING === $outcome && $is_new && $attempt['auto'] ) {
					return 'wait';
				}
				if ( YSPaymentApplier::PROCESSING === $outcome && $is_new && ! $attempt['let_go'] ) {
					$state = 'open';
				}
			}
			if ( YSPaymentApplier::UNKNOWN === $outcome ) {
				// PayNow 說付過了，但訂單剛好沒有存到：會改成「剛剛送出」等下一次入帳，這時不能讓他再付一次。
				if ( YSAttempts::sent_since( YSOrderLock::fresh( $order_id ), $since ) ) {
					return 'wait';
				}
				$silent[ $attempt['route'] ] = true;
			}
		}

		return $state;
	}

	/**
	 * 還不確定有沒有付款，或客人取過號、還沒過期時，先不讓 WooCommerce 自動取消訂單
	 *
	 * @param bool      $cancel 是否取消。
	 * @param \WC_Order $order  訂單。
	 */
	public static function hold_cancel( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof \WC_Order ) {
			return $cancel;
		}

		foreach ( YSAttempts::in_state( $order, YSAttempts::STATE_SENT, YSAttempts::STATE_WAITING ) as $key => $attempt ) {
			$until = YSAttempts::STATE_SENT === $attempt['state'] ? (int) $attempt['sent'] + DAY_IN_SECONDS : self::last_check( $attempt );
			if ( time() < $until ) {
				if ( ! self::has_schedule( $order->get_id(), (string) $key ) ) {
					self::schedule( $order->get_id(), (string) $key, 2, time() + 30 );
				}
				return false;
			}
		}
		return $cancel;
	}

	/**
	 * 停用外掛時清掉排程（補查、退款進度、晚點再扣的續訂），先記下來
	 */
	public static function pause() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$list = array();
		$find = array(
			'group'    => self::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		);
		foreach ( as_get_scheduled_actions( $find ) as $action ) {
			$list[] = array( $action->get_hook(), $action->get_args() );
		}
		YSOptions::set( self::PAUSED, $list );
		as_unschedule_all_actions( '', array(), self::GROUP );
	}

	/**
	 * 重新啟用時接著做；停用期間 PayNow 的通知收不到，所以馬上全部查一次
	 */
	public static function resume() {
		$list = YSOptions::get( self::PAUSED, array() );
		if ( ! is_array( $list ) || ! $list || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		foreach ( $list as $i => $action ) {
			as_schedule_single_action( time() + 60 + $i, $action[0], $action[1], self::GROUP );
		}
		YSOptions::set( self::PAUSED, array() );
	}

	/**
	 * 向 PayNow 查
	 *
	 * @param array $attempt 這一次付款。
	 */
	public static function query( array $attempt ): YSPaymentResult {
		if ( YSAttempts::ONSITE === $attempt['route'] ) {
			return YSIntentReader::query( $attempt['intent'], $attempt['env'] );
		}

		$result = YSRedirectApi::query( $attempt['key'], $attempt['env'] );

		// 先取號的付款方式，「沒有完成」不是失敗：PayNow 有交易編號代表取過號、還沒繳費，沒有代表還沒取號。
		if ( $result->is( YSPaymentResult::FAILED, YSPaymentResult::UNPAID ) && YSRedirectGateway::is_offline( $attempt['gateway'] ) ) {
			$result->state = '' !== $result->txn ? YSPaymentResult::WAITING : YSPaymentResult::UNPAID;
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
			case YSAttempts::STATE_FAILED: // 顧客可能在 PayNow 頁面按上一頁再刷一次。
			case YSAttempts::STATE_NEW:    // 送出過又改回「可以付款」的，PayNow 可能晚一點才出現。
				return time() - (int) $attempt['sent'] >= YSAttempts::WATCH_SECONDS;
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
		$mail    = true;

		if ( YSAttempts::STATE_PAID === $attempt['state'] ) {
			if ( $answer->is( YSPaymentResult::UNPAID, YSPaymentResult::FAILED ) ) {
				/* translators: %s: payment number */
				$message = __( '訂單收到付款成功的通知（單號 %s），但是向 PayNow 查詢時沒有這筆成功的付款。出貨前請到 PayNow 核對。', 'ys-paynow-payment' );
			}
		} elseif ( YSAttempts::ONSITE === $attempt['route'] || YSRedirectApi::can_query() ) {
			if ( YSAttempts::STATE_WAITING === $attempt['state'] ) {
				/* translators: %s: payment number */
				$message = __( '繳費期限已經過了，還是問不到 PayNow 客人有沒有繳費（單號 %s）。請到 PayNow 核對，再決定要不要取消訂單。', 'ys-paynow-payment' );
			} elseif ( $answer->is( YSPaymentResult::PROCESSING ) && $attempt['auto'] ) {
				/* translators: %s: payment number */
				$message = __( '自動扣款送出後 24 小時，PayNow 還是顯示「處理中」（單號 %s），目前不會再扣。請到 PayNow 核對：有扣到，把訂單改成「處理中」；沒有扣到，把訂單改成「失敗」，就能重新扣款或請客人付款。', 'ys-paynow-payment' );
			} elseif ( $answer->is( YSPaymentResult::PROCESSING ) ) {
				// 客人離開銀行驗證頁很常見，只寫在訂單，不寄信。
				/* translators: %s: payment number */
				$message = __( '顧客送出付款後 24 小時，PayNow 還是顯示「處理中」（單號 %s），通常是沒有做完銀行驗證。如果客人說已經扣款，請到 PayNow 核對。', 'ys-paynow-payment' );
				$mail    = false;
			} elseif ( $answer->is( YSPaymentResult::PAID ) ) {
				/* translators: %s: payment number */
				$message = __( 'PayNow 已經收到這筆付款（單號 %s），但是訂單一直沒有存成已付款，可能是資料庫或其他外掛出錯。請先排除問題，再到訂單頁按「向 PayNow 查詢」重新入帳；還是不行，核對後把訂單改成「處理中」。', 'ys-paynow-payment' );
			} else {
				/* translators: %s: payment number */
				$message = __( '付款送出後 24 小時，還是查不到結果（單號 %s）。請到 PayNow 核對有沒有扣款。', 'ys-paynow-payment' );
			}
		}

		if ( '' !== $message ) {
			$message = sprintf( $message, $attempt['key'] );
			wc_get_order( $order_id )->add_order_note( $message );
			if ( $mail ) {
				YSNotifier::shop( $order_id, $message );
			}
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
