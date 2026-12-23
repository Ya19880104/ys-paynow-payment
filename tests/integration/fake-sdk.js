// 假的 PayNow 刷卡元件：介面和真的相同，按鈕決定結果。window.ysFakeResult 可以指定 checkout 的回應。
(function () {
	'use strict';
	const listeners = {};
	let config = null;
	let host = null;
	const fire = (name, data) => (listeners[name] || []).forEach((call) => call(data));
	window.PayNow = {
		log: [],
		createPayment(options) {
			config = options;
			this.log.push(['createPayment', Object.assign({}, options, { url: location.href })]);
		},
		on(name, call) {
			(listeners[name] = listeners[name] || []).push(call);
		},
		async mount(target, options) {
			this.log.push(['mount', options]);
			if (window.ysFakeMount === 'fail') {
				throw new Error('mount failed');
			}
			host = typeof target === 'string' ? document.querySelector(target) : target;
			host.innerHTML = '<div style="border:1px solid #d9d9e3;border-radius:8px;padding:16px;background:#fff;color:#333">'
				+ '<p style="margin:0 0 12px;font-weight:600">（測試用的 PayNow 表單：' + options.paymentMethods.join('、') + '）</p>'
				+ '<label style="display:block;margin-bottom:8px">卡號<input style="display:block;width:100%;padding:8px" value="4242 4242 4242 4242"></label>'
				+ '<label style="display:block">有效期限<input style="display:block;width:100%;padding:8px" value="12/30"></label></div>';
			setTimeout(() => fire('mounted', {}), 150);
		},
		unmount() {
			this.log.push(['unmount']);
			if (host) {
				host.innerHTML = '';
			}
		},
		async checkout() {
			this.log.push(['checkout']);
			const plan = window.ysFakeResult || { change: 'success', answer: { result: {} } };
			await new Promise((done) => setTimeout(done, 400));
			const id = config.secret.replace(/_secret$/, '');
			if (plan.change) {
				await fetch('/?ys_pnp_tool=intent&id=' + id + '&change=' + encodeURIComponent(JSON.stringify(plan.change)));
			}
			if (plan.leave) {
				location.href = plan.leave;
			}
			if (plan.leave || plan.hang) {
				return new Promise(() => {});
			}
			return plan.answer;
		},
	};
})();
