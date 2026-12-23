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
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSRefunds {

	const HOOK = 'ys_paynow_payment_refund_check';

	/** 處理中的退款幾秒後查：10 分、1 小時、6 小時、1 天、3 天、7 天 */
	const STEPS = array( 600, 3600, 21600, 86400, 259200, 604800 );

	const SENT       = 'sent';        // 送出了，不知道結果
	const PROCESSING = 'processing';  // PayNow 收到了，處理中
	const DONE       = 'done';        // 已退款
	const REFUSED    = 'refused';     // 沒有退款

	/**
	 * 掛上排程與訂單頁按鈕
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'follow_up' ), 10, 3 );
		add_action( 'admin_post_ys_paynow_refund_release', array( __CLASS__, 'release' ) );
	}

	/*
	|----------------------------------------------------------------------
	| 退款
	|----------------------------------------------------------------------
	*/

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

		$open = self::unresolved( $order );
		if ( $open ) {
			$found = self::look_up( $order_id, $open );
			if ( null === $found ) {
				return self::error( __( '前一次退款不知道有沒有成功，為避免重複退款，先不送出。請到 PayNow 後台確認；如果 PayNow 沒有那筆退款，按「PayNow 付款資料」裡的「解除」再退一次。', 'ys-paynow-payment' ) );
			}
			if ( self::REFUSED !== $found && (int) $open['amount'] === $whole ) {
				return true;
			}
			if ( self::REFUSED !== $found ) {
				/* translators: %s: amount */
				return self::error( sprintf( __( '前一次的退款 NT$%s 其實 PayNow 已經收到。請先核對，再決定要不要退這一筆。', 'ys-paynow-payment' ), number_format( $open['amount'] ) ) );
			}
		}

		$id = strtolower( bin2hex( random_bytes( 5 ) ) );
		if ( ! self::reserve( $order_id, $id, $paid, $whole ) ) {
			return self::error( __( '這張訂單正在處理另一筆退款，請稍後再試。', 'ys-paynow-payment' ) );
		}

		$answer = self::send( $paid, $whole, '' !== trim( $reason ) ? trim( $reason ) : __( '店家退款', 'ys-paynow-payment' ), $bank );
		$state  = self::state_of( $answer );
		self::update( $order_id, $id, $state, (string) ( $answer['result']['uuid'] ?? '' ) );

		if ( self::REFUSED === $state ) {
			/* translators: %s: reason */
			return self::error( sprintf( __( 'PayNow 沒有退款：%s', 'ys-paynow-payment' ), self::reason_of( $answer ) ) );
		}
		if ( self::SENT === $state ) {
			return self::error( __( '已送出退款，但沒有收到 PayNow 的回覆。請到 PayNow 後台確認有沒有退成功，再決定要不要重退。', 'ys-paynow-payment' ) );
		}

		if ( self::PROCESSING === $state ) {
			self::schedule( $order_id, $id, 0 );
		}
		/* translators: %s: amount */
		$note = self::DONE === $state ? __( 'PayNow 已退款 NT$%s。', 'ys-paynow-payment' ) : __( 'PayNow 已收到退款 NT$%s，處理中，有結果會再記在這裡。', 'ys-paynow-payment' );
		wc_get_order( $order_id )->add_order_note( sprintf( $note, number_format( $whole ) ) );
		return true;
	}

	/**
	 * 先記下這一筆，才能送出；同一時間只能有一筆不知道結果的
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 * @param array  $paid     那一次付款。
	 * @param int    $amount   金額。
	 */
	private static function reserve( int $order_id, string $id, array $paid, int $amount ): bool {
		try {
			return YSOrderLock::run(
				$order_id,
				function ( $order ) use ( $id, $paid, $amount ) {
					if ( self::unresolved( $order ) ) {
						return false;
					}
					self::put(
						$order,
						array(
							'id'     => $id,
							'uuid'   => '',
							'route'  => $paid['route'],
							'key'    => $paid['key'],
							'intent' => $paid['intent'],
							'env'    => $paid['env'],
							'amount' => $amount,
							'state'  => self::SENT,
							'time'   => time(),
						)
					);
					$order->save();
					return true;
				}
			);
		} catch ( YSLockBusyException $e ) {
			return false;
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
		if ( ! $record || self::PROCESSING !== $record['state'] || self::is_finished( $order, $record ) ) {
			return;
		}

		if ( isset( self::STEPS[ (int) $step + 1 ] ) ) {
			self::schedule( (int) $order_id, $id, (int) $step + 1 );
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
	 * 立刻查這張訂單還沒有結果的退款（後台按鈕）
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
		}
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
			self::update( $order->get_id(), $record['id'], $state, '' );
			/* translators: %s: amount */
			$order->add_order_note( sprintf( __( 'PayNow 已完成退款 NT$%s。', 'ys-paynow-payment' ), $amount ) );
			return true;
		}
		if ( self::REFUSED === $state && 'ok' === $answer['outcome'] ) {
			self::update( $order->get_id(), $record['id'], $state, '' );
			/* translators: 1: amount, 2: reason */
			$message = sprintf( __( 'PayNow 沒有退成功：NT$%1$s（%2$s）。WooCommerce 已經登記這筆退款，請刪除那筆退款紀錄後重新退款。', 'ys-paynow-payment' ), $amount, self::reason_of( $answer ) );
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
		$uuid   = '';

		if ( YSAttempts::REDIRECT === $record['route'] ) {
			// 這個查詢分不出是哪一筆，之前退過款的就不能用它判斷。
			$before = array_intersect( wp_list_pluck( $others, 'state' ), array( self::DONE, self::PROCESSING ) );
			$seen   = $before ? 'none' : YSRedirectApi::refund_state( $record['key'], $record['env'] );
			$state  = 'none' === $seen ? null : ( 'done' === $seen ? self::DONE : self::PROCESSING );
		} else {
			// 官方沒有寫退款列表的格式，只認得出編號、付款編號、金額都對的那一筆。
			$rows = ( new YSPaynowApi( $record['env'] ) )->list_refunds( 1, 100 )['result'];
			$rows = isset( $rows['items'] ) && is_array( $rows['items'] ) ? $rows['items'] : $rows;
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && ! empty( $row['uuid'] ) && is_string( $row['uuid'] )
					&& (string) ( $row['paymentIntentId'] ?? '' ) === $record['intent']
					&& YSAmount::parse( $row['amount'] ?? null ) === (int) $record['amount']
					&& ! in_array( $row['uuid'], wp_list_pluck( $others, 'uuid' ), true ) ) {
					$state = self::state_of( array( 'outcome' => 'ok', 'result' => $row ) );
					$state = self::SENT === $state ? null : $state;
					$uuid  = $row['uuid'];
					break;
				}
			}
		}

		if ( null !== $state ) {
			self::update( $order_id, $record['id'], $state, $uuid );
			if ( self::PROCESSING === $state ) {
				self::schedule( $order_id, $record['id'], 0 );
			}
		}
		return $state;
	}

	/**
	 * 店家在 PayNow 後台確認沒有那筆退款後，解除鎖定
	 */
	public static function release() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'ys_paynow_refund_release_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		$open  = $order ? self::unresolved( $order ) : null;
		if ( $open ) {
			self::update( $order_id, $open['id'], self::REFUSED, '' );
			/* translators: 1: user name, 2: amount */
			$order->add_order_note( sprintf( __( '%1$s 確認 PayNow 沒有退款 NT$%2$s，解除鎖定。', 'ys-paynow-payment' ), wp_get_current_user()->display_name, number_format( $open['amount'] ) ) );
		}
		wp_safe_redirect( $order ? $order->get_edit_order_url() : admin_url() );
		exit;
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
		if ( 'rejected' === $answer['outcome'] ) {
			return self::REFUSED;
		}
		if ( 'ok' !== $answer['outcome'] ) {
			return self::SENT;
		}
		$status = $answer['result']['status'] ?? '';
		switch ( is_string( $status ) ? strtolower( $status ) : '' ) {
			case 'success':
				return self::DONE;
			case 'processing':
				return self::PROCESSING;
			case 'failed':
			case 'rejected':
			case 'validation_error':
				return self::REFUSED;
		}
		return self::SENT;
	}

	/**
	 * 拒絕的原因
	 *
	 * @param array $answer API 回應。
	 */
	private static function reason_of( array $answer ): string {
		foreach ( array( $answer['result']['rejectReason'] ?? '', $answer['message'] ?? '' ) as $text ) {
			if ( is_string( $text ) && '' !== trim( $text ) ) {
				return sanitize_text_field( $text );
			}
		}
		return __( 'PayNow 沒有說明原因', 'ys-paynow-payment' );
	}

	/**
	 * 更新一筆紀錄；PayNow 收下之後就不用再留客人的帳戶
	 *
	 * @param int    $order_id 訂單編號。
	 * @param string $id       退款紀錄。
	 * @param string $state    狀態。
	 * @param string $uuid     PayNow 退款編號。
	 */
	private static function update( int $order_id, string $id, string $state, string $uuid ) {
		YSOrderLock::run(
			$order_id,
			function ( $order ) use ( $id, $state, $uuid ) {
				$record = self::all( $order )[ $id ] ?? null;
				if ( ! $record ) {
					return;
				}
				$record['state'] = $state;
				$record['uuid']  = '' !== $uuid ? sanitize_text_field( $uuid ) : $record['uuid'];
				self::put( $order, $record );
				if ( in_array( $state, array( self::DONE, self::PROCESSING ), true ) ) {
					$order->delete_meta_data( YSOrderMeta::REFUND_BANK );
				}
				$order->save();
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
	 */
	private static function schedule( int $order_id, string $id, int $step ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::STEPS[ $step ], self::HOOK, array( $order_id, $id, $step ), YSRecheck::GROUP );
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
