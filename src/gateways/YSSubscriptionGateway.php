<?php
/**
 * 信用卡定期扣款（WooCommerce Subscriptions）
 *
 * 只在購物車或訂單有訂閱時出現。首次付款時 PayNow 記住卡片，之後由主機扣款。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\gateways;

use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAmount;

defined( 'ABSPATH' ) || exit;

final class YSSubscriptionGateway extends YSOnsiteGateway {

	/**
	 * 建構函式
	 */
	public function __construct() {
		parent::__construct( self::SUBSCRIPTION );
		$this->has_fields = true;
		$this->supports   = array(
			'products',
			'refunds',
			'tokenization',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
			'multiple_subscriptions',
		);
	}

	/** 只在有訂閱時出現；不用付款的情況要先有存好的卡 */
	public function is_available() {
		if ( ! parent::is_available() || ! YSSubscriptions::in_context() ) {
			return false;
		}
		return ! $this->needs_saved_card() || YSCards::of_user( get_current_user_id() );
	}

	/**
	 * 每次都存卡
	 *
	 * @param \WC_Order $order 訂單。
	 */
	protected function binds_card( $order ): bool {
		return true;
	}

	/** 定期扣款的說明；結帳前一定要讓顧客看到 */
	public static function consent_text(): string {
		return __( '付款後 PayNow 會記住這張卡，之後每一期自動扣款；你可以隨時在「我的帳號」取消訂閱或刪除卡片。', 'ys-paynow-payment' );
	}

	/** 結帳頁內容 */
	public function payment_fields() {
		if ( ! $this->needs_saved_card() ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
			echo '<p class="ys-paynow-consent">' . esc_html( self::consent_text() ) . '</p>';
			return;
		}

		// 換卡、首期 0 元：PayNow 沒有「只綁卡不扣款」，所以從已存的卡片選。
		echo '<fieldset class="ys-paynow-cards"><legend>' . esc_html__( '選擇扣款的卡片', 'ys-paynow-payment' ) . '</legend>';
		$checked = true;
		foreach ( YSCards::of_user( get_current_user_id() ) as $token ) {
			printf(
				'<label><input type="radio" name="ys_paynow_card" value="%1$d" %2$s /> %3$s</label><br />',
				(int) $token->get_id(),
				checked( $checked, true, false ),
				esc_html( $token->get_display_name() )
			);
			$checked = false;
		}
		echo '</fieldset><p>' . esc_html__( '要換成新的卡片，請在下一次付款時輸入新卡。', 'ys-paynow-payment' ) . '</p>';
	}

	/**
	 * 結帳、換卡
	 *
	 * @param int $order_id 訂單或訂閱編號。
	 */
	public function process_payment( $order_id ) {
		$order       = wc_get_order( $order_id );
		$is_changing = function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order );

		if ( ! $is_changing && (float) $order->get_total() > 0 ) {
			return parent::process_payment( $order_id );
		}

		$card = $this->chosen_card( (int) $order->get_user_id() );
		if ( ! $card ) {
			throw new \Exception( esc_html__( '請先選擇一張已存的卡片。', 'ys-paynow-payment' ) );
		}

		if ( $is_changing ) {
			YSSubscriptions::bind( $order, $card );
			return array(
				'result'   => 'success',
				'redirect' => $order->get_view_order_url(),
			);
		}

		YSSubscriptions::bind_order( $order, $card );
		$order->payment_complete();
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** 這一次不會刷卡，只能用已存的卡（換卡、首期 0 元） */
	private function needs_saved_card(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定畫面。
		return isset( $_GET['change_payment_method'] ) || YSAmount::at_checkout() <= 0;
	}

	/**
	 * 顧客選的卡；沒有送出選擇時用預設卡（區塊結帳）
	 *
	 * @param int $user_id 會員編號。
	 */
	private function chosen_card( int $user_id ) {
		$cards = YSCards::of_user( $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce 結帳流程已核對。
		$id = isset( $_POST['ys_paynow_card'] ) && is_scalar( $_POST['ys_paynow_card'] ) ? absint( $_POST['ys_paynow_card'] ) : 0;
		if ( $id ) {
			return $cards[ $id ] ?? null;
		}
		foreach ( $cards as $card ) {
			if ( $card->is_default() ) {
				return $card;
			}
		}
		return $cards ? reset( $cards ) : null;
	}
}
