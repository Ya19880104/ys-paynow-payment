// 瀏覽器測試共用：每個案例一個獨立的瀏覽器與假 PayNow 狀態
//
// 只在測試站使用；要先把 tests/integration 放到測試站並載入 mu-loader.php。
//   npm install
//   YS_PNP_BASE=https://測試站 YS_PNP_CODE=放測試代碼的檔案 node pay.js [案例…]
// 截圖放在 YS_PNP_SHOTS，沒有指定就放系統暫存資料夾。
const fs = require('fs');
const os = require('os');
const path = require('path');
const { chromium } = require('playwright-core');
const BASE = String(process.env.YS_PNP_BASE || '').replace(/\/$/, '');
if (!BASE || !process.env.YS_PNP_CODE) throw new Error('請先設定 YS_PNP_BASE（測試站網址）與 YS_PNP_CODE（放測試代碼的檔案）');
const CODE = fs.readFileSync(process.env.YS_PNP_CODE, 'utf8').trim();
const SHOTS = process.env.YS_PNP_SHOTS || path.join(os.tmpdir(), 'ys-pnp-shots');
fs.mkdirSync(SHOTS, { recursive: true });
/** 截圖檔的位置 */
const shotFile = (name) => path.join(SHOTS, name + '.png');
const DOING = { status: 'processing', payment: { status: 'Processing' } };

class Case {
	constructor(browser, name) { this.browser = browser; this.name = name; this.lines = []; this.passed = 0; this.errors = []; }
	async open({ mobile = false, admin = false, fast = true, cookies = {} } = {}) {
		this.ctx = await this.browser.newContext(Object.assign({ locale: 'zh-TW', timezoneId: 'Asia/Taipei', ignoreHTTPSErrors: false },
			mobile ? { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true } : { viewport: { width: 1280, height: 860 } }));
		const all = Object.assign({ ys_pnp_test: CODE, ys_pnp_state: this.name.replace(/[^a-z0-9]/g, '').slice(0, 16) }, admin ? { ys_pnp_admin: '1' } : {}, cookies);
		await this.ctx.addCookies(Object.entries(all).map(([name, value]) => ({ name, value, url: BASE })));
		// 等待時間縮短，其他程式不變
		if (fast) {
			await this.ctx.route('**/ys-paynow-pay.js*', async (route) => {
				try {
					const r = await route.fetch();
					let body = await r.text();
					body = body.replace('EVERY = 5000', 'EVERY = 700').replace('SENDING = 60000', 'SENDING = 3000').replace('LOADING = 30000', 'LOADING = 6000');
					await route.fulfill({ response: r, body });
				} catch (e) {
					// 頁面已經離開或測試已經結束；不印出錯誤，裡面有測試用的 cookie
				}
			});
		}
		// 不真的送到 PayNow
		await this.ctx.route(/paynow\.com\.tw/, (route) => route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: '<h1>PayNow page (blocked in test)</h1>' }));
		this.page = await this.ctx.newPage();
		this.page.setDefaultTimeout(20000);
		this.page.on('pageerror', (e) => this.errors.push('pageerror ' + String(e.message).slice(0, 200)));
		this.page.on('console', (m) => m.type() === 'error' && this.errors.push('console ' + m.text().slice(0, 200)));
		this.page.on('response', (r) => r.status() === 403 && this.errors.push('403 ' + r.url().slice(0, 200)));
		return this.page;
	}
	async tool(name, q = {}) {
		const r = await this.ctx.request.get(BASE + '/?' + new URLSearchParams(Object.assign({ ys_pnp_tool: name }, q)));
		return r.json();
	}
	same(what, want, got) {
		if (JSON.stringify(want) === JSON.stringify(got)) { this.passed++; } else { this.lines.push(`✗ ${what}\n    預期 ${JSON.stringify(want)}\n    實際 ${JSON.stringify(got)}`); }
	}
	async shot(name, target) {
		await (target || this.page).screenshot({ path: shotFile(name), animations: 'disabled' });
	}
	plan(p) { return this.page.evaluate((x) => { window.ysFakeResult = x; }, p); }
	ready() { return this.page.locator('.ys-paynow-submit:not([hidden]):not([disabled])').waitFor(); }
	status() { return this.page.locator('.ys-paynow-status').first().innerText(); }
}

async function run(cases, chosen, parallel = 3) {
	const browser = await chromium.launch({ headless: true });
	const list = Object.entries(cases).filter(([n]) => !chosen.length || chosen.includes(n));
	const out = [];
	let i = 0;
	const t0 = Date.now();
	await Promise.all(Array.from({ length: parallel }, async () => {
		while (i < list.length) {
			const [name, fn] = list[i++];
			const c = new Case(browser, name);
			const t = Date.now();
			try { await fn(c); } catch (e) {
				c.lines.push('✗ 中斷 ' + String(e.message).split('\n').slice(0, 3).join(' '));
				try { await c.shot('FAIL-' + name); } catch (x) {}
			}
			try { await c.ctx.unrouteAll({ behavior: 'ignoreErrors' }); await c.ctx.close(); } catch (e) {}
			out.push([name, c, Date.now() - t]);
		}
	}));
	await browser.close();
	let bad = 0, good = 0;
	for (const [name, c, ms] of out.sort((a, b) => a[0] < b[0] ? -1 : 1)) {
		bad += c.lines.length; good += c.passed;
		console.log((c.lines.length ? '✗ ' : '✓ ') + name + ` (${(ms / 1000).toFixed(1)}s)` + (c.lines.length ? '\n' + c.lines.join('\n') : ''));
		const errors = [...new Set(c.errors)];
		if (errors.length) console.log('    頁面訊息：' + errors.join('\n              '));
	}
	console.log(`瀏覽器測試：${good} 通過，${bad} 失敗，${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
}
module.exports = { BASE, DOING, Case, run, shotFile };
