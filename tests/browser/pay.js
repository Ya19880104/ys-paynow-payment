// 付款頁
const { BASE, DOING, run } = require('./lib.js');
const FAILED = { status: 'draft', payment: { status: 'Failed', amount: 1250, meta: { respCode: '51' } } };
const cases = {
	async payok(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.shot('pay-ready');
		c.same('網址上的訂單鑰匙放回來了', true, p.url().includes('key='));
		const log = await p.evaluate(() => window.PayNow.log);
		c.same('元件看不到訂單鑰匙', false, JSON.stringify(log).includes('wc_order_'));
		await p.locator('.ys-paynow-submit').click();
		await p.waitForTimeout(250);
		await c.shot('pay-sending');
		await p.waitForURL('**order-received**');
		await c.shot('thanks-credit');
		c.same('入帳', 'processing', (await c.tool('look', { id: o.id })).status);
	},
	async payrefused(c) {
		const p = await c.open({ mobile: true });
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.shot('pay-ready-mobile');
		await c.plan({ change: FAILED, answer: { error: { message: '餘額不足' } } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForFunction(() => document.querySelector('.ys-paynow-status').className.includes('is-error'));
		await c.ready();
		await c.shot('pay-refused-mobile');
		c.same('說明', true, (await c.status()).includes('沒有扣款'));
		await c.plan({ change: 'success', answer: { result: {} } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		const info = await c.tool('look', { id: o.id });
		c.same('第二次成功，用了兩筆', ['processing', 2], [info.status, info.attempts.length]);
	},
	async payfields(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ answer: { error: { message: 'invalid', fields: ['cardNumber'] } } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForFunction(() => document.querySelector('.ys-paynow-status').className.includes('is-error'));
		c.same('請填完整', '請把付款資料填完整。', await c.status());
		await c.plan({ change: 'success', answer: { result: {} } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('同一頁可以馬上再付，只用一筆', 1, (await c.tool('look', { id: o.id })).attempts.length);
	},
	async payblank(c) {
		// 元件的錯誤沒有說明
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ answer: { error: { status: '400' } } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForFunction(() => document.querySelector('.ys-paynow-status').className.includes('is-error'));
		c.same('用一般的說明', '付款沒有成功，沒有扣款，請再試一次。', await c.status());
	},
	async payunsure(c) {
		// 元件斷線：不知道有沒有送出，先等；一分鐘後確定沒有交易才讓顧客再按
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ answer: { error: { message: 'Network Error' } } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForTimeout(2500);
		c.same('先等，不能再按', [true, true], [(await p.locator('.ys-paynow-status').first().getAttribute('class')).includes('is-busy'), await p.locator('.ys-paynow-submit').isDisabled()]);
		await c.tool('age', { id: o.id, seconds: 61 });
		await p.waitForFunction(() => document.querySelector('.ys-paynow-status').className.includes('is-error'));
		await c.ready();
		await c.shot('pay-unsure');
		c.same('說明原因', true, (await c.status()).includes('Network Error'));
		await c.plan({ change: 'success', answer: { result: {} } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('再按一次成功，只用一筆', ['processing', 1], await c.tool('look', { id: o.id }).then((x) => [x.status, x.attempts.length]));
	},
	async pay3d(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ change: DOING, leave: BASE + '/?ys_pnp_tool=sdk' });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**ys_pnp_tool=sdk**');
		await p.goBack();
		await p.locator('.ys-paynow-submit:not([hidden])', { hasText: '重新付款' }).waitFor();
		await c.shot('pay-open');
		await p.locator('.ys-paynow-submit').click();
		await p.locator('#ys-paynow-fields p').waitFor();
		await c.ready();
		c.same('重新付款後有付款按鈕', '確認付款', await p.locator('.ys-paynow-submit').innerText());
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		const info = await c.tool('look', { id: o.id });
		c.same('第二筆成功', ['processing', 2], [info.status, info.attempts.length]);
	},
	async paywait(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ change: DOING, answer: { result: {} } });
		await p.locator('.ys-paynow-submit').click();
		await p.locator('.ys-paynow-submit:not([hidden])', { hasText: '再查一次' }).waitFor({ timeout: 40000 });
		await c.shot('pay-slow');
		const info = await c.tool('look', { id: o.id });
		await c.tool('intent', { id: info.attempts[0].intent, change: '"success"' });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('再查一次就到感謝頁', 'processing', (await c.tool('look', { id: o.id })).status);
	},
	async payhang(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ change: 'success', hang: true });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('元件沒有回應，問主機就知道成功', 'processing', (await c.tool('look', { id: o.id })).status);
	},
	async paybroken(c) {
		const p = await c.open({ mobile: true });
		await p.addInitScript(() => { window.ysFakeMount = sessionStorage.getItem('ok') ? '' : 'fail'; });
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await p.locator('.ys-paynow-submit:not([hidden])', { hasText: '再試一次' }).waitFor();
		await c.shot('pay-broken-mobile');
		await p.evaluate(() => { window.ysFakeMount = ''; });
		await p.locator('.ys-paynow-submit').click();
		await c.ready();
		c.same('再試一次可以載入', '確認付款', await p.locator('.ys-paynow-submit').innerText());
	},
	async payatm(c) {
		const p = await c.open({ mobile: true });
		const o = await c.tool('order', { method: 'ys_paynow_atm' });
		await p.goto(o.pay);
		await c.ready();
		const due = new Date(Date.now() + 3 * 864e5).toISOString().slice(0, 19) + 'Z';
		await c.plan({ change: { status: 'pending_review', payment: { status: 'Pending', amount: 1250, transactionNo: '8000001100000000001', meta: { atmInfo: { bankCode: '007', bankName: '第一銀行', bankBranchName: '營業部', virtualAccountNo: '96123456789012', expiredAt: due } } } }, answer: { atmInfo: {} } });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		await p.locator('.ys-paynow-codes').scrollIntoViewIfNeeded();
		await c.shot('thanks-atm-mobile');
		c.same('感謝頁有帳號', true, (await p.locator('.ys-paynow-codes').innerText()).includes('96123456789012'));
		const r = await c.ctx.request.get(BASE + '/?ys_pnp_tool=email&type=WC_Email_Customer_On_Hold_Order&id=' + o.id);
		const html = await r.text();
		const m = await c.ctx.newPage();
		await m.setContent(html);
		await m.setViewportSize({ width: 640, height: 900 });
		await c.shot('email-atm', m);
		c.same('信裡有帳號', true, html.includes('96123456789012'));
		c.same('純文字信有帳號', true, (await (await c.ctx.request.get(BASE + '/?ys_pnp_tool=email&plain=1&type=WC_Email_Customer_On_Hold_Order&id=' + o.id)).text()).includes('轉帳帳號：96123456789012'));
	},
	async paychoose(c) {
		const p = await c.open();
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		await c.ready();
		await p.locator('.ys-paynow-switch a').click();
		await p.waitForURL('**pay_for_order**');
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('choose');
		await p.goto(o.pay);
		await c.ready();
		await c.plan({ change: DOING, leave: BASE + '/?ys_pnp_tool=sdk' });
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**ys_pnp_tool=sdk**');
		await p.goto(o.choose);
		await p.locator('text=前一次付款還在確認結果').waitFor();
		await c.shot('choose-open');
		c.same('等待時沒有付款方式', 0, await p.locator('#payment').count());
		await p.locator('a', { hasText: '重新付款' }).click();
		await p.locator('#payment').waitFor();
		c.same('網址沒有留下參數', false, p.url().includes('ys_paynow_again'));
	},
	async payredirect(c) {
		const p = await c.open({ mobile: true });
		const o = await c.tool('order', { method: 'paynow-credit' });
		await p.goto(o.pay, { waitUntil: 'commit' });
		await p.waitForURL('**paynow.com.tw**');
		c.same('送到 PayNow 測試平台', true, p.url().startsWith('https://test.paynow.com.tw/service/etopm.aspx'));
	},
};
run(cases, process.argv.slice(2), 4);
