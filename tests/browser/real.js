// 真的 PayNow 元件（測試環境）配上不存在的付款：只看畫面怎麼反應，不會產生交易
const { BASE, run } = require('./lib.js');
const cases = {
	async realsdk(c) {
		const p = await c.open({ fast: false, cookies: { ys_pnp_sdk: 'real' } });
		await c.ctx.unrouteAll();
		const seen = [];
		p.on('response', (r) => { if (/paynow/.test(new URL(r.url()).host)) seen.push(r.status() + ' ' + r.request().method() + ' ' + r.url().split('?')[0]); });
		p.on('requestfailed', (r) => { if (/paynow/.test(new URL(r.url()).host)) seen.push('FAILED ' + r.url().split('?')[0] + ' ' + (r.failure() || {}).errorText); });
		const o = await c.tool('order', { method: 'ys_paynow_credit' });
		await p.goto(o.pay);
		const t = Date.now();
		await p.waitForFunction(() => { const s = document.querySelector('.ys-paynow-status'); return s && s.className.includes('is-error'); }, null, { timeout: 40000 }).catch(() => {});
		await c.shot('real-sdk');
		console.log('    等了 ' + ((Date.now() - t) / 1000).toFixed(1) + ' 秒');
		console.log('    狀態：' + (await c.status().catch(() => '（沒有）')));
		console.log('    按鈕：' + (await p.locator('.ys-paynow-submit').first().innerText().catch(() => '（沒有）')));
		console.log('    元件區塊：' + (await p.locator('#ys-paynow-fields').innerHTML().catch(() => '')).slice(0, 400));
		console.log('    連線：\n      ' + [...new Set(seen)].join('\n      '));
		c.same('網址上的訂單鑰匙有放回來', true, p.url().includes('key='));
	},
};
run(cases, process.argv.slice(2), 1);
