// 結帳頁、區塊結帳、我的帳號
const { BASE, DOING, run } = require('./lib.js');
const FAILED = { status: 'draft', payment: { status: 'Failed', amount: 45, meta: { respCode: '51' } } };
const BLOCK = BASE + '/?page_id=38062';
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
	await p.goto(BLOCK);
	await p.locator(`#radio-control-wc-payment-method-options-${method}`).waitFor({ state: 'attached', timeout: 40000 });
	for (const [id, value] of Object.entries({ first_name: '測試', last_name: '王', address_1: '測試路 1 號', city: '台北市', postcode: '100', phone: '0912345678', state: '台北市' })) {
		const field = p.locator('#billing-' + id);
		if (await field.count() && !(await field.inputValue())) await field.fill(value);
	}
	await p.locator(`label[for=radio-control-wc-payment-method-options-${method}]`).click();
	await p.waitForTimeout(800);
}
const placeBlock = (c) => c.page.locator('.wc-block-components-checkout-place-order-button').click();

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
