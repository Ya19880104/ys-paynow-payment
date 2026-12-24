<?php
/**
 * 顧客看到的付款資訊：繳費代碼、卡片末四碼、未付款提醒
 *
 * 感謝頁、我的帳號、訂單信都會顯示。舊外掛留下的繳費資訊也讀得到。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\frontend;

use yangsheep\paynow\payment\api\YSRedirectApi;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\handlers\YSPaymentApplier;
use yangsheep\paynow\payment\settings\YSLegacyMigration;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSOrderDisplay {

	/**
	 * 掛上顯示位置
	 */
	public static function init() {
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'page' ), 5 );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'page' ), 5 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email' ), 10, 3 );
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'totals' ), 10, 2 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( __CLASS__, 'received_text' ), 20, 2 );
	}

	/**
	 * 感謝頁、我的帳號
	 *
	 * @param int $order_id 訂單編號。
	 */
	public static function page( $order_id ) {
		$order = wc_get_order( $order_id );
		$info  = $order ? self::how_to_pay( $order ) : array();

		if ( $info ) {
			YSPayPage::style();
			echo '<section class="ys-paynow-codes"><h2>' . esc_html( $info['title'] ) . '</h2><dl>';
			foreach ( $info['rows'] as $label => $value ) {
				echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
			}
			echo '</dl><p>' . esc_html( $info['hint'] ) . '</p>';
			if ( '' !== $info['url'] ) {
				echo '<p><a class="button" href="' . esc_url( $info['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $info['link'] ) . '</a></p>';
			}
			echo '</section>';
			return;
		}

		$latest = $order ? YSAttempts::latest( $order ) : null;
		if ( $latest && YSAttempts::STATE_SENT === $latest['state'] && time() - (int) $latest['sent'] < DAY_IN_SECONDS && $order->needs_payment() ) {
			YSPayPage::style();
			echo '<p class="ys-paynow-status">' . esc_html__( '付款結果還在確認中，有結果會自動更新訂單並寄信通知，請不要重複付款。', 'ys-paynow-payment' ) . '</p>';
		}
	}

	/**
	 * 寄給顧客的信
	 *
	 * @param \WC_Order $order    訂單。
	 * @param bool      $to_admin 是不是寄給店家。
	 * @param bool      $is_plain 是不是純文字信。
	 */
	public static function email( $order, $to_admin, $is_plain = false ) {
		$info = $to_admin || ! $order instanceof \WC_Order ? array() : self::how_to_pay( $order );
		if ( ! $info ) {
			return;
		}

		if ( $is_plain ) {
			$lines = array( $info['title'] );
			foreach ( $info['rows'] as $label => $value ) {
				$lines[] = $label . '：' . $value;
			}
			$lines[] = $info['hint'];
			$lines[] = esc_url_raw( $info['url'] );
			echo "\n" . wp_strip_all_tags( implode( "\n", $lines ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 純文字信，網址不能轉成 HTML 寫法。
			return;
		}

		echo '<h2>' . esc_html( $info['title'] ) . '</h2><table cellspacing="0" cellpadding="6" border="1" style="width:100%;margin-bottom:16px;">';
		foreach ( $info['rows'] as $label => $value ) {
			echo '<tr><th scope="row" style="text-align:left;">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</table><p>' . esc_html( $info['hint'] ) . '</p>';
		if ( '' !== $info['url'] ) {
			echo '<p><a href="' . esc_url( $info['url'] ) . '">' . esc_html( $info['link'] ) . '</a></p>';
		}
	}

	/**
	 * 訂單明細的付款方式加上末四碼與分期
	 *
	 * @param array     $rows  明細。
	 * @param \WC_Order $order 訂單。
	 */
	public static function totals( $rows, $order ) {
		if ( ! $order instanceof \WC_Order || ! YSPaymentApplier::is_ours( $order ) ) {
			return $rows;
		}
		$card = $order->get_meta( YSOrderMeta::CARD );
		$card = is_array( $card ) ? $card : array();
		if ( ! $card && YSRedirectGateway::knows( $order->get_payment_method() ) ) {
			$card['last4'] = (string) $order->get_meta( YSOrderMeta::OLD_PAN_NO4 );
		}
		if ( empty( $card['last4'] ) || ! isset( $rows['payment_method']['value'] ) ) {
			return $rows;
		}

		/* translators: %s: last four digits */
		$text = sprintf( __( '末四碼 %s', 'ys-paynow-payment' ), $card['last4'] );
		if ( ! empty( $card['installments'] ) && (int) $card['installments'] > 1 ) {
			/* translators: %d: number of installments */
			$text .= '，' . sprintf( __( '分 %d 期', 'ys-paynow-payment' ), (int) $card['installments'] );
		}
		$rows['payment_method']['value'] .= esc_html( '（' . $text . '）' );
		return $rows;
	}

	/**
	 * 訂單成立但還沒付款時的提醒；店家在付款方式設定裡寫的優先
	 *
	 * @param string          $text  原本的文字。
	 * @param \WC_Order|false $order 訂單。
	 */
	public static function received_text( $text, $order ) {
		if ( ! $order instanceof \WC_Order || YSPaymentApplier::is_paid( $order ) || YSLegacyMigration::old_plugin_active() || ! YSRedirectGateway::knows( $order->get_payment_method() ) ) {
			return $text;
		}
		$settings = get_option( 'woocommerce_' . $order->get_payment_method() . '_settings' );
		$message  = is_array( $settings ) ? trim( (string) ( $settings['incomplete_payment_message'] ?? '' ) ) : '';
		return '' !== $message ? wp_kses_post( $message ) : esc_html__( '我們已經收到你的訂單，但還沒有收到付款。', 'ys-paynow-payment' );
	}

	/**
	 * 怎麼繳費；已付款、過期或沒有取號時回空陣列
	 *
	 * @param \WC_Order $order 訂單。
	 * @return array{title:string,rows:array,hint:string,url:string,link:string}|array{}
	 */
	public static function how_to_pay( $order ): array {
		if ( YSPaymentApplier::is_paid( $order ) || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			return array();
		}

		$codes   = $order->get_meta( YSOrderMeta::CODES );
		$codes   = is_array( $codes ) && ! empty( $codes['number'] ) ? $codes : self::old_codes( $order );
		$attempt = YSAttempts::get( $order, $codes['key'] ?? '' );
		if ( ! $codes || ( $attempt && YSAttempts::STATE_WAITING !== $attempt['state'] ) ) {
			return array();
		}

		$due = ! empty( $codes['due'] ) ? YSDates::text( (int) $codes['due'] ) : (string) ( $codes['due_text'] ?? '' );
		if ( ! empty( $codes['due'] ) && (int) $codes['due'] < time() ) {
			return array(
				'title' => __( '繳費期限已過', 'ys-paynow-payment' ),
				'rows'  => array( __( '繳費期限', 'ys-paynow-payment' ) => $due ),
				'hint'  => __( '原本的繳費資訊不能再使用。已經繳費的不用處理，入帳後會自動更新訂單；還沒繳費的，請重新下單。', 'ys-paynow-payment' ),
				'url'   => '',
				'link'  => '',
			);
		}

		$rows = array();
		$url  = '';
		$link = '';
		switch ( $codes['type'] ) {
			case 'atm':
				$rows[ __( '銀行代碼', 'ys-paynow-payment' ) ] = trim( $codes['bank'] . ' ' . ( $codes['bank_name'] ?? '' ) );
				$rows[ __( '轉帳帳號', 'ys-paynow-payment' ) ] = $codes['number'];
				$hint = __( '請用 ATM 或網路銀行轉帳，金額要完全相同。收到款項後訂單會自動更新，不用另外通知。', 'ys-paynow-payment' );
				break;
			case 'ibon':
				$rows[ __( 'ibon 繳費代碼', 'ys-paynow-payment' ) ] = $codes['number'];
				$hint = __( '請到 7-ELEVEN 的 ibon 選「代碼輸入」，輸入代碼並列印繳費單，再到櫃台付款。', 'ys-paynow-payment' );
				break;
			case 'famiport':
				$rows[ __( 'FamiPort 繳費代碼', 'ys-paynow-payment' ) ] = $codes['number'];
				$hint = __( '請到全家便利商店的 FamiPort 輸入代碼並列印繳費單，再到櫃台付款。', 'ys-paynow-payment' );
				break;
			case 'icash':
				$rows[ __( 'icash Pay 付款代碼', 'ys-paynow-payment' ) ] = $codes['number'];
				$hint = __( '請用 icash Pay 完成付款。', 'ys-paynow-payment' );
				$url  = (string) ( $codes['url'] ?? '' );
				$link = __( '打開 icash Pay', 'ys-paynow-payment' );
				break;
			default:
				$rows[ __( '繳費單號', 'ys-paynow-payment' ) ] = $codes['number'];
				$hint = __( '請打開繳費條碼，到超商櫃台出示條碼付款。', 'ys-paynow-payment' );
				$url  = YSRedirectApi::barcode_url( $codes['env'] ?? YSOptions::redirect_env(), $codes['number'] );
				$link = __( '打開繳費條碼', 'ys-paynow-payment' );
		}

		// 帳號和代碼的金額在取號時就固定了，之後改訂單不會跟著變。
		$rows[ __( '繳費金額', 'ys-paynow-payment' ) ] = 'NT$' . number_format( $attempt ? (int) $attempt['amount'] : YSAmount::of_order( $order ) );
		if ( '' !== $due ) {
			$rows[ __( '繳費期限', 'ys-paynow-payment' ) ] = $due;
		}

		return array(
			'title' => __( '繳費資訊', 'ys-paynow-payment' ),
			'rows'  => array_filter( $rows, 'strlen' ),
			'hint'  => $hint,
			'url'   => $url,
			'link'  => $link,
		);
	}

	/**
	 * 舊外掛留在訂單上的繳費資訊
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function old_codes( $order ): array {
		$types = array(
			'paynow-virtual-account' => array( 'atm', YSOrderMeta::OLD_ATM_NO ),
			'paynow-ibon'            => array( 'ibon', YSOrderMeta::OLD_IBON_NO ),
			'paynow-barcode'         => array( 'barcode', YSOrderMeta::OLD_TRAN_ID ),
		);
		$type = $types[ $order->get_payment_method() ] ?? null;
		if ( ! $type || YSLegacyMigration::old_plugin_active() || 'F' !== (string) $order->get_meta( YSOrderMeta::OLD_TRAN_STATUS ) ) {
			return array();
		}
		$number = (string) $order->get_meta( $type[1] );
		$due    = (string) $order->get_meta( YSOrderMeta::OLD_DUE_DATE );
		return '' === $number ? array() : array(
			'type'     => $type[0],
			'number'   => $number,
			'bank'     => (string) $order->get_meta( YSOrderMeta::OLD_BANK_CODE ),
			'due'      => YSDates::parse( $due ),
			'due_text' => $due,
		);
	}
}
