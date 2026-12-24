<?php
/**
 * 最近一次收到通知、自動查詢的時間，顯示在設定頁
 *
 * 通知有沒有送到、排程有沒有在執行，平常看不出來；付款沒有入帳時，從這裡看得出是哪一段出問題。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSSignals {

	const NOTICE  = 'notice';   // 收到 PayNow 主機的通知，核對過是真的
	const REFUSED = 'refused';  // 簽章或檢查碼不對，沒有處理
	const FOUND   = 'found';    // 沒有收到通知，自動查詢才入帳
	const CHECKED = 'recheck';  // 執行過自動查詢，兩條路線合在一起

	/**
	 * 記下現在的時間；一分鐘內不重複寫
	 *
	 * @param string $what  上面的其中一種。
	 * @param string $route YSAttempts::ONSITE 或 REDIRECT；不分路線時空白。
	 */
	public static function saw( string $what, string $route = '' ) {
		if ( time() - self::last( $what, $route ) >= MINUTE_IN_SECONDS ) {
			YSOptions::set( self::name( $what, $route ), time(), false );
		}
	}

	/**
	 * 最近一次的時間；沒有過是 0
	 *
	 * @param string $what  上面的其中一種。
	 * @param string $route 路線。
	 */
	public static function last( string $what, string $route = '' ): int {
		return (int) YSOptions::get( self::name( $what, $route ), 0 );
	}

	/**
	 * 設定的名稱，例如 last_onsite_notice
	 *
	 * @param string $what  種類。
	 * @param string $route 路線。
	 */
	private static function name( string $what, string $route ): string {
		return 'last_' . ( '' !== $route ? $route . '_' : '' ) . $what;
	}
}
