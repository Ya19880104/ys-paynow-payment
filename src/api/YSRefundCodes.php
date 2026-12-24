<?php
/**
 * PayNow 的退款代碼
 *
 * 出自官方退款文件 V1.6 的附錄。新版 API 用同一套，而且常常只給代碼（例如「退款失敗：R018」）。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

defined( 'ABSPATH' ) || exit;

final class YSRefundCodes {

	const BROKEN = 'R000'; // PayNow 的系統出錯，不知道有沒有退
	const WHOLE  = 'R017'; // 取消了整筆信用卡付款，錢會退
	const SLOW   = 'R037'; // 撥款超過 180 天，錢會退，只是比較久

	/**
	 * 找出代碼；沒有就是空字串
	 *
	 * @param string $text PayNow 的原文。
	 */
	public static function find( string $text ): string {
		return preg_match( '/(?<![A-Za-z0-9])R0\d{2}(?!\d)/', $text, $match ) ? $match[0] : '';
	}

	/**
	 * 列在錯誤代碼裡，但錢會退
	 *
	 * @param string $code 代碼。
	 */
	public static function is_refunding( string $code ): bool {
		return in_array( $code, array( self::WHOLE, self::SLOW ), true );
	}

	/**
	 * 換成店家看得懂的話，句尾不帶句號；沒有列在這裡的是空字串
	 *
	 * @param string $code 代碼。
	 */
	public static function explain( string $code ): string {
		$bank  = __( '客人的退款帳戶不對，請在訂單頁改好再退；那裡沒有欄位可以填的，請到 PayNow 後台退', 'ys-paynow-payment' );
		$texts = array(
			'R003'       => __( '商家代號不對，請確認設定（公司填統編，個人填身分證字號）', 'ys-paynow-payment' ),
			'R009'       => __( '檢查碼不對，請確認設定裡的商家代號和交易密碼', 'ys-paynow-payment' ),
			'R011'       => __( '今天收的款，PayNow 當天不能退，請明天再退', 'ys-paynow-payment' ),
			'R012'       => __( '這筆款不是現在設定的商家代號收的，請到 PayNow 後台退', 'ys-paynow-payment' ),
			'R013'       => __( 'PayNow 查不到這筆交易，請到 PayNow 後台核對', 'ys-paynow-payment' ),
			'R014'       => $bank,
			'R015'       => $bank,
			'R016'       => $bank,
			self::WHOLE  => __( 'PayNow 取消了整筆信用卡付款，全部金額都會退給客人', 'ys-paynow-payment' ),
			'R018'       => __( '這筆交易沒有付款成功，或已經取消、退過，請到 PayNow 後台核對', 'ys-paynow-payment' ),
			'R020'       => __( '付款太久了，PayNow 不能退，請聯絡 PayNow', 'ys-paynow-payment' ),
			'R021'       => __( '付款金額不到 30 元，PayNow 不能退', 'ys-paynow-payment' ),
			'R023'       => __( '這筆交易已經請款，PayNow 不能退，請聯絡 PayNow', 'ys-paynow-payment' ),
			'R027'       => __( '這筆交易已經送到發卡銀行、還在等回覆，請晚一點再退', 'ys-paynow-payment' ),
			'R031'       => __( '退款金額不對，請到 PayNow 後台看還可以退多少', 'ys-paynow-payment' ),
			'R032'       => __( '這筆付款現在不能只退一部分，請退全額，或過幾天再試；還是不行，請到 PayNow 後台確認', 'ys-paynow-payment' ),
			'R033'       => __( 'PayNow 今天的請款金額不夠扣這筆退款，請改天再退', 'ys-paynow-payment' ),
			self::SLOW   => __( '這筆款撥款超過 180 天，PayNow 要 2 到 3 個工作天才會退完', 'ys-paynow-payment' ),
		);
		return $texts[ $code ] ?? '';
	}
}
