<?php
/**
 * 日期
 *
 * PayNow 的時間沒寫時區時一律是台北時間。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSDates {

	/** 台北時區 */
	public static function zone(): \DateTimeZone {
		return new \DateTimeZone( 'Asia/Taipei' );
	}

	/**
	 * 轉成時間戳；只有日期時算到當天最後一秒；看不懂回 0
	 *
	 * @param mixed $value 外部的時間。
	 */
	public static function parse( $value ): int {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( ! preg_match( '#^\d{4}[-/]\d{1,2}[-/]\d{1,2}#', $value ) ) {
			return 0;
		}

		try {
			$date = new \DateTimeImmutable( $value, self::zone() );
		} catch ( \Exception $e ) {
			return 0;
		}

		if ( preg_match( '#^\d{4}[-/]\d{1,2}[-/]\d{1,2}$#D', $value ) ) {
			$date = $date->setTime( 23, 59, 59 );
		}
		return $date->getTimestamp();
	}

	/**
	 * 給人看的時間
	 *
	 * @param int $timestamp 時間戳。
	 */
	public static function text( int $timestamp ): string {
		return $timestamp > 0 ? (string) wp_date( 'Y/m/d H:i', $timestamp, self::zone() ) : '';
	}
}
