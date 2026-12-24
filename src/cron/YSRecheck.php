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
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSSignals;

defined( 'ABSPATH' ) || exit;

final class YSRecheck {

	const HOOK  = 'ys_paynow_payment_recheck';
	const CLAIM = 'ys_paynow_payment_claim';
	const GROUP = 'ys-paynow-payment';

	/** 送出後幾秒查：5、15、30 分鐘，1、2、4、8、16、24 小時 */
	const STEPS = array( 300, 900, 1800, 3600, 7200, 14400, 28800, 57600, 86400 );

	/** 收到付款成功的通知卻沒有入帳時，幾秒後再查：1、5、15 分鐘，1、6、24 小時 */
	const CLAIM_STEPS = array( 60, 300, 900, 3600, 21600, 86400 );

	/** 過了時間幾秒還沒有執行，就當作網站的排程停了；流量少的網站要有人打開網頁才會執行，所以抓寬一點 */
	const STUCK_SECONDS = 7200;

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
		add_action( self::CLAIM, array( __CLASS__, 'run_claim' ), 10, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'hold_cancel' ), 20, 2 );
	}

	/**
	 * 送出付款後開始排查詢；5 分鐘內已經有的就不重複，排在更久以後的（同一筆隔一陣子才再送出）改成現在重新開始
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	public static function start( int $order_id, string $key ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$when = time() + self::STEPS[0];
		foreach ( array_keys( self::STEPS ) as $step ) {
			$args = array( $order_id, $key, $step );
			$next = as_next_scheduled_action( self::HOOK, $args, self::GROUP );
			if ( true === $next || ( $next && $next <= $when ) ) {
				return;
			}
			if ( $next ) {
				as_unschedule_all_actions( self::HOOK, $args, self::GROUP );
			}
		}
		self::schedule( $order_id, $key, 0, $when );
	}

	/**
	 * PayNow 說付款成功，這裡卻沒有記成已付款（通知來了但查不到、訂單正在處理、存不進去）：自己接著查，查到記好為止
	 *
	 * 官方沒有寫通知沒收好時會不會再送，不能只等它。訂單已經取消、以為沒付成或過期的，也一樣要查。
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	public static function claim( int $order_id, string $key ) {
		if ( ! self::has_schedule( $order_id, $key, self::CLAIM ) ) {
			self::schedule( $order_id, $key, 0, time() + self::CLAIM_STEPS[0], self::CLAIM );
		}
	}

	/**
	 * 排程執行：查一次
	 *
	 * 先排好下一次才開始查：這一次萬一中途當掉，後面照樣有人接著查。已經有結果的，下一次一開始就會停。
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param int    $step     第幾次。
	 */
	public static function run( $order_id, $key, $step = 0 ) {
		$order_id = (int) $order_id;
		$key      = (string) $key;
		$step     = (int) $step;
		$attempt  = self::attempt( $order_id, $key );
		if ( ! $attempt || self::is_settled( $attempt ) ) {
			return;
		}
		$is_last = ! self::plan_next( $order_id, $attempt, $step );

		YSSignals::saw( YSSignals::CHECKED );
		$was_paid = YSAttempts::STATE_PAID === $attempt['state'];
		try {
			$answer = self::query( $attempt );

			// 期限過了很久，PayNow 還是說沒有付款，才當作過期。
			if ( YSAttempts::STATE_WAITING === $attempt['state'] && $answer->is( YSPaymentResult::UNPAID, YSPaymentResult::WAITING ) && time() > self::last_check( $attempt ) ) {
				$answer = YSPaymentResult::make( YSPaymentResult::EXPIRED );
			}
			YSPaymentApplier::apply( $order_id, $key, $answer, 'recheck' );
		} catch ( YSLockBusyException $e ) {
			self::schedule( $order_id, $key, $step, time() + 120 );
			return;
		}

		$attempt = self::attempt( $order_id, $key );
		if ( $attempt && ! $was_paid && YSAttempts::STATE_PAID === $attempt['state'] && ! self::has_schedule( $order_id, $key, self::CLAIM ) ) {
			YSSignals::saw( YSSignals::FOUND, $attempt['route'] );
		}
		if ( ! $is_last || ! $attempt || self::is_settled( $attempt ) ) {
			return;
		}
		if ( YSAttempts::STATE_WAITING === $attempt['state'] && self::plan_next( $order_id, $attempt, $step ) ) {
			return; // 最後一次才查到已經取號，繼續等繳費。
		}
		self::give_up( $order_id, $attempt, $answer );
	}

	/**
	 * 排程執行：PayNow 說過付款成功，再查一次；最後還是沒有記好，就請店家核對
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param int    $step     第幾次。
	 */
	public static function run_claim( $order_id, $key, $step = 0 ) {
		$order_id = (int) $order_id;
		$key      = (string) $key;
		$step     = (int) $step;
		$order    = wc_get_order( $order_id );
		$attempt  = $order ? YSAttempts::get( $order, $key ) : null;
		// 舊外掛送出的付款沒有紀錄；通知來的時候訂單正在處理，就還沒有補。
		$is_old = $order && ! $attempt && (string) $order->get_order_number() === $key;
		if ( ! $is_old && ( ! $attempt || YSAttempts::STATE_PAID === $attempt['state'] ) ) {
			return;
		}
		$is_last = ! isset( self::CLAIM_STEPS[ $step + 1 ] );
		if ( ! $is_last ) {
			self::schedule( $order_id, $key, $step + 1, time() + self::CLAIM_STEPS[ $step + 1 ] - self::CLAIM_STEPS[ $step ], self::CLAIM );
		}

		YSSignals::saw( YSSignals::CHECKED );
		$answer = YSPaymentResult::make( YSPaymentResult::UNKNOWN );
		try {
			$attempt = $is_old ? YSAttempts::get( YSAttempts::adopt( $order ), $key ) : $attempt;
			$answer  = self::query( $attempt );
			YSPaymentApplier::apply( $order_id, $key, $answer, 'claim' );
		} catch ( \Throwable $e ) {
			// 訂單還在處理，或其他外掛出錯：等下一次。最後一次要往下走，才能告訴店家。
			if ( ! $is_last && ! $e instanceof YSLockBusyException ) {
				throw $e; // 讓排程記下是哪裡出錯。
			}
			YSLogger::warning( '接著查的這一次沒有完成', array( 'order' => $order_id, 'attempt' => $key, 'reason' => YSPaymentApplier::crash( $e ) ) );
		}

		$order   = wc_get_order( $order_id );
		$attempt = $order ? YSAttempts::get( $order, $key ) : null;
		if ( ! $is_last || ! $order || ( $attempt && YSAttempts::STATE_PAID === $attempt['state'] ) ) {
			return;
		}
		if ( $attempt && YSAttempts::STATE_WAITING === $attempt['state'] ) {
			self::start( $order_id, $key ); // PayNow 說還在等繳費：交回一般的補查，查到期限過後。
			return;
		}
		if ( YSPaymentApplier::is_paid( $order ) ) {
			/* translators: %s: payment number */
			$message = __( 'PayNow 說過這筆付款成功了（單號 %s），但是過了 24 小時還是沒有記到訂單上。這張訂單已經是付清的，請到 PayNow 核對客人有沒有付兩次；有的話，退掉其中一筆。', 'ys-paynow-payment' );
		} elseif ( $answer->is( YSPaymentResult::PAID ) ) {
			/* translators: %s: payment number */
			$message = __( 'PayNow 已經收到這筆付款（單號 %s），但是訂單一直沒有存成已付款，可能是資料庫或其他外掛出錯。請先排除問題，再到訂單頁按「向 PayNow 查詢」重新入帳；還是不行，核對後把訂單改成「處理中」。', 'ys-paynow-payment' );
		} else {
			/* translators: %s: payment number */
			$message = __( 'PayNow 說過這筆付款成功了（單號 %s），但是過了 24 小時還是沒有確認。請到 PayNow 核對有沒有收到這筆錢；有收到，就到訂單頁按「向 PayNow 查詢」，還是不行再把訂單改成「處理中」。', 'ys-paynow-payment' );
			if ( $order->has_status( 'on-hold' ) ) {
				$message .= __( '沒有收到，把訂單改成「失敗」，就能重新扣款或請客人付款。', 'ys-paynow-payment' );
			}
		}
		self::tell( $order_id, sprintf( $message, $key ) );
	}

	/**
	 * PayNow 說過這一次付款成功，這裡還沒有記好，正在接著查
	 *
	 * @param int   $order_id 訂單編號。
	 * @param array $attempt  這一次付款。
	 */
	public static function is_claimed( int $order_id, array $attempt ): bool {
		return YSAttempts::STATE_PAID !== $attempt['state'] && self::has_schedule( $order_id, $attempt['key'], self::CLAIM );
	}

	/**
	 * 這張訂單有沒有 PayNow 說付過款、這裡還沒有記好的
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function has_claim( $order ): bool {
		foreach ( YSAttempts::all( $order ) as $attempt ) {
			if ( self::is_claimed( $order->get_id(), $attempt ) ) {
				return true;
			}
		}
		return false;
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

		// PayNow 說付過款、還沒有記好的先看，不管先前判成什麼。其他的從最近送出的看起，只看三次，更早的由排程處理。
		$claimed = array_filter(
			YSAttempts::all( $order ),
			function ( $attempt ) use ( $order_id ) {
				return self::is_claimed( $order_id, $attempt );
			}
		);
		$recent  = YSAttempts::unsettled( $order );
		uasort(
			$recent,
			function ( $a, $b ) {
				return (int) $b['sent'] <=> (int) $a['sent'];
			}
		);
		$state  = 'clear';
		$silent = array();
		foreach ( $claimed + array_slice( $recent, 0, 3, true ) as $attempt ) {
			$is_onsite = YSAttempts::ONSITE === $attempt['route'];
			$age       = time() - (int) $attempt['sent'];
			$is_new    = $age < ( $attempt['auto'] ? DAY_IN_SECONDS : self::HOLD_SECONDS );
			// PayNow 沒有回應時不再問更早的，避免顧客等太久；剛送出的站內付還不確定就要擋，一定要問。
			if ( isset( $silent[ $attempt['route'] ] ) && ! ( $is_onsite && $is_new ) ) {
				continue;
			}

			$outcome = self::check( $order_id, $attempt, 'before_pay' );
			if ( in_array( $outcome, YSPaymentApplier::MONEY_IN, true ) || ( $is_onsite && YSPaymentApplier::WAITING === $outcome ) ) {
				return 'done';
			}
			// PayNow 說付過款，只是還沒有記好：這時不管查到什麼，都不能讓他再付一次。
			if ( self::is_claimed( $order_id, $attempt ) ) {
				return 'wait';
			}
			// 顧客從跳轉付款頁按上一頁回來，是要改用別的方式付，不需要擋。
			if ( $is_onsite ) {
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
				$silent[ $attempt['route'] ] = true;
			}
		}

		return $state;
	}

	/**
	 * 還不確定有沒有付款、PayNow 說付過款還沒有記好，或客人取過號、還沒過期時，先不讓 WooCommerce 自動取消訂單
	 *
	 * @param bool      $cancel 是否取消。
	 * @param \WC_Order $order  訂單。
	 */
	public static function hold_cancel( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof \WC_Order ) {
			return $cancel;
		}

		if ( self::has_claim( $order ) ) {
			return false;
		}
		foreach ( YSAttempts::in_state( $order, YSAttempts::STATE_SENT, YSAttempts::STATE_WAITING ) as $key => $attempt ) {
			$until = YSAttempts::STATE_SENT === $attempt['state'] ? (int) $attempt['sent'] + DAY_IN_SECONDS : self::last_check( $attempt );
			if ( time() < $until ) {
				if ( ! self::has_schedule( $order->get_id(), (string) $key ) ) {
					self::schedule( $order->get_id(), (string) $key, 3, time() + 30 );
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

	/** 到時間的查詢一直沒有執行：網站的排程停了 */
	public static function is_stuck(): bool {
		return function_exists( 'as_get_scheduled_actions' ) && as_get_scheduled_actions(
			array(
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => time() - self::STUCK_SECONDS,
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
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
	 * 讀一次付款；訂單已經刪除時是 null
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 */
	private static function attempt( int $order_id, string $key ): ?array {
		$order = wc_get_order( $order_id );
		return $order ? YSAttempts::get( $order, $key ) : null;
	}

	/**
	 * 不用再查了：查證過已付款，或過了繳費期限
	 *
	 * 看起來沒付成的也要查滿一天：顧客可能還停在 PayNow 的付款頁，晚一點才付，或按上一頁再刷一次。
	 *
	 * @param array $attempt 這一次付款。
	 */
	private static function is_settled( array $attempt ): bool {
		return YSAttempts::STATE_EXPIRED === $attempt['state'] || ( YSAttempts::STATE_PAID === $attempt['state'] && $attempt['confirmed'] );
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
		$can_ask = YSAttempts::ONSITE === $attempt['route'] || YSRedirectApi::can_query();

		if ( YSAttempts::STATE_PAID === $attempt['state'] ) {
			if ( $answer->is( YSPaymentResult::UNPAID, YSPaymentResult::FAILED ) ) {
				/* translators: %s: payment number */
				$message = __( '訂單收到付款成功的通知（單號 %s），但是向 PayNow 查詢時沒有這筆成功的付款。出貨前請到 PayNow 核對。', 'ys-paynow-payment' );
			}
		} elseif ( self::is_claimed( $order_id, $attempt ) ) {
			return; // 還在接著查；最後由那邊告訴店家。
		} elseif ( YSAttempts::STATE_WAITING === $attempt['state'] && $can_ask ) {
			/* translators: %s: payment number */
			$message = __( '繳費期限已經過了，還是問不到 PayNow 客人有沒有繳費（單號 %s）。請到 PayNow 核對，再決定要不要取消訂單。', 'ys-paynow-payment' );
		} elseif ( YSAttempts::STATE_SENT === $attempt['state'] && $can_ask ) {
			if ( $answer->is( YSPaymentResult::PROCESSING ) && $attempt['auto'] ) {
				/* translators: %s: payment number */
				$message = __( '自動扣款送出後 24 小時，PayNow 還是顯示「處理中」（單號 %s），目前不會再扣。請到 PayNow 核對：有扣到，把訂單改成「處理中」；沒有扣到，把訂單改成「失敗」，就能重新扣款或請客人付款。', 'ys-paynow-payment' );
			} elseif ( $answer->is( YSPaymentResult::PROCESSING ) ) {
				// 客人離開銀行驗證頁很常見，只寫在訂單，不寄信。
				/* translators: %s: payment number */
				$message = __( '顧客送出付款後 24 小時，PayNow 還是顯示「處理中」（單號 %s），通常是沒有做完銀行驗證。如果客人說已經扣款，請到 PayNow 核對。', 'ys-paynow-payment' );
				$mail    = false;
			} else {
				/* translators: %s: payment number */
				$message = __( '付款送出後 24 小時，還是查不到結果（單號 %s）。請到 PayNow 核對有沒有扣款。', 'ys-paynow-payment' );
			}
		}

		if ( '' !== $message ) {
			self::tell( $order_id, sprintf( $message, $attempt['key'] ), $mail );
		}
	}

	/**
	 * 請店家核對：寫訂單備註，並且寄信
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $message  內容。
	 * @param bool   $mail     要不要寄信。
	 */
	private static function tell( int $order_id, string $message, bool $mail = true ) {
		wc_get_order( $order_id )->add_order_note( $message );
		if ( $mail ) {
			YSNotifier::shop( $order_id, $message );
		}
	}

	/**
	 * 排好一般補查的下一次；已經是最後一次時不排，回 false
	 *
	 * @param int   $order_id 訂單編號。
	 * @param array $attempt  這一次付款。
	 * @param int   $step     現在是第幾次。
	 */
	private static function plan_next( int $order_id, array $attempt, int $step ): bool {
		if ( YSAttempts::STATE_WAITING === $attempt['state'] ) {
			if ( time() > self::last_check( $attempt ) + DAY_IN_SECONDS * 3 ) {
				return false;
			}
			// 大多在取號後一天內繳費，這段時間查得勤一點。
			$when = time() + ( time() - (int) $attempt['sent'] < DAY_IN_SECONDS ? 1 : 6 ) * HOUR_IN_SECONDS;
		} else {
			++$step;
			if ( ! isset( self::STEPS[ $step ] ) ) {
				return false;
			}
			$when = max( time() + 60, (int) $attempt['sent'] + self::STEPS[ $step ] );
		}

		// 訂單正在處理而晚兩分鐘重查的那一次，下一次已經排好了。
		$planned = array(
			'hook'     => self::HOOK,
			'args'     => array( $order_id, $attempt['key'], $step ),
			'group'    => self::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);
		if ( ! as_get_scheduled_actions( $planned, 'ids' ) ) {
			self::schedule( $order_id, $attempt['key'], $step, $when );
		}
		return true;
	}

	/**
	 * 排一次查詢
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param int    $step     第幾次。
	 * @param int    $when     時間。
	 * @param string $hook     HOOK 或 CLAIM。
	 */
	private static function schedule( int $order_id, string $key, int $step, int $when, string $hook = self::HOOK ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, $hook, array( $order_id, $key, $step ), self::GROUP );
		}
	}

	/**
	 * 這一次付款是否已經排了查詢
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $key      付款單號。
	 * @param string $hook     HOOK 或 CLAIM。
	 */
	private static function has_schedule( int $order_id, string $key, string $hook = self::HOOK ): bool {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		foreach ( array_keys( self::CLAIM === $hook ? self::CLAIM_STEPS : self::STEPS ) as $step ) {
			if ( as_has_scheduled_action( $hook, array( $order_id, $key, $step ), self::GROUP ) ) {
				return true;
			}
		}
		return false;
	}
}
