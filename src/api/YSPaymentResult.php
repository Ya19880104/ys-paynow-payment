<?php
/**
 * 一次付款的結果
 *
 * 不管是通知、回跳、查詢還是扣款，都先整理成這個樣子，再交給 YSPaymentApplier 處理。
 *
 * @package yangsheep\paynow\payment
 */

namespace yangsheep\paynow\payment\api;

defined( 'ABSPATH' ) || exit;

final class YSPaymentResult {

	const PAID       = 'paid';        // 付款成功
	const WAITING    = 'waiting';     // 已取號，等顧客繳費
	const PROCESSING = 'processing';  // 處理中（例如銀行驗證）
	const FAILED     = 'failed';      // 明確失敗
	const UNPAID     = 'unpaid';      // 沒有付款，或還沒付
	const EXPIRED    = 'expired';     // 過了繳費期限
	const UNKNOWN    = 'unknown';     // 問不到、看不懂

	/** @var string */
	public $state = self::UNKNOWN;

	/** @var int|null PayNow 說的金額；null 是沒有提供 */
	public $amount = null;

	/** @var string */
	public $currency = '';

	/** @var string PayNow 交易編號 */
	public $txn = '';

	/** @var string 給店家看的說明 */
	public $message = '';

	/** @var array 卡片資訊：last4、brand、approval、installments */
	public $card = array();

	/** @var array 繳費資訊 */
	public $codes = array();

	/** @var string 卡片代碼（存卡） */
	public $token = '';

	/** @var string PayNow 顧客編號 */
	public $customer = '';

	/** @var bool 這一次付款不能再付了 */
	public $closed = false;

	/** @var int PayNow 回報的成功筆數 */
	public $count = 1;

	/** @var bool 由主機向 PayNow 查到的，或由 PayNow 主機直接送來的 */
	public $confirmed = false;

	/**
	 * 建立結果
	 *
	 * @param string $state 狀態。
	 * @param array  $props 其他欄位。
	 */
	public static function make( $state, array $props = array() ): self {
		$result        = new self();
		$result->state = $state;
		foreach ( $props as $name => $value ) {
			$result->$name = $value;
		}
		return $result;
	}

	/**
	 * 是否為其中一種狀態
	 *
	 * @param string ...$states 狀態。
	 */
	public function is( ...$states ): bool {
		return in_array( $this->state, $states, true );
	}
}
