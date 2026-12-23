<?php
/**
 * 一張訂單的每一次付款
 *
 * 每次付款有自己的單號，單號與金額綁在一起。通知、回跳、補查都要先對到其中一次才會處理。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSAttempts {

	const ONSITE   = 'onsite';
	const REDIRECT = 'redirect';

	const STATE_NEW     = 'new';      // 建立了，顧客還沒按付款
	const STATE_SENT    = 'sent';     // 送出了，還沒有結果
	const STATE_WAITING = 'waiting';  // 已取號，等顧客繳費
	const STATE_FAILED  = 'failed';   // 沒付成
	const STATE_UNPAID  = 'unpaid';   // PayNow 說沒有付款
	const STATE_EXPIRED = 'expired';  // 過了繳費期限
	const STATE_PAID    = 'paid';     // 付款成功

	/** 同一張訂單一天內最多幾次 */
	const MAX_PER_DAY = 20;

	/** 最多保留幾次 */
	const KEEP = 40;

	/**
	 * 全部紀錄，舊的在前
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 */
	public static function all( $order ): array {
		$list = $order->get_meta( YSOrderMeta::ATTEMPTS );
		return is_array( $list ) ? array_filter( $list, 'is_array' ) : array();
	}

	/**
	 * 依單號取一次
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 * @param string             $key   單號。
	 */
	public static function get( $order, $key ): ?array {
		$list = self::all( $order );
		return isset( $list[ $key ] ) ? $list[ $key ] : null;
	}

	/**
	 * 最近一次
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 */
	public static function latest( $order ): ?array {
		$list = self::all( $order );
		return $list ? end( $list ) : null;
	}

	/**
	 * 依 PayNow 付款編號找
	 *
	 * @param \WC_Abstract_Order $order  訂單。
	 * @param string             $intent 付款編號（pp_…）。
	 */
	public static function by_intent( $order, $intent ): ?array {
		foreach ( self::all( $order ) as $attempt ) {
			if ( '' !== (string) $intent && $attempt['intent'] === $intent ) {
				return $attempt;
			}
		}
		return null;
	}

	/**
	 * 取某些狀態的付款
	 *
	 * @param \WC_Abstract_Order $order     訂單。
	 * @param string             ...$states 狀態。
	 */
	public static function in_state( $order, ...$states ): array {
		return array_filter(
			self::all( $order ),
			function ( $attempt ) use ( $states ) {
				return in_array( $attempt['state'], $states, true );
			}
		);
	}

	/**
	 * 真正付清這張訂單的那一次（重複付款、待核對的不算）
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 */
	public static function paid( $order ): ?array {
		foreach ( self::in_state( $order, self::STATE_PAID ) as $attempt ) {
			if ( 'duplicate' !== $attempt['flag'] ) {
				return $attempt;
			}
		}
		return null;
	}

	/**
	 * 一次付款的欄位，沒給的補預設值
	 *
	 * @param array $values 欄位。
	 */
	public static function make( array $values ): array {
		return array_merge(
			array(
				'key'       => '',
				'route'     => self::ONSITE,
				'gateway'   => '',
				'env'       => YSOptions::PRODUCTION,
				'intent'    => '',
				'amount'    => 0,
				'created'   => time(),
				'sent'      => 0,
				'state'     => self::STATE_NEW,
				'txn'       => '',      // PayNow 交易編號
				'confirmed' => 0,       // 主機向 PayNow 查到付款成功的時間
				'due'       => 0,       // 繳費期限
				'flag'      => '',      // duplicate、review
				'auto'      => false,   // 主機自動扣款（訂閱續扣）
				'customer'  => '',      // PayNow 顧客編號；有帶才會存卡
				'message'   => '',
			),
			$values
		);
	}

	/**
	 * 建立一次付款的紀錄（只放進訂單物件，由呼叫的人存檔）
	 *
	 * @param \WC_Abstract_Order $order  訂單。
	 * @param array              $values 欄位。
	 */
	public static function add( $order, array $values ): array {
		$attempt = self::make( $values );
		self::put( $order, $attempt );
		return $attempt;
	}

	/**
	 * 舊外掛送出的付款沒有紀錄：單號就是訂單編號，補一筆
	 *
	 * @param \WC_Order $order 訂單。
	 * @return \WC_Order 有紀錄的訂單。
	 */
	public static function adopt( $order ) {
		return YSOrderLock::run(
			$order->get_id(),
			function ( $order ) {
				$key = (string) $order->get_order_number();
				if ( ! self::get( $order, $key ) ) {
					self::add(
						$order,
						array(
							'key'     => $key,
							'route'   => self::REDIRECT,
							'gateway' => $order->get_payment_method(),
							'env'     => YSOptions::redirect_env(),
							'amount'  => YSAmount::of_order( $order ),
							'sent'    => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time(),
							'state'   => self::STATE_SENT,
						)
					);
					$order->save();
				}
				return $order;
			}
		);
	}

	/**
	 * 寫回一次付款（只放進訂單物件，由呼叫的人存檔）
	 *
	 * @param \WC_Abstract_Order $order   訂單。
	 * @param array              $attempt 紀錄。
	 */
	public static function put( $order, array $attempt ) {
		$list                    = self::all( $order );
		$list[ $attempt['key'] ] = $attempt;

		// 太多時從最舊、確定沒付的開始丟。
		if ( count( $list ) > self::KEEP ) {
			foreach ( $list as $key => $item ) {
				if ( count( $list ) <= self::KEEP ) {
					break;
				}
				if ( in_array( $item['state'], array( self::STATE_UNPAID, self::STATE_EXPIRED ), true ) ) {
					unset( $list[ $key ] );
				}
			}
		}

		$order->update_meta_data( YSOrderMeta::ATTEMPTS, $list );
	}

	/**
	 * 標記為已送出，並留下「還沒有結果」的記號（由呼叫的人存檔）
	 *
	 * @param \WC_Abstract_Order $order   訂單。
	 * @param array              $attempt 紀錄。
	 */
	public static function mark_sent( $order, array $attempt ): array {
		$attempt['state'] = self::STATE_SENT;
		$attempt['sent']  = time();
		self::put( $order, $attempt );
		$order->update_meta_data( YSOrderMeta::PENDING, (string) $attempt['sent'] );
		return $attempt;
	}

	/**
	 * 過去 24 小時的次數是否到上限
	 *
	 * @param \WC_Abstract_Order $order 訂單。
	 */
	public static function too_many( $order ): bool {
		$recent = 0;
		foreach ( self::all( $order ) as $attempt ) {
			if ( (int) $attempt['created'] > time() - DAY_IN_SECONDS ) {
				++$recent;
			}
		}
		return $recent >= self::MAX_PER_DAY;
	}
}
