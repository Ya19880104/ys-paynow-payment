<?php
/**
 * 設定頁（電商工具箱 → PayNow 金流）
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\settings;

use yangsheep\paynow\payment\admin\YSToolbox;
use yangsheep\paynow\payment\api\YSPaynowApi;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\gateways\YSOnsiteGateway;
use yangsheep\paynow\payment\gateways\YSRedirectGateway;
use yangsheep\paynow\payment\handlers\YSRedirectEndpoints;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSDates;
use yangsheep\paynow\payment\utils\YSLogger;
use yangsheep\paynow\payment\utils\YSOptions;
use yangsheep\paynow\payment\utils\YSOrderMeta;
use yangsheep\paynow\payment\utils\YSSignals;

defined( 'ABSPATH' ) || exit;

final class YSSettingsTab {

	const PAGE  = 'ys-paynow-payment';
	const NONCE = 'ys_paynow_payment_settings';

	/** 會儲存的欄位 ⇒ 種類；secret 不會印在頁面上，留白代表不改；public 要先確認貼的不是私鑰 */
	const FIELDS = array(
		'onsite_enabled'         => 'toggle',
		'redirect_enabled'       => 'toggle',
		'cancel_expired'         => 'toggle',
		'debug_log'              => 'toggle',
		'accent_color'           => 'color',
		'onsite_testmode'        => 'toggle',
		'production_public_key'  => 'public',
		'production_private_key' => 'secret',
		'sandbox_public_key'     => 'public',
		'sandbox_private_key'    => 'secret',
		'redirect_testmode'      => 'toggle',
		'redirect_web_no'        => 'code',
		'redirect_password'      => 'secret',
	);

	/** @var self|null */
	private static $instance = null;

	/** 取得唯一的實例 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** 掛上選單與工具箱卡片 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 21 );
		add_filter( 'ys_toolbox_plugins', array( $this, 'toolbox_card' ) );
	}

	/**
	 * 工具箱卡片
	 *
	 * @param array $plugins 已註冊的外掛。
	 */
	public function toolbox_card( $plugins ) {
		$plugins[] = array(
			'name'    => __( 'PayNow 金流', 'ys-paynow-payment' ),
			'version' => YS_PAYNOW_PAYMENT_VERSION,
			'icon'    => 'dashicons-money-alt',
			'desc'    => __( 'PayNow 站內付（信用卡、分期、虛擬帳號、超商代碼、LINE Pay、Apple Pay、訂閱扣款）與跳轉付款頁。', 'ys-paynow-payment' ),
			'url'     => admin_url( 'admin.php?page=' . self::PAGE ),
		);
		return $plugins;
	}

	/** 選單 */
	public function menu() {
		YSToolbox::ensure_menu();
		$hook = add_submenu_page( YSToolbox::SLUG, __( 'PayNow 金流設定', 'ys-paynow-payment' ), __( 'PayNow 金流', 'ys-paynow-payment' ), 'manage_options', self::PAGE, array( $this, 'render' ) );
		add_action( 'load-' . $hook, array( $this, 'load' ) );
	}

	/** 打開設定頁之前：儲存、載入樣式 */
	public function load() {
		if ( isset( $_POST['ys_paynow_save'] ) ) {
			check_admin_referer( self::NONCE );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( '權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
			}
			$message = $this->save( wp_unslash( $_POST ) );
			$tab     = isset( $_POST['tab'] ) ? sanitize_key( $_POST['tab'] ) : 'general';
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $tab . '&ys_message=' . $message ) );
			exit;
		}
		YSToolbox::style();
		wp_enqueue_script( 'ys-paynow-admin', YS_PAYNOW_PAYMENT_PLUGIN_URL . 'assets/js/ys-paynow-admin.js', array(), YS_PAYNOW_PAYMENT_VERSION, true );
	}

	/*
	|----------------------------------------------------------------------
	| 儲存
	|----------------------------------------------------------------------
	*/

	/**
	 * 儲存設定
	 *
	 * @param array $post 表單內容。
	 * @return string 要顯示哪一則訊息。
	 */
	private function save( array $post ): string {
		foreach ( self::FIELDS as $key => $type ) {
			$value = isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? trim( $post[ $key ] ) : '';
			switch ( $type ) {
				case 'toggle':
					$value = 'yes' === $value ? 'yes' : 'no';
					break;
				case 'secret':
					// 不用 sanitize_text_field()：它會改掉 %xx 之類的字元，密碼就不對了。
					$value = preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
					if ( '' === $value ) {
						continue 2;
					}
					break;
				case 'color':
					$value = (string) sanitize_hex_color( $value );
					break;
				case 'code':
					$value = strtoupper( sanitize_text_field( $value ) );
					break;
				default:
					continue 2;
			}
			YSOptions::set( $key, $value );
		}

		// 只改店家在這一頁動過的開關；剛在 WooCommerce 付款頁改好的不蓋掉。
		$chosen = isset( $post['ys_paynow_gateways'] ) && is_array( $post['ys_paynow_gateways'] ) ? $post['ys_paynow_gateways'] : array();
		$before = isset( $post['ys_paynow_before'] ) && is_array( $post['ys_paynow_before'] ) ? $post['ys_paynow_before'] : array();
		foreach ( $this->gateways() as $id => $gateway ) {
			$enabled = isset( $chosen[ $id ] ) ? 'yes' : 'no';
			if ( isset( $before[ $id ] ) && $enabled !== $before[ $id ] ) {
				$gateway->update_option( 'enabled', $enabled );
			}
		}

		$message = 'saved';
		foreach ( array( YSOptions::PRODUCTION, YSOptions::SANDBOX ) as $env ) {
			$value   = $post[ $env . '_public_key' ] ?? '';
			$result  = $this->save_public_key( $env, is_string( $value ) ? sanitize_text_field( $value ) : '' );
			$message = 'saved' === $message ? $result : $message;
		}

		if ( 'saved' === $message && YSOptions::onsite_enabled() && '' !== YSOptions::private_key() ) {
			$answer  = ( new YSPaynowApi() )->list_refunds( 1, 1 );
			$message = in_array( $answer['http'], array( 401, 403 ), true ) ? 'bad_key' : $message;
		}
		return $message;
	}

	/**
	 * 儲存公鑰。公鑰會送到顧客的瀏覽器，所以先確認貼的不是私鑰：和存過的私鑰相同，或 PayNow 把它當私鑰收下，都不存。
	 * 只有 401 明確代表「不是這個環境的私鑰」；其他拒絕也可能是帳號還不能查，要同一個環境的私鑰查得到才算數。
	 *
	 * @param string $env   環境。
	 * @param string $value 新的公鑰。
	 * @return string 要顯示哪一則訊息。
	 */
	private function save_public_key( string $env, string $value ): string {
		if ( '' !== $value && in_array( $value, array( YSOptions::private_key( YSOptions::PRODUCTION ), YSOptions::private_key( YSOptions::SANDBOX ) ), true ) ) {
			if ( YSOptions::public_key( $env ) === $value ) {
				YSOptions::set( $env . '_public_key', '' );
			}
			return 'same_key';
		}
		if ( '' !== $value && $value !== YSOptions::public_key( $env ) ) {
			$answer = ( new YSPaynowApi( $env, $value ) )->list_refunds( 1, 1 );
			if ( 'ok' === $answer['outcome'] ) {
				return 'same_key';
			}
			if ( self::is_busy( $answer ) ) {
				return 'not_checked';
			}
			if ( 401 !== $answer['http'] ) {
				$private = ( new YSPaynowApi( $env ) )->list_refunds( 1, 1 );
				if ( 'ok' !== $private['outcome'] ) {
					return self::is_busy( $private ) ? 'not_checked' : 'not_sure';
				}
			}
			// 貼成另一個環境的私鑰時，這個環境也不認得，要問那一邊。
			$other = YSOptions::SANDBOX === $env ? YSOptions::PRODUCTION : YSOptions::SANDBOX;
			if ( 'ok' === ( new YSPaynowApi( $other, $value ) )->list_refunds( 1, 1 )['outcome'] ) {
				return 'same_key';
			}
		}
		YSOptions::set( $env . '_public_key', $value );
		return 'saved';
	}

	/**
	 * PayNow 暫時沒有回答，過一會兒再問就好
	 *
	 * @param array $answer API 回應。
	 */
	private static function is_busy( array $answer ): bool {
		return 'unknown' === $answer['outcome'] || 429 === $answer['http'];
	}

	/** 本外掛的付款方式；舊外掛還在運作時，跳轉的由它處理，不在這裡 */
	private function gateways(): array {
		return array_filter(
			WC()->payment_gateways()->payment_gateways(),
			function ( $gateway ) {
				return $gateway instanceof YSOnsiteGateway || $gateway instanceof YSRedirectGateway;
			}
		);
	}

	/*
	|----------------------------------------------------------------------
	| 畫面
	|----------------------------------------------------------------------
	*/

	/** 設定頁 */
	public function render() {
		$tabs = array(
			'general'      => __( '一般設定', 'ys-paynow-payment' ),
			'onsite'       => __( '站內付', 'ys-paynow-payment' ),
			'redirect'     => __( '跳轉付款頁', 'ys-paynow-payment' ),
			'subscription' => __( '訂閱扣款', 'ys-paynow-payment' ),
			'confirm'      => __( '付款確認', 'ys-paynow-payment' ),
			'legacy'       => __( '舊外掛轉移', 'ys-paynow-payment' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定顯示哪一頁。
		$now = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		$now = isset( $tabs[ $now ] ) ? $now : 'general';
		?>
		<div class="wrap ys-settings-wrap">
			<div class="ys-settings-header">
				<h1><span class="dashicons dashicons-money-alt" aria-hidden="true"></span> <?php esc_html_e( 'PayNow 金流設定', 'ys-paynow-payment' ); ?></h1>
				<p><?php esc_html_e( '設定 PayNow 站內付與跳轉付款頁、訂閱扣款，並接手舊版 PayNow Payment 的設定。', 'ys-paynow-payment' ); ?></p>
			</div>
			<hr class="wp-header-end">
			<?php $this->message(); ?>

			<nav class="ys-paynow-tabs">
				<?php foreach ( $tabs as $id => $name ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $id ) ); ?>" class="nav-tab<?php echo $id === $now ? ' nav-tab-active' : ''; ?>" data-tab="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" class="ys-settings-form" autocomplete="off">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="tab" value="<?php echo esc_attr( $now ); ?>">
				<?php foreach ( $tabs as $id => $name ) : ?>
					<div class="ys-tab-content" id="ys-tab-<?php echo esc_attr( $id ); ?>"<?php echo $id === $now ? '' : ' hidden'; ?>>
						<?php $this->{ 'tab_' . $id }(); ?>
					</div>
				<?php endforeach; ?>
				<p class="ys-submit-wrap"><button type="submit" name="ys_paynow_save" value="1" class="button button-primary button-large"><?php esc_html_e( '儲存設定', 'ys-paynow-payment' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/** 儲存或轉移後的訊息 */
	private function message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定顯示哪一句話。
		$key  = isset( $_GET['ys_message'] ) ? sanitize_key( $_GET['ys_message'] ) : '';
		$list = array(
			'saved'    => array( 'success', __( '設定已儲存。', 'ys-paynow-payment' ) ),
			'bad_key'  => array( 'error', __( '設定已儲存，但 PayNow 不接受這組私鑰，站內付還不能使用。請確認環境（測試或正式）對不對、公鑰和私鑰有沒有貼反。', 'ys-paynow-payment' ) ),
			'same_key' => array( 'error', __( '貼在公鑰欄位的是私鑰，所以公鑰沒有儲存（其他設定已儲存）。公鑰會送到顧客的瀏覽器，私鑰不能外流，請重新貼上公鑰。', 'ys-paynow-payment' ) ),
			'not_checked' => array( 'error', __( '公鑰沒有儲存（其他設定已儲存）：目前連不到 PayNow，無法確認貼的不是私鑰。請過幾分鐘再儲存一次。', 'ys-paynow-payment' ) ),
			'not_sure' => array( 'error', __( '公鑰沒有儲存（其他設定已儲存）：PayNow 沒有明確說貼的是不是私鑰，要等它接受同一個環境的私鑰才能確認。請確認私鑰有填、測試和正式沒有弄反，再把公鑰貼上儲存一次。', 'ys-paynow-payment' ) ),
			'taken'    => array( 'success', __( '已由 YS PayNow Payment 接手，舊的 PayNow 金流已停用。PayNow 後台的網址不用改。', 'ys-paynow-payment' ) ),
			'manual'   => array( 'warning', __( '設定已經帶入，但找不到舊外掛的檔案，請到「外掛」頁自己停用舊的 PayNow 金流外掛。', 'ys-paynow-payment' ) ),
			'migrated' => array( 'success', __( '已重新帶入舊外掛的設定。', 'ys-paynow-payment' ) ),
		);
		if ( isset( $list[ $key ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $list[ $key ][0] ) . ' is-dismissible"><p>' . esc_html( $list[ $key ][1] ) . '</p></div>';
		}
	}

	/** 一般設定 */
	private function tab_general() {
		$this->open( __( '付款路線', 'ys-paynow-payment' ), __( '兩條路線可以同時使用，也可以只用一條', 'ys-paynow-payment' ) );
		$this->toggle( 'onsite_enabled', __( '站內付', 'ys-paynow-payment' ), __( '顧客在本站付款，不離開網站。需要 PayNow 的公鑰與私鑰。', 'ys-paynow-payment' ), 'yes', $this->onsite_state() );
		$this->toggle( 'redirect_enabled', __( '跳轉付款頁', 'ys-paynow-payment' ), __( '顧客到 PayNow 的網頁付款，完成後回到本站。使用商家代號與交易密碼，和舊版 PayNow Payment 相同。', 'ys-paynow-payment' ), 'no', $this->redirect_state() );
		$this->note( __( '關掉一條路線後，結帳頁不會再出現那條路線的付款方式；已經成立的訂單仍然收得到付款結果，也可以退款、自動續扣。', 'ys-paynow-payment' ) );
		$this->close();

		$this->open( __( '訂單與外觀', 'ys-paynow-payment' ) );
		$this->toggle( 'cancel_expired', __( '逾期自動取消', 'ys-paynow-payment' ), __( '虛擬帳號、超商代碼過了繳費期限，並且向 PayNow 確認沒有付款後，自動取消訂單、放回庫存。', 'ys-paynow-payment' ), 'yes' );
		$this->row(
			'accent_color',
			__( '付款表單主色', 'ys-paynow-payment' ),
			sprintf( '<input type="text" id="accent_color" name="accent_color" value="%s" class="regular-text" placeholder="#2c3e50" pattern="#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})" maxlength="7">', esc_attr( YSOptions::get( 'accent_color' ) ) ),
			__( '站內付表單的重點顏色，例如 #2c3e50。空白時用 PayNow 的預設。', 'ys-paynow-payment' )
		);
		$this->toggle( 'debug_log', __( '詳細紀錄', 'ys-paynow-payment' ), __( '平常只記錄異常；打開後每一步都會記錄，方便查問題。不會記錄卡號、金鑰和顧客資料。', 'ys-paynow-payment' ), 'no' );
		$this->row( '', __( '紀錄位置', 'ys-paynow-payment' ), '<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=' . YSLogger::SOURCE ) ) . '">' . esc_html__( 'WooCommerce → 狀態 → 記錄', 'ys-paynow-payment' ) . '</a>' );
		$this->close();
	}

	/** 站內付 */
	private function tab_onsite() {
		$this->open( __( '連線', 'ys-paynow-payment' ), __( '金鑰請向 PayNow 申請，測試與正式各一組', 'ys-paynow-payment' ) );
		$this->toggle( 'onsite_testmode', __( '測試環境', 'ys-paynow-payment' ), __( '打開時使用 PayNow 測試環境，不會真的收款。正式營業前要關掉。', 'ys-paynow-payment' ), 'yes', $this->onsite_state() );
		$this->text( 'production_public_key', __( '正式公鑰（PublicKey）', 'ys-paynow-payment' ) );
		$this->secret( 'production_private_key', __( '正式私鑰（PrivateKey）', 'ys-paynow-payment' ) );
		$this->text( 'sandbox_public_key', __( '測試公鑰（PublicKey）', 'ys-paynow-payment' ) );
		$this->secret( 'sandbox_private_key', __( '測試私鑰（PrivateKey）', 'ys-paynow-payment' ) );
		$this->close();
		$this->gateway_table( array_keys( YSOnsiteGateway::types() ) );
	}

	/** 跳轉付款頁 */
	private function tab_redirect() {
		$this->open( __( '連線', 'ys-paynow-payment' ), __( '和舊版 PayNow Payment 使用同一組資料', 'ys-paynow-payment' ) );
		$this->toggle( 'redirect_testmode', __( '測試環境', 'ys-paynow-payment' ), __( '打開時送到 PayNow 測試平台，不會真的收款。正式營業前要關掉。', 'ys-paynow-payment' ), 'yes', $this->redirect_state() );
		$this->text( 'redirect_web_no', __( '商家代號（WebNo）', 'ys-paynow-payment' ), __( '通常是統一編號或身分證字號。', 'ys-paynow-payment' ) );
		$this->secret( 'redirect_password', __( '交易密碼', 'ys-paynow-payment' ), __( 'PayNow 商家後台的「交易密碼」，不是登入密碼。', 'ys-paynow-payment' ) );
		$this->close();

		if ( YSLegacyMigration::old_plugin_active() ) {
			$this->notice( __( '舊的 PayNow 金流還在運作，跳轉付款目前由它處理。到「舊外掛轉移」按一下就能接手，接手後這裡會出現各付款方式的開關。', 'ys-paynow-payment' ) );
			return;
		}
		$this->gateway_table( array_keys( YSRedirectGateway::types() ) );
	}

	/** 訂閱扣款 */
	private function tab_subscription() {
		$gateway = $this->gateways()[ YSOnsiteGateway::SUBSCRIPTION ] ?? null;
		$yes     = __( '已完成', 'ys-paynow-payment' );
		$steps   = array(
			array( __( '安裝並啟用 WooCommerce Subscriptions', 'ys-paynow-payment' ), YSSubscriptions::is_active() ? $yes : __( '還沒有啟用', 'ys-paynow-payment' ), YSSubscriptions::is_active() ),
			array( __( '站內付的公鑰與私鑰', 'ys-paynow-payment' ), YSOptions::onsite_ready() ? $yes : __( '還沒有填', 'ys-paynow-payment' ), YSOptions::onsite_ready() ),
			array( __( '啟用「信用卡定期扣款（站內付）」', 'ys-paynow-payment' ), $gateway && 'yes' === $gateway->enabled ? $yes : __( '還沒有啟用', 'ys-paynow-payment' ), $gateway && 'yes' === $gateway->enabled ),
			array( __( '請 PayNow 開通「存卡」與「執行付款 API」', 'ys-paynow-payment' ), __( '請向 PayNow 確認', 'ys-paynow-payment' ), false ),
		);

		$this->open( __( '開始之前', 'ys-paynow-payment' ), __( '四項都完成，才能自動扣款', 'ys-paynow-payment' ) );
		foreach ( $steps as $step ) {
			$this->row( '', $step[0], $this->badge( $step[1], $step[2] ? 'good' : 'wait' ) );
		}
		$this->close();

		$this->open( __( '運作方式', 'ys-paynow-payment' ) );
		$this->note( __( '首次付款：會員付款時由 PayNow 記住卡片，本站只存末四碼與代碼。', 'ys-paynow-payment' ) );
		$this->note( __( '每一期：到期時由主機向 PayNow 扣款，成功後訂單自動完成付款。', 'ys-paynow-payment' ) );
		$this->note( __( '扣款失敗：依 WooCommerce Subscriptions 的失敗重試規則處理，會員也可以用付款連結自己付款。', 'ys-paynow-payment' ) );
		$this->note( __( '不確定有沒有扣到：訂單先保留並持續向 PayNow 查詢，不會重複扣款。', 'ys-paynow-payment' ) );
		$this->note( __( '更換卡片：會員在「我的帳號 → 訂閱」更改付款方式。PayNow 只能在付款時記住新卡，不能單獨綁卡。', 'ys-paynow-payment' ) );
		$this->close();
	}

	/** 付款確認 */
	private function tab_confirm() {
		$this->open( __( 'PayNow 要通知的網址', 'ys-paynow-payment' ), __( '從舊外掛換過來的商店，網址相同，不用改', 'ys-paynow-payment' ) );
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			$this->notice( __( '網站的永久連結還是「預設」，PayNow 的通知會收不到。請到「設定 → 永久連結」選其他格式。', 'ys-paynow-payment' ) );
		}
		$this->url( __( '跳轉：信用卡、分期、WebATM、銀聯', 'ys-paynow-payment' ), WC()->api_request_url( YSRedirectEndpoints::ONLINE ) );
		$this->url( __( '跳轉：虛擬帳號、超商條碼、ibon、FamiPort、icash Pay', 'ys-paynow-payment' ), WC()->api_request_url( YSRedirectEndpoints::OFFLINE ) );
		$this->note( __( '請到 PayNow 商家專區，把每一項服務的「交易成功回傳網址」與「交易失敗回傳網址」都填成上面的網址。', 'ys-paynow-payment' ) );
		$this->note( __( '站內付不用設定：每次付款時會自動告訴 PayNow 要通知哪裡。', 'ys-paynow-payment' ) );
		$this->close();

		$this->connection();

		$orders = wc_get_orders(
			array(
				'limit'        => 20,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_key'     => YSOrderMeta::PENDING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		$this->open( __( '還在等結果的訂單', 'ys-paynow-payment' ), __( '外掛會自動向 PayNow 查詢，最多顯示 20 筆', 'ys-paynow-payment' ) );
		if ( ! $orders ) {
			$this->note( __( '目前沒有。', 'ys-paynow-payment' ) );
		}
		foreach ( $orders as $order ) {
			$sent = YSAttempts::in_state( $order, YSAttempts::STATE_SENT );
			$last = end( $sent );
			$this->row(
				'',
				'#' . $order->get_order_number(),
				sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( $order->get_edit_order_url() ),
					/* translators: 1: time, 2: order status */
					esc_html( sprintf( __( '%1$s 送出，訂單狀態「%2$s」', 'ys-paynow-payment' ), $last ? YSDates::text( (int) $last['sent'] ) : '—', wc_get_order_status_name( $order->get_status() ) ) )
				)
			);
		}
		$this->close();
	}

	/** 通知與自動查詢最近的情形；付款沒有入帳時，從這裡看得出是哪一段出問題 */
	private function connection() {
		$routes = array();
		if ( YSOptions::onsite_ready() ) {
			/* translators: %s: time */
			$routes[ YSAttempts::ONSITE ] = array( __( '站內付的通知', 'ys-paynow-payment' ), __( '%s 收到簽章不對的通知，沒有處理。如果在 PayNow 換過私鑰，請到「站內付」分頁重新貼上。', 'ys-paynow-payment' ) );
		}
		if ( YSOptions::redirect_ready() && ! YSLegacyMigration::old_plugin_active() ) {
			/* translators: %s: time */
			$routes[ YSAttempts::REDIRECT ] = array( __( '跳轉付款的通知', 'ys-paynow-payment' ), __( '%s 收到檢查碼不對的結果，沒有處理。如果在 PayNow 改過交易密碼，請到「跳轉付款頁」分頁重新填寫。', 'ys-paynow-payment' ) );
		}
		if ( ! $routes ) {
			return;
		}

		$this->open( __( '連線狀況', 'ys-paynow-payment' ), __( '沒有收到通知時，外掛會自己向 PayNow 查詢', 'ys-paynow-payment' ) );
		foreach ( $routes as $route => $texts ) {
			$notice  = YSSignals::last( YSSignals::NOTICE, $route );
			$refused = YSSignals::last( YSSignals::REFUSED, $route );
			$found   = YSSignals::last( YSSignals::FOUND, $route );
			$help    = '';
			if ( $refused > $notice ) {
				$help = sprintf( $texts[1], YSDates::text( $refused ) );
			} elseif ( $found > $notice ) {
				$help = YSAttempts::REDIRECT === $route
					/* translators: %s: time */
					? __( '%s 有一筆付款沒有收到通知，是自動查詢才入帳的。常常這樣的話，請先確認 PayNow 商家專區填的是上面的網址，再請主機商檢查防火牆有沒有擋下 PayNow 的通知。', 'ys-paynow-payment' )
					/* translators: %s: time */
					: __( '%s 有一筆付款沒有收到通知，是自動查詢才入帳的。常常這樣的話，請主機商檢查防火牆有沒有擋下 PayNow 的通知。', 'ys-paynow-payment' );
				$help = sprintf( $help, YSDates::text( $found ) );
			}
			/* translators: %s: time */
			$text = $notice ? sprintf( __( '最近收到：%s', 'ys-paynow-payment' ), YSDates::text( $notice ) ) : __( '還沒有收到過', 'ys-paynow-payment' );
			$this->row( '', $texts[0], '' !== $help ? $this->badge( $text, 'wait' ) : esc_html( $text ), $help );
		}

		$checked  = YSSignals::last( YSSignals::CHECKED );
		$is_stuck = YSRecheck::is_stuck();
		/* translators: %s: time */
		$text = $checked ? sprintf( __( '最近執行：%s', 'ys-paynow-payment' ), YSDates::text( $checked ) ) : __( '還沒有執行過', 'ys-paynow-payment' );
		$this->row( '', __( '自動查詢', 'ys-paynow-payment' ), $is_stuck ? $this->badge( $text, 'wait' ) : esc_html( $text ), $is_stuck ? __( '有查詢過了時間一直沒有執行，網站的排程可能停了。請主機商檢查 WP-Cron。', 'ys-paynow-payment' ) : '' );
		$this->close();
	}

	/** 舊外掛轉移 */
	private function tab_legacy() {
		$active = YSLegacyMigration::old_plugin_active();
		$has    = YSLegacyMigration::has_old_settings();
		$done   = (int) YSOptions::get( YSLegacyMigration::DONE, 0 );
		$state  = $active ? __( '還在運作，跳轉付款目前由舊外掛處理', 'ys-paynow-payment' ) : ( $has ? __( '已停用，由本外掛處理', 'ys-paynow-payment' ) : __( '這個網站沒有舊外掛的設定', 'ys-paynow-payment' ) );

		$this->open( __( '目前狀態', 'ys-paynow-payment' ), __( '適用舊版 PayNow Payment，以及好用版擴充內建的 PayNow 金流', 'ys-paynow-payment' ) );
		$this->row( '', __( '舊的 PayNow 金流', 'ys-paynow-payment' ), $this->badge( $state, $active ? 'wait' : 'good' ) );
		if ( $has ) {
			$this->row( '', __( '商家代號', 'ys-paynow-payment' ), esc_html( YSOptions::web_no() ) );
			$this->row( '', __( '交易密碼', 'ys-paynow-payment' ), esc_html( '' !== YSOptions::trans_password() ? __( '已帶入', 'ys-paynow-payment' ) : __( '沒有', 'ys-paynow-payment' ) ) );
			$this->row( '', __( '環境', 'ys-paynow-payment' ), esc_html( YSOptions::SANDBOX === YSOptions::redirect_env() ? __( '測試', 'ys-paynow-payment' ) : __( '正式', 'ys-paynow-payment' ) ) );
			$this->row( '', __( '帶入時間', 'ys-paynow-payment' ), esc_html( $done ? YSDates::text( $done ) : '—' ) );
		}
		$this->close();

		if ( $active || $has ) {
			$this->open( __( '動作', 'ys-paynow-payment' ) );
			if ( $active ) {
				$this->row( '', __( '接手', 'ys-paynow-payment' ), $this->button( 'ys_paynow_take_over', __( '改由 YS PayNow Payment 接手', 'ys-paynow-payment' ), true ), __( '用舊外掛現在的商家代號、交易密碼、環境接手（在本外掛自己改過的，照本外掛的），並停用舊的 PayNow 金流。付款方式的名稱、開關、排序，以及 PayNow 後台的網址都不變。', 'ys-paynow-payment' ) );
			}
			if ( $has ) {
				$this->row( '', __( '重新帶入', 'ys-paynow-payment' ), $this->button( 'ys_paynow_migrate', __( '再帶入一次舊設定', 'ys-paynow-payment' ), false ), __( '用舊外掛現在的商家代號、交易密碼、環境覆蓋這裡的設定。', 'ys-paynow-payment' ) );
			}
			$this->close();
		}

		$this->open( __( '說明', 'ys-paynow-payment' ) );
		$this->note( __( '舊外掛的設定只讀不改。要退回時，停用 YS PayNow Payment，再重新啟用舊外掛就會恢復；原本用好用版擴充的，重新打開它的「啟用立吉富金流」。', 'ys-paynow-payment' ) );
		$this->note( __( '舊外掛收的款也可以在訂單頁直接退款，還沒繳費的舊訂單也會照常收到付款結果。', 'ys-paynow-payment' ) );
		$this->close();
	}

	/*
	|----------------------------------------------------------------------
	| 欄位
	|----------------------------------------------------------------------
	*/

	/**
	 * 區塊開始
	 *
	 * @param string $title 標題。
	 * @param string $text  說明。
	 */
	private function open( string $title, string $text = '' ) {
		echo '<div class="ys-section-header"><h2>' . esc_html( $title ) . '</h2>' . ( '' !== $text ? '<span class="ys-section-desc">' . esc_html( $text ) . '</span>' : '' ) . '</div><table class="form-table" role="presentation"><tbody>';
	}

	/** 區塊結束 */
	private function close() {
		echo '</tbody></table>';
	}

	/**
	 * 一列
	 *
	 * @param string $field 欄位代號；沒有欄位時空白。
	 * @param string $label 名稱。
	 * @param string $html  內容（已跳脫）。
	 * @param string $help  說明。
	 */
	private function row( string $field, string $label, string $html, string $help = '' ) {
		echo '<tr><th scope="row">' . ( '' !== $field ? '<label for="' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label ) ) . '</th><td>';
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 呼叫的地方都已跳脫。
		echo ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
	}

	/**
	 * 整列的說明
	 *
	 * @param string $text 文字。
	 */
	private function note( string $text ) {
		echo '<tr><td colspan="2" class="ys-paynow-note">' . esc_html( $text ) . '</td></tr>';
	}

	/**
	 * 要店家注意的事
	 *
	 * @param string $text 文字。
	 */
	private function notice( string $text ) {
		echo '<p class="ys-paynow-alert">' . esc_html( $text ) . '</p>';
	}

	/**
	 * 開關
	 *
	 * @param string $key     設定。
	 * @param string $label   名稱。
	 * @param string $help    說明。
	 * @param string $default 預設。
	 * @param string $extra   附在開關旁邊的內容（已跳脫）。
	 */
	private function toggle( string $key, string $label, string $help, string $default, string $extra = '' ) {
		$this->row( $key, $label, $this->switch_html( $key, $key, YSOptions::is_yes( $key, $default ) ) . $extra, $help );
	}

	/**
	 * 開關本體
	 *
	 * @param string $id   代號。
	 * @param string $name 欄位名稱。
	 * @param bool   $on   是否打開。
	 */
	private function switch_html( string $id, string $name, bool $on ): string {
		return sprintf(
			'<span class="ys-toggle-switch"><input type="checkbox" id="%1$s" name="%2$s" value="yes"%3$s><span class="ys-toggle-slider" aria-hidden="true"></span></span>',
			esc_attr( $id ),
			esc_attr( $name ),
			checked( $on, true, false )
		);
	}

	/**
	 * 文字欄位
	 *
	 * @param string $key   設定。
	 * @param string $label 名稱。
	 * @param string $help  說明。
	 */
	private function text( string $key, string $label, string $help = '' ) {
		$this->row( $key, $label, sprintf( '<input type="text" id="%1$s" name="%1$s" value="%2$s" class="regular-text" autocomplete="off" spellcheck="false">', esc_attr( $key ), esc_attr( YSOptions::get( $key ) ) ), $help );
	}

	/**
	 * 密碼類欄位：只說有沒有設定，不印出來
	 *
	 * @param string $key   設定。
	 * @param string $label 名稱。
	 * @param string $help  說明。
	 */
	private function secret( string $key, string $label, string $help = '' ) {
		$has = '' !== (string) YSOptions::get( $key );
		$this->row(
			$key,
			$label,
			sprintf(
				'<input type="password" id="%1$s" name="%1$s" value="" class="regular-text" autocomplete="new-password" placeholder="%2$s">',
				esc_attr( $key ),
				esc_attr( $has ? __( '已設定，留白代表不改', 'ys-paynow-payment' ) : __( '還沒有設定', 'ys-paynow-payment' ) )
			),
			$help
		);
	}

	/**
	 * 可以複製的網址
	 *
	 * @param string $label 名稱。
	 * @param string $url   網址。
	 */
	private function url( string $label, string $url ) {
		$this->row( '', $label, '<span class="ys-paynow-copy"><input type="text" readonly value="' . esc_attr( $url ) . '" class="regular-text" aria-label="' . esc_attr( $label ) . '"><button type="button" class="button" data-done="' . esc_attr__( '已複製', 'ys-paynow-payment' ) . '">' . esc_html__( '複製', 'ys-paynow-payment' ) . '</button></span>' );
	}

	/**
	 * 狀態標籤
	 *
	 * @param string $text 文字。
	 * @param string $type good、test、wait。
	 */
	private function badge( string $text, string $type ): string {
		return '<span class="ys-paynow-badge is-' . esc_attr( $type ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * 動作按鈕
	 *
	 * @param string $action     動作。
	 * @param string $text       文字。
	 * @param bool   $is_primary 是否為主要按鈕。
	 */
	private function button( string $action, string $text, bool $is_primary ): string {
		return '<a class="button' . ( $is_primary ? ' button-primary' : '' ) . '" href="' . esc_url( YSLegacyMigration::link( $action ) ) . '">' . esc_html( $text ) . '</a>';
	}

	/** 站內付現在能不能用 */
	private function onsite_state(): string {
		if ( ! YSOptions::onsite_ready() ) {
			return $this->badge( __( '還沒有填金鑰', 'ys-paynow-payment' ), 'wait' );
		}
		return YSOptions::SANDBOX === YSOptions::onsite_env() ? $this->badge( __( '測試環境，不會真的收款', 'ys-paynow-payment' ), 'test' ) : $this->badge( __( '正式環境', 'ys-paynow-payment' ), 'good' );
	}

	/** 跳轉付款頁現在能不能用 */
	private function redirect_state(): string {
		if ( YSLegacyMigration::old_plugin_active() ) {
			return $this->badge( __( '目前由舊外掛處理', 'ys-paynow-payment' ), 'wait' );
		}
		if ( ! YSOptions::redirect_ready() ) {
			return $this->badge( __( '還沒有填商家代號與交易密碼', 'ys-paynow-payment' ), 'wait' );
		}
		return YSOptions::SANDBOX === YSOptions::redirect_env() ? $this->badge( __( '測試環境，不會真的收款', 'ys-paynow-payment' ), 'test' ) : $this->badge( __( '正式環境', 'ys-paynow-payment' ), 'good' );
	}

	/**
	 * 付款方式與開關
	 *
	 * @param array $ids 付款方式代號。
	 */
	private function gateway_table( array $ids ) {
		$gateways = array_intersect_key( $this->gateways(), array_flip( $ids ) );

		$this->open( __( '付款方式', 'ys-paynow-payment' ), __( '打開後，還要 PayNow 已經替你開通才能使用', 'ys-paynow-payment' ) );
		foreach ( $gateways as $id => $gateway ) {
			$field = 'gateway-' . $id;
			$html  = $this->switch_html( $field, 'ys_paynow_gateways[' . $id . ']', 'yes' === $gateway->enabled );
			$html .= sprintf( '<input type="hidden" name="ys_paynow_before[%1$s]" value="%2$s">', esc_attr( $id ), 'yes' === $gateway->enabled ? 'yes' : 'no' );
			$html .= ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $id ) ) . '">' . esc_html__( '名稱與細部設定', 'ys-paynow-payment' ) . '</a>';
			if ( 'yes' === $gateway->enabled && $gateway->needs_setup() ) {
				$html .= ' ' . $this->badge( __( '還有必填的資料沒填', 'ys-paynow-payment' ), 'wait' );
			}
			$this->row( $field, $gateway->get_method_title(), $html, $gateway->get_method_description() );
		}
		$this->close();
	}
}
