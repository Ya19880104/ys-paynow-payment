<?php
/**
 * 區塊結帳
 *
 * 結帳頁只顯示名稱、說明、卡片選項；訂單成立後到付款頁輸入付款資料。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\gateways\YSSubscriptionGateway;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSBlocksMethod extends AbstractPaymentMethodType {

	const HANDLE = 'ys-paynow-blocks';

	/** @var YSOnsiteGateway|YSRedirectGateway */
	private $gateway;

	/**
	 * 建構函式
	 *
	 * @param YSOnsiteGateway|YSRedirectGateway $gateway 付款方式。
	 */
	public function __construct( $gateway ) {
		$this->gateway = $gateway;
		$this->name    = $gateway->id;
	}

	/**
	 * 登記每一種付款方式
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry 登記處。
	 */
	public static function register( $registry ) {
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( $gateway instanceof YSOnsiteGateway || $gateway instanceof YSRedirectGateway ) {
				$registry->register( new self( $gateway ) );
			}
		}
	}

	/** 讀設定 */
	public function initialize() {
		$this->settings = $this->gateway->settings;
	}

	/** 有沒有打開；金額、幣別等條件由 WooCommerce 依購物車判斷 */
	public function is_active() {
		$is_on = $this->gateway instanceof YSOnsiteGateway ? YSOptions::onsite_enabled() : YSOptions::redirect_enabled();
		return $is_on && 'yes' === $this->gateway->enabled && ! $this->gateway->needs_setup();
	}

	/** 前端程式（所有付款方式共用一支） */
	public function get_payment_method_script_handles() {
		wp_register_script( self::HANDLE, YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/js/ys-paynow-blocks.js', array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities' ), YS_PAYNOW_PAYMENT_VERSION, true );
		wp_add_inline_script( self::HANDLE, '(window.ysPaynowBlocks=window.ysPaynowBlocks||{})[' . wp_json_encode( $this->name ) . ']=' . wp_json_encode( $this->get_payment_method_data() ) . ';', 'before' );
		return array( self::HANDLE );
	}

	/** 給前端的資料 */
	public function get_payment_method_data() {
		$data = array(
			'id'          => $this->gateway->id,
			'title'       => $this->gateway->get_title(),
			'description' => wp_strip_all_tags( $this->gateway->get_description() ),
			'icon'        => $this->gateway->icon,
			'supports'    => array_values( $this->gateway->supports ),
			'applePay'    => YSOnsiteGateway::APPLE_PAY === $this->gateway->id,
		);
		if ( $this->gateway instanceof YSOnsiteGateway && $this->gateway->offers_saved_card() && is_user_logged_in() ) {
			$has              = (bool) YSCards::of_user( get_current_user_id() );
			$data['saveCard'] = array(
				'label'   => YSOnsiteGateway::saved_card_label( $has ),
				'checked' => $has,
			);
		}
		if ( $this->gateway instanceof YSSubscriptionGateway ) {
			$data['consent'] = YSSubscriptionGateway::consent_text();
			$data['choose']  = __( '選擇扣款的卡片', 'ys-paynow-payment' );
			$data['cards']   = array();
			foreach ( YSCards::of_user( get_current_user_id() ) as $card ) {
				$data['cards'][] = array(
					'id'    => (string) $card->get_id(),
					'label' => $card->get_display_name(),
				);
			}
		}
		return $data;
	}
}
