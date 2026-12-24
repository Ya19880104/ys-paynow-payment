// 結帳頁、區塊結帳、我的帳號
const { BASE, DOING, run } = require('./lib.js');
const FAILED = { status: 'draft', payment: { status: 'Failed', amount: 45, meta: { respCode: '51' } } };
const idle = (p) => p.waitForFunction(() => !document.querySelector('.blockUI') && (!window.jQuery || !window.jQuery.active), null, { timeout: 30000 });

async function member(c) {
	const user = await c.tool('user');
	await c.tool('login', { user: user.login });
	return user;
}
/** PayNow 那邊存了一張卡 */
const saveCard = (c) => c.tool('set', { name: 'cards', value: JSON.stringify([{ token: 'card-token-' + c.name, suffix: '4242', card_type: 'VISA' }]) });
async function cart(c, product = 723, quantity = 3) {
	await c.page.goto(`${BASE}/?add-to-cart=${product}&quantity=${quantity}`, { waitUntil: 'domcontentloaded' });
}
async function classic(c, method, { create = false } = {}) {
	const p = c.page;
	await p.goto(BASE + '/checkout/');
	await idle(p);
	await p.fill('[name=billing_first_name]', '王測試');
	await p.fill('[name=billing_phone]', '0912345678');
	if (!(await p.inputValue('[name=billing_email]'))) {
		await p.fill('[name=billing_email]', 'pnp-test-' + Date.now() + '@example.com');
	}
	if (create) await p.locator('#createaccount').check({ force: true });
	await idle(p);
	await p.locator(`label[for=payment_method_${method}]`).first().click();
	await idle(p);
}
async function place(c) {
	await c.page.locator('#place_order').click();
	await c.page.locator('dialog.ys-paynow-dialog').waitFor({ timeout: 40000 });
	await c.page.locator('dialog .ys-paynow-submit:not([hidden]):not([disabled])').waitFor();
}
const orderId = (url) => (url.match(/order-received\/(\d+)/) || url.match(/order-pay\/(\d+)/) || [])[1];
async function block(c, method) {
	const p = c.page;
	await p.goto((await c.tool('page')).url);
	await p.locator(`#radio-control-wc-payment-method-options-${method}`).waitFor({ state: 'attached', timeout: 40000 });
	for (const [id, value] of Object.entries({ first_name: '測試', last_name: '王', address_1: '測試路 1 號', city: '台北市', postcode: '100', phone: '0912345678', state: '台北市' })) {
		const field = p.locator('#billing-' + id);
		if (await field.count() && !(await field.inputValue())) await field.fill(value);
	}
	await p.locator(`label[for=radio-control-wc-payment-method-options-${method}]`).click();
	await p.waitForTimeout(800);
}
const placeBlock = (c) => c.page.locator('.wc-block-components-checkout-place-order-button').click();
/** 在 PayNow 付款表單按付款，到銀行驗證頁就離開；$change 是 PayNow 那邊的狀態 */
async function leaveBank(c, change, scope = '') {
	await c.plan({ change, leave: BASE + '/?ys_pnp_tool=sdk' });
	await c.page.locator(scope + ' .ys-paynow-submit').click();
	await c.page.waitForURL('**ys_pnp_tool=sdk**');
}
/** 結帳頁顯示「先不要重複付款」 */
const refusal = (c) => c.page.locator('.woocommerce-error, .wc-block-components-notice-banner.is-error, .woocommerce-notices-wrapper .is-error', { hasText: '不要重複付款' }).first();
/** 等提示出現，頁面也捲到提示之後截圖 */
async function refused(c, shot) {
	await refusal(c).waitFor({ timeout: 40000 });
	await c.page.waitForTimeout(1500);
	await c.shot(shot);
}

const cases = {
	async classicok(c) {
		const p = await c.open();
		await cart(c);
		await classic(c, 'ys_paynow_credit');
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('checkout-method');
		await place(c);
		await c.shot('dialog');
		c.same('結帳表單已解除鎖定', false, await p.evaluate(() => document.querySelector('form.checkout').classList.contains('processing')));
		await p.locator('dialog .ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('入帳', 'processing', (await c.tool('look', { id: orderId(p.url()) })).status);
	},
	async classicclose(c) {
		const p = await c.open({ mobile: true });
		await cart(c);
		await classic(c, 'ys_paynow_credit');
		await place(c);
		await c.shot('dialog-mobile');
		const first = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		await p.locator('.ys-paynow-close').click();
		await p.waitForTimeout(500);
		c.same('視窗關閉，還在結帳頁', [0, true], [await p.locator('dialog').count(), p.url().includes('/checkout/')]);
		await place(c);
		const second = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		c.same('再按一次用同一張訂單', first, second);
		await c.plan({ change: FAILED, answer: { error: { message: '餘額不足' } } });
		await p.locator('dialog .ys-paynow-submit').click();
		await p.waitForFunction(() => document.querySelector('dialog .ys-paynow-status').className.includes('is-error'));
		await p.locator('dialog .ys-paynow-submit:not([hidden]):not([disabled])').waitFor();
		await c.shot('dialog-refused-mobile');
		await c.plan({ change: 'success', answer: { result: {} } });
		await p.locator('dialog .ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('換卡成功', ['processing', first], [(await c.tool('look', { id: first })).status, orderId(p.url())]);
	},
	async classicnew(c) {
		const p = await c.open();
		await cart(c);
		await classic(c, 'ys_paynow_credit', { create: true });
		if (await p.locator('#account_username').isVisible().catch(() => false)) await p.fill('#account_username', 'pnptest' + Date.now());
		if (await p.locator('#account_password').isVisible().catch(() => false)) await p.fill('#account_password', 'pnp-test-' + Date.now());
		await place(c);
		const id = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		await p.locator('.ys-paynow-close').click();
		await p.waitForURL('**pay_for_order**');
		c.same('結帳時建立帳號，關掉視窗到這張訂單的付款頁', id, orderId(p.url()));
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('choose-new-member');
		await p.locator('label[for=payment_method_ys_paynow_credit]').first().click();
		await p.locator('#place_order').click();
		await p.waitForURL((url) => !url.href.includes('pay_for_order'));
		await c.ready();
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		const info = await c.tool('look', { id });
		c.same('同一張訂單付款成功，屬於新會員', ['processing', id, true], [info.status, orderId(p.url()), info.user > 0]);
		c.newUser = info.user;
	},
	async classicredir(c) {
		const p = await c.open();
		await cart(c);
		await classic(c, 'paynow-credit');
		await p.locator('#place_order').click();
		await p.waitForURL('**paynow.com.tw**', { timeout: 40000 });
		c.same('跳轉付款送到 PayNow', 'https://test.paynow.com.tw/service/etopm.aspx', p.url());
	},
	async classicother(c) {
		// 銀行驗證做到一半，回結帳頁改用銀行轉帳
		const p = await c.open();
		await cart(c);
		await classic(c, 'ys_paynow_credit');
		await place(c);
		const id = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		await leaveBank(c, DOING, 'dialog');
		await classic(c, 'bacs');
		await p.locator('#place_order').click();
		await refused(c, 'checkout-other');
		c.same('同一張訂單，還沒有交給銀行轉帳', 'pending', (await c.tool('look', { id })).status);
		await refusal(c).locator('a', { hasText: '重新付款' }).click();
		await p.locator('#payment').waitFor();
		c.same('說前一次沒有做完，就能選付款方式', id, orderId(p.url()));
		await p.locator('label[for=payment_method_bacs]').first().click();
		await p.locator('#place_order').click();
		await p.waitForURL('**order-received**');
		c.same('同一張訂單改用銀行轉帳', ['on-hold', 'bacs', id], await c.tool('look', { id }).then((x) => [x.status, x.method, orderId(p.url())]));
	},
	async classicpaid(c) {
		// 其實已經付成功，瀏覽器沒有回來，客人回結帳頁改用銀行轉帳
		const p = await c.open({ mobile: true });
		await cart(c);
		await classic(c, 'ys_paynow_credit');
		await place(c);
		const id = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		await leaveBank(c, 'success', 'dialog');
		await classic(c, 'bacs');
		await p.locator('#place_order').click();
		await refused(c, 'checkout-paid-mobile');
		c.same('用前一次的付款入帳', ['processing', 'ys_paynow_credit'], await c.tool('look', { id }).then((x) => [x.status, x.method]));
		const other = await c.ctx.newPage();
		await other.goto(BASE + '/cart/');
		c.same('購物車已經清空，再按一次也不會多一張訂單', 0, await other.locator('.cart_item, .wc-block-cart-items__row').count());
		await other.close();
		await refusal(c).locator('a').click();
		await p.waitForURL('**order-received**');
		c.same('連結到這張訂單', id, orderId(p.url()));
	},
	async classickeep(c) {
		// 訂閱商品：擋下來的時候，原本那筆訂閱不能被訂閱外掛刪掉重建
		const p = await c.open({ cookies: { ys_pnp_trial: '0', ys_pnp_manual: '1' } });
		await member(c);
		await cart(c, 1074, 1);
		await classic(c, 'ys_paynow_credit_subscription');
		await place(c);
		const id = await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order);
		const before = (await c.tool('look', { id })).subs.map((s) => s.id);
		await leaveBank(c, DOING, 'dialog');
		await classic(c, 'bacs');
		await p.locator('#place_order').click();
		await refused(c, 'checkout-subscription-other');
		c.same('訂閱還是同一筆', [1, before], [before.length, (await c.tool('look', { id })).subs.map((s) => s.id)]);
	},
	async classicrenew(c) {
		// 續訂訂單的付款連結，訂閱外掛一律帶到結帳頁
		const p = await c.open({ cookies: { ys_pnp_manual: '1' } });
		const user = await member(c);
		const renewal = await c.tool('renewal', { user: user.id, product: 1074 });
		const id = String(renewal.id);
		const pay = async (method) => {
			await idle(p);
			await p.fill('[name=billing_first_name]', '王測試');
			await p.fill('[name=billing_phone]', '0912345678');
			await idle(p);
			await p.locator(`label[for=payment_method_${method}]`).first().click();
			await idle(p);
		};
		await p.goto(renewal.choose);
		c.same('付款連結到了結帳頁', true, p.url().includes('/checkout/') && !p.url().includes('order-pay'));
		await pay('ys_paynow_credit_subscription');
		await place(c);
		c.same('付的就是這張續訂訂單', id, await p.evaluate(() => document.querySelector('dialog .ys-paynow-pay').dataset.order));
		await leaveBank(c, DOING, 'dialog');
		await p.goto(renewal.choose);
		await pay('bacs');
		await p.locator('#place_order').click();
		await refused(c, 'checkout-renewal');
		c.same('續訂訂單還沒有交給銀行轉帳', 'pending', (await c.tool('look', { id })).status);
		await refusal(c).locator('a', { hasText: '重新付款' }).click();
		await p.waitForURL((url) => url.pathname === '/checkout/');
		await pay('bacs');
		await p.locator('#place_order').click();
		await p.waitForURL('**order-received**');
		c.same('說前一次沒有做完，就能改用銀行轉帳', ['on-hold', 'bacs', id], await c.tool('look', { id }).then((x) => [x.status, x.method, orderId(p.url())]));
	},
	async classicsub(c) {
		const p = await c.open({ cookies: { ys_pnp_trial: '0' } });
		await member(c);
		await saveCard(c);
		await cart(c, 1074, 1);
		await classic(c, 'ys_paynow_credit_subscription');
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('checkout-subscription');
		c.same('只有能定期扣款的方式', true, (await p.locator('#payment').innerText()).includes('定期'));
		await place(c);
		await p.locator('dialog .ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		await c.shot('thanks-subscription');
		const info = await c.tool('look', { id: orderId(p.url()) });
		c.same('訂閱啟用，綁好卡片', ['active', 'ys_paynow_credit_subscription', true], [info.subs[0].status, info.subs[0].method, info.subs[0].token !== '']);

		await p.goto(BASE + '/my-account/payment-methods/');
		await c.shot('account-cards');
		const cards = await p.locator('.woocommerce-MyAccount-content').innerText();
		c.same('存了一張卡，標出預設', [1, true], [cards.split('4242').length - 1, cards.includes('預設') || (await p.locator('.default-payment-method').count()) > 0]);
		await p.locator('a', { hasText: '同步 PayNow 卡片' }).click();
		await p.waitForLoadState();
		await c.shot('account-synced');
		await p.goto(BASE + '/my-account/view-subscription/' + info.subs[0].id + '/');
		await c.shot('account-subscription');

		// 首期 0 元，用存過的卡片
		await c.ctx.addCookies([{ name: 'ys_pnp_trial', value: '7', url: BASE }]);
		await cart(c, 1074, 1);
		await classic(c, 'ys_paynow_credit_subscription');
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('checkout-free');
		c.same('列出存過的卡片', 1, await p.locator('input[name=ys_paynow_card]').count());
		await p.locator('#place_order').click();
		await p.waitForURL('**order-received**', { timeout: 40000 });
		const free = await c.tool('look', { id: orderId(p.url()) });
		c.same('首期 0 元：訂閱啟用，綁好卡片', ['active', true, 0], [free.subs[0].status, free.subs[0].token !== '', free.attempts.length]);
	},
	async classicnocard(c) {
		const p = await c.open({ cookies: { ys_pnp_trial: '7' } });
		await member(c);
		await cart(c, 1074, 1);
		await p.goto(BASE + '/checkout/');
		await idle(p);
		await p.locator('#payment').scrollIntoViewIfNeeded();
		await c.shot('checkout-free-nocard');
		c.same('沒有存過卡：首期 0 元不能用 PayNow 定期扣款', 0, await p.locator('#payment_method_ys_paynow_credit_subscription').count());
	},
	async blockok(c) {
		const p = await c.open({ admin: true });
		await member(c);
		await cart(c);
		await block(c, 'ys_paynow_credit');
		await c.shot('block-method');
		const box = p.locator('.ys-paynow-consent input[type=checkbox]');
		c.same('可以記住卡片', 1, await box.count());
		await box.check();
		await placeBlock(c);
		await p.waitForURL('**order-pay**', { timeout: 40000 });
		await c.ready();
		const id = orderId(p.url());
		c.same('有記下要存卡', 'yes', (await c.tool('look', { id })).saveCard);
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		c.same('入帳，付款方式是顧客選的', ['processing', 'ys_paynow_credit'], await c.tool('look', { id }).then((x) => [x.status, x.method]));
	},
	async blockredir(c) {
		const p = await c.open({ admin: true });
		await member(c);
		await cart(c);
		await block(c, 'paynow-credit');
		await placeBlock(c);
		await p.waitForURL('**paynow.com.tw**', { timeout: 40000 });
		c.same('跳轉付款送到 PayNow', 'https://test.paynow.com.tw/service/etopm.aspx', p.url());
	},
	async blockpaid(c) {
		// 其實已經付成功，回區塊結帳改用銀行轉帳：說明和訂單連結要留在畫面上
		const p = await c.open({ admin: true });
		await member(c);
		await cart(c);
		await block(c, 'ys_paynow_credit');
		await placeBlock(c);
		await p.waitForURL('**order-pay**', { timeout: 40000 });
		await c.ready();
		const id = orderId(p.url());
		await leaveBank(c, 'success');
		await block(c, 'bacs');
		await placeBlock(c);
		await refused(c, 'block-paid');
		c.same('用前一次的付款入帳', ['processing', 'ys_paynow_credit'], await c.tool('look', { id }).then((x) => [x.status, x.method]));
		await refusal(c).locator('a').click();
		await p.waitForURL('**order-received**');
		c.same('連結到這張訂單', id, orderId(p.url()));
	},
	async blockother(c) {
		// 銀行驗證做到一半，回區塊結帳改用銀行轉帳
		const p = await c.open({ admin: true });
		await member(c);
		await cart(c);
		await block(c, 'ys_paynow_credit');
		await placeBlock(c);
		await p.waitForURL('**order-pay**', { timeout: 40000 });
		await c.ready();
		const id = orderId(p.url());
		await leaveBank(c, DOING);
		await block(c, 'bacs');
		await placeBlock(c);
		await refused(c, 'block-other');
		c.same('同一張訂單，還沒有交給銀行轉帳', 'pending', (await c.tool('look', { id })).status);
		await refusal(c).locator('a', { hasText: '重新付款' }).click();
		await p.locator('#payment').waitFor();
		c.same('說前一次沒有做完，就能選付款方式', id, orderId(p.url()));
		await block(c, 'bacs');
		await placeBlock(c);
		await p.waitForURL('**order-received**', { timeout: 40000 });
		c.same('回到區塊結帳，同一張訂單改用銀行轉帳', ['on-hold', 'bacs', id], await c.tool('look', { id }).then((x) => [x.status, x.method, orderId(p.url())]));
	},
	async blocksub(c) {
		const p = await c.open({ admin: true, cookies: { ys_pnp_trial: '0' } });
		await member(c);
		await saveCard(c);
		await cart(c, 1074, 1);
		await block(c, 'ys_paynow_credit_subscription');
		await c.shot('block-subscription');
		c.same('有定期扣款的說明', 1, await p.locator('.ys-paynow-consent').count());
		await placeBlock(c);
		await p.waitForURL('**order-pay**', { timeout: 40000 });
		await c.ready();
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		const info = await c.tool('look', { id: orderId(p.url()) });
		c.same('訂閱啟用', ['active', true], [info.subs[0].status, info.subs[0].token !== '']);

		await c.ctx.addCookies([{ name: 'ys_pnp_trial', value: '7', url: BASE }]);
		await cart(c, 1074, 1);
		await block(c, 'ys_paynow_credit_subscription');
		await c.shot('block-free');
		c.same('首期 0 元：選卡片', [1, 0], [await p.locator('.ys-paynow-cards input[type=radio]').count(), await p.locator('p.ys-paynow-consent').count()]);
		c.same('WooCommerce 沒有另外列出這張卡', 0, await p.locator('[name^=radio-control-wc-payment-method-saved-tokens]').count());
		await placeBlock(c);
		await p.waitForURL('**order-received**', { timeout: 40000 });
		const free = await c.tool('look', { id: orderId(p.url()) });
		c.same('首期 0 元：訂閱啟用', ['active', true, 0], [free.subs[0].status, free.subs[0].token !== '', free.attempts.length]);

		// 存過卡的會員買一般商品
		await cart(c);
		await block(c, 'ys_paynow_credit');
		await c.shot('block-member-card');
		c.same('一般商品也沒有列出定期扣款的卡', 0, await p.locator('[name^=radio-control-wc-payment-method-saved-tokens]').count());
		await placeBlock(c);
		await p.waitForURL('**order-pay**', { timeout: 40000 });
		await c.ready();
		c.same('付款方式正確', 'ys_paynow_credit', (await c.tool('look', { id: orderId(p.url()) })).method);
	},
};
run(cases, process.argv.slice(2), 4);
