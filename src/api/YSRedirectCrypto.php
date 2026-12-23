<?php
/**
 * PayNow 舊版背景 API（查詢、退款）的加密與檢核碼
 *
 * 固定的 Key／IV 是官方文件公開的，只用來交換真正的金鑰。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

use yangsheep\paynow\payment\utils\YSDates;

defined( 'ABSPATH' ) || exit;

final class YSRedirectCrypto {

	const OPEN_KEY = 'paynowencryptpaynowcomtw28229955';
	const OPEN_IV  = 'encrypt282299550';

	const WEIGHTS = '93193193193193193193193';

	/**
	 * 時間戳：西元年末碼＋當年第幾天（3 碼）＋時分秒，台北時間
	 *
	 * @param int $timestamp 時間戳。
	 */
	public static function time_string( int $timestamp ): string {
		$date = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( YSDates::zone() );
		return substr( $date->format( 'Y' ), -1 )
			. str_pad( (string) ( (int) $date->format( 'z' ) + 1 ), 3, '0', STR_PAD_LEFT )
			. $date->format( 'His' );
	}

	/**
	 * 加權檢核碼（16 碼）
	 *
	 * 商家代號取 9 位數字：統編左邊補 0，身分證字號去掉開頭的英文。
	 *
	 * @param string $account 商家代號。
	 * @param string $time    10 碼時間戳。
	 * @param string $mode    GP 或 GK。
	 */
	public static function check_code( string $account, string $time, string $mode ): string {
		$account = substr( '0' . $account, -9 );
		$digits  = 'GP' === $mode
			? substr( $account, 0, 5 ) . $time . substr( $time, 0, 4 ) . substr( $account, -4 )
			: substr( $account, -5 ) . $time . substr( $time, 0, 4 ) . substr( $account, 0, 4 );

		$sum = 0;
		for ( $i = 0; $i < 23; $i++ ) {
			$sum += ( (int) $digits[ $i ] * (int) self::WEIGHTS[ $i ] ) % 10;
		}

		return substr( $digits, 0, 15 ) . ( ( 10 - $sum % 10 ) % 10 );
	}

	/**
	 * GP 用的驗證碼
	 *
	 * @param string $account 商家代號。
	 * @param string $time    時間戳。
	 */
	public static function gp_code( string $account, string $time ): string {
		return strtoupper( hash( 'sha256', $account . self::check_code( $account, $time, 'GP' ) ) );
	}

	/**
	 * GK 用的驗證碼
	 *
	 * @param string $account 商家代號。
	 * @param string $time    時間戳。
	 * @param string $number  PayNow 給的 8 碼檢查碼。
	 */
	public static function gk_code( string $account, string $time, string $number ): string {
		return strtoupper( hash_hmac( 'sha256', $account . self::check_code( $account, $time, 'GK' ), $number ) );
	}

	/**
	 * AES-256-CBC 加密（補 0），輸出 base64
	 *
	 * @param string $plain 明文。
	 * @param string $key   32 碼。
	 * @param string $iv    16 碼。
	 */
	public static function encrypt( string $plain, string $key, string $iv ): string {
		$short = strlen( $plain ) % 16;
		if ( $short ) {
			$plain .= str_repeat( "\0", 16 - $short );
		}
		return base64_encode( (string) openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv ) );
	}

	/**
	 * 解密；失敗回空字串
	 *
	 * @param string $cipher base64，可能還帶著網址編碼。
	 * @param string $key    32 碼。
	 * @param string $iv     16 碼。
	 */
	public static function decrypt( string $cipher, string $key, string $iv ): string {
		// 網址解碼會把 base64 的 + 變成空白，換回來。
		$raw = base64_decode( str_replace( ' ', '+', urldecode( trim( $cipher ) ) ), true );
		if ( ! $raw || 0 !== strlen( $raw ) % 16 ) {
			return '';
		}
		$plain = openssl_decrypt( $raw, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv );
		return false === $plain ? '' : rtrim( $plain, "\0" );
	}
}
