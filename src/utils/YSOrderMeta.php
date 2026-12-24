<?php
/**
 * 訂單與訂閱上的欄位名稱
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\utils;

defined( 'ABSPATH' ) || exit;

final class YSOrderMeta {

	const PREFIX = '_ys_pnp_';

	/** 每一次付款的紀錄 */
	const ATTEMPTS = '_ys_pnp_attempts';

	/** 送出付款、還沒有結果；值是送出的時間 */
	const PENDING = '_ys_pnp_pending';

	/** 繳費資訊（虛擬帳號、超商代碼、條碼） */
	const CODES = '_ys_pnp_codes';

	/** 信用卡資訊（末四碼、卡別、授權碼、分期） */
	const CARD = '_ys_pnp_card';

	/** 給顧客看的上一次失敗原因 */
	const LAST_ERROR = '_ys_pnp_last_error';

	/** 需要店家核對的原因 */
	const REVIEW = '_ys_pnp_review';

	/** 退款紀錄 */
	const REFUNDS = '_ys_pnp_refunds';

	/** 虛擬帳號、超商付款要退到哪個帳戶；退款送出後就刪除 */
	const REFUND_BANK = '_ys_pnp_refund_bank';

	/** 顧客結帳時選擇記住卡片 */
	const SAVE_CARD = '_ys_pnp_save_card';

	/** 續扣用的卡片代碼（存在訂閱上） */
	const CARD_TOKEN = '_ys_pnp_card_token';

	/**
	 * 舊外掛的欄位。跳轉付款照寫，退回舊外掛時看得懂。
	 */
	const OLD_TRAN_ID     = '_paynow_tran_id';
	const OLD_TRAN_STATUS = '_paynow_tran_status';
	const OLD_PAN_NO4     = '_paynow_pan_no4';
	const OLD_ERRDESC     = '_paynow_errdesc';
	const OLD_BANK_CODE   = '_paynow_bank_code';
	const OLD_ATM_NO      = '_paynow_atm_no';
	const OLD_NEW_DATE    = '_paynow_new_date';
	const OLD_DUE_DATE    = '_paynow_due_date';
	const OLD_IBON_NO     = '_paynow_ibon_no';

	/** 舊外掛的付款紀錄全部的名稱。物流與發票外掛的欄位也是 _paynow_ 開頭，所以要逐項列出 */
	const OLD_PAYMENT = array(
		self::OLD_TRAN_ID,
		self::OLD_TRAN_STATUS,
		self::OLD_PAN_NO4,
		self::OLD_ERRDESC,
		self::OLD_BANK_CODE,
		self::OLD_ATM_NO,
		self::OLD_NEW_DATE,
		self::OLD_DUE_DATE,
		self::OLD_IBON_NO,
		'_paynow_errdes',
		'_paynow_pay_status',
		'_paynow_passcode2',
		'barcode1',
		'barcode2',
		'barcode3',
	);
}
