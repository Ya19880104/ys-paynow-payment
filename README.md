# YS PayNow Payment for WooCommerce

整合 PayNow 金流至 WooCommerce：站內付、跳轉付款頁、訂閱自動扣款、退款，並自動帶入舊版 PayNow Payment 的設定。

## 版本資訊

**當前版本**：1.0BETA2（測試版）
**最後更新**：2026-12-25
**開發者**：羊羊數位科技有限公司（YANGSHEEP DESIGN）
**網站**：https://yangsheep.com.tw
**命名空間**：`yangsheep\paynow\payment`

> **測試版說明**：付款、訂閱扣款與退款已用模擬的 PayNow 完整測試，還沒有用真正的 PayNow 金鑰驗證。請先在測試環境使用；正式收款前，務必用自己的 PayNow 帳號實際付款、退款各走一次。

需要 WordPress 5.8、WooCommerce 7.1、PHP 7.4 以上（模擬測試涵蓋 PHP 7.4～8.5）。支援 HPOS（高效能訂單儲存）、一般結帳與區塊結帳。

---

## 功能特色

### 1. 站內付（顧客不離開網站）

| 付款方式 | 代號 |
|---|---|
| 信用卡（會員可記住卡片） | `ys_paynow_credit` |
| 信用卡定期扣款（WooCommerce Subscriptions） | `ys_paynow_credit_subscription` |
| 信用卡分期 | `ys_paynow_installment` |
| ATM 虛擬帳號 | `ys_paynow_atm` |
| 超商代碼 | `ys_paynow_cvs` |
| LINE Pay | `ys_paynow_linepay` |
| Apple Pay | `ys_paynow_applepay` |

卡號由 PayNow 的表單直接收取，不經過網站主機。會員存過的卡片在 PayNow 的表單裡選，結帳頁不會另外列出。

### 2. 跳轉付款頁

| 付款方式 | 代號 |
|---|---|
| 信用卡 | `paynow-credit` |
| 信用卡分期 | `paynow-credit-installment` |
| 虛擬帳號 | `paynow-virtual-account` |
| WebATM | `paynow-webatm` |
| ibon 代碼 | `paynow-ibon` |
| 全家 FamiPort 代碼 | `paynow-famiport` |
| icash Pay | `paynow-icash` |
| 超商條碼 | `paynow-barcode` |
| 銀聯卡 | `paynow-unionpay` |

### 3. 接手舊版 PayNow Payment

- 啟用時自動帶入商家代號、交易密碼、測試模式、除錯紀錄。接手前舊外掛又改過設定的，以它最後的設定為準；在本外掛自己改過的不會被蓋掉。
- 付款方式的開關、名稱、說明、排序，以及 PayNow 後台的回傳網址都不用改。
- 舊外掛還在運作時由它繼續處理，按一下才換手；舊設定只讀不改，隨時可以退回。
- 同時適用「好用版擴充」內建的 PayNow 金流。
- 要退回時，停用 YS PayNow Payment，再重新啟用舊外掛；原本用好用版擴充的，重新打開它的「啟用立吉富金流」。退回之後，用站內付、FamiPort、icash Pay、銀聯卡付款的訂單，舊外掛不能處理，要到 PayNow 後台退款。

### 4. 訂閱自動扣款

- 首次付款時由 PayNow 記住卡片，之後每一期由主機扣款。
- 扣款被拒時改用會員的預設卡；仍然失敗時，依 WooCommerce Subscriptions 的重試規則處理。
- 不確定有沒有扣到時先查清楚，不會重複扣款。

### 5. 訂單與退款

- 在訂單頁直接退款，兩條路線都支援，也能退舊外掛收的款。
- 前一筆退款還沒有明確結果時，不會再送出新的退款；查到有退會自動補登。PayNow 查不出結果時，由店家看過 PayNow 後台，在訂單頁回答有沒有退。
- 店家在 PayNow 後台退過、訂單上還沒登記的，查得到時會先擋下，不會再退一次。
- PayNow 已經退款，別的外掛出錯讓 WooCommerce 沒有登記成功時，也會先擋住下一次退款，按「向 PayNow 查詢」補登。
- 訂單頁的「PayNow 付款資料」有付款紀錄、卡片末四碼、繳費資訊、退款進度，以及「向 PayNow 查詢」。
- 虛擬帳號、超商代碼、條碼的繳費資訊會顯示在感謝頁、我的帳號與訂單信。
- 前一次付款還沒有結果時，先向 PayNow 查清楚才讓顧客再付；回到結帳頁改選別家的付款方式也一樣。
- 加強付款結果驗證；沒收到通知時會自動向 PayNow 查詢：付款送出後第一個小時查四次，之後間隔拉長，查滿 24 小時；取號後等繳費的，第一天每小時、之後每 6 小時查一次。
- PayNow 說付款成功、訂單卻沒有入帳時，1 分鐘後開始重新查詢；過了 24 小時還沒好，寄信請店家核對。
- 設定頁看得到最近一次收到通知與自動查詢的時間，不正常時會提示可能的原因。

### 6. 會員卡片

- 我的帳號 → 付款方式：設定預設卡、刪除、向 PayNow 同步。
- 後台會員資料頁：卡片、自動扣款的訂閱、最近的付款。

---

## 設定

電商工具箱 → PayNow 金流

| 分頁 | 內容 |
|---|---|
| 一般設定 | 兩條付款路線的開關、逾期自動取消、付款表單主色、詳細紀錄 |
| 站內付 | 測試與正式環境的公鑰、私鑰，各付款方式的開關 |
| 跳轉付款頁 | 商家代號、交易密碼，各付款方式的開關 |
| 訂閱扣款 | 自動扣款需要完成的項目 |
| 付款確認 | 要填在 PayNow 後台的網址、連線狀況、還在等結果的訂單 |
| 舊外掛轉移 | 接手、重新帶入舊設定 |

### 第一次安裝

1. 剛裝好時：站內付開啟、跳轉付款頁關閉，兩條路線都是測試環境，各付款方式都還沒啟用。
2. 填入站內付的公鑰、私鑰，或跳轉付款頁的商家代號、交易密碼，再啟用要用的付款方式。
3. LINE Pay 要填 Channel ID，Apple Pay 要填 Merchant ID 與網域驗證檔內容；「記住卡片」與分期期數也在各付款方式的「名稱與細部設定」。
4. 使用跳轉付款頁的，把「付款確認」分頁的兩個網址填到 PayNow 商家專區各項服務的「交易成功回傳網址」與「交易失敗回傳網址」。站內付不用填。
5. 付款、退款都測試過之後，再把環境改成正式。

下列功能要先請 PayNow 開通：站內付金鑰、存卡、執行付款 API（訂閱扣款與 Apple Pay）、LINE Pay、Apple Pay。

### 使用限制

- 商店幣別要是新台幣（TWD），否則不會出現 PayNow 的付款方式。PayNow 只收整數金額：訂單有小數時四捨五入，退款請輸入整數。
- 網站的永久連結不能是「預設」，否則收不到 PayNow 的通知。
- 跳轉付款頁的訂單至少 NT$30。
- 跳轉付款頁的自動查詢與訂單頁退款，商家代號要是統一編號或身分證字號；其他格式只能付款，結果以 PayNow 的通知為準。
- 跳轉付款的退款依 PayNow 規定：付款當天不能退，請款完成前不能部分退款。被拒絕時，訂單頁會顯示原因。
- 站內付的虛擬帳號、超商代碼要退到客人的銀行帳戶，退款前先在訂單頁填好。
- 在 PayNow 後台退過的款，請用「手動退款」登記到訂單。PayNow 的查詢不會說是哪一筆，訂單上已經登記過別的退款時，外掛不一定擋得住重複退款。
- 站內付只能在付款時記住卡片，不能單獨綁卡。首期 0 元的訂閱，只有已經存過卡片的會員可以使用；會員替訂閱換卡時，也是從已經存過的卡片選。
- Apple Pay 一個網域只能放一份驗證檔。網站上已經有其他金流的驗證檔時，只能選用其中一家。
- 舊 Pro 外掛的「信用卡定期扣款」（`paynow-credit-recurring`）由 PayNow 自己扣款，不會接手。

---

## 檔案結構

```
ys-paynow-payment/
├── assets/
│   ├── css/                          # 付款頁、後台樣式
│   ├── js/
│   │   ├── ys-paynow-pay.js          # 站內付表單（付款頁、結帳視窗）
│   │   ├── ys-paynow-blocks.js       # 區塊結帳
│   │   └── ys-paynow-admin.js        # 設定頁
│   └── images/
├── src/
│   ├── YSPaynowPayment.php           # 主要類別
│   ├── admin/                        # 工具箱選單、訂單區塊、會員卡片
│   ├── api/                          # PayNow API 與回應解讀
│   ├── blocks/                       # 區塊結帳
│   ├── cron/                         # 自動補查
│   ├── customer/                     # PayNow 顧客、存卡
│   ├── frontend/                     # 付款頁、繳費資訊、我的帳號
│   ├── gateways/                     # 付款方式
│   ├── handlers/                     # 付款結果、退款、通知接收
│   ├── settings/                     # 設定頁、舊外掛轉移
│   ├── subscription/                 # 訂閱扣款
│   └── utils/                        # 設定、訂單紀錄、鎖、金額、日期、連線狀況
├── templates/                        # 等待付款結果的頁面
├── tests/                            # 單元測試：php tests/test-*.php；integration/、browser/ 只在測試站使用
├── vendor/                           # YS Plugin Hub Client
└── ys-paynow-payment.php             # 主外掛檔案
```

---

## 開發者

| 過濾器 | 用途 |
|---|---|
| `ys_paynow_payment_appearance` | 站內付表單外觀（格式同 PayNow 元件的 `appearance`） |
| `paynow_transaction_args_{付款方式代號}` | 跳轉付款送出的欄位（沿用舊外掛的名稱） |

---

## 更新紀錄

### 1.0BETA2

- 兩個人同時替同一張訂單退款時，只送出先按的那一筆；後按的會請他重新整理訂單再確認。

### 1.0BETA

第一個公開測試版。

- 全新架構。
- 新增站內付、LINE Pay、Apple Pay、訂閱自動扣款、會員存卡。
- 新增 FamiPort、icash Pay、銀聯卡。
- 新增訂單頁退款。
- 加強付款結果驗證。
- 自動帶入舊版 PayNow Payment 的設定。
