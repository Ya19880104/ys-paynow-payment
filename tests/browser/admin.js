// 後台：設定頁、訂單的 PayNow 區塊、退款、會員資料、訂閱、WooCommerce 付款設定
const { BASE, run, shotFile } = require('./lib.js');
const ADMIN = BASE + '/wp-admin/';
const PAGE = ADMIN + 'admin.php?page=ys-paynow-payment&tab=';
const TABS = ['general', 'onsite', 'redirect', 'subscription', 'confirm', 'legacy'];

async function admin(c, options = {}) {
	const p = await c.open(Object.assign({ admin: true }, options));
	const user = await c.tool('user');
	await c.tool('login', { user: user.login });
	return [p, user];
}
/** 在付款頁付清一張訂單 */
async function paid(c, method = 'ys_paynow_credit', q = {}, change = null) {
	const o = await c.tool('order', Object.assign({ method }, q));
	await c.page.goto(o.pay);
	await c.ready();
	if (change) await c.plan(change);
	await c.page.locator('.ys-paynow-submit').click();
	await c.page.waitForURL('**order-received**');
	return o;
}
const edit = async (c, id) => {
	await c.page.goto(`${ADMIN}admin.php?page=wc-orders&action=edit&id=${id}`, { waitUntil: 'domcontentloaded' });
	await c.page.locator('#ys-paynow-payment').waitFor();
};
const box = (c) => c.page.locator('#ys-paynow-payment');
/** 按「退費」，填金額，再按 PayNow 的退款按鈕 */
async function refund(c, amount) {
	const p = c.page;
	await p.waitForLoadState('load');
	await p.locator('button.refund-items').click();
	await p.locator('tr.fee input.refund_line_total').first().fill(String(amount));
	await p.locator('tr.fee input.refund_line_total').first().blur();
	await p.locator('button.do-api-refund').waitFor();
	await c.shot('order-refund-button-' + c.name);
	const text = [];
	const onDialog = (d) => { text.push(d.message()); d.accept(); };
	p.on('dialog', onDialog);
	await p.locator('button.do-api-refund').click();
	await Promise.race([p.waitForEvent('load', { timeout: 30000 }).catch(() => {}), p.waitForTimeout(6000)]);
	await p.waitForTimeout(500);
	p.off('dialog', onDialog);
	return text;
}
// 畫面上也有別的外掛的通知，只看設定頁自己的
const notice = (p) => p.locator('.ys-settings-wrap .notice', { hasText: /^\s*(設定已儲存|貼在公鑰|公鑰沒有儲存)/ }).first().innerText().then((t) => t.trim().split('\n')[0]);

const cases = {
	async tabs(c) {
		const [p] = await admin(c);
		for (const tab of TABS) {
			await p.goto(PAGE + tab, { waitUntil: 'domcontentloaded' });
			await p.locator('#ys-tab-' + tab).waitFor();
			await p.screenshot({ path: shotFile('set-' + tab), fullPage: true, animations: 'disabled' });
			const full = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			c.same(tab + '：沒有左右捲動', true, full <= 0);
			if (tab === 'confirm') c.same('付款確認：看得到連線狀況', true, await p.locator('h2', { hasText: '連線狀況' }).isVisible());
		}
		// 切換分頁不用重新載入
		await p.locator('.ys-paynow-tabs [data-tab=onsite]').click();
		c.same('切換分頁', [true, 'onsite', true], [p.url().endsWith('tab=onsite'), await p.locator('input[name=tab]').inputValue(), await p.locator('#ys-tab-onsite').isVisible()]);
		await p.goto(PAGE + 'general');
		await p.locator('.ys-submit-wrap button').click();
		await p.locator('.ys-settings-wrap .notice', { hasText: '設定已儲存' }).waitFor();
		c.same('沒有改任何東西也能存', '設定已儲存。', await notice(p));
	},
	async tabsmobile(c) {
		const [p] = await admin(c, { mobile: true });
		for (const tab of ['general', 'onsite', 'confirm']) {
			await p.goto(PAGE + tab, { waitUntil: 'domcontentloaded' });
			await p.locator('#ys-tab-' + tab).waitFor();
			await p.screenshot({ path: shotFile('set-mobile-' + tab), fullPage: true, animations: 'disabled' });
			c.same(tab + '：手機沒有左右捲動', true, await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth <= 0));
		}
	},
	async saving(c) {
		const [p] = await admin(c);
		const save = async () => { await p.locator('.ys-submit-wrap button').click(); await p.waitForLoadState('load'); await p.locator('.ys-settings-wrap').waitFor(); };
		await p.goto(PAGE + 'onsite');
		c.same('私鑰不印在頁面上', ['', false], [await p.inputValue('#sandbox_private_key'), (await p.content()).includes('mock_private_key')]);

		// 錯的私鑰：說得出原因，還留在同一個分頁
		await p.fill('#sandbox_private_key', 'wrong-key');
		await save();
		await c.shot('save-bad-key');
		c.same('錯的私鑰', [true, true], [(await notice(p)).includes('PayNow 不接受這組私鑰'), p.url().includes('tab=onsite')]);

		// 公鑰貼成私鑰
		await p.fill('#sandbox_private_key', 'mock_private_key');
		await p.fill('#sandbox_public_key', 'mock_private_key');
		await save();
		await c.shot('save-same-key');
		c.same('公鑰欄位貼了私鑰，不存', [true, 'mock_public_key'], [(await notice(p)).includes('貼在公鑰欄位的是私鑰'), await p.inputValue('#sandbox_public_key')]);
		await save();
		c.same('私鑰改對以後就正常', '設定已儲存。', await notice(p));

		// 關掉一個付款方式、關掉一條路線
		await p.locator('label[for=gateway-ys_paynow_atm], #gateway-ys_paynow_atm').last().uncheck({ force: true });
		await save();
		c.same('付款方式的開關', [false, true], [await p.isChecked('#gateway-ys_paynow_atm'), await p.isChecked('#gateway-ys_paynow_credit')]);
		await p.goto(PAGE + 'general');
		await p.locator('#redirect_enabled').uncheck({ force: true });
		await save();
		c.same('路線的開關', [true, false], [await p.isChecked('#onsite_enabled'), await p.isChecked('#redirect_enabled')]);

		// 顏色填錯：在別的分頁按儲存，會自動切回那一頁
		await p.fill('#accent_color', 'red');
		await p.locator('.ys-paynow-tabs [data-tab=confirm]').click();
		await p.locator('.ys-submit-wrap button').click();
		await p.waitForTimeout(400);
		c.same('格式不對時切到那一頁', true, await p.locator('#accent_color').isVisible());
		await p.fill('#accent_color', '#2c7a7b');
		await save();
		c.same('顏色存好了', '#2c7a7b', await p.inputValue('#accent_color'));
	},
	async credit(c) {
		const [p] = await admin(c);
		const o = await paid(c);
		await edit(c, o.id);
		await box(c).screenshot({ path: shotFile('box-credit') });
		await c.shot('order-credit');
		const text = await box(c).innerText();
		c.same('單號、卡號、授權碼', [true, true, true], [text.includes('YP' + o.id + 'T'), text.includes('4242'), text.includes('123456')]);
		await box(c).locator('a.button', { hasText: '向 PayNow 查詢' }).click();
		await box(c).waitFor();
		c.same('查詢後的說明', true, (await box(c).innerText()).includes('已查詢，沒有需要更新的資料。'));

		const asked = await refund(c, 250);
		c.same('退款前會問一次', 1, asked.length);
		await edit(c, o.id);
		await box(c).screenshot({ path: shotFile('box-refunded') });
		const info = await c.tool('look', { id: o.id });
		c.same('部分退款成功', [1, 250, true], [info.refunds.length, info.refunds[0].amount, (await box(c).innerText()).includes('NT$250')]);
	},
	async atm(c) {
		const [p] = await admin(c);
		const due = new Date(Date.now() + 3 * 864e5).toISOString().slice(0, 19) + 'Z';
		const o = await paid(c, 'ys_paynow_atm', {}, { change: { status: 'pending_review', payment: { status: 'Pending', amount: 1250, transactionNo: '8000001100000000001', meta: { atmInfo: { bankCode: '007', bankName: '第一銀行', bankBranchName: '營業部', virtualAccountNo: '96123456789012', expiredAt: due } } } }, answer: { atmInfo: {} } });
		await edit(c, o.id);
		await box(c).screenshot({ path: shotFile('box-atm-waiting') });
		c.same('等待繳費時看得到帳號', true, (await box(c).innerText()).includes('96123456789012'));
		const before = await c.tool('look', { id: o.id });
		await c.tool('intent', { id: before.attempts[0].intent, change: '"success"' });
		await box(c).locator('a.button', { hasText: '向 PayNow 查詢' }).click();
		await box(c).waitFor();
		c.same('查詢後入帳', [true, 'processing'], [(await box(c).innerText()).includes('已查詢：付款成功。'), (await c.tool('look', { id: o.id })).status]);
		await box(c).screenshot({ path: shotFile('box-atm-bank') });

		// 沒有填帳戶就退：說明要填什麼
		const asked = await refund(c, 1250);
		c.same('沒有帳戶不能退，說明原因', true, asked.some((t) => t.includes('退款帳戶') || t.includes('銀行')));
		await edit(c, o.id);
		// 填錯。WooCommerce 的提示全站共用：重新載入之前，別人剛好打開後台，提示就被他看掉了（不開後台首頁，WordPress 會在那裡建一篇空白草稿）
		await p.fill('[name="ys_paynow_bank[bank]"]', '7');
		const form = await box(c).evaluate((el) => ({ url: el.closest('form').getAttribute('action') || '', body: new URLSearchParams(new FormData(el.closest('form'))).toString() }));
		const saved = await c.ctx.request.post(new URL(form.url, p.url()).href, { data: form.body, headers: { 'content-type': 'application/x-www-form-urlencoded' }, maxRedirects: 0 });
		await c.ctx.request.get(ADMIN + 'profile.php');
		await p.goto(new URL(saved.headers().location, BASE).href, { waitUntil: 'load' });
		c.same('提示被別人看掉，PayNow 區塊裡還是有原因', [302, 0, true], [saved.status(), await p.locator('#woocommerce_errors', { hasText: '銀行代碼要 3 碼' }).count(), (await box(c).innerText()).includes('銀行代碼要 3 碼')]);
		await box(c).screenshot({ path: shotFile('box-bank-wrong') });
		await edit(c, o.id);
		await p.fill('[name="ys_paynow_bank[bank]"]', '7');
		await p.fill('[name="ys_paynow_bank[branch]"]', '0015');
		await p.fill('[name="ys_paynow_bank[account]"]', '123456789012');
		await p.locator('#woocommerce-order-actions button.save_order').click();
		await p.waitForLoadState('load');
		await box(c).waitFor();
		await c.shot('order-bank-wrong');
		c.same('銀行代碼不對，說明原因', true, (await box(c).innerText()).includes('銀行代碼要 3 碼'));
		await p.fill('[name="ys_paynow_bank[bank]"]', '007');
		await p.fill('[name="ys_paynow_bank[branch]"]', '0015');
		await p.fill('[name="ys_paynow_bank[account]"]', '123456789012');
		await p.locator('#woocommerce-order-actions button.save_order').click();
		await p.waitForLoadState('load');
		await box(c).waitFor();
		c.same('帳戶存好了，不再說沒有儲存', ['123456789012', false], [await p.inputValue('[name="ys_paynow_bank[account]"]'), (await box(c).innerText()).includes('沒有儲存')]);
		await refund(c, 1250);
		await edit(c, o.id);
		await box(c).screenshot({ path: shotFile('box-atm-refunded') });
		const info = await c.tool('look', { id: o.id });
		c.same('退款成功', ['refunded', 1], [info.status, info.refunds.length]);
		c.same('全部退完就不再問退款帳戶', 0, await p.locator('[name="ys_paynow_bank[bank]"]').count());
	},
	async answer(c) {
		// 查不到結果時，店家到 PayNow 後台看過，回來自己按
		const [p] = await admin(c);
		const o = await paid(c);
		await c.tool('set', { name: 'rules', value: '{"refund":"down"}' });
		await edit(c, o.id);
		await refund(c, 300);
		await c.tool('set', { name: 'rules', value: '{}' });
		await edit(c, o.id);
		c.same('剛送出時先不請店家回答', [0, true], [await box(c).locator('a.button', { hasText: 'PayNow 沒有退款' }).count(), (await box(c).innerText()).includes('過三分鐘再重新整理')]);
		await box(c).screenshot({ path: shotFile('box-refund-early') });
		await c.tool('age', { id: o.id, seconds: 200, refund: 1 });
		await edit(c, o.id);
		await box(c).screenshot({ path: shotFile('box-refund-unknown') });
		const old = await box(c).locator('a.button', { hasText: 'PayNow 沒有退款' }).getAttribute('href');
		await box(c).locator('a.button', { hasText: 'PayNow 沒有退款' }).click();
		await box(c).waitFor();
		let info = await c.tool('look', { id: o.id });
		c.same('回答沒有退', ['refused', false], [info.refunds[0].state, (await box(c).innerText()).includes('不知道有沒有成功')]);
		await c.tool('set', { name: 'refund_reply', value: '"lost"' });
		await edit(c, o.id);
		await refund(c, 300);
		await c.tool('set', { name: 'refund_reply', value: '""' });
		await c.tool('age', { id: o.id, seconds: 200, refund: 1 });
		// 從舊的分頁再按一次：不能算到新的這一筆
		await p.goto(old, { waitUntil: 'domcontentloaded' });
		c.same('舊分頁的按鈕不影響新的退款', ['refused', 'sent'], (await c.tool('look', { id: o.id })).refunds.map((r) => r.state));
		await edit(c, o.id);
		await box(c).locator('a.button', { hasText: 'PayNow 已經退款' }).click();
		await box(c).waitFor();
		await c.shot('order-refund-answered');
		info = await c.tool('look', { id: o.id });
		c.same('回答有退：補登', [2, 'done', true], [info.refunds.length, info.refunds[1].state, info.refunds[1].booked]);
		c.same('訂單上看得到退款', true, (await p.locator('#woocommerce-order-items').innerText()).includes('補登 PayNow 的退款'));
		c.same('備註寫是誰回答的', 1, info.notes.filter((t) => t.includes('確認 PayNow 已經退款 NT$300')).length);
	},
	async unknown(c) {
		const [p] = await admin(c);
		const o = await paid(c);
		await c.tool('set', { name: 'refund_reply', value: '"lost"' });
		await edit(c, o.id);
		const asked = await refund(c, 300);
		await edit(c, o.id);
		c.same('說明不知道結果', [true, true], [asked.length > 1, (await box(c).innerText()).includes('不知道有沒有成功')]);
		// 再退一次會被擋下
		const again = await refund(c, 300);
		c.same('不會再送一次', true, again.some((t) => t.includes('還沒有確定結果')));
		// 向 PayNow 查詢後補登
		await edit(c, o.id);
		await box(c).locator('a.button', { hasText: '向 PayNow 查詢' }).click();
		await box(c).waitFor();
		await box(c).screenshot({ path: shotFile('box-refund-found') });
		const info = await c.tool('look', { id: o.id });
		c.same('查到後自動補登', [1, true], [info.refunds.length, info.refunds[0].booked === true]);
		c.same('直接說出退款有更新', true, (await box(c).innerText()).includes('已查詢，退款進度已更新。'));
		c.lines.push(...(info.refunds[0].booked ? [] : ['  ' + JSON.stringify(info.refunds) + JSON.stringify(info.notes)]));
	},
	async woosettings(c) {
		const [p] = await admin(c);
		await p.goto(ADMIN + 'admin.php?page=wc-settings&tab=checkout', { waitUntil: 'domcontentloaded' });
		await p.waitForTimeout(9000);
		await p.screenshot({ path: shotFile('woo-payments'), fullPage: true });
		for (const id of ['ys_paynow_credit', 'ys_paynow_credit_subscription', 'ys_paynow_installment', 'ys_paynow_atm', 'ys_paynow_linepay', 'ys_paynow_applepay', 'paynow-credit']) {
			await p.goto(ADMIN + 'admin.php?page=wc-settings&tab=checkout&section=' + id, { waitUntil: 'domcontentloaded' });
			await p.waitForTimeout(700);
			c.same(id + ' 有設定欄位', true, (await p.locator('table.form-table tr').count()) > 1);
			await p.screenshot({ path: shotFile('woo-' + id), fullPage: true });
		}
	},
	async addmethod(c) {
		const p = await c.open();
		const user = await c.tool('user');
		await c.tool('login', { user: user.login });
		const r = await p.goto(BASE + '/my-account/add-payment-method/', { waitUntil: 'domcontentloaded' });
		await c.shot('add-method');
		const ids = await p.locator('input[name=payment_method]').evaluateAll((list) => list.map((x) => x.value));
		c.same('新增付款方式頁不列出 PayNow', [], ids.filter((x) => x.includes('paynow')));
		console.log('    新增付款方式頁 ' + r.status() + ' ' + p.url() + ' ' + JSON.stringify(ids));
	},
	async profile(c) {
		const [p, user] = await admin(c);
		await c.tool('set', { name: 'cards', value: JSON.stringify([{ token: 'card-token-' + c.name, suffix: '4242', card_type: 'VISA' }]) });
		// 用「記住卡片」付一次款
		const o = await c.tool('order', { method: 'ys_paynow_credit', user: user.id });
		await p.goto(o.choose);
		await p.waitForTimeout(500);
		const save = p.locator('[name=ys_paynow_save_card]').first();
		await p.locator('label[for=payment_method_ys_paynow_credit]').first().click();
		await p.waitForTimeout(400);
		await save.check({ force: true });
		await p.locator('#place_order').click();
		await p.waitForURL('**order-pay**', { timeout: 30000 });
		await c.ready();
		await p.locator('.ys-paynow-submit').click();
		await p.waitForURL('**order-received**');
		await p.goto(ADMIN + 'profile.php', { waitUntil: 'domcontentloaded' });
		await p.locator('#ys-paynow-cards').scrollIntoViewIfNeeded();
		await c.shot('profile');
		c.same('看得到卡片與訂單', [true, true], [(await p.locator('#ys-paynow-cards').innerText()).includes('4242'), (await p.locator('#ys-paynow-cards').innerText()).includes('#' + o.number)]);
		await p.locator('#ys-paynow-cards a.button', { hasText: '同步卡片' }).click();
		await p.locator('#ys-paynow-cards .ys-paynow-info').waitFor();
		c.same('同步後的說明', true, (await p.locator('#ys-paynow-cards .ys-paynow-info').innerText()).length > 4);
		await c.shot('profile-synced');
	},
	takeover: (c) => takeOver(c, 'plugin'),
	takewoomp: (c) => takeOver(c, 'woomp'),
	takemanual: (c) => takeOver(c, 'plugin', { stop: true }),
	takegone: (c) => takeOver(c, 'woomp', { gone: true }),
};

/** 舊的 PayNow 金流還在運作 → 自動帶入設定 → 按一下接手 → 再帶入一次 → 退回舊的 */
const SANDBOX_TEXT = '目前是測試環境，不會真的收款';
async function takeOver(c, kind, { stop = false, gone = false } = {}) {
	const mark = kind + String(Date.now()).slice(-6); // 每次都當作第一次啟用
	const old = (value) => c.ctx.addCookies([{ name: 'ys_pnp_old', value, url: BASE }]);
	const [p] = await admin(c, { cookies: { ys_pnp_old: mark } });
	const png = (name) => p.screenshot({ path: shotFile(name + '-' + kind), fullPage: true, animations: 'disabled' });
	const sandbox = async (how) => {
		await p.goto(ADMIN + 'plugins.php', { waitUntil: 'domcontentloaded' });
		c.same(how + '：接手後是測試環境，外掛頁有提醒', 1, await p.locator('.notice', { hasText: SANDBOX_TEXT }).count());
		await c.shot('legacy-sandbox-' + kind);
	};
	const noticeRow = () => p.locator('#ys-tab-confirm th', { hasText: '跳轉付款的通知' }).count();
	const empty = {};
	for (const name of ['redirect_web_no', 'redirect_password', 'redirect_testmode', 'redirect_enabled', 'debug_log', 'migrated_at', 'migrated_copy']) empty['ys_paynow_payment_' + name] = '';
	await c.tool('set', { name: 'override', value: JSON.stringify(empty) });

	// 還沒接手：設定已經帶入，跳轉付款由舊的處理
	await p.goto(ADMIN + 'plugins.php', { waitUntil: 'domcontentloaded' });
	const button = p.locator('.notice a.button-primary', { hasText: '改由 YS PayNow Payment 接手' });
	c.same('外掛頁有接手的提醒', 1, await button.count());
	await c.shot('legacy-notice-' + kind);
	await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
	await png('legacy-redirect');
	c.same('設定自動帶入', ['A123456789', true, true], [await p.inputValue('#redirect_web_no'), await p.isChecked('#redirect_testmode'), (await p.getAttribute('#redirect_password', 'placeholder')).includes('已設定')]);
	c.same('付款方式的開關先不顯示', 0, await p.locator('#gateway-paynow-credit').count());
	await p.goto(PAGE + 'general', { waitUntil: 'domcontentloaded' });
	c.same('路線與紀錄也帶入', [true, true], [await p.isChecked('#redirect_enabled'), await p.isChecked('#debug_log')]);
	await p.goto(PAGE + 'legacy', { waitUntil: 'domcontentloaded' });
	await png('legacy-before');
	c.same('說明目前狀態', true, (await p.locator('#ys-tab-legacy').innerText()).includes('還在運作'));
	c.same('連線狀況：跳轉的通知由舊外掛接收，不列', 0, await noticeRow());

	// 帶入之後店家又改了舊外掛的商家代號，才按接手（跳轉付款的開關先關著）
	await old(mark + 'b');
	if (stop) {
		// 不按「接手」，自己到外掛頁停用舊外掛
		await p.goto(ADMIN + 'plugins.php', { waitUntil: 'domcontentloaded' });
		await p.locator('tr[data-plugin="wc-paynow-payment/wc-paynow-payment.php"] .deactivate a').click();
		await p.waitForURL('**deactivate=true**');
		await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
		c.same('自己停用舊外掛：用它最後的設定接手', ['B123456789', true, 1], [await p.inputValue('#redirect_web_no'), await p.isChecked('#redirect_testmode'), await p.locator('#gateway-paynow-credit').count()]);
		await sandbox('自己停用舊外掛');
		return;
	}
	if (gone) {
		// 看過一次後台之後，舊外掛的檔案直接不見
		await p.goto(ADMIN + 'plugins.php', { waitUntil: 'domcontentloaded' });
		await old(mark + 'bx');
		await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
		c.same('舊外掛直接不見：也用它最後的設定接手', ['B123456789', true, 1], [await p.inputValue('#redirect_web_no'), await p.isChecked('#redirect_testmode'), await p.locator('#gateway-paynow-credit').count()]);
		await sandbox('舊外掛直接不見');
		return;
	}
	// 接手前先存過一次設定、跳轉付款關著：不能當成自己改過連線資料，接手時會打開
	await p.goto(PAGE + 'general', { waitUntil: 'load' });
	await p.locator('#redirect_enabled').uncheck({ force: true });
	await p.locator('.ys-submit-wrap button').click();
	await p.waitForURL('**ys_message**');
	c.same('跳轉付款先關著', false, await p.isChecked('#redirect_enabled'));
	await p.goto(PAGE + 'legacy', { waitUntil: 'domcontentloaded' });
	await p.locator('#ys-tab-legacy a.button-primary').click();
	await p.waitForURL('**ys_message=taken**');
	await png('legacy-after');
	const text = await p.locator('.ys-settings-wrap').innerText();
	c.same('接手完成', [true, true], [text.includes('舊的 PayNow 金流已停用'), text.includes('已停用，由本外掛處理')]);
	await sandbox('按接手');
	await p.goto(PAGE + 'redirect', { waitUntil: 'load' });
	await p.locator('#redirect_testmode').uncheck({ force: true });
	await p.locator('.ys-submit-wrap button').click();
	await p.waitForURL('**ys_message**');
	c.same('改成正式環境後不再提醒', 0, await p.locator('.notice', { hasText: SANDBOX_TEXT }).count());
	await p.locator('#redirect_testmode').check({ force: true });
	await p.locator('.ys-submit-wrap button').click();
	await p.waitForURL('**ys_message**');
	await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
	c.same('付款方式由新外掛接手，用舊外掛現在的商家代號，跳轉付款打開', [1, 'B123456789', true], [await p.locator('#gateway-paynow-credit').count(), await p.inputValue('#redirect_web_no'), await p.isChecked('#redirect_enabled')]);
	c.same('連線狀況：接手後列出跳轉的通知', 1, await noticeRow());
	await p.goto(ADMIN + 'plugins.php', { waitUntil: 'domcontentloaded' });
	c.same('提醒不再出現', 0, await button.count());

	// 用帶入的商家代號付款
	const o = await c.tool('order', { method: 'paynow-credit' });
	const sent = p.waitForRequest((r) => /paynow\.com\.tw/.test(r.url()) && r.method() === 'POST');
	await p.goto(o.pay, { waitUntil: 'domcontentloaded' }).catch(() => {});
	const request = await sent;
	const body = new URLSearchParams(request.postData());
	c.same('送到 PayNow 測試平台，用舊的商家代號', ['test.paynow.com.tw', 'B123456789'], [new URL(request.url()).host, body.get('WebNo')]);

	// 改掉之後可以再帶入一次
	await p.goto(PAGE + 'redirect', { waitUntil: 'load' });
	await p.fill('#redirect_web_no', 'B000000000');
	await p.locator('.ys-submit-wrap button').click();
	await p.waitForURL('**ys_message**');
	c.same('改成別的代號', 'B000000000', await p.inputValue('#redirect_web_no'));
	await p.goto(PAGE + 'legacy', { waitUntil: 'load' });
	await p.locator('#ys-tab-legacy a.button', { hasText: '再帶入一次舊設定' }).click();
	await p.waitForURL('**ys_message=migrated**');
	await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
	c.same('重新帶入', 'B123456789', await p.inputValue('#redirect_web_no'));

	// 重新啟用舊的：新外掛自動讓開
	await old(mark + '2');
	await p.goto(PAGE + 'redirect', { waitUntil: 'domcontentloaded' });
	c.same('舊的重新啟用後，新外掛讓開', [0, true], [await p.locator('#gateway-paynow-credit').count(), (await p.locator('#ys-tab-redirect').innerText()).includes('舊的 PayNow 金流還在運作')]);
}
if (require.main === module) run(cases, process.argv.slice(2), 3);
