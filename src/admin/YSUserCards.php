<?php
/**
 * 後台會員資料頁的「PayNow 付款卡片」
 *
 * 只讀本站資料，打開頁面不會呼叫 PayNow；要更新時由店家按「同步卡片」。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\admin;

use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSUserCards {

	const SYNC = 'ys_paynow_sync_cards';

	/**
	 * 掛上會員資料頁
	 */
	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'render' ), 40 );
		add_action( 'edit_user_profile', array( __CLASS__, 'render' ), 40 );
		add_action( 'admin_post_' . self::SYNC, array( __CLASS__, 'sync' ) );
	}

	/**
	 * 內容；沒有用過 PayNow 存卡的會員不顯示
	 *
	 * @param \WP_User $user 會員。
	 */
	public static function render( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$customer      = YSCustomers::of( $user->ID, YSOptions::onsite_env() );
		$cards         = YSCards::of_user( $user->ID );
		$subscriptions = self::subscriptions( $user->ID );
		if ( '' === $customer && ! $cards && ! $subscriptions ) {
			return;
		}

		YSToolbox::style();
		echo '<h2>' . esc_html__( 'PayNow 付款卡片', 'ys-paynow-payment' ) . '</h2><div id="ys-paynow-cards">';
		echo '<p class="description">' . esc_html__( '這裡只顯示本站的紀錄；本站沒有卡號，只有末四碼與 PayNow 給的代碼。', 'ys-paynow-payment' ) . '</p>';
		self::sync_result();

		$labels = array();
		$rows   = array();
		foreach ( $cards as $card ) {
			$labels[ $card->get_token() ] = $card->get_display_name();

			$rows[] = array(
				$card->get_display_name(),
				$card->is_default() ? __( '預設', 'ys-paynow-payment' ) : '',
				$card->get_id(),
				'…' . substr( $card->get_token(), -6 ),
			);
		}
		self::table( __( '已存卡片', 'ys-paynow-payment' ), array( __( '卡片', 'ys-paynow-payment' ), __( '預設', 'ys-paynow-payment' ), __( '編號', 'ys-paynow-payment' ), __( 'PayNow 代碼', 'ys-paynow-payment' ) ), $rows );

		if ( '' !== $customer ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SYNC . '&user_id=' . $user->ID ), self::SYNC . '_' . $user->ID );
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( '同步卡片', 'ys-paynow-payment' ) . '</a> <span class="description">' . esc_html__( '向 PayNow 取回這位會員存過的卡，補上本站沒有的。', 'ys-paynow-payment' ) . '</span></p>';
		}

		$rows = array();
		foreach ( $subscriptions as $subscription ) {
			$code   = (string) $subscription->get_meta( YSOrderMeta::CARD_TOKEN );
			$rows[] = array(
				array( '#' . $subscription->get_order_number(), $subscription->get_edit_order_url() ),
				wcs_get_subscription_status_name( $subscription->get_status() ),
				$labels[ $code ] ?? ( '' === $code ? __( '沒有綁卡', 'ys-paynow-payment' ) : __( '綁定的卡片已經不在', 'ys-paynow-payment' ) ),
				$subscription->get_date_to_display( 'next_payment' ),
			);
		}
		if ( $rows ) {
			self::table( __( '自動扣款的訂閱', 'ys-paynow-payment' ), array( __( '訂閱', 'ys-paynow-payment' ), __( '狀態', 'ys-paynow-payment' ), __( '扣款卡片', 'ys-paynow-payment' ), __( '下次扣款', 'ys-paynow-payment' ) ), $rows );
		}

		$rows = array();
		foreach ( self::recent_orders( $user->ID ) as $order ) {
			$rows[] = array(
				array( '#' . $order->get_order_number(), $order->get_edit_order_url() ),
				$order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '',
				$order->get_payment_method_title(),
				wc_get_order_status_name( $order->get_status() ),
			);
		}
		if ( $rows ) {
			self::table( __( '最近的 PayNow 付款', 'ys-paynow-payment' ), array( __( '訂單', 'ys-paynow-payment' ), __( '時間', 'ys-paynow-payment' ), __( '付款方式', 'ys-paynow-payment' ), __( '狀態', 'ys-paynow-payment' ) ), $rows );
		}
		echo '</div>';
	}

	/**
	 * 同步卡片
	 */
	public static function sync() {
		$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0;
		check_admin_referer( self::SYNC . '_' . $user_id );
		if ( ! $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
		}
		$added = YSCards::sync( $user_id );
		wp_safe_redirect( add_query_arg( 'ys_paynow_synced', null === $added ? 'failed' : $added, get_edit_user_link( $user_id ) ) . '#ys-paynow-cards' );
		exit;
	}

	/** 剛才同步的結果 */
	private static function sync_result() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定顯示哪一句話。
		$result = isset( $_GET['ys_paynow_synced'] ) ? sanitize_key( $_GET['ys_paynow_synced'] ) : '';
		if ( '' !== $result ) {
			echo '<p class="ys-paynow-info">' . esc_html( YSCards::sync_text( ctype_digit( $result ) ? (int) $result : null ) ) . '</p>';
		}
	}

	/**
	 * 用定期扣款付款的訂閱
	 *
	 * @param int $user_id 會員編號。
	 */
	private static function subscriptions( int $user_id ): array {
		return YSSubscriptions::is_active() ? array_filter(
			wcs_get_users_subscriptions( $user_id ),
			function ( $subscription ) {
				return YSSubscriptions::GATEWAY === $subscription->get_payment_method();
			}
		) : array();
	}

	/**
	 * 最近 20 張訂單裡用 PayNow 付款的，最多 5 張
	 *
	 * @param int $user_id 會員編號。
	 */
	private static function recent_orders( int $user_id ): array {
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 20,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		return array_slice( array_filter( $orders, array( YSAttempts::class, 'all' ) ), 0, 5 );
	}

	/**
	 * 表格
	 *
	 * @param string $title 標題。
	 * @param array  $heads 欄名。
	 * @param array  $rows  內容；[文字, 網址] 會變成連結。
	 */
	private static function table( string $title, array $heads, array $rows ) {
		echo '<h3>' . esc_html( $title ) . '</h3><table class="widefat striped ys-paynow-table"><thead><tr>';
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $cell ) {
				echo '<td>' . ( is_array( $cell ) ? '<a href="' . esc_url( $cell[1] ) . '">' . esc_html( $cell[0] ) . '</a>' : esc_html( $cell ) ) . '</td>';
			}
			echo '</tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="' . count( $heads ) . '">' . esc_html__( '沒有資料', 'ys-paynow-payment' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
