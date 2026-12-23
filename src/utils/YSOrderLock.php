<?php
/**
 * 訂單鎖
 *
 * PayNow 的通知、顧客回跳、補查常常在同一秒到。同一張訂單一次只讓一個處理，
 * 而且拿到鎖以後重新從資料庫讀訂單，才不會入帳兩次。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSOrderLock {

	/** @var array<int,int> 本次請求已經拿到的鎖 */
	private static $held = array();

	/**
	 * 拿到鎖之後執行
	 *
	 * @param int      $order_id 訂單編號。
	 * @param callable $callback 收到重新讀出來的訂單；回傳值原樣交回。
	 * @param int      $wait     最多等幾秒。
	 * @return mixed
	 * @throws YSLockBusyException 等不到鎖。
	 * @throws \RuntimeException   訂單不存在。
	 */
	public static function run( int $order_id, callable $callback, int $wait = 15 ) {
		$nested = isset( self::$held[ $order_id ] );

		if ( ! $nested ) {
			self::acquire( $order_id, $wait );
		}
		self::$held[ $order_id ] = ( self::$held[ $order_id ] ?? 0 ) + 1;

		try {
			$order = self::fresh( $order_id );
			if ( ! $order ) {
				throw new \RuntimeException( 'order_not_found' );
			}
			return $callback( $order );
		} finally {
			--self::$held[ $order_id ];
			if ( self::$held[ $order_id ] < 1 ) {
				unset( self::$held[ $order_id ] );
				self::release( $order_id );
			}
		}
	}

	/**
	 * 略過所有快取重新讀訂單
	 *
	 * @param int $order_id 訂單編號。
	 * @return \WC_Order|false
	 */
	public static function fresh( int $order_id ) {
		clean_post_cache( $order_id );

		try {
			$container = wc_get_container();

			$cache = '\Automattic\WooCommerce\Caches\OrderCache';
			if ( class_exists( $cache ) ) {
				$container->get( $cache )->remove( $order_id );
			}

			$store = '\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore';
			if ( class_exists( $store ) && method_exists( $store, 'clear_cached_data' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$container->get( $store )->clear_cached_data( array( $order_id ) );
			}
		} catch ( \Throwable $e ) {
			YSLogger::warning( '清除訂單快取失敗', array( 'order' => $order_id ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order instanceof \WC_Order ) {
			return false;
		}
		$order->read_meta_data( true );
		return $order;
	}

	/**
	 * 存檔，並確認「已送出」的紀錄真的寫進資料庫
	 *
	 * WooCommerce 存檔時遇到資料庫錯誤（例如忙碌時互相等待而被拒絕）不會回報。
	 * 付款或退款的紀錄沒有存到就不能送出，否則錢會對不到訂單。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $name  訂單欄位。
	 * @param string    $key   哪一筆。
	 */
	public static function save_sent( $order, string $name, string $key ): bool {
		$order->save();
		$saved = self::fresh( $order->get_id() );
		$list  = $saved ? $saved->get_meta( $name ) : array();
		if ( is_array( $list ) && 'sent' === ( $list[ $key ]['state'] ?? '' ) ) {
			return true;
		}
		YSLogger::warning( '資料庫沒有存到紀錄，這次不送出', array( 'order' => $order->get_id(), 'attempt' => $key ) );
		return false;
	}

	/**
	 * 取得資料庫鎖
	 *
	 * @param int $order_id 訂單編號。
	 * @param int $wait     秒。
	 * @throws YSLockBusyException 等不到鎖。
	 */
	private static function acquire( int $order_id, int $wait ) {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $order_id ), $wait ) );

		if ( '1' === (string) $result ) {
			return;
		}
		if ( '0' === (string) $result ) {
			YSLogger::warning( '等不到訂單鎖', array( 'order' => $order_id ) );
			throw new YSLockBusyException( 'order_lock_busy' );
		}

		// NULL：資料庫不支援這個功能。收到的錢一定要記，所以繼續，只留紀錄。
		YSLogger::warning( '資料庫不支援訂單鎖，改為不鎖定處理', array( 'order' => $order_id ) );
	}

	/**
	 * 放開資料庫鎖
	 *
	 * @param int $order_id 訂單編號。
	 */
	private static function release( int $order_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $order_id ) ) );
	}

	/**
	 * 鎖的名稱（同一台資料庫可能有好幾個網站，MySQL 上限 64 字）
	 *
	 * @param int $order_id 訂單編號。
	 */
	private static function name( int $order_id ): string {
		global $wpdb;
		return 'ys_pnp_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 12 ) . '_' . $order_id;
	}
}
