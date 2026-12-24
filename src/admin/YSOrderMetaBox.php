<?php
/**
 * 訂單編輯頁的「PayNow 付款資料」
 *
 * 付款紀錄、卡片、繳費代碼、退款進度、退款帳戶，以及「向 PayNow 查詢」。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\admin;

use yangsheep\paynow\payment\api\YSPaymentResult;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\frontend\YSOrderDisplay;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\handlers\YSPaymentApplier;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\settings\YSLegacyMigration;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSLockBusyException;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

final class YSOrderMetaBox {

	const RECHECK = 'ys_paynow_recheck';

	/**
	 * 掛上訂單頁（新舊兩種訂單儲存方式都用同一個掛點）
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ), 10, 2 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_bank' ), 60 );
		add_action( 'admin_post_' . self::RECHECK, array( __CLASS__, 'recheck' ) );
	}

	/**
	 * 只在 PayNow 的訂單顯示
	 *
	 * @param string             $screen 畫面。
	 * @param \WC_Order|\WP_Post $object 訂單。
	 */
	public static function register( $screen, $object = null ) {
		if ( ! in_array( $screen, array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) ) {
			return;
		}
		$order = self::order_of( $object );
		if ( $order && self::is_ours( $order ) ) {
			YSToolbox::style();
			add_meta_box( 'ys-paynow-payment', __( 'PayNow 付款資料', 'ys-paynow-payment' ), array( __CLASS__, 'render' ), $screen, 'side', 'high' );
		}
	}

	/**
	 * 內容
	 *
	 * @param \WC_Order|\WP_Post $object 訂單。
	 */
	public static function render( $object ) {
		$order  = self::order_of( $object );
		$review = $order->has_status( 'on-hold' ) ? (string) $order->get_meta( YSOrderMeta::REVIEW ) : '';
		$paid   = YSRefunds::payment_of( $order );

		if ( '' !== $review ) {
			/* translators: %s: reason */
			echo '<p class="ys-paynow-alert">' . esc_html( sprintf( __( '這筆付款要請你核對：%s。核對沒問題後，把訂單改成「處理中」即可。', 'ys-paynow-payment' ), $review ) ) . '</p>';
		}
		$checked = self::checked_text();
		if ( '' !== $checked ) {
			echo '<p class="ys-paynow-info">' . esc_html( $checked ) . '</p>';
		}

		self::summary( $order, $paid ? $paid : YSAttempts::latest( $order ) );
		self::attempts( $order );
		self::refunds( $order );
		if ( $paid && ! YSAttempts::all( $order ) && ! $order->get_total_refunded() ) {
			echo '<p class="ys-paynow-info">' . esc_html__( '這筆是舊外掛收的款。如果以前在 PayNow 後台退過，請先用「手動退款」登記到這張訂單，避免退兩次。', 'ys-paynow-payment' ) . '</p>';
		}
		if ( $paid && YSRefunds::needs_bank( $paid ) && $order->get_remaining_refund_amount() > 0 ) {
			self::bank( $order );
		}

		printf(
			'<p><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::RECHECK . '&order_id=' . $order->get_id() ), self::RECHECK . '_' . $order->get_id() ) ),
			esc_html__( '向 PayNow 查詢', 'ys-paynow-payment' )
		);
	}

	/**
	 * 儲存訂單時一起存退款帳戶
	 *
	 * @param int $order_id 訂單編號。
	 */
	public static function save_bank( $order_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce 儲存訂單時已核對。
		$post = isset( $_POST['ys_paynow_bank'] ) && is_array( $_POST['ys_paynow_bank'] ) ? wp_unslash( $_POST['ys_paynow_bank'] ) : null;
		if ( null === $post ) {
			return;
		}

		$bank = array();
		foreach ( array( 'bank', 'branch', 'account' ) as $name ) {
			$bank[ $name ] = isset( $post[ $name ] ) && is_string( $post[ $name ] ) ? preg_replace( '/\D/', '', $post[ $name ] ) : '';
		}
		$is_empty = '' === implode( '', $bank );
		if ( ! $is_empty && ( 3 !== strlen( $bank['bank'] ) || 4 !== strlen( $bank['branch'] ) || strlen( $bank['account'] ) < 8 || strlen( $bank['account'] ) > 16 ) ) {
			self::bank_not_saved( 'bank' );
			return;
		}

		try {
			YSOrderLock::run(
				(int) $order_id,
				function ( $order ) use ( $bank, $is_empty ) {
					if ( $is_empty ) {
						$order->delete_meta_data( YSOrderMeta::REFUND_BANK );
					} else {
						$order->update_meta_data( YSOrderMeta::REFUND_BANK, $bank );
					}
					$order->save();
				}
			);
		} catch ( YSLockBusyException $e ) {
			self::bank_not_saved( 'bank_busy' );
		}
	}

	/**
	 * 按下「向 PayNow 查詢」
	 */
	public static function recheck() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( self::RECHECK . '_' . $order_id );
		$order = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! self::is_ours( $order ) ) {
			wp_die( esc_html__( '找不到訂單，或權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
		}

		try {
			$outcome = self::look_up( $order );
		} catch ( YSLockBusyException $e ) {
			$outcome = YSPaymentApplier::UNKNOWN;
		}

		wp_safe_redirect( add_query_arg( 'ys_paynow_checked', $outcome, $order->get_edit_order_url() ) );
		exit;
	}

	/**
	 * 還沒有結果的付款與退款都向 PayNow 查一次
	 *
	 * @param \WC_Order $order 訂單。
	 * @return string 要告訴店家哪一個結果：收到錢的優先，其次是最新的一筆付款；都沒有變動時，看退款有沒有更新。
	 */
	public static function look_up( $order ): string {
		$order_id = $order->get_id();
		$was_paid = YSPaymentApplier::is_paid( $order );

		// 舊外掛送出的付款沒有紀錄，先補一筆才查得到。
		if ( ! $was_paid && ! YSAttempts::all( $order ) && YSRedirectGateway::knows( $order->get_payment_method() ) ) {
			$order = YSAttempts::adopt( $order );
		}
		$open = array_filter(
			YSAttempts::all( $order ),
			function ( $attempt ) {
				return $attempt['sent'] && YSAttempts::STATE_PAID !== $attempt['state'];
			}
		);

		// 訂單本來就收到錢了（已付清，或等店家核對），這幾種代表另外那一筆沒有新的結果。
		$nothing = $was_paid ? array( YSPaymentApplier::PAID ) : array();
		if ( ! $was_paid && YSAttempts::paid( $order ) ) {
			$nothing = array( YSPaymentApplier::UNPAID, YSPaymentApplier::FAILED, YSPaymentApplier::EXPIRED );
		}

		$outcome = 'none';
		foreach ( array_reverse( array_slice( $open, -3, null, true ) ) as $attempt ) {
			$result = YSRecheck::query( $attempt );
			$seen   = YSPaymentApplier::apply( $order_id, $attempt['key'], $result, 'admin' );
			if ( $result->is( YSPaymentResult::UNKNOWN ) ) {
				$seen = YSPaymentApplier::UNKNOWN;
			}
			if ( in_array( $seen, $nothing, true ) ) {
				continue;
			}
			if ( YSPaymentApplier::UNKNOWN === $seen || in_array( $seen, YSPaymentApplier::MONEY_IN, true ) ) {
				$outcome = $seen;
				break;
			}
			$outcome = 'none' === $outcome ? $seen : $outcome;
		}

		$before = YSRefunds::all( YSOrderLock::fresh( $order_id ) );
		YSRefunds::recheck( $order_id );
		$order = YSOrderLock::fresh( $order_id );
		if ( 'none' === $outcome && YSRefunds::all( $order ) !== $before ) {
			$outcome = 'refund';
		} elseif ( 'none' === $outcome && YSRefunds::unresolved( $order ) ) {
			$outcome = YSPaymentApplier::UNKNOWN;
		}
		return $outcome;
	}

	/*
	|----------------------------------------------------------------------
	| 各區塊
	|----------------------------------------------------------------------
	*/

	/**
	 * 最重要的一次付款
	 *
	 * @param \WC_Order  $order   訂單。
	 * @param array|null $attempt 付款成功的那一次，或最近一次。
	 */
	private static function summary( $order, ?array $attempt ) {
		$rows = array();
		$card = $order->get_meta( YSOrderMeta::CARD );
		$card = is_array( $card ) ? $card : array( 'last4' => (string) $order->get_meta( YSOrderMeta::OLD_PAN_NO4 ) );

		if ( $attempt ) {
			$rows[ __( '付款方式', 'ys-paynow-payment' ) ] = self::method_name( $attempt['gateway'] );
			if ( YSOptions::SANDBOX === $attempt['env'] ) {
				$rows[ __( '環境', 'ys-paynow-payment' ) ] = __( '測試環境，沒有真的收款', 'ys-paynow-payment' );
			}
			$rows[ __( '單號', 'ys-paynow-payment' ) ]     = $attempt['key'];
			$rows[ __( '交易編號', 'ys-paynow-payment' ) ] = $attempt['txn'];
			if ( $attempt['confirmed'] ) {
				$rows[ __( '向 PayNow 查證', 'ys-paynow-payment' ) ] = YSDates::text( (int) $attempt['confirmed'] );
			}
		} else {
			$rows[ __( '交易編號', 'ys-paynow-payment' ) ] = (string) $order->get_meta( YSOrderMeta::OLD_TRAN_ID );
			$rows[ __( '錯誤訊息', 'ys-paynow-payment' ) ] = (string) $order->get_meta( YSOrderMeta::OLD_ERRDESC );
		}

		if ( ! empty( $card['last4'] ) ) {
			$rows[ __( '卡片', 'ys-paynow-payment' ) ] = trim( strtoupper( $card['brand'] ?? '' ) . ' •••• ' . $card['last4'] );
		}
		if ( ! empty( $card['approval'] ) ) {
			$rows[ __( '授權碼', 'ys-paynow-payment' ) ] = $card['approval'];
		}
		if ( ! empty( $card['installments'] ) && (int) $card['installments'] > 1 ) {
			/* translators: %d: number of installments */
			$rows[ __( '分期', 'ys-paynow-payment' ) ] = sprintf( __( '%d 期', 'ys-paynow-payment' ), (int) $card['installments'] );
		}
		$rows += YSOrderDisplay::how_to_pay( $order )['rows'] ?? array();

		echo '<dl class="ys-paynow-rows">';
		foreach ( array_filter( $rows, 'strlen' ) as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl>';
	}

	/**
	 * 每一次付款
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function attempts( $order ) {
		$list = YSAttempts::all( $order );
		if ( ! $list ) {
			return;
		}
		/* translators: %d: number of attempts */
		echo '<details class="ys-paynow-list"><summary>' . esc_html( sprintf( __( '付款紀錄（%d 次）', 'ys-paynow-payment' ), count( $list ) ) ) . '</summary><ul>';
		foreach ( array_reverse( $list ) as $attempt ) {
			$time = (int) ( $attempt['sent'] ? $attempt['sent'] : $attempt['created'] );
			$text = array( YSDates::text( $time ), self::method_name( $attempt['gateway'] ), 'NT$' . number_format( (int) $attempt['amount'] ), self::state_name( $attempt ), $attempt['message'], $attempt['key'] );
			echo '<li>' . esc_html( implode( '，', array_filter( $text, 'strlen' ) ) ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * 退款進度
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function refunds( $order ) {
		$list = YSRefunds::all( $order );
		if ( ! $list ) {
			return;
		}

		$names = array(
			YSRefunds::SENT       => __( '不知道有沒有成功', 'ys-paynow-payment' ),
			YSRefunds::PROCESSING => __( 'PayNow 處理中', 'ys-paynow-payment' ),
			YSRefunds::DONE       => __( '已退款', 'ys-paynow-payment' ),
			YSRefunds::REFUSED    => __( '沒有退款', 'ys-paynow-payment' ),
		);
		echo '<h4>' . esc_html__( '退款', 'ys-paynow-payment' ) . '</h4><ul class="ys-paynow-refunds">';
		foreach ( array_reverse( $list ) as $record ) {
			echo '<li>' . esc_html( 'NT$' . number_format( (int) $record['amount'] ) . '，' . ( $names[ $record['state'] ] ?? '' ) . '，' . YSDates::text( (int) $record['time'] ) ) . '</li>';
		}
		echo '</ul>';

		if ( array_filter( $list, array( YSRefunds::class, 'needs_booking' ) ) ) {
			echo '<p class="ys-paynow-alert">' . esc_html__( 'PayNow 收下了一筆退款，但 WooCommerce 還沒有登記。請按下面的「向 PayNow 查詢」補登，不要再退一次。', 'ys-paynow-payment' ) . '</p>';
		}
		$open = YSRefunds::unresolved( $order );
		if ( $open && ! YSRefunds::is_answerable( $open ) ) {
			echo '<p class="ys-paynow-alert">' . esc_html__( '有一筆退款不知道結果，這段期間不會再送出退款。請按下面的「向 PayNow 查詢」；還是沒有結果，過三分鐘再重新整理這一頁，會請你回答有沒有退。', 'ys-paynow-payment' ) . '</p>';
		} elseif ( $open ) {
			$name = YSRefunds::ANSWER . '_' . $order->get_id() . '_' . $open['id'];
			$url  = wp_nonce_url( admin_url( 'admin-post.php?action=' . YSRefunds::ANSWER . '&order_id=' . $order->get_id() . '&refund=' . $open['id'] ), $name );
			/* translators: %s: amount */
			echo '<p class="ys-paynow-alert">' . esc_html( sprintf( __( '退款 NT$%s 不知道結果，這段期間不會再送出退款。請先按下面的「向 PayNow 查詢」；還是沒有結果，就到 PayNow 後台看有沒有這筆退款，再按：', 'ys-paynow-payment' ), number_format( (int) $open['amount'] ) ) ) . '</p>';
			echo '<p class="ys-paynow-answers"><a class="button" href="' . esc_url( $url . '&refunded=1' ) . '">' . esc_html__( 'PayNow 已經退款', 'ys-paynow-payment' ) . '</a> <a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'PayNow 沒有退款', 'ys-paynow-payment' ) . '</a></p>';
		}
	}

	/**
	 * 虛擬帳號與超商付款的退款帳戶
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function bank( $order ) {
		$bank   = $order->get_meta( YSOrderMeta::REFUND_BANK );
		$bank   = is_array( $bank ) ? $bank : array();
		$fields = array(
			'bank'    => array( __( '銀行代碼（3 碼）', 'ys-paynow-payment' ), 3 ),
			'branch'  => array( __( '分行代碼（4 碼）', 'ys-paynow-payment' ), 4 ),
			'account' => array( __( '帳號', 'ys-paynow-payment' ), 20 ),
		);

		echo '<h4>' . esc_html__( '客人的退款帳戶', 'ys-paynow-payment' ) . '</h4>';
		echo '<p class="description">' . esc_html__( '這種付款要退到銀行帳戶。填好後先按「更新」儲存訂單，再按退款；PayNow 收下退款後，帳號會自動清除。', 'ys-paynow-payment' ) . '</p>';
		$why = self::bank_texts()[ self::told() ] ?? '';
		if ( '' !== $why ) {
			$why .= $bank ? __( '目前還是原來填的帳戶。', 'ys-paynow-payment' ) : '';
			echo '<p class="ys-paynow-alert">' . esc_html( $why ) . '</p>';
		}
		foreach ( $fields as $name => $field ) {
			printf(
				'<p><label>%1$s<input type="text" inputmode="numeric" autocomplete="off" name="ys_paynow_bank[%2$s]" maxlength="%3$d" value="%4$s" /></label></p>',
				esc_html( $field[0] ),
				esc_attr( $name ),
				absint( $field[1] ),
				esc_attr( $bank[ $name ] ?? '' )
			);
		}
	}

	/*
	|----------------------------------------------------------------------
	| 小工具
	|----------------------------------------------------------------------
	*/

	/** 重新載入訂單頁時，網址帶著要說明的事 */
	private static function told(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定顯示哪一句話。
		return isset( $_GET['ys_paynow_checked'] ) ? sanitize_key( $_GET['ys_paynow_checked'] ) : '';
	}

	/** 退款帳戶沒有儲存的原因 */
	private static function bank_texts(): array {
		return array(
			'bank'      => __( 'PayNow 退款帳戶沒有儲存：銀行代碼要 3 碼、分行代碼要 4 碼、帳號要 8 到 16 碼。', 'ys-paynow-payment' ),
			'bank_busy' => __( 'PayNow 退款帳戶沒有儲存：這張訂單正在處理付款，請稍後再存一次。', 'ys-paynow-payment' ),
		);
	}

	/**
	 * 說明退款帳戶為什麼沒有儲存
	 *
	 * WooCommerce 的提示是全站共用的，別人這時打開後台就會先被他看掉，所以區塊裡也說明一次。
	 *
	 * @param string $why bank_texts() 的代碼。
	 */
	private static function bank_not_saved( string $why ) {
		\WC_Admin_Meta_Boxes::add_error( self::bank_texts()[ $why ] );
		$mark = function ( $url ) use ( $why ) {
			return add_query_arg( 'ys_paynow_checked', $why, $url );
		};
		add_filter( 'woocommerce_redirect_order_location', $mark );
		add_filter( 'redirect_post_location', $mark );
	}

	/** 剛才按「向 PayNow 查詢」的結果 */
	private static function checked_text(): string {
		$texts = array(
			'none'                       => __( '已查詢，沒有需要更新的資料。', 'ys-paynow-payment' ),
			'refund'                     => __( '已查詢，退款進度已更新。', 'ys-paynow-payment' ),
			YSPaymentApplier::PAID       => __( '已查詢：付款成功。', 'ys-paynow-payment' ),
			YSPaymentApplier::DUPLICATE  => __( '已查詢：收到付款，但這張訂單之前已經付清，請看訂單備註。', 'ys-paynow-payment' ),
			YSPaymentApplier::REVIEW     => __( '已查詢：收到付款，但需要你核對，請看訂單備註。', 'ys-paynow-payment' ),
			YSPaymentApplier::WAITING    => __( '已查詢：還沒繳費。', 'ys-paynow-payment' ),
			YSPaymentApplier::PROCESSING => __( '已查詢：PayNow 還在處理。', 'ys-paynow-payment' ),
			YSPaymentApplier::FAILED     => __( '已查詢：付款失敗。', 'ys-paynow-payment' ),
			YSPaymentApplier::UNPAID     => __( '已查詢：沒有付款。', 'ys-paynow-payment' ),
			YSPaymentApplier::EXPIRED    => __( '已查詢：繳費期限已過，沒有付款。', 'ys-paynow-payment' ),
			YSPaymentApplier::UNKNOWN    => __( 'PayNow 沒有給出明確的結果，請稍後再查一次。', 'ys-paynow-payment' ),
		);
		return $texts[ self::told() ] ?? '';
	}

	/**
	 * 一次付款的狀態
	 *
	 * @param array $attempt 付款。
	 */
	private static function state_name( array $attempt ): string {
		if ( YSAttempts::STATE_NEW === $attempt['state'] && $attempt['sent'] ) {
			return __( '送出過，沒有付成', 'ys-paynow-payment' );
		}
		$flags = array(
			YSPaymentApplier::DUPLICATE => __( '重複付款', 'ys-paynow-payment' ),
			YSPaymentApplier::REVIEW    => __( '收到款項，待核對', 'ys-paynow-payment' ),
		);
		$names = array(
			YSAttempts::STATE_NEW     => __( '沒有按下付款', 'ys-paynow-payment' ),
			YSAttempts::STATE_SENT    => __( '等待結果', 'ys-paynow-payment' ),
			YSAttempts::STATE_WAITING => __( '等待繳費', 'ys-paynow-payment' ),
			YSAttempts::STATE_FAILED  => __( '失敗', 'ys-paynow-payment' ),
			YSAttempts::STATE_UNPAID  => __( '沒有付款', 'ys-paynow-payment' ),
			YSAttempts::STATE_EXPIRED => __( '繳費期限已過', 'ys-paynow-payment' ),
			YSAttempts::STATE_PAID    => __( '付款成功', 'ys-paynow-payment' ),
		);
		return $flags[ $attempt['flag'] ] ?? ( $names[ $attempt['state'] ] ?? '' );
	}

	/**
	 * 付款方式的後台名稱
	 *
	 * @param string $id 付款方式代號。
	 */
	private static function method_name( string $id ): string {
		$types = YSOnsiteGateway::types() + YSRedirectGateway::types();
		return $types[ $id ][1] ?? $id;
	}

	/**
	 * 是不是由本外掛處理的訂單
	 *
	 * @param \WC_Order $order 訂單。
	 */
	private static function is_ours( $order ): bool {
		$method = $order->get_payment_method();
		return isset( YSOnsiteGateway::types()[ $method ] )
			|| YSAttempts::all( $order )
			|| ( YSRedirectGateway::knows( $method ) && ! YSLegacyMigration::old_plugin_active() );
	}

	/**
	 * 兩種訂單頁給的東西不同，統一成訂單
	 *
	 * @param mixed $object 訂單或文章。
	 */
	private static function order_of( $object ): ?\WC_Order {
		$order = $object instanceof \WP_Post ? wc_get_order( $object->ID ) : $object;
		return $order instanceof \WC_Order ? $order : null;
	}
}
