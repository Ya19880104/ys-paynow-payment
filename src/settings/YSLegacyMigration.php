<?php
/**
 * 從舊版 PayNow Payment 接手
 *
 * 適用獨立的舊外掛，以及「好用版擴充」內建的 PayNow 金流。
 * 啟用時自動帶入商家代號、交易密碼、測試模式、除錯紀錄；付款方式的名稱、說明、開關、排序
 * 因為代號相同，本來就共用。舊設定只讀不改，所以重新啟用舊外掛就能退回。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\settings;

use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\utils\YSOptions;

defined( 'ABSPATH' ) || exit;

final class YSLegacyMigration {

	/** 舊設定 ⇒ 新設定 */
	const MAP = array(
		'paynow_payment_web_no'            => 'redirect_web_no',
		'paynow_payment_trans_pwd'         => 'redirect_password',
		'paynow_payment_testmode_enabled'  => 'redirect_testmode',
		'paynow_payment_debug_log_enabled' => 'debug_log',
	);

	/** 轉移過的時間 */
	const DONE = 'migrated_at';

	/** 上次帶入的連線資料（只存指紋），用來分辨店家後來有沒有自己改過 */
	const COPIED = 'migrated_copy';

	/** 好用版擴充的 PayNow 金流開關 */
	const WOOMP_SWITCH = 'wc_woomp_setting_paynow_gateway';

	/**
	 * 掛上後台動作
	 */
	public static function init() {
		// 不是由「啟用」裝上的（例如直接覆蓋檔案），也要轉移一次。
		if ( ! YSOptions::get( self::DONE ) ) {
			add_action( 'init', array( __CLASS__, 'run' ), 1, 0 );
		}
		// 舊的停用那一刻再帶入一次：第一次帶入之後，店家可能又改過舊外掛的設定。
		if ( defined( 'PAYNOW_BASENAME' ) ) {
			add_action( 'deactivate_' . PAYNOW_BASENAME, array( __CLASS__, 'run' ), 10, 0 );
		}
		add_action( 'update_option_' . self::WOOMP_SWITCH, array( __CLASS__, 'run' ), 10, 0 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_ys_paynow_take_over', array( __CLASS__, 'take_over' ) );
		add_action( 'admin_post_ys_paynow_migrate', array( __CLASS__, 'migrate_again' ) );
	}

	/** 啟用外掛時 */
	public static function on_activation() {
		self::run();
		YSRecheck::resume();
	}

	/**
	 * 帶入舊設定
	 *
	 * 商家代號、交易密碼、環境是一組：店家在這裡自己改過的整組保留，沒改過的跟著舊外掛更新。
	 *
	 * @param bool $overwrite 自己改過的是否也覆蓋。
	 * @return int 帶入幾項。
	 */
	public static function run( bool $overwrite = false ): int {
		$is_own = ! $overwrite && YSOptions::redirect_ready() && self::fingerprint() !== YSOptions::get( self::COPIED );
		$copied = 0;
		foreach ( self::MAP as $old => $new ) {
			// 舊外掛沒有存過測試模式時，實際連的是正式環境。
			$value = get_option( $old, 'redirect_testmode' === $new && self::has_old_settings() ? 'no' : '' );
			$keep  = 'debug_log' === $new ? ! $overwrite && '' !== (string) YSOptions::get( $new, '' ) : $is_own;
			if ( $keep || ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			YSOptions::set( $new, 'redirect_web_no' === $new ? strtoupper( trim( $value ) ) : $value );
			++$copied;
		}

		if ( $copied && YSOptions::redirect_ready() && ( $overwrite || '' === (string) YSOptions::get( 'redirect_enabled', '' ) ) ) {
			YSOptions::set( 'redirect_enabled', 'yes' );
		}
		if ( ! $is_own ) {
			YSOptions::set( self::COPIED, self::fingerprint() );
		}
		YSOptions::set( self::DONE, (string) time() );
		return $copied;
	}

	/** 目前連線資料的指紋 */
	private static function fingerprint(): string {
		return hash( 'sha256', implode( "\n", array( YSOptions::web_no(), YSOptions::trans_password(), YSOptions::redirect_env() ) ) );
	}

	/** 舊外掛（或好用版擴充內建的 PayNow 金流）是否正在運作 */
	public static function old_plugin_active(): bool {
		return defined( 'PAYNOW_PLUGIN_URL' ) || class_exists( 'PayNow_Payment', false );
	}

	/** 資料庫裡有沒有舊外掛的商家代號 */
	public static function has_old_settings(): bool {
		return '' !== trim( (string) get_option( 'paynow_payment_web_no', '' ) );
	}

	/**
	 * 由新外掛接手：帶入舊外掛現在的設定，打開跳轉付款，停用舊外掛
	 */
	public static function take_over() {
		self::authorize( 'ys_paynow_take_over', 'activate_plugins' );
		self::run();
		if ( YSOptions::redirect_ready() ) {
			YSOptions::set( 'redirect_enabled', 'yes' );
		}

		if ( defined( 'PAYNOW_BASENAME' ) && is_plugin_active( PAYNOW_BASENAME ) ) {
			deactivate_plugins( PAYNOW_BASENAME );
			self::back( 'taken' );
		}
		if ( 'yes' === get_option( self::WOOMP_SWITCH ) ) {
			update_option( self::WOOMP_SWITCH, 'no' );
			self::back( 'taken' );
		}
		self::back( 'manual' );
	}

	/**
	 * 再帶入一次舊設定（會覆蓋）
	 */
	public static function migrate_again() {
		self::authorize( 'ys_paynow_migrate', 'manage_options' );
		self::run( true );
		self::back( 'migrated' );
	}

	/**
	 * 舊外掛還在運作時的提醒
	 */
	public static function notice() {
		$screen = get_current_screen();
		$where  = $screen ? $screen->id : '';
		if ( ! self::old_plugin_active() || ! current_user_can( 'activate_plugins' ) || ( 'plugins' !== $where && false === strpos( $where, 'ys-paynow-payment' ) && false === strpos( $where, 'wc-settings' ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a></p></div>',
			esc_html__( '舊的 PayNow 金流還在運作，跳轉付款目前由它處理。設定已經自動帶入 YS PayNow Payment，按下面的按鈕就會改由新外掛接手，PayNow 後台的網址不用改。', 'ys-paynow-payment' ),
			esc_url( self::link( 'ys_paynow_take_over' ) ),
			esc_html__( '改由 YS PayNow Payment 接手', 'ys-paynow-payment' )
		);
	}

	/**
	 * 後台動作的網址
	 *
	 * @param string $action 動作。
	 */
	public static function link( string $action ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action );
	}

	/**
	 * 核對動作
	 *
	 * @param string $action     動作。
	 * @param string $capability 需要的權限。
	 */
	private static function authorize( string $action, string $capability ) {
		check_admin_referer( $action );
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-paynow-payment' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * 回設定頁
	 *
	 * @param string $message 要顯示哪一則訊息。
	 */
	private static function back( string $message ) {
		wp_safe_redirect( admin_url( 'admin.php?page=ys-paynow-payment&tab=legacy&ys_message=' . $message ) );
		exit;
	}
}
