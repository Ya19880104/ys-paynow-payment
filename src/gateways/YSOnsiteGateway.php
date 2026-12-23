<?php
/**
 * 站內付的付款方式：信用卡、分期、虛擬帳號、超商代碼、LINE Pay、Apple Pay
 *
 * 流程：下單 → 訂單成立 → 主機建立 PayNow 付款並先記在訂單 → 顧客在本站付款頁付款。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\gateways;

use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\customer\YSCards;
use yangsheep\paynow\payment\customer\YSCustomers;
use yangsheep\paynow\payment\frontend\YSPayPage;
use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\utils\YSAmount;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderLock;
use yangsheep\paynow\payment\utils\YSOrderMeta;

defined( 'ABSPATH' ) || exit;

class YSOnsiteGateway extends \WC_Payment_Gateway {

	const CREDIT       = 'ys_paynow_credit';
	const SUBSCRIPTION = 'ys_paynow_credit_subscription';
	const INSTALLMENT  = 'ys_paynow_installment';
	const ATM          = 'ys_paynow_atm';
	const CVS          = 'ys_paynow_cvs';
	const LINE_PAY     = 'ys_paynow_linepay';
	const APPLE_PAY    = 'ys_paynow_applepay';

	const PERIODS = array( 3, 6, 9, 12, 18, 24 );

	/** 建立付款時連不到 PayNow 的錯誤代碼 */
	const OFFLINE = 'offline';

	/** 各付款方式的名稱與 PayNow 代碼 */
	public static function types(): array {
		return array(
			self::CREDIT       => array( 'CreditCard', __( 'PayNow 信用卡（站內付）', 'ys-paynow-payment' ), __( '信用卡', 'ys-paynow-payment' ), __( '在本站輸入卡號，一次付清。', 'ys-paynow-payment' ) ),
			self::SUBSCRIPTION => array( 'CreditCard', __( 'PayNow 信用卡定期扣款（站內付）', 'ys-paynow-payment' ), __( '信用卡定期扣款', 'ys-paynow-payment' ), __( '首次付款時記住卡片，之後每一期自動扣款。', 'ys-paynow-payment' ) ),
			self::INSTALLMENT  => array( 'CreditCardInstallment', __( 'PayNow 信用卡分期（站內付）', 'ys-paynow-payment' ), __( '信用卡分期', 'ys-paynow-payment' ), __( '在本站輸入卡號，選擇分期期數。', 'ys-paynow-payment' ) ),
			self::ATM          => array( 'ATM', __( 'PayNow 虛擬帳號（站內付）', 'ys-paynow-payment' ), __( 'ATM 虛擬帳號', 'ys-paynow-payment' ), __( '取得專屬帳號後，用 ATM 或網路銀行轉帳。', 'ys-paynow-payment' ) ),
			self::CVS          => array( 'ConvenienceStore', __( 'PayNow 超商代碼（站內付）', 'ys-paynow-payment' ), __( '超商代碼繳費', 'ys-paynow-payment' ), __( '取得代碼後，到 7-ELEVEN 或全家繳費。', 'ys-paynow-payment' ) ),
			self::LINE_PAY     => array( 'LINEPayOnline', __( 'PayNow LINE Pay（站內付）', 'ys-paynow-payment' ), __( 'LINE Pay', 'ys-paynow-payment' ), __( '用 LINE Pay 付款。', 'ys-paynow-payment' ) ),
			self::APPLE_PAY    => array( 'ApplePay', __( 'PayNow Apple Pay（站內付）', 'ys-paynow-payment' ), __( 'Apple Pay', 'ys-paynow-payment' ), __( '用 Apple 裝置上的 Apple Pay 付款。', 'ys-paynow-payment' ) ),
		);
	}

	/** @var string PayNow 的付款方式代碼 */
	protected $api_method;

	/**
	 * 建構函式
	 *
	 * @param string $id 付款方式代號。
	 */
	public function __construct( string $id ) {
		list( $method, $name, $title, $text ) = self::types()[ $id ];

		$this->id                 = $id;
		$this->api_method         = $method;
		$this->method_title       = $name;
		$this->method_description = $text;
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->form_fields = $this->fields( $title, $text );
		$this->init_settings();
		$this->title       = $this->get_option( 'title', $title );
		$this->description = $this->get_option( 'description', $text );
		$this->has_fields  = $this->offers_saved_card();

		add_action( 'woocommerce_update_options_payment_gateways_' . $id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $id, array( $this, 'receipt_page' ) );
	}

	/**
	 * 設定欄位
	 *
	 * @param string $title 預設名稱。
	 * @param string $text  預設說明。
	 */
	private function fields( string $title, string $text ): array {
		$fields = array(
			'enabled'     => array(
				'title'   => __( '啟用', 'ys-paynow-payment' ),
				'type'    => 'checkbox',
				/* translators: %s: payment method name */
				'label'   => sprintf( __( '啟用 %s', 'ys-paynow-payment' ), $this->method_title ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( '名稱', 'ys-paynow-payment' ),
				'type'        => 'text',
				'description' => __( '顧客在結帳頁看到的名稱。', 'ys-paynow-payment' ),
				'default'     => $title,
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( '說明', 'ys-paynow-payment' ),
				'type'        => 'textarea',
				'description' => __( '顧客選擇這個付款方式時看到的說明。', 'ys-paynow-payment' ),
				'default'     => $text,
				'desc_tip'    => true,
			),
		);

		if ( self::CREDIT === $this->id ) {
			$fields['save_card'] = array(
				'title'       => __( '記住卡片', 'ys-paynow-payment' ),
				'type'        => 'checkbox',
				'label'       => __( '讓會員勾選「記住卡片」，下次不用再輸入卡號', 'ys-paynow-payment' ),
				'description' => __( '需要 PayNow 開通存卡功能。卡號由 PayNow 保存，本站只有末四碼。', 'ys-paynow-payment' ),
				'default'     => 'no',
			);
		}

		if ( self::INSTALLMENT === $this->id ) {
			$fields['periods']   = array(
				'title'       => __( '可分期數', 'ys-paynow-payment' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => array_combine( self::PERIODS, self::PERIODS ),
				'description' => __( '只列出 PayNow 已經替你開通的期數。', 'ys-paynow-payment' ),
				'default'     => array( '3', '6', '12' ),
			);
			$fields['min_total'] = array(
				'title'             => __( '最低訂單金額', 'ys-paynow-payment' ),
				'type'              => 'number',
				'description'       => __( '低於這個金額不顯示分期；0 為不限制。', 'ys-paynow-payment' ),
				'default'           => '0',
				'custom_attributes' => array( 'min' => 0 ),
			);
		}

		if ( in_array( $this->id, array( self::ATM, self::CVS ), true ) ) {
			$fields['expire_days'] = array(
				'title'             => __( '繳費期限（天）', 'ys-paynow-payment' ),
				'type'              => 'number',
				'description'       => __( '從取號當天算起，含當天。', 'ys-paynow-payment' ),
				'default'           => '3',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 30,
				),
			);
		}

		if ( self::LINE_PAY === $this->id ) {
			$fields['channel_id'] = array(
				'title'       => __( 'LINE Pay Channel ID', 'ys-paynow-payment' ),
				'type'        => 'text',
				'description' => __( 'LINE Pay 商家中心提供的 Channel ID，要先請 PayNow 開通 LINE Pay。沒填就不會出現在結帳頁。', 'ys-paynow-payment' ),
				'default'     => '',
			);
		}

		if ( self::APPLE_PAY === $this->id ) {
			$fields['merchant_identifier'] = array(
				'title'       => __( 'Apple Merchant ID', 'ys-paynow-payment' ),
				'type'        => 'text',
				'description' => __( 'Apple 開發者帳號裡的 merchant.xxx.xxx；憑證要和 PayNow 交換，並請 PayNow 開通「執行付款」API。沒填就不會出現在結帳頁。', 'ys-paynow-payment' ),
				'default'     => '',
			);
			$fields['display_name']        = array(
				'title'       => __( '付款時顯示的店名', 'ys-paynow-payment' ),
				'type'        => 'text',
				'description' => __( '顧客在 Apple Pay 畫面看到的名稱，空白時用網站名稱。', 'ys-paynow-payment' ),
				'default'     => '',
			);
			$fields['domain_file']         = array(
				'title'       => __( '網域驗證檔內容', 'ys-paynow-payment' ),
				'type'        => 'textarea',
				/* translators: %s: verification URL */
				'description' => sprintf( __( '在 Apple 開發者後台下載 apple-developer-merchantid-domain-association，用記事本打開後整段貼上。外掛會放在 %s，不用自己上傳檔案。', 'ys-paynow-payment' ), '<code>' . esc_html( home_url( YSOnsiteEndpoints::APPLE_FILE ) ) . '</code>' ),
				'default'     => '',
			);
		}

		return $fields;
	}

	/** 這個付款方式要用的資料是否都填了 */
	private function is_set_up(): bool {
		$needed = array(
			self::LINE_PAY  => 'channel_id',
			self::APPLE_PAY => 'merchant_identifier',
		);
		return YSOptions::onsite_ready() && ( ! isset( $needed[ $this->id ] ) || '' !== trim( (string) $this->get_option( $needed[ $this->id ] ) ) );
	}

	/** 還沒填完時，WooCommerce 會顯示「完成設定」 */
	public function needs_setup() {
		return ! $this->is_set_up();
	}

	/** 結帳頁是否顯示 */
	public function is_available() {
		if ( ! parent::is_available() || ! YSOptions::onsite_enabled() || ! $this->is_set_up() || 'TWD' !== get_woocommerce_currency() ) {
			return false;
		}
		$minimum = self::INSTALLMENT === $this->id ? (float) $this->get_option( 'min_total', 0 ) : 0;
		return $minimum <= 0 || YSAmount::at_checkout() >= $minimum;
	}

	/** Apple Pay 設定頁：網站上已經有別家放的驗證檔時提醒 */
	public function admin_options() {
		$file = ABSPATH . ltrim( YSOnsiteEndpoints::APPLE_FILE, '/' );
		if ( self::APPLE_PAY === $this->id && is_readable( $file ) && trim( (string) file_get_contents( $file ) ) !== trim( (string) $this->get_option( 'domain_file' ) ) ) {
			/* translators: %s: file path */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( '網站上已經有一個 Apple 網域驗證檔（%s），可能是別的金流外掛放的。Apple 會讀到那個檔案，下面貼的內容不會生效；一個網域只能放一份，要改用 PayNow 的，請先移走那個檔案。', 'ys-paynow-payment' ), YSOnsiteEndpoints::APPLE_FILE ) ) . '</p></div>';
		}
		parent::admin_options();
	}

	/** PayNow 的付款方式 */
	public function api_methods(): array {
		return array( $this->api_method );
	}

	/** 結帳頁內容：說明，以及會員的「記住卡片」 */
	public function payment_fields() {
		echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		if ( ! $this->offers_saved_card() || ! is_user_logged_in() ) {
			return;
		}
		$saved = YSCards::of_user( get_current_user_id() );
		printf(
			'<p class="ys-paynow-consent"><label><input type="checkbox" name="ys_paynow_save_card" value="1" %1$s /> %2$s</label></p>',
			checked( ! empty( $saved ), true, false ),
			esc_html( self::saved_card_label( ! empty( $saved ) ) )
		);
	}

	/**
	 * 「記住卡片」的文字；PayNow 存卡和用舊卡是同一個開關
	 *
	 * @param bool $has_cards 會員是否已經有存過的卡。
	 */
	public static function saved_card_label( bool $has_cards ): string {
		return $has_cards
			? __( '使用我存過的卡片，或記住這次輸入的卡片', 'ys-paynow-payment' )
			: __( '由 PayNow 記住這張卡片，下次不用再輸入卡號', 'ys-paynow-payment' );
	}

	/** 是否提供「記住卡片」 */
	public function offers_saved_card(): bool {
		return self::CREDIT === $this->id && 'yes' === $this->get_option( 'save_card' );
	}

	/**
	 * 結帳：訂單成立後到付款頁；一般結帳頁會用視窗直接開，不換頁
	 *
	 * @param int $order_id 訂單編號。
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $this->offers_saved_card() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce 結帳流程已核對。
			$order->update_meta_data( YSOrderMeta::SAVE_CARD, empty( $_POST['ys_paynow_save_card'] ) ? 'no' : 'yes' );
			$order->save();
		}
		return array(
			'result'           => 'success',
			'redirect'         => YSPayPage::url_for( $order, $this->id ),
			'ys_paynow_order'  => $order->get_id(),
			'ys_paynow_key'    => $order->get_order_key(),
			'ys_paynow_member' => is_user_logged_in(),
			'ys_paynow_choose' => $order->get_checkout_payment_url(),
		);
	}

	/**
	 * 付款頁
	 *
	 * @param int $order_id 訂單編號。
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		?>
		<div class="ys-paynow-pay" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-key="<?php echo esc_attr( $order->get_order_key() ); ?>">
			<p class="ys-paynow-status" role="status"><?php esc_html_e( '正在載入付款表單…', 'ys-paynow-payment' ); ?></p>
		</div>
		<noscript><p><?php esc_html_e( '付款需要開啟瀏覽器的 JavaScript。', 'ys-paynow-payment' ); ?></p></noscript>
		<?php
		YSPayPage::switch_link( $order );
	}

	/**
	 * 取得可以付款的 PayNow 付款；同一張訂單、同樣金額會沿用還沒按過付款的那一筆
	 *
	 * 送出過的一律不沿用：上一次的失敗會留在 PayNow 那一筆上，沿用的話分不出是哪一次的結果。
	 *
	 * @param \WC_Order $order 訂單。
	 * @return array{key:string,secret:string,env:string}|\WP_Error
	 */
	public function open_payment( $order ) {
		$env   = YSOptions::onsite_env();
		$binds = YSCustomers::is_owner( $order ) && $this->binds_card( $order );

		if ( self::SUBSCRIPTION === $this->id && ! $binds ) {
			return new \WP_Error( 'login', __( '定期扣款要記住你的卡片，請先登入會員再付款。', 'ys-paynow-payment' ) );
		}

		$customer = $binds ? YSCustomers::for_order( $order, $env ) : '';
		if ( self::SUBSCRIPTION === $this->id && '' === $customer ) {
			// 沒有顧客編號就存不了卡，收了首期、下一期卻扣不到款，所以先不讓顧客付。
			$order->add_order_note( __( 'PayNow 沒有建立這位會員的資料，存不了卡片，所以沒有開放付款。請客人稍後再試；一直這樣時請聯絡 PayNow。', 'ys-paynow-payment' ) );
			return new \WP_Error( 'no_customer', self::sorry() );
		}

		foreach ( array_reverse( YSAttempts::in_state( $order, YSAttempts::STATE_NEW ) ) as $attempt ) {
			if ( $attempt['gateway'] !== $this->id || $attempt['env'] !== $env || (int) $attempt['amount'] !== YSAmount::of_order( $order )
				|| $attempt['auto'] || $attempt['customer'] !== $customer ) {
				continue;
			}
			$answer = ( new YSPaynowApi( $env ) )->get_intent( $attempt['intent'] );
			$intent = $answer['result'];
			if ( 'ok' === $answer['outcome'] && self::is_untouched( $intent ) ) {
				return array(
					'key'    => $attempt['key'],
					'secret' => (string) $intent['secret'],
					'env'    => $env,
				);
			}
			break;
		}

		return $this->create_payment( $order, $customer );
	}

	/**
	 * PayNow 那一筆是不是還沒有人付過；官方範例的 payment 是空的，欄位說明則寫可能是 Draft，兩種都接受
	 *
	 * @param array $intent PayNow 的付款。
	 */
	private static function is_untouched( array $intent ): bool {
		$status  = $intent['status'] ?? '';
		$payment = $intent['payment'] ?? null;
		$inner   = is_array( $payment ) && $payment ? ( $payment['status'] ?? '' ) : 'draft';
		return is_string( $status ) && 'draft' === strtolower( $status ) && is_string( $inner ) && 'draft' === strtolower( $inner )
			&& ! empty( $intent['secret'] ) && is_string( $intent['secret'] );
	}

	/** 建立不了付款時給顧客看的話 */
	private static function sorry(): string {
		return __( '目前無法建立付款，請稍後再試，或改用其他付款方式。', 'ys-paynow-payment' );
	}

	/**
	 * 向 PayNow 建立付款，並先記在訂單上
	 *
	 * @param \WC_Order $order    訂單。
	 * @param string    $customer PayNow 顧客編號；有帶就會存卡。
	 * @param bool      $auto     主機自動扣款（訂閱續扣）。
	 * @return array|\WP_Error
	 */
	public function create_payment( $order, string $customer = '', bool $auto = false ) {
		if ( YSAttempts::too_many( $order ) ) {
			return new \WP_Error( 'too_many', __( '這張訂單今天嘗試付款的次數太多，請明天再試，或聯絡店家。', 'ys-paynow-payment' ) );
		}

		$env    = YSOptions::onsite_env();
		$key    = 'YP' . $order->get_id() . 'T' . strtoupper( bin2hex( random_bytes( 6 ) ) );
		$amount = YSAmount::of_order( $order );
		$body   = array(
			'amount'                => $amount,
			'currency'              => 'TWD',
			'paymentNo'             => $key,
			/* translators: 1: site name, 2: order number */
			'description'           => mb_substr( sprintf( __( '%1$s 訂單 %2$s', 'ys-paynow-payment' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number() ), 0, 200 ),
			'resultUrl'             => YSOnsiteEndpoints::back_url( $key ),
			'webhookUrl'            => YSOnsiteEndpoints::webhook_url(),
			'allowedPaymentMethods' => $this->api_methods(),
		);
		if ( '' !== $customer ) {
			$body['customer'] = $customer;
		}
		if ( self::INSTALLMENT === $this->id ) {
			$body['allowInstallments'] = array_values( array_intersect( self::PERIODS, array_map( 'intval', (array) $this->get_option( 'periods' ) ) ) );
		}
		if ( in_array( $this->id, array( self::ATM, self::CVS ), true ) ) {
			$body['expireDays'] = min( 30, max( 1, (int) $this->get_option( 'expire_days', 3 ) ) );
		}
		if ( self::LINE_PAY === $this->id ) {
			$body['linePayOnlineInfo'] = $this->line_pay_info( $order, $amount, $body['description'] );
		}
		if ( ! in_array( $this->api_method, array( 'CreditCard', 'CreditCardInstallment' ), true ) ) {
			// 訂單上已經有帳單資料，不用請顧客再填一次（信用卡是 PayNow 規定要填）。
			$body['isBillToRequiredMethods'] = array( $this->api_method => false );
		}

		$answer = ( new YSPaynowApi( $env ) )->create_intent( $body );
		$intent = $answer['result'];
		if ( 'ok' !== $answer['outcome'] || empty( $intent['id'] ) || empty( $intent['secret'] ) ) {
			/* translators: %s: reason */
			$order->add_order_note( sprintf( __( '無法建立 PayNow 付款：%s', 'ys-paynow-payment' ), '' !== $answer['message'] ? $answer['message'] : __( 'PayNow 沒有說明原因', 'ys-paynow-payment' ) ) );
			return new \WP_Error( 'unknown' === $answer['outcome'] ? self::OFFLINE : 'create_failed', self::sorry() );
		}

		// 訂閱一定要能存卡，否則下一期扣不到款。
		if ( self::SUBSCRIPTION === $this->id && true !== ( $intent['meta']['allowUseCardToken'] ?? null ) ) {
			$order->add_order_note( __( 'PayNow 還沒有替這個商家開通存卡功能，所以不能使用定期扣款。請聯絡 PayNow 開通。', 'ys-paynow-payment' ) );
			YSLogger::warning( 'PayNow 沒有開通存卡，定期扣款不能使用', array( 'order' => $order->get_id(), 'env' => $env ) );
			return new \WP_Error( 'no_card_token', self::sorry() );
		}

		YSOrderLock::run(
			$order->get_id(),
			function ( $order ) use ( $key, $env, $amount, $intent, $customer, $auto ) {
				YSAttempts::add(
					$order,
					array(
						'key'      => $key,
						'route'    => YSAttempts::ONSITE,
						'gateway'  => $this->id,
						'env'      => $env,
						'intent'   => (string) $intent['id'],
						'amount'   => $amount,
						'customer' => $customer,
						'auto'     => $auto,
					)
				);
				$order->save();
			}
		);

		return array(
			'key'    => $key,
			'secret' => (string) $intent['secret'],
			'env'    => $env,
			'intent' => (string) $intent['id'],
		);
	}

	/**
	 * LINE Pay 需要的商品資料；整張訂單算一項，金額才會剛好相同
	 *
	 * @param \WC_Order $order  訂單。
	 * @param int       $amount 金額。
	 * @param string    $name   名稱。
	 */
	private function line_pay_info( $order, int $amount, string $name ): array {
		$id = (string) $order->get_id();
		return array(
			'channelId' => trim( (string) $this->get_option( 'channel_id' ) ),
			'options'   => array( 'displayLocale' => 'zh_TW' ),
			'packages'  => array(
				array(
					'id'       => $id,
					'name'     => mb_substr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 100 ),
					'amount'   => $amount,
					'products' => array(
						array(
							'id'       => $id,
							'name'     => $name,
							'price'    => $amount,
							'quantity' => 1,
						),
					),
				),
			),
		);
	}

	/** 付款按鈕的文字 */
	public function button_text(): string {
		$texts = array(
			self::ATM      => __( '取得轉帳帳號', 'ys-paynow-payment' ),
			self::CVS      => __( '取得繳費代碼', 'ys-paynow-payment' ),
			self::LINE_PAY => __( '前往 LINE Pay', 'ys-paynow-payment' ),
		);
		return $texts[ $this->id ] ?? __( '確認付款', 'ys-paynow-payment' );
	}

	/** Apple Pay 畫面顯示的店名 */
	public function apple_name(): string {
		$name = trim( (string) $this->get_option( 'display_name' ) );
		return mb_substr( '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 64 );
	}

	/**
	 * 這張訂單付款時會不會存卡
	 *
	 * @param \WC_Order $order 訂單。
	 */
	protected function binds_card( $order ): bool {
		return $this->offers_saved_card() && 'yes' === $order->get_meta( YSOrderMeta::SAVE_CARD );
	}

	/**
	 * 能不能從訂單頁直接退款
	 *
	 * @param \WC_Order $order 訂單。
	 */
	public function can_refund_order( $order ) {
		return parent::can_refund_order( $order ) && $order && null !== YSRefunds::payment_of( $order );
	}

	/**
	 * 退款
	 *
	 * @param int        $order_id 訂單編號。
	 * @param float|null $amount   金額。
	 * @param string     $reason   原因。
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return YSRefunds::refund( (int) $order_id, $amount, (string) $reason );
	}
}
