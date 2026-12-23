<?php
/**
 * PayNow 記住的卡片（WooCommerce 付款代碼）
 *
 * 只存代碼、卡別、末四碼，不存卡號。PayNow 沒有提供有效期限，所以不用 WooCommerce 內建的信用卡類別。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\customer;

defined( 'ABSPATH' ) || exit;

final class YSCardToken extends \WC_Payment_Token {

	const TYPE = 'ys_paynow_card';

	/** @var string */
	protected $type = self::TYPE;

	/** @var array */
	protected $extra_data = array(
		'last4'     => '',
		'card_type' => '',
		'customer'  => '',
		'env'       => '',
	);

	/**
	 * 掛上 WooCommerce
	 */
	public static function init() {
		add_filter(
			'woocommerce_payment_token_class',
			function ( $class, $type ) {
				return self::TYPE === $type ? self::class : $class;
			},
			10,
			2
		);
		add_filter( 'woocommerce_payment_methods_list_item', array( __CLASS__, 'list_item' ), 10, 2 );
		add_action( 'woocommerce_payment_token_deleted', array( __CLASS__, 'deleted' ), 10, 2 );
	}

	/**
	 * 顯示名稱
	 *
	 * @param string $deprecated 舊參數，沒有使用。
	 */
	public function get_display_name( $deprecated = '' ) {
		/* translators: 1: card brand, 2: last four digits */
		return sprintf( __( '%1$s 末四碼 %2$s', 'ys-paynow-payment' ), wc_get_credit_card_type_label( $this->get_card_type() ? $this->get_card_type() : __( '信用卡', 'ys-paynow-payment' ) ), $this->get_last4() );
	}

	/** 欄位名稱的前綴 */
	protected function get_hook_prefix() {
		return 'woocommerce_payment_token_ys_paynow_card_get_';
	}

	/** 資料是否完整 */
	public function validate() {
		return parent::validate() && preg_match( '/^\d{4}$/D', (string) $this->get_last4( 'edit' ) ) && $this->get_customer( 'edit' ) && $this->get_env( 'edit' );
	}

	/**
	 * 「我的帳號 → 付款方式」列表
	 *
	 * @param array             $item  一列。
	 * @param \WC_Payment_Token $token 卡片。
	 */
	public static function list_item( $item, $token ) {
		if ( self::TYPE === $token->get_type() ) {
			$item['method']['last4'] = $token->get_last4();
			$item['method']['brand'] = $token->get_card_type() ? $token->get_card_type() : __( '信用卡', 'ys-paynow-payment' );
		}
		return $item;
	}

	/**
	 * 會員刪掉卡片
	 *
	 * @param int               $token_id 編號。
	 * @param \WC_Payment_Token $token    卡片。
	 */
	public static function deleted( $token_id, $token ) {
		if ( $token instanceof self && YSCustomers::of( $token->get_user_id(), $token->get_env() ) === $token->get_customer() ) {
			YSCustomers::forget( $token->get_user_id(), $token->get_env() );
		}
	}

	/** 末四碼 */
	public function get_last4( $context = 'view' ) {
		return $this->get_prop( 'last4', $context );
	}

	/** 設定末四碼 */
	public function set_last4( $value ) {
		$this->set_prop( 'last4', $value );
	}

	/** 卡別 */
	public function get_card_type( $context = 'view' ) {
		return $this->get_prop( 'card_type', $context );
	}

	/** 設定卡別 */
	public function set_card_type( $value ) {
		$this->set_prop( 'card_type', strtolower( (string) $value ) );
	}

	/** PayNow 顧客編號 */
	public function get_customer( $context = 'view' ) {
		return $this->get_prop( 'customer', $context );
	}

	/** 設定 PayNow 顧客編號 */
	public function set_customer( $value ) {
		$this->set_prop( 'customer', $value );
	}

	/** 環境 */
	public function get_env( $context = 'view' ) {
		return $this->get_prop( 'env', $context );
	}

	/** 設定環境 */
	public function set_env( $value ) {
		$this->set_prop( 'env', $value );
	}
}
