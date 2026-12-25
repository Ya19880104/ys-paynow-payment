<?php
/**
 * 退款：站內付與跳轉付款共用
 *
 * 先在訂單記下要退多少，才送給 PayNow。送出後斷線、不知道有沒有退成功時，擋住下一次退款，
 * 直到從 PayNow 查到答案，或店家自己確認過。PayNow 沒有退款通知，處理中的由排程追。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\handlers;

use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\api\YSRedirectApi;
use yangsheep\paynow\payment\api\YSRefundCodes;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSRefunds {

	const HOOK   = 'ys_paynow_payment_refund_check';
	const ANSWER = 'ys_paynow_refund_answer';

	/** 處理中的退款幾秒後查：10 分、1 小時、6 小時、1 天、3 天、7 天 */
	const STEPS = array( 600, 3600, 21600, 86400, 259200, 604800 );

	/** 送出後幾秒內可能還在等 PayNow 回應：過了才請店家回答有沒有退，才判斷 WooCommerce 有沒有登記 */
	const ANSWER_AFTER = 180;

	const SENT       = 'sent';        // 送出了，不知道結果
	const PROCESSING = 'processing';  // PayNow 收到了，處理中
	const DONE       = 'done';        // 已退款
	const REFUSED    = 'refused';     // 沒有退款

	/** @var array<int,float> 這次退款之前，訂單已經登記的退款總額 */
	private static $before = array();

	/**
	 * 掛上排程與訂單頁按鈕
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'follow_up' ), 10, 3 );
		add_action( 'woocommerce_before_order_refund_object_save', array( __CLASS__, 'remember' ) );
		add_action( 'admin_post_' . self::ANSWER, array( __CLASS__, 'answer' ) );
	}

	/*
	|----------------------------------------------------------------------
	| 退款
	|----------------------------------------------------------------------
	*/

	/**
	 * 記下這次退款之前登記過多少；WooCommerce 會先存這次的退款，才呼叫 refund()
	 *
	 * @param \WC_Order_Refund $refund 即將存檔的退款。
	 */
	public static function remember( $refund ) {
		$order = $refund->get_id() ? false : wc_get_order( $refund->get_parent_id() );
		if ( $order instanceof \WC_Order ) {
			self::$before[ $order->get_id() ] = array_sum( self::booked( $order ) );
		}
	}

	/**
	 * 要退的是哪一次付款；不能從這裡退時回 null
	 *
	 * 舊外掛收的款沒有付款紀錄，用訂單上的 PayNow 交易編號補出來。
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function payment_of( $order ): ?array {
		$paid = YSAttempts::paid( $order );
		if ( ! $paid && YSRedirectGateway::knows( $order->get_payment_method() ) && $order->get_date_paid() ) {
			$txn  = (string) $order->get_meta( YSOrderMeta::OLD_TRAN_ID );
			$paid = YSAttempts::make(
				array(
					'key'     => (string) $order->get_order_number(),
					'route'   => YSAttempts::REDIRECT,
					'gateway' => $order->get_payment_method(),
					'env'     => YSOptions::redirect_env(),
					'amount'  => YSAmount::of_order( $order ),
					'txn'     => '' !== $txn ? $txn : (string) $order->get_transaction_id(),
				)
			);
		}
		if ( ! $paid ) {
			return null;
		}
		return '' !== ( YSAttempts::ONSITE === $paid['route'] ? $paid['intent'] : $paid['txn'] ) ? $paid : null;
	}

	/**
	 * 這次付款退款時，PayNow 要不要知道退到哪個帳戶
	 *
	 * @param array $paid 那一次付款。
	 */
	public static function needs_bank( array $paid ): bool {
		return in_array( $paid['gateway'], array( YSOnsiteGateway::ATM, YSOnsiteGateway::CVS ), true );
	}

	/**
	 * 退款
	 *
	 * @param int        $order_id 訂單編號。
	 * @param float|null $amount   金額。
	 * @param string     $reason   原因。
	 * @return true|\WP_Error
	 */
	public static function refund( int $order_id, $amount, string $reason ) {
		$before = self::$before[ $order_id ] ?? null;
		unset( self::$before[ $order_id ] );
		$whole = YSAmount::parse( (float) $amount );
		if ( ! $whole ) {
			return self::error( __( 'PayNow 只能退整數金額，請輸入沒有小數的金額。', 'ys-paynow-payment' ) );
		}

		$order = wc_get_order( $order_id );
		$paid  = $order ? self::payment_of( $order ) : null;
		if ( ! $paid ) {
			return self::error( __( '這張訂單沒有 PayNow 的付款紀錄，不能從這裡退款，請到 PayNow 後台處理。', 'ys-paynow-payment' ) );
		}
		$bank = self::needs_bank( $paid ) ? (array) $order->get_meta( YSOrderMeta::REFUND_BANK ) : array();
		if ( self::needs_bank( $paid ) && empty( $bank['account'] ) ) {
			return self::error( __( '虛擬帳號與超商付款要退到客人的銀行帳戶：請先在這一頁的「PayNow 付款資料」填好退款帳戶並儲存，再按退款。', 'ys-paynow-payment' ) );
		}

		$open = self::unfinished( $order );
		if ( $open ) {
			/* translators: %s: amount */
			return self::error( sprintf( __( '前一次退款 NT$%s 還沒有確定結果，為避免重複退款，先不送出這一筆。請按「PayNow 付款資料」裡的「向 PayNow 查詢」，查到有退款會自動補登。', 'ys-paynow-payment' ), number_format( $open['amount'] ) ) );
		}

		if ( self::is_refunded_elsewhere( $order, $paid, $whole ) ) {
			return self::error( __( 'PayNow 那邊已經有這筆付款的退款或退款申請，但這張訂單沒有登記，所以這次沒有送出，避免退兩次。請到 PayNow 後台核對：已經退的，用「手動退款」登記到這張訂單，之後就可以再退剩下的；還沒退的，請直接在 PayNow 後台退。', 'ys-paynow-payment' ) );
		}

		$id = strtolower( bin2hex( random_bytes( 5 ) ) );
		$stop = self::reserve( $order_id, $id, $paid, $whole, $before );
		if ( '' !== $stop ) {
			return self::error( $stop );
		}

		add_action(
			'shutdown',
			function () use ( $order_id, $id ) {
				self::check_booked( $order_id, $id );
			}
		);
		$answer = self::send( $paid, $whole, '' !== trim( $reason ) ? trim( $reason ) : __( '店家退款', 'ys-paynow-payment' ), $bank );
		try {
			$state = self::update( $order_id, $id, self::state_of( $answer ), self::marks_of( $answer ), true );
		} catch ( YSLockBusyException $e ) {
			return self::error( __( '退款已經送出，但這張訂單正在處理別的動作，還沒有記錄結果。請過一分鐘後按「PayNow 付款資料」裡的「向 PayNow 查詢」。', 'ys-paynow-payment' ) );
		}

		if ( self::REFUSED === $state ) {
			/* translators: %s: reason */
			return self::error( sprintf( __( 'PayNow 沒有退款：%s', 'ys-paynow-payment' ), self::reason_of( $answer ) ) );
		}
		$code = self::code_of( $answer );
		if ( self::SENT === $state ) {
			$what = YSRefundCodes::BROKEN === $code
				? __( 'PayNow 的系統出錯（R000），不知道有沒有退', 'ys-paynow-payment' )
				: __( '已送出退款，但沒有收到 PayNow 的回覆', 'ys-paynow-payment' );
			/* translators: %s: what happened */
			return self::error( sprintf( __( '%s，先不要再退一次。請過幾分鐘按「PayNow 付款資料」裡的「向 PayNow 查詢」，查到有退就會自動補登。', 'ys-paynow-payment' ), $what ) );
		}

		if ( self::PROCESSING === $state ) {
			self::schedule( $order_id, $id, 0 );
		}
		/* translators: %s: amount */
		$note = self::DONE === $state ? __( 'PayNow 已退款 NT$%s。', 'ys-paynow-payment' ) : __( 'PayNow 已收到退款 NT$%s，處理中，有結果會再記在這裡。', 'ys-paynow-payment' );
		self::note( $order_id, sprintf( $note, number_format( $whole ) ), $code );
		return true;
	}

	/**
	 * 請求結束前，確認剛退的這一筆還登記在 WooCommerce
	 *
	 * PayNow 收下之後，別的外掛（點數、發票等）在登記途中出錯，WooCommerce 會把剛登記的退款刪掉，店家會以為沒有退、再退一次。
	 * 改回「還沒登記」，之後的退款就先擋住，按「向 PayNow 查詢」會補登。
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 */
	public static function check_booked( int $order_id, string $id ) {
		try {
			YSOrderLock::run(
				$order_id,
				function ( $order ) use ( $id ) {
					$record = self::all( $order )[ $id ] ?? null;
					if ( $record && $record['booked'] && self::count_booked( $order, (int) $record['amount'] ) < $record['same'] ) {
						$record['booked'] = false;
						self::put( $order, $record );
						$order->save();
					}
				}
			);
		} catch ( \Throwable $e ) {
			YSLogger::warning( '沒有確認到退款還有沒有登記', array( 'order' => $order_id, 'refund' => $id ) );
		}
	}

	/**
	 * 寫訂單備註；代碼代表錢會退的，補上說明。整筆都取消、這張訂單卻只登記了一部分時，另外寄信
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $note     備註。
	 * @param string $code     PayNow 的代碼。
	 */
	private static function note( int $order_id, string $note, string $code ) {
		$order     = YSOrderLock::fresh( $order_id );
		$is_partly = YSRefundCodes::WHOLE === $code && self::unbooked( $order ) > 0;
		if ( YSRefundCodes::is_refunding( $code ) ) {
			$note .= YSRefundCodes::explain( $code ) . '。';
		}
		if ( $is_partly ) {
			$note .= __( '這次只登記了一部分，剩下的請用「手動退款」登記，並和客人確認要不要重新付款。', 'ys-paynow-payment' );
		}
		$order->add_order_note( $note );
		if ( $is_partly ) {
			YSNotifier::shop( $order_id, $note );
		}
	}

	/**
	 * PayNow 那邊有沒有這張訂單不知道的退款，例如店家自己在 PayNow 後台退的；查不出來時當成沒有
	 *
	 * @param \WC_Order $order  訂單。
	 * @param array     $paid   那一次付款。
	 * @param int       $amount 這次要退的金額。
	 */
	private static function is_refunded_elsewhere( $order, array $paid, int $amount ): bool {
		// WooCommerce 先登記才呼叫這裡，要扣掉這一筆；有的外掛是退完才登記，所以也看從這裡退過多少。
		$sent  = array_sum( wp_list_pluck( array_filter( self::all( $order ), array( __CLASS__, 'is_accepted' ) ), 'amount' ) );
		$known = max( round( array_sum( self::booked( $order ) ) - $amount, 2 ), $sent );
		if ( YSAttempts::REDIRECT === $paid['route'] ) {
			// 這個查詢只說有沒有退過，不說退了多少。
			return $known <= 0 && 'none' !== YSRedirectApi::refund_state( $paid['key'], $paid['env'] );
		}

		$refunded = 0;
		foreach ( self::rows_of( $paid ) as $row ) {
			if ( in_array( self::state_of( array( 'outcome' => 'ok', 'result' => $row ) ), array( self::DONE, self::PROCESSING ), true ) ) {
				$refunded += (int) YSAmount::parse( $row['amount'] ?? null );
			}
		}
		return $refunded > $known;
	}

	/**
	 * 先記下這一筆，才能送出；同一時間只能有一筆還沒處理完的
	 *
	 * @param int        $order_id 訂單編號。
	 * @param string     $id       退款紀錄。
	 * @param array      $paid     那一次付款。
	 * @param int        $amount   金額。
	 * @param float|null $before   這次退款之前登記過多少；不知道時為 null。
	 * @return string 不能送出的原因；空白為可以送出。
	 */
	private static function reserve( int $order_id, string $id, array $paid, int $amount, $before ): string {
		$busy = __( '這張訂單正在處理別的動作，還沒有送出退款，請稍後再試。', 'ys-paynow-payment' );
		try {
			return YSOrderLock::run(
				$order_id,
				function ( $order ) use ( $id, $paid, $amount, $before, $busy ) {
					if ( self::unfinished( $order ) ) {
						return $busy;
					}
					// 兩個人同時按：先按的剛退完，後按的看到的還是舊餘額，照送就會多退一次。
					if ( null !== $before && array_sum( self::booked( $order ) ) - $amount - $before > 0.5 ) {
						return __( '這張訂單剛剛登記了另一筆退款，所以這次沒有送出。請重新整理訂單，確認後再操作。', 'ys-paynow-payment' );
					}
					self::put(
						$order,
						array(
							'id'     => $id,
							'uuid'   => '',
							'code'   => '', // PayNow 給的代碼
							'route'  => $paid['route'],
							'key'    => $paid['key'],
							'intent' => $paid['intent'],
							'env'    => $paid['env'],
							'amount' => $amount,
							'state'  => self::SENT,
							'booked' => false, // WooCommerce 有沒有登記
							'same'   => self::count_booked( $order, $amount ), // WooCommerce 先登記才呼叫這裡，沒退成才刪掉，所以包含這一筆
							'time'   => time(),
						)
					);
					return YSOrderLock::save_sent( $order, YSOrderMeta::REFUNDS, $id ) ? '' : $busy;
				}
			);
		} catch ( YSLockBusyException $e ) {
			return $busy;
		}
	}

	/**
	 * 送給 PayNow
	 *
	 * @param array  $paid   那一次付款。
	 * @param int    $amount 金額。
	 * @param string $reason 原因。
	 * @param array  $bank   退款帳戶。
	 */
	private static function send( array $paid, int $amount, string $reason, array $bank ): array {
		if ( YSAttempts::REDIRECT === $paid['route'] ) {
			return YSRedirectApi::refund( $paid, $amount, $reason );
		}
		return ( new YSPaynowApi( $paid['env'] ) )->refund_intent(
			$paid['intent'],
			array(
				'amount'         => $amount,
				'reason'         => mb_substr( $reason, 0, 200 ),
				'bankCode'       => $bank['bank'] ?? null,
				'bankBranchCode' => $bank['branch'] ?? null,
				'bankAccount'    => $bank['account'] ?? null,
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| 追處理中的退款
	|----------------------------------------------------------------------
	*/

	/**
	 * 排程
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 * @param int    $step     第幾次。
	 */
	public static function follow_up( $order_id, $id, $step = 0 ) {
		$order  = wc_get_order( (int) $order_id );
		$record = $order ? ( self::all( $order )[ $id ] ?? null ) : null;
		if ( ! $record || self::PROCESSING !== $record['state'] ) {
			return;
		}
		// 先排好下一次才開始查：這一次萬一中途當掉，後面照樣有人接著查。
		$is_last = ! isset( self::STEPS[ (int) $step + 1 ] );
		if ( ! $is_last ) {
			self::schedule( (int) $order_id, $id, (int) $step + 1 );
		}
		try {
			if ( self::is_finished( $order, $record ) || ! $is_last ) {
				return;
			}
		} catch ( YSLockBusyException $e ) {
			if ( $is_last ) {
				self::schedule( (int) $order_id, $id, (int) $step, 600 );
			}
			return;
		}

		/* translators: %s: amount */
		$message = sprintf( __( 'PayNow 在 7 天前收到退款 NT$%s，到現在還查不到完成的紀錄，請到 PayNow 後台確認。', 'ys-paynow-payment' ), number_format( $record['amount'] ) );
		$order->add_order_note( $message );
		// 跳轉付款的查詢看不出部分退款，所以只寫在訂單，不寄信。
		if ( YSAttempts::ONSITE === $record['route'] ) {
			YSNotifier::shop( (int) $order_id, $message );
		}
	}

	/**
	 * 立刻查這張訂單還沒有結果的退款，並補上沒登記到的（後台按鈕）
	 *
	 * @param int $order_id 訂單編號。
	 */
	public static function recheck( int $order_id ) {
		foreach ( self::all( wc_get_order( $order_id ) ) as $record ) {
			if ( self::SENT === $record['state'] ) {
				self::look_up( $order_id, $record );
			} elseif ( self::PROCESSING === $record['state'] ) {
				self::is_finished( wc_get_order( $order_id ), $record );
			}
			if ( ! $record['booked'] ) {
				self::book( $order_id, $record['id'] );
			}
		}
	}

	/**
	 * 送出後斷線、後來查到其實退成功的：WooCommerce 沒有登記時，這裡補上
	 *
	 * 不補的話，店家看到訂單沒有退款，會再退一次。沒有補成功時維持「沒登記」，在那之前不會再送出退款。
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 */
	private static function book( int $order_id, string $id ) {
		$result = YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $order_id, $id ) {
				$record = self::all( $order )[ $id ] ?? null;
				if ( ! $record || ! self::needs_booking( $record ) ) {
					return null;
				}
				// 同金額的退款比送出時少，代表這一筆沒有登記，店家也還沒有自己補登。
				$is_missing = self::count_booked( $order, (int) $record['amount'] ) < $record['same'];
				// 送出的那個請求逾時後，WooCommerce 才會刪掉它先建好的退款；剛送出時還在，不代表已經登記，晚一點再判斷。
				if ( ! $is_missing && time() - (int) $record['time'] < self::ANSWER_AFTER ) {
					return null;
				}
				/* translators: %s: amount */
				$note = __( '退款 NT$%s 確定有送到，不用再退一次。', 'ys-paynow-payment' );
				if ( $is_missing ) {
					$done = wc_create_refund(
						array(
							'order_id' => $order_id,
							'amount'   => $record['amount'],
							'reason'   => __( '補登 PayNow 的退款', 'ys-paynow-payment' ),
						)
					);
					/* translators: %s: amount */
					$note = __( '退款 NT$%s 其實有送到，已經補登，不用再退一次。如果你已經自己登記過，請刪掉重複的那一筆。', 'ys-paynow-payment' );
					if ( is_wp_error( $done ) ) {
						if ( self::unbooked( $order ) >= $record['amount'] ) {
							/* translators: 1: amount, 2: error message */
							$order->add_order_note( sprintf( __( 'PayNow 其實已經收到退款 NT$%1$s，但 WooCommerce 沒有登記成功（%2$s）。請用「手動退款」補登，再按一次「向 PayNow 查詢」；不要再從 PayNow 退一次。', 'ys-paynow-payment' ), number_format( $record['amount'] ), mb_substr( sanitize_text_field( $done->get_error_message() ), 0, 120 ) ) );
							return null;
						}
						/* translators: %s: amount */
						$note = __( '退款 NT$%s 其實有送到，但訂單剩下可以退的金額不夠，沒有補登。請核對總共退了多少。', 'ys-paynow-payment' );
					}
				}
				$order            = YSOrderLock::fresh( $order_id );
				$record['booked'] = true;
				self::put( $order, $record );
				$order->save();
				return array( sprintf( $note, number_format( $record['amount'] ) ), $record['code'] ?? '' );
			}
		);
		if ( $result ) {
			self::note( $order_id, $result[0], $result[1] );
		}
	}

	/**
	 * PayNow 已經收下，WooCommerce 還沒有登記
	 *
	 * @param array $record 退款紀錄。
	 */
	public static function needs_booking( array $record ): bool {
		return self::is_accepted( $record ) && ! $record['booked'];
	}

	/**
	 * PayNow 收下了（處理中或已退款）
	 *
	 * @param array $record 退款紀錄。
	 */
	private static function is_accepted( array $record ): bool {
		return in_array( $record['state'], array( self::DONE, self::PROCESSING ), true );
	}

	/**
	 * WooCommerce 登記了幾筆這個金額的退款
	 *
	 * 訂單可能另外有不經 PayNow 的退款，只比總額會看不出少了哪一筆。
	 * 直接查，不用 get_refunds()：它有快取，別人剛好在刪除退款時讀到，會多算已經刪掉的那一筆。
	 *
	 * @param \WC_Order $order  訂單。
	 * @param int       $amount 金額。
	 */
	private static function count_booked( $order, int $amount ): int {
		return count( array_keys( array_map( array( YSAmount::class, 'parse' ), self::booked( $order ) ), $amount, true ) );
	}

	/**
	 * WooCommerce 登記過的每一筆退款金額
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function booked( $order ): array {
		$list = wc_get_orders(
			array(
				'type'   => 'shop_order_refund',
				'parent' => $order->get_id(),
				'limit'  => -1,
			)
		);
		return array_map(
			function ( $refund ) {
				return (float) $refund->get_amount();
			},
			$list
		);
	}

	/**
	 * 訂單還有多少金額沒有登記退款；不用 get_remaining_refund_amount()，它也有快取
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function unbooked( $order ): float {
		return round( (float) $order->get_total() - array_sum( self::booked( $order ) ), 2 );
	}

	/**
	 * 查一筆處理中的退款；有結果就寫進訂單
	 *
	 * @param \WC_Order $order  訂單。
	 * @param array     $record 退款紀錄。
	 */
	private static function is_finished( $order, array $record ): bool {
		$answer = self::ask( $record );
		$state  = self::state_of( $answer );
		$amount = number_format( $record['amount'] );

		if ( self::DONE === $state ) {
			if ( self::update( $order->get_id(), $record['id'], $state, array(), false, self::PROCESSING ) ) {
				/* translators: %s: amount */
				$order->add_order_note( sprintf( __( 'PayNow 已完成退款 NT$%s。', 'ys-paynow-payment' ), $amount ) );
			}
			return true;
		}
		// 收下時的代碼說錢會退，後來只說拒絕、沒有原因：還是當成處理中，不能請店家再退一次。
		$is_unclear = YSRefundCodes::is_refunding( $record['code'] ?? '' ) && '' === self::words_of( $answer ) . self::code_of( $answer );
		if ( self::REFUSED === $state && 'ok' === $answer['outcome'] && ! $is_unclear ) {
			if ( ! self::update( $order->get_id(), $record['id'], $state, array(), false, self::PROCESSING ) ) {
				return true;
			}
			$message = $record['booked']
				/* translators: 1: amount, 2: reason */
				? __( 'PayNow 沒有退成功：NT$%1$s（%2$s）。WooCommerce 已經登記這筆退款，請刪除那筆退款紀錄後重新退款。', 'ys-paynow-payment' )
				/* translators: 1: amount, 2: reason */
				: __( 'PayNow 沒有退成功：NT$%1$s（%2$s）。請重新退款。', 'ys-paynow-payment' );
			$message = sprintf( $message, $amount, self::reason_of( $answer ) );
			$order->add_order_note( $message );
			YSNotifier::shop( $order->get_id(), $message );
			return true;
		}
		return false;
	}

	/**
	 * 查一筆退款現在的狀態
	 *
	 * @param array $record 退款紀錄。
	 */
	private static function ask( array $record ): array {
		if ( YSAttempts::REDIRECT === $record['route'] ) {
			$is_done = 'done' === YSRedirectApi::refund_state( $record['key'], $record['env'] );
			return array(
				'outcome' => 'ok',
				'message' => '',
				'result'  => array( 'status' => $is_done ? 'success' : 'processing' ),
			);
		}
		return ( new YSPaynowApi( $record['env'] ) )->get_refund( $record['uuid'] );
	}

	/**
	 * 找不知道結果的那一筆；找不到答案回 null
	 *
	 * 看不懂或查不到時一律當成「不知道」，不當成「沒有退款」。
	 *
	 * @param int   $order_id 訂單編號。
	 * @param array $record   退款紀錄。
	 */
	private static function look_up( int $order_id, array $record ): ?string {
		$others = array_diff_key( self::all( wc_get_order( $order_id ) ), array( $record['id'] => 1 ) );
		$state  = null;
		$marks  = array();

		if ( YSAttempts::REDIRECT === $record['route'] ) {
			// 這個查詢分不出是哪一筆，之前退過款的就不能用它判斷。
			$before = array_filter( $others, array( __CLASS__, 'is_accepted' ) );
			$seen   = $before ? 'none' : YSRedirectApi::refund_state( $record['key'], $record['env'] );
			$state  = 'none' === $seen ? null : ( 'done' === $seen ? self::DONE : self::PROCESSING );
		} else {
			// 沒有拿到編號的同金額退款（被拒絕的，或店家自己確認過的）和這一筆分不清楚，查到同一種結果就不能算數。
			$unnamed = array();
			foreach ( $others as $other ) {
				if ( '' === $other['uuid'] && (int) $other['amount'] === (int) $record['amount'] ) {
					$unnamed[ self::is_accepted( $other ) ? 'accepted' : 'refused' ] = true;
				}
			}
			foreach ( self::rows_of( $record ) as $row ) {
				if ( YSAmount::parse( $row['amount'] ?? null ) === (int) $record['amount']
					&& ! in_array( $row['uuid'], wp_list_pluck( $others, 'uuid' ), true ) ) {
					// 同金額有好幾筆時，有收下的那一筆優先。
					$answer = array( 'outcome' => 'ok', 'result' => $row );
					$seen   = self::state_of( $answer );
					$skip   = self::SENT === $seen || isset( $unnamed[ self::REFUSED === $seen ? 'refused' : 'accepted' ] );
					if ( ! $skip && ( null === $state || self::REFUSED === $state ) ) {
						$state = $seen;
						$marks = self::marks_of( $answer );
					}
				}
			}
		}

		// 查的時候可能已經有人處理好了：「沒有退款」只能寫在還不知道結果的那一筆。
		if ( null !== $state ) {
			self::update( $order_id, $record['id'], $state, $marks, false, self::REFUSED === $state ? self::SENT : '' );
			if ( self::PROCESSING === $state ) {
				self::schedule( $order_id, $record['id'], 0 );
			}
		}
		return $state;
	}

	/**
	 * PayNow 的退款列表裡，屬於這次付款的那幾筆；查不到時是空的
	 *
	 * 官方沒有寫列表的格式，只認得出有退款編號、付款編號也對的。
	 *
	 * @param array $payment 付款或退款紀錄。
	 */
	private static function rows_of( array $payment ): array {
		$rows = ( new YSPaynowApi( $payment['env'] ) )->list_refunds( 1, 100 )['result'];
		$rows = isset( $rows['items'] ) && is_array( $rows['items'] ) ? $rows['items'] : $rows;
		$mine = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['uuid'] ) && is_string( $row['uuid'] ) && ( $row['paymentIntentId'] ?? '' ) === $payment['intent'] ) {
				$mine[ $row['uuid'] ] = $row;
			}
		}
		return $mine;
	}

	/**
	 * 查不到結果時，店家到 PayNow 後台看過，回到訂單按「PayNow 已經退款」或「PayNow 沒有退款」
	 */
	public static function answer() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$id       = isset( $_GET['refund'] ) ? sanitize_key( $_GET['refund'] ) : '';
		check_admin_referer( self::ANSWER . '_' . $order_id . '_' . $id );
		$order = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( '找不到訂單，或權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
		}

		try {
			self::settle( $order_id, $id, ! empty( $_GET['refunded'] ) );
		} catch ( YSLockBusyException $e ) {
			wp_die( esc_html__( '這張訂單正在處理別的動作，請回上一頁，過一分鐘再按一次。', 'ys-paynow-payment' ), '', array( 'response' => 503, 'back_link' => true ) );
		}
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * 照店家的回答處理那一筆；已經有結果（例如從舊的分頁按）就不做事
	 *
	 * @param int    $order_id    訂單編號。
	 * @param string $id          退款紀錄。
	 * @param bool   $is_refunded PayNow 後台有沒有這筆退款。
	 */
	public static function settle( int $order_id, string $id, bool $is_refunded ) {
		$order  = wc_get_order( $order_id );
		$record = self::all( $order )[ $id ] ?? null;
		if ( ! $record || ! self::is_answerable( $record ) || ! self::update( $order_id, $id, $is_refunded ? self::DONE : self::REFUSED, array(), false, self::SENT ) ) {
			return;
		}

		$note = $is_refunded
			/* translators: 1: user name, 2: amount */
			? __( '%1$s 確認 PayNow 已經退款 NT$%2$s。', 'ys-paynow-payment' )
			/* translators: 1: user name, 2: amount */
			: __( '%1$s 確認 PayNow 沒有退款 NT$%2$s，可以重新退款。如果訂單上已經有這筆退款紀錄，請把它刪除。', 'ys-paynow-payment' );
		$order->add_order_note( sprintf( $note, wp_get_current_user()->display_name, number_format( $record['amount'] ) ) );

		if ( $is_refunded ) {
			self::book( $order_id, $id );
		}
	}

	/**
	 * 可以請店家回答有沒有退了：不知道結果，而且一定已經不在等 PayNow 回應
	 *
	 * @param array $record 退款紀錄。
	 */
	public static function is_answerable( array $record ): bool {
		return self::SENT === $record['state'] && time() - (int) $record['time'] >= self::ANSWER_AFTER;
	}

	/*
	|----------------------------------------------------------------------
	| 紀錄
	|----------------------------------------------------------------------
	*/

	/**
	 * 不知道結果的那一筆
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function unresolved( $order ): ?array {
		foreach ( self::all( $order ) as $record ) {
			if ( self::SENT === $record['state'] ) {
				return $record;
			}
		}
		return null;
	}

	/**
	 * 還沒處理完的那一筆：不知道結果，或 PayNow 收下了但 WooCommerce 還沒有登記
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function unfinished( $order ): ?array {
		foreach ( self::all( $order ) as $record ) {
			if ( self::SENT === $record['state'] || self::needs_booking( $record ) ) {
				return $record;
			}
		}
		return null;
	}

	/**
	 * 全部退款紀錄
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public static function all( $order ): array {
		$list = $order->get_meta( YSOrderMeta::REFUNDS );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * 讀懂退款回應
	 *
	 * @param array $answer API 回應。
	 */
	public static function state_of( array $answer ): string {
		if ( ! in_array( $answer['outcome'], array( 'ok', 'rejected' ), true ) ) {
			return self::SENT;
		}
		$status = 'ok' === $answer['outcome'] ? ( $answer['result']['status'] ?? '' ) : 'rejected';
		switch ( is_string( $status ) ? strtolower( $status ) : '' ) {
			case 'success':
				return self::DONE;
			case 'processing':
				return self::PROCESSING;
			case 'failed':
			case 'rejected':
			case 'validation_error':
				$code = self::code_of( $answer );
				if ( YSRefundCodes::BROKEN === $code ) {
					return self::SENT;
				}
				return YSRefundCodes::is_refunding( $code ) ? self::PROCESSING : self::REFUSED;
		}
		return self::SENT;
	}

	/**
	 * 拒絕的原因，給店家看
	 *
	 * @param array $answer API 回應。
	 */
	private static function reason_of( array $answer ): string {
		$words = self::words_of( $answer );
		$code  = self::code_of( $answer );
		$plain = YSRefundCodes::explain( $code );
		if ( '' !== $plain ) {
			return $code . '，' . $plain;
		}
		$words = '' !== $words ? $words : $code;
		return '' !== $words ? $words : __( 'PayNow 沒有說明原因', 'ys-paynow-payment' );
	}

	/**
	 * PayNow 說明退款結果的原文
	 *
	 * 請求成功時外層的 message 是「成功」，說的是這次請求，不是退款；退款的原因只在 rejectReason。
	 *
	 * @param array $answer API 回應。
	 */
	private static function words_of( array $answer ): string {
		$text = 'ok' === $answer['outcome'] ? ( $answer['result']['rejectReason'] ?? '' ) : $answer['message'];
		return is_string( $text ) ? sanitize_text_field( $text ) : '';
	}

	/**
	 * 回應裡的退款代碼；官方文件寫在原因裡，萬一寫在外層的 message 也要認得，否則會以為沒有退
	 *
	 * @param array $answer API 回應。
	 */
	private static function code_of( array $answer ): string {
		$code = YSRefundCodes::find( self::words_of( $answer ) );
		return '' !== $code ? $code : YSRefundCodes::find( (string) ( $answer['message'] ?? '' ) );
	}

	/**
	 * 回應裡要記住的：PayNow 退款編號、代碼；沒有的不列
	 *
	 * @param array $answer API 回應。
	 */
	private static function marks_of( array $answer ): array {
		return array_filter(
			array(
				'uuid' => sanitize_text_field( (string) ( $answer['result']['uuid'] ?? '' ) ),
				'code' => self::code_of( $answer ),
			)
		);
	}

	/**
	 * 更新一筆紀錄；PayNow 收下之後就不用再留客人的帳戶
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 * @param string $state    狀態。
	 * @param array  $marks    回應裡要記住的，見 marks_of()。
	 * @param bool   $booked   PayNow 收下時，WooCommerce 會接著登記。
	 * @param string $from     現在還是這個狀態才改；空白為都可以。
	 * @return string|null 最後的狀態；別人已經先處理好、沒有改時為 null。
	 */
	private static function update( int $order_id, string $id, string $state, array $marks, bool $booked = false, string $from = '' ): ?string {
		return YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $id, $state, $marks, $booked, $from ) {
				$record = self::all( $order )[ $id ] ?? null;
				if ( ! $record ) {
					return $state;
				}
				if ( '' !== $from && $from !== $record['state'] ) {
					return null;
				}
				// 等回應的時候，別人已經按「向 PayNow 查詢」查到結果了。
				$record['state'] = self::SENT === $state ? $record['state'] : $state;
				$record          = array_merge( $record, $marks );
				if ( self::is_accepted( $record ) ) {
					$record['booked'] = $record['booked'] || $booked;
					$order->delete_meta_data( YSOrderMeta::REFUND_BANK );
				}
				self::put( $order, $record );
				$order->save();
				return $record['state'];
			}
		);
	}

	/**
	 * 寫回一筆紀錄（由呼叫的人存檔）
	 *
	 * @param \WC_Order $order  訂單。
	 * @param array     $record 紀錄。
	 */
	private static function put( $order, array $record ) {
		$list                  = self::all( $order );
		$list[ $record['id'] ] = $record;
		$order->update_meta_data( YSOrderMeta::REFUNDS, $list );
	}

	/**
	 * 排下一次查詢
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 * @param int    $step     第幾次。
	 * @param int    $delay    幾秒後；0 為照順序。
	 */
	private static function schedule( int $order_id, string $id, int $step, int $delay = 0 ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + ( $delay ? $delay : self::STEPS[ $step ] ), self::HOOK, array( $order_id, $id, $step ), YSRecheck::GROUP );
		}
	}

	/**
	 * 錯誤
	 *
	 * @param string $message 說明。
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'ys_paynow_refund', $message );
	}
}
