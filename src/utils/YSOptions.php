<?php
/**
 * 外掛設定的讀取
 *
 * 所有設定都從這裡讀，其他地方不直接呼叫 get_option()。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSOptions {

	const PREFIX = 'ys_paynow_payment_';

	const PRODUCTION = 'production';
	const SANDBOX    = 'sandbox';

	/**
	 * 讀一個設定
	 *
	 * @param string $key     不含前綴的名稱。
	 * @param mixed  $default 沒有時的值。
	 * @return mixed
	 */
	public static function get( $key, $default = '' ) {
		return get_option( self::PREFIX . $key, $default );
	}

	/**
	 * 寫一個設定
	 *
	 * @param string    $key      不含前綴的名稱。
	 * @param mixed     $value    值。
	 * @param bool|null $autoload 要不要每一頁都載入；null 由 WordPress 決定。
	 */
	public static function set( $key, $value, $autoload = null ) {
		update_option( self::PREFIX . $key, $value, $autoload );
	}

	/**
	 * 是否為 yes
	 *
	 * @param string $key     不含前綴的名稱。
	 * @param string $default 沒有時的值。
	 */
	public static function is_yes( $key, $default = 'no' ): bool {
		return 'yes' === self::get( $key, $default );
	}

	/*
	|----------------------------------------------------------------------
	| 站內付
	|----------------------------------------------------------------------
	*/

	/** 是否使用站內付 */
	public static function onsite_enabled(): bool {
		return self::is_yes( 'onsite_enabled', 'yes' );
	}

	/** 站內付目前的環境 */
	public static function onsite_env(): string {
		return self::is_yes( 'onsite_testmode', 'yes' ) ? self::SANDBOX : self::PRODUCTION;
	}

	/**
	 * 公鑰
	 *
	 * @param string $env 環境；空白為目前環境。
	 */
	public static function public_key( $env = '' ): string {
		return trim( (string) self::get( self::valid_env( $env ) . '_public_key' ) );
	}

	/**
	 * 私鑰
	 *
	 * @param string $env 環境；空白為目前環境。
	 */
	public static function private_key( $env = '' ): string {
		return trim( (string) self::get( self::valid_env( $env ) . '_private_key' ) );
	}

	/**
	 * 鑰匙是否都填了
	 *
	 * @param string $env 環境；空白為目前環境。
	 */
	public static function onsite_ready( $env = '' ): bool {
		return '' !== self::public_key( $env ) && '' !== self::private_key( $env );
	}

	/**
	 * 只接受已知的環境
	 *
	 * @param string $env 環境。
	 */
	private static function valid_env( $env ): string {
		return in_array( $env, array( self::PRODUCTION, self::SANDBOX ), true ) ? $env : self::onsite_env();
	}

	/*
	|----------------------------------------------------------------------
	| 跳轉付款頁
	|----------------------------------------------------------------------
	*/

	/** 是否使用跳轉付款頁 */
	public static function redirect_enabled(): bool {
		return self::is_yes( 'redirect_enabled', 'no' );
	}

	/** 跳轉付款頁目前的環境 */
	public static function redirect_env(): string {
		return self::is_yes( 'redirect_testmode', 'yes' ) ? self::SANDBOX : self::PRODUCTION;
	}

	/** 商家代號（統編或身分證字號，英文一律大寫） */
	public static function web_no(): string {
		return strtoupper( trim( (string) self::get( 'redirect_web_no' ) ) );
	}

	/** 交易密碼 */
	public static function trans_password(): string {
		return (string) self::get( 'redirect_password' );
	}

	/** 商家代號與交易密碼是否都填了 */
	public static function redirect_ready(): bool {
		return '' !== self::web_no() && '' !== self::trans_password();
	}
}
