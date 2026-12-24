"""經過網頁的測試：通知、回跳、同時送達、付款連結頁。PayNow 是假的。

用法：YS_PNP_BASE=https://測試站 YS_PNP_CODE=代碼檔 python web-test.py [測試名稱…]
"""
import concurrent.futures, hashlib, hmac, html, json, os, re, sys, urllib.error, urllib.parse, urllib.request

BASE = os.environ['YS_PNP_BASE'].rstrip('/')
CODE = open(os.environ['YS_PNP_CODE']).read().strip()
KEY, WEB, PWD = b'mock_private_key', '28229955', 'mockpass01'
AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36'
BROWSER = {'Accept': 'text/html,application/xhtml+xml', 'Sec-Fetch-Mode': 'navigate', 'Origin': 'https://test.paynow.com.tw', 'Referer': 'https://test.paynow.com.tw/'}
DOING = '{"status":"processing","payment":{"status":"Processing"}}'
blocked = []


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class Shop:
    """一個測試的瀏覽器與假 PayNow 狀態；各測試互不影響"""

    def __init__(self, name):
        self.cookies = {'ys_pnp_test': CODE, 'ys_pnp_state': name.replace('_', '')}
        self.opener = urllib.request.build_opener(NoRedirect)
        self.passed, self.lines = 0, []

    def same(self, name, want, got):
        if want == got:
            self.passed += 1
        else:
            self.lines.append(f'✗ {name}\n    預期 {want}\n    實際 {got}')

    def call(self, path, data=None, headers=None, raw=None, cookie=True):
        url = path if path.startswith('http') else BASE + path
        head = {'User-Agent': AGENT, 'Accept': '*/*'}
        if cookie:
            head['Cookie'] = '; '.join(f'{k}={v}' for k, v in self.cookies.items())
        head.update(headers or {})
        body = raw if raw is not None else (urllib.parse.urlencode(data).encode() if data is not None else None)
        try:
            r = self.opener.open(urllib.request.Request(url, data=body, headers=head), timeout=60)
            code = r.status
        except urllib.error.HTTPError as e:
            r, code = e, e.code
        if code == 403:
            blocked.append(url.split('?')[0])
        for line in r.headers.get_all('Set-Cookie') or []:
            k, v = line.split(';')[0].split('=', 1)
            if cookie and not k.startswith('ys_pnp_'):
                self.cookies[k] = v
        return code, {k.lower(): v for k, v in r.headers.items()}, r.read().decode('utf-8', 'replace')

    def tool(self, name, **q):
        return json.loads(self.call('/?' + urllib.parse.urlencode(dict(q, ys_pnp_tool=name)))[2])

    def ajax(self, step, order, **more):
        return json.loads(self.call('/?wc-ajax=ys_paynow_' + step, data=dict(more, order_id=order['id'], order_key=order['key']))[2])

    def look(self, order):
        return self.tool('look', id=order['id'])

    def notice(self, body, sig=None):
        raw = json.dumps(body).encode()
        sig = hmac.new(KEY, raw, hashlib.sha256).hexdigest() if sig is None else sig
        return self.call('/wc-api/ys_paynow_payment_webhook', raw=raw, headers={'Content-Type': 'application/json', 'X-Payment-Center-Hmac-Sha256': sig, 'User-Agent': 'PayNow'})

    def redirect_fields(self, order):
        page = self.call(order['pay'], headers=BROWSER)[2]
        return dict(re.findall(r'<input type="hidden" name="(\w+)" value="([^"]*)"', page)), page


def at_once(jobs):
    with concurrent.futures.ThreadPoolExecutor(len(jobs)) as pool:
        return [f.result() for f in [pool.submit(*job) for job in jobs]]


def completes(info):
    return info['notes'].count('TEST payment_complete')


def legacy(order, key, total, state, with_state=True, **more):
    d = dict({'WebNo': WEB, 'OrderNo': key, 'TotalPrice': str(total), 'TranStatus': state, 'Note1': str(order['id']), 'BuysafeNo': '8000001112240000001', 'PayType': '01'}, **more)
    d['PassCode'] = hashlib.sha1((WEB + key + str(total) + PWD + (state if with_state else '')).encode()).hexdigest().upper()
    return d


def onsite(s):
    o = s.tool('order', method='ys_paynow_credit')
    s.same('錯的鑰匙', True, 'error' in s.ajax('prepare', dict(o, key='wc_order_x')))
    r = s.ajax('prepare', o)
    s.same('準備', True, r.get('ok'))
    s.same('檢查', {'ok': True}, s.ajax('check', o, attempt=r['attempt']))
    intent = r['secret'][:-7]
    body = {'paymentNo': r['attempt'], 'paymentIntentId': intent, 'status': 'Success'}
    s.same('沒有簽章', 401, s.notice(body, '')[0])
    s.same('簽章錯', 401, s.notice(body, 'a' * 64)[0])
    s.same('不認得的付款', 404, s.notice(dict(body, paymentNo='YP1TAAAAAAAAAAAA'))[0])
    s.same('付款編號對不上', 404, s.notice(dict(body, paymentIntentId='pp_x'))[0])
    s.same('通知說成功但查不到：請它再送', 503, s.notice(body)[0])
    s.same('訂單不變', 'pending', s.look(o)['status'])
    s.tool('intent', id=intent, change='"success"')
    # 通知三次、顧客確認兩次，同時到
    res = at_once([(s.notice, body)] * 3 + [(lambda: s.ajax('confirm', o, attempt=r['attempt']),)] * 2)
    s.same('通知都回 200', [200] * 3, [x[0] for x in res[:3]])
    s.same('顧客都到感謝頁', [True] * 2, ['redirect' in x for x in res[3:]])
    info = s.look(o)
    s.same('只入帳一次', ('processing', 1, 1), (info['status'], completes(info), len(info['attempts'])))
    code, head, _ = s.call(o['pay'], headers=BROWSER)
    s.same('已付款的付款頁轉到感謝頁', (303, True), (code, 'order-received' in head.get('location', '')))


def back(s):
    o = s.tool('order', method='ys_paynow_credit')
    r = s.ajax('prepare', o)
    s.ajax('check', o, attempt=r['attempt'])
    code, head, _ = s.call('/wc-api/ys_paynow_payment_return?pay=%s&code=%s' % (r['attempt'], '0' * 32), headers=BROWSER)
    s.same('回跳代碼不對', (303, False), (code, 'order' in head.get('location', '')))
    # 銀行驗證完帶顧客回來，官方沒有寫用 GET 還是 POST
    for name, data in (('GET', None), ('POST', {'status': 'success', 'message': '驗證成功'})):
        p = s.tool('order', method='ys_paynow_credit')
        paid = s.ajax('prepare', p)
        s.ajax('check', p, attempt=paid['attempt'])
        s.tool('intent', id=paid['secret'][:-7], change='"success"')
        code, head, _ = s.call(s.look(p)['back'], data=data, headers=BROWSER)
        s.same(f'用 {name} 回來：到感謝頁', (303, True, 'processing'), (code, 'order-received' in head.get('location', ''), s.look(p)['status']))
    code, head, text = s.call(o['pay'], headers=BROWSER)
    s.same('打開付款頁', 200, code)
    s.same('付款頁不快取、不給嵌入', (True, True), ('no-store' in head.get('cache-control', '') or 'no-cache' in head.get('cache-control', ''), bool(head.get('x-frame-options') or 'frame-ancestors' in head.get('content-security-policy', ''))))
    s.same('付款頁有表單位置與設定，沒有私鑰', (True, True, False), ('ys-paynow-pay' in text, 'window.ysPaynowPay' in text, 'mock_private_key' in text))


def redirect_ok(s):
    o = s.tool('order', method='paynow-credit')
    fields, page = s.redirect_fields(o)
    s.same('付款頁送往 PayNow', (True, '1250'), ('https://test.paynow.com.tw/service/etopm.aspx' in page, fields.get('TotalPrice')))
    key = fields['OrderNo']
    bad = dict(legacy(o, key, 1250, 'S'), PassCode='B' * 40)
    code, _, text = s.call('/wc-api/paynow_payment', data=bad)
    s.same('檢查碼錯，主機', (400, '0'), (code, text))
    code, _, text = s.call('/wc-api/paynow_payment', data=bad, headers=BROWSER)
    s.same('檢查碼錯，瀏覽器看到說明', (400, True), (code, '不用再付一次' in text))
    good = legacy(o, key, 1250, 'S', pan_no4='1111')
    res = at_once([(s.call, '/wc-api/paynow_payment', good)] * 3 + [(s.call, '/wc-api/paynow_payment', good, BROWSER)] * 2)
    s.same('主機收到 1', [(200, '1')] * 3, [(x[0], x[2]) for x in res[:3]])
    s.same('瀏覽器到感謝頁', [True] * 2, ['order-received' in x[1].get('location', '') for x in res[3:]])
    info = s.look(o)
    s.same('只入帳一次', ('processing', 1), (info['status'], completes(info)))
    code, _, text = s.call('/wc-api/paynow_payment', data=dict(good, method='paynow_return'), headers=BROWSER)
    s.same('官方背景通知（帶 method）回 1', (200, '1'), (code, text))


def redirect_fail(s):
    o = s.tool('order', method='paynow-credit')
    key = s.redirect_fields(o)[0]['OrderNo']
    code, head, _ = s.call('/wc-api/paynow_payment', data=legacy(o, key, 1250, 'F', ErrDesc=urllib.parse.quote('餘額不足')), headers=BROWSER)
    s.same('失敗回到選付款方式', (303, True), (code, 'pay_for_order=true' in head.get('location', '')))
    code, _, text = s.call(head['location'], headers=BROWSER)
    s.same('看得到原因', (200, True), (code, '餘額不足' in text))
    s.same('訂單失敗', 'failed', s.look(o)['status'])


def atm(s):
    o = s.tool('order', method='paynow-virtual-account')
    key = s.redirect_fields(o)[0]['OrderNo']
    post = legacy(o, key, 1250, 'F', False, PayType='03', ATMNo='96100000000001', BankCode='007', DueDate='2099/12/31', NewDate='2026/12/24')
    code, head, _ = s.call('/wc-api/paynow_payment', data=post, headers=BROWSER)
    s.same('取號到感謝頁', (303, True), (code, 'order-received' in head.get('location', '')))
    s.same('感謝頁有帳號', True, '96100000000001' in s.call(head['location'], headers=BROWSER)[2])
    good = legacy(o, key, 1250, 'S', PayType='03')
    code, _, text = s.call('/wc-api/paynow_payment_offline', data=good, headers={'User-Agent': 'x', 'Accept': ''})
    s.same('繳費通知（沒有 method）回 1', (200, '1'), (code, text))
    s.same('入帳', 'processing', s.look(o)['status'])


def barcode(s):
    o = s.tool('order', method='paynow-barcode')
    good = legacy(o, s.redirect_fields(o)[0]['OrderNo'], 1250, 'S', PayType='10')
    del good['Note1'], good['BuysafeNo']
    code, _, text = s.call('/wc-api/paynow_payment_offline', data=dict(good, BuySafeNo='8000001112240000077'), headers={'User-Agent': 'x', 'Accept': ''})
    info = s.look(o)
    s.same('沒有 Note1 的條碼通知', (200, '1', 'processing', '8000001112240000077'), (code, text, info['status'], info['txn']))


def apple(s):
    path = '/.well-known/apple-developer-merchantid-domain-association.txt'
    code, _, text = s.call(path)
    s.same('Apple 網域驗證檔', (200, 'APPLE-DOMAIN-FILE-TEST'), (code, text.strip()))
    s.same('沒設定時照舊', False, 'APPLE-DOMAIN-FILE-TEST' in s.call(path, cookie=False)[2])


def two_tabs(s):
    # 兩個分頁同時按付款：只能有一個送出
    o = s.tool('order', method='ys_paynow_credit')
    keys = [x.get('attempt') for x in at_once([(s.ajax, 'prepare', o)] * 2)]
    res = at_once([(lambda k=k: s.ajax('check', o, attempt=k),) for k in keys])
    s.same('只放行一個', 1, sum(1 for x in res if x.get('ok')))


def choose_wait(s):
    # 前一次付款還沒有結果時，付款連結頁先請顧客等
    o = s.tool('order', method='ys_paynow_credit')
    page = s.call(o['choose'], headers=BROWSER)[2]
    s.same('平常可以選付款方式', True, 'payment_method_ys_paynow_credit' in page)
    nonce = re.search(r'name="woocommerce-pay-nonce" value="([^"]+)"', page).group(1)
    r = s.ajax('prepare', o)
    s.ajax('check', o, attempt=r['attempt'])
    s.tool('intent', id=r['secret'][:-7], change=DOING)
    page = s.call(o['choose'], headers=BROWSER)[2]
    s.same('等待中不能選', (True, False, True), ('還在確認結果' in page, 'payment_method_ys_paynow_credit' in page, 'ys_paynow_again=1' in page))
    form = {'woocommerce_pay': '1', 'payment_method': 'paynow-credit', 'woocommerce-pay-nonce': nonce}
    code, head, _ = s.call(o['choose'], data=form, headers=dict(BROWSER, Origin=BASE, Referer=o['choose']))
    s.same('用之前打開的頁面送出也擋下', (303, True, 'ys_paynow_credit'), (code, 'pay_for_order' in head.get('location', ''), s.look(o)['method']))
    link = html.unescape(re.search(r'href="([^"]*ys_paynow_again=1[^"]*)"', page).group(1))
    code, head, _ = s.call(link, headers=BROWSER)
    s.same('說沒有完成', (303, False), (code, 'ys_paynow_again' in head.get('location', 'ys_paynow_again')))
    page = s.call(o['choose'], headers=BROWSER)[2]
    s.same('可以重新選', (True, False), ('payment_method_ys_paynow_credit' in page, '還在確認結果' in page))
    s.tool('intent', id=r['secret'][:-7], change='"success"')
    form = {'woocommerce_pay': '1', 'payment_method': 'paynow-credit', 'woocommerce-pay-nonce': nonce}
    code, head, _ = s.call(o['choose'], data=form, headers=dict(BROWSER, Origin=BASE, Referer=o['choose']))
    s.same('其實前一次付成了：到感謝頁', (303, True, 'processing'), (code, 'order-received' in head.get('location', ''), s.look(o)['status']))


def member(s):
    user = s.tool('user')
    o = s.tool('order', method='ys_paynow_credit', user=user['id'])
    s.same('會員訂單沒登入：付款連結頁請先登入', (True, False), (lambda t: ('name="password"' in t, 'payment_method_ys_paynow_credit' in t))(s.call(o['choose'], headers=BROWSER)[2]))
    s.same('結帳後的付款頁可以付', (200, True), (lambda r: (r[0], 'class="ys-paynow-pay"' in r[2]))(s.call(o['pay'], headers=BROWSER)))
    o = s.tool('order', method='ys_paynow_credit_subscription', user=user['id'])
    code, head, _ = s.call(o['pay'], headers=BROWSER)
    s.same('定期扣款沒登入：先到可以登入的頁面', (303, True), (code, 'pay_for_order' in head.get('location', '')))
    s.tool('login', user=user['login'])
    s.same('登入後可以付', (200, True), (lambda r: (r[0], 'class="ys-paynow-pay"' in r[2]))(s.call(o['pay'], headers=BROWSER)))
    s.same('會帶出卡片的付款資料', True, s.ajax('prepare', o).get('ok'))


def restore(s):
    # 區塊結帳存草稿時，把付款方式蓋回前一個選擇
    o = s.tool('order', method='ys_paynow_credit', via='store-api')

    def open_page(method, at):
        page = s.call(f'{o["pay"]}&ys_paynow_method={method}.{at}', headers=BROWSER)[2]
        shown = 'onsite' if 'class="ys-paynow-pay"' in page else 'redirect' if 'service/etopm.aspx' in page else ''
        return shown, s.look(o)['method']

    s.tool('method', id=o['id'], to='bacs')
    s.same('不認得的方式不改', ('', 'bacs'), open_page('cod', 1))
    s.same('改回顧客選的站內付', ('onsite', 'ys_paynow_credit'), open_page('ys_paynow_credit', 1))
    s.tool('method', id=o['id'], to='bacs')
    s.same('改回顧客選的跳轉付款', ('redirect', 'paynow-credit'), open_page('paynow-credit', 1))
    opened = s.look(o)['attempts'][-1]['created']
    s.tool('method', id=o['id'], to='bacs')
    s.same('付款頁打開過，顧客又改選別的，再按上一頁回來：不改', ('', 'bacs'), open_page('paynow-credit', opened))
    s.same('之後重新結帳一次：照這一次選的', ('redirect', 'paynow-credit'), open_page('paynow-credit', opened + 1))


def refund_broken(s):
    # PayNow 退款之後別的外掛出錯，WooCommerce 刪掉剛登記的退款：不能再退一次
    o = s.tool('order', method='ys_paynow_credit')
    r = s.ajax('prepare', o)
    s.ajax('check', o, attempt=r['attempt'])
    s.tool('intent', id=r['secret'][:-7], change='"success"')
    s.ajax('confirm', o, attempt=r['attempt'])
    s.same('正常退款', (True, [True]), (s.tool('refund', id=o['id'], amount=100)['done'], [x['booked'] for x in s.look(o)['refunds']]))
    s.same('別的外掛出錯', '測試：別的外掛出錯', s.tool('refund', id=o['id'], amount=500, broken=1)['done'])
    s.same('請求結束時改回還沒登記', [('done', True), ('done', False)], [(x['state'], x['booked']) for x in s.look(o)['refunds']])
    s.same('再退一次先擋下', (True, 2), ('還沒有確定結果' in s.tool('refund', id=o['id'], amount=500)['done'], len(s.look(o)['refunds'])))


TESTS = [onsite, back, redirect_ok, redirect_fail, atm, barcode, apple, two_tabs, choose_wait, member, restore, refund_broken]


def run(test):
    shop = Shop(test.__name__)
    try:
        test(shop)
    except Exception as e:
        shop.lines.append(f'✗ 中斷 {type(e).__name__} {str(e)[:200]}')
    return shop


chosen = [t for t in TESTS if len(sys.argv) < 2 or t.__name__ in sys.argv[1:]]
with concurrent.futures.ThreadPoolExecutor(4) as pool:
    shops = list(pool.map(run, chosen))
for test, shop in zip(chosen, shops):
    print('✗' if shop.lines else '✓', test.__name__, *([''] + shop.lines), sep='\n' if shop.lines else ' ')
print('網頁測試：%d 通過，%d 失敗；403：%s' % (sum(x.passed for x in shops), sum(len(x.lines) for x in shops), blocked or '無'))
