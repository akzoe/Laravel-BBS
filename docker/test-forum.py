import concurrent.futures
import html
import http.cookiejar
import json
import re
import secrets
import subprocess
import sys
import threading
import urllib.error
import urllib.parse
import urllib.request


def check(ok, step):
    if not ok:
        raise RuntimeError(step)


def field(page, name):
    match = re.search(r'name="' + name + r'"[^>]*?value="([^"]*)"', page)
    check(match, 'Missing form field ' + name)
    return html.unescape(match[1])


def thread_path(base, thread_id, page=1, previous_page=1):
    return f'{base}thread-{thread_id}-{page}-{previous_page}.html'


def posted_thread_id(base, path):
    match = re.fullmatch(re.escape(base) + r'thread-([1-9][0-9]*)-1-1\.html', path)
    check(match, 'Post submission returned an unexpected path: ' + path)
    return int(match[1])


def stylesheet_hrefs(page):
    hrefs = []
    for tag in re.findall(r'<link\b[^>]*>', page):
        if 'rel="stylesheet"' not in tag:
            continue
        match = re.search(r'href="([^"]+)"', tag)
        check(match, 'Stylesheet link without href: ' + tag)
        hrefs.append(match[1])
    return hrefs


class Browser:
    def __init__(self, port):
        self.origin = 'http://127.0.0.1:' + str(int(port))
        self.client = urllib.request.build_opener(urllib.request.ProxyHandler({}),
                                                   urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def get(self, path, form=None, expected=(200,), token=None, *, binary=False):
        data, headers = None, {}
        if token is not None:
            data = json.dumps(form).encode()
            headers = {'Content-Type': 'application/json', 'X-CSRF-Token': token}
        elif form is not None:
            data = urllib.parse.urlencode(form).encode()
        try:
            response = self.client.open(urllib.request.Request(self.origin + path, data, headers), timeout=25)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            check(response.code in expected, f'{path} returned {response.code}')
            self.path = response.url[len(self.origin):]
            body = response.read()
            return body if binary else body.decode()

    def submit(self, path, **values):
        return self.get(path, dict(values, csrf_token=field(self.get(path), 'csrf_token')))


def check_support_tabs(web_port, admin, site):
    class PauseRedirect(urllib.request.HTTPRedirectHandler):
        handler_order = urllib.request.HTTPRedirectHandler.handler_order - 1

        def http_error_303(self, req, fp, code, msg, headers):
            self.location = headers['Location']
            return fp

    guest = Browser(web_port)
    redirects = PauseRedirect()
    guest.client.add_handler(redirects)
    path = f'/{site}/support.html'
    form = dict(action='create', topic='refund', contact='trial@example.org',
                csrf_token=field(guest.get(path), 'csrf_token'))
    tabs = {}
    for order in ('0', ''):
        guest.get(path, dict(form, order_id=order, description='查订单'), (303,))
        check(re.fullmatch(re.escape(path) + r'\?submitted=[a-f0-9]{32}', redirects.location),
              'Expected an opaque confirmation key')
        tabs[order] = redirects.location
    check(len(set(tabs.values())) == 2, 'Confirmation collision')
    repeat = guest.get(path, dict(form, order_id=' 0 ', description=' 查订单 ', contact=' trial@example.org '))
    check('刚刚已提交过相同申请' in repeat, 'Interleaved padded duplicate')
    check('<code>' not in guest.get(path + '?submitted[]=1'), 'Malformed confirmation')
    for order, location in tabs.items():
        receipt = re.search(r'<code>([A-F0-9]{16}-[a-f0-9]{32})</code>', guest.get(location))
        check(receipt and '<code>' not in guest.get(location), 'Confirmation must display exactly once')
        number = receipt[1][:16]
        detail = admin.get(f'/support.php?site={site}&ticket={number}')
        check('申请人填写的订单号 ' + (order or '未提供') + '</p>' in detail, 'Receipt or order label mismatch')
        check(number in guest.submit(path, action='lookup', receipt=receipt[1]), 'Receipt lookup after refresh')
    print('PASS', site, 'two pending confirmations, normalized replay, zero and absent order IDs')


def purchase(api, buyer, site, gift, context, container):
    checkout = '/' + site + '/local-checkout.html'
    registration = '/' + site + '/register.html'
    price = '2.30' if site == 'zhongkao' else '19.99'
    settings = api('getSite', site)['settings']

    def quote(amount, enabled):
        api('updateSiteSettings', site, dict(name=settings['site_name'], invite_code_price=amount, sales_enabled=enabled))

    quote('2.01', True)
    old = buyer.get(checkout)
    quote(price, True)
    changed = buyer.get(checkout, dict(action='create', price=field(old, 'price'),
                                        csrf_token=field(old, 'csrf_token')), (409,))
    check('未创建订单' in changed, site + ' stale quote')
    ids = []
    for _ in range(2):
        check(field(buyer.get(checkout), 'price') == price, site + ' current quote')
        page = buyer.submit(checkout, action='create', price=price)
        check('¥' + price in page and '等待模拟付款' in page, site + ' order confirmation')
        check(urllib.parse.urlsplit(buyer.path).path == checkout, site + ' order redirect')
        ids.append(urllib.parse.parse_qs(urllib.parse.urlsplit(buyer.path).query)['order_id'][0])
    quote(price, False)
    check(len(set(ids)) == 2 and '本站暂停售码' in buyer.get(checkout), site + ' stop sales')
    for order in ids:
        command = ['docker', '--context', context, 'exec']
        if site == 'zhongkao':
            command.extend([container, 'sh', '-ec', 'export DB_PASS="$(cat /keys/db-pass)"; exec php local-checkout.php "$@"', 'sh'])
        else:
            command.extend(['-e', 'FORUM_LOCAL_SITE=' + site, container, 'php', '-d',
                            'auto_prepend_file=/opt/forum-site-pool/web.php', 'local-checkout.php'])
        for result in ('unknown', 'paid', 'paid'):
            subprocess.run([*command, order, result], stdout=subprocess.DEVNULL, check=True, timeout=15)
            if result == 'unknown':
                check('付款待确认' in buyer.get(checkout), site + ' pending verification')
        check(api('getOrder', site, order_id=order)['order']['amount'] == price, site + ' recorded price')
    check(buyer.get(checkout).count('模拟付款已确认') == 2, site + ' prior orders')
    codes = re.findall(r'<option value="([A-F0-9]{32})"', buyer.get(registration))
    check(len(set(codes)) == 2, site + ' purchased codes')
    invalid = buyer.submit(registration, register=1, username='', invite_code=gift)
    check(field(invalid, 'invite_code') == gift, site + ' manual invite lost')
    print('PASS', site, 'stale quote, two simulated orders, stop sales, unknown, replay, manual gift')
    return codes


def run(web_port, platform_port, context, container, project):
    check(context in ('colima', 'colima-wfwf', 'desktop-linux', 'default') and re.fullmatch(r'[a-f0-9]{64}', container),
          'Expected isolated web container')
    admin = Browser(platform_port)
    password = sys.stdin.readline().rstrip('\r\n')
    check(password, 'Missing isolated platform login')
    admin.get('/', dict(action='login', password=password, csrf=field(admin.get('/'), 'csrf')))
    csrf = json.loads(admin.get('/?api=getSession'))['csrf']

    def api(op, site='', body=None, **params):
        path = '/?' + urllib.parse.urlencode(dict(api=op, site=site, **params))
        return json.loads(admin.get(path, body, (200, 201), csrf if body is not None else None))

    check(any(t['title'] == 'API-TEST-THREAD' for t in api('listThreads', 'zhongkao', search='API-TEST-THREAD')['threads']),
          'Expected a disposable platform with API fixtures')
    web = Browser(web_port)
    check('/sheying/register.html' in web.get('/sheying/'), 'Photography site initialization')
    legacy = Browser(web_port)
    legacy.submit('/zhongkao/login.php', username='api_reader', password='reader-' + project,
                  login='1', redirect='/zhongkao/user.php')
    check(legacy.path in ('/zhongkao/user.php', '/zhongkao/space-profile-1.html')
          and 'api_reader' in legacy.get(legacy.path), 'Legacy member login')
    for listing in ('', 'forum-latest-1.html', 'forum-hot-1.html'):
        check('class="forum-identity"' in legacy.get('/zhongkao/' + listing), 'Signed-in header on ' + listing)
    legacy.get('/zhongkao/logout.html')
    check(legacy.path == '/zhongkao/' and 'class="forum-identity"' not in legacy.get('/zhongkao/'), 'Logout return')
    legacy.get('/zhongkao/space-profile-1.html')
    check(urllib.parse.urlsplit(legacy.path).path == '/zhongkao/login.html', 'Logout cleared member session')
    print('PASS legacy member login and HTML logout')
    nonce = secrets.token_hex(4)
    dynamic = 'trial-' + nonce
    web.get('/' + dynamic + '/register.html', expected=(404,))
    api('createSite', body=dict(site=dynamic))
    check(api('getSite', dynamic)['settings']['sales_enabled'] is False, 'New site on sale')
    api('createCategory', dynamic, dict(name='试用栏目', slug='trial-room'))
    people = [Browser(web_port) for i in range(4)]
    pwd = 'Trial-' + secrets.token_hex(10)
    names = ['trial' + str(i) + nonce for i in range(4)]
    for site in ['zhongkao', dynamic]:
        base = '/' + site + '/'
        category = next(c for c in api('listCategories', site)['categories'] if int(c['is_active']))
        codes = api('generateInviteCodes', site, dict(count=4))['codes']
        destination = thread_path(base, 101, 2) if site == 'zhongkao' else base
        path = base + 'register.html?callback=' + urllib.parse.quote(destination, safe='')

        def register(i, code, barrier):
            browser = people[i]
            token = field(browser.get(path), 'csrf_token')
            barrier.wait(timeout=20)
            response = browser.get(path, dict(username=names[i], password=pwd, confirm_password=pwd,
                                              invite_code=code, register='1', csrf_token=token))
            return '注册成功' in response

        def race(indices, tickets):
            barrier = threading.Barrier(2)
            with concurrent.futures.ThreadPoolExecutor(2) as pool:
                results = [pool.submit(register, i, ticket, barrier) for i, ticket in zip(indices, tickets)]
                return sum(job.result() for job in results)

        check(race([2, 3], [codes[2]] * 2) == 1, site + ' single-use race')
        paid_codes = purchase(api, people[0], site, codes[3], context, container)
        check(race([0, 1], paid_codes) == 2, site + ' distinct invite race')
        check(people[0].get(base + 'local-checkout.html').count('邀请码已使用') == 2, site + ' transferred invite')
        if site == dynamic:
            totals = api('getBusinessStats', site, period='total')['stats']
            check(totals['paid_orders'] == 2 and totals['net_revenue'] == 39.98 and totals['paying_users'] is None
                  and totals['period_used_codes'] == totals['period_identified_users'] == 3
                  and totals['period_free_codes_used'] == 1, 'Payments, gift and transferred code attribution')
            print('PASS two purchases, three recipients, one free gift, no inferred payer count')
        author, reader = people[:2]
        for i, browser in enumerate((author, reader)):
            login = base + 'login.html?callback=' + urllib.parse.quote(destination, safe='')
            browser.submit(login, username=names[i], password=pwd, login='1', redirect=destination)
            check(browser.path == destination, site + ' login return')
        board = str(category['id'])
        compose_link = base + 'post.html?category_id=' + board
        category_page = author.get(base + 'forum-' + board + '-1.html')
        check(compose_link in category_page, site + ' post link from board')
        check(re.search(r'<option value="' + board + r'"\s+selected', author.get(compose_link)), site + ' selected board')
        title = site + ' 体验稿 ' + nonce
        post = dict(title=title, content='这是用于审核流程的完整试用正文。', hidden_content='解锁验证' + nonce,
                    category_id=category['id'], submit_thread='1')
        author.submit(base + 'post.html', **post)
        submitted_id = posted_thread_id(base, author.path)
        check(title in author.get(base + 'space-threads-1.html'), site + ' missing pending post')
        rows = api('listThreads', site, status='reviewing', search=nonce)['threads']
        check(len(rows) == 1 and rows[0]['title'] == title, site + ' review queue')
        tid = int(rows[0]['id'])
        check(submitted_id == tid, site + ' submitted thread ID')
        thread = thread_path(base, tid)
        guest = Browser(web_port)
        guest.get(thread, expected=(404,))
        def moderate(decision):
            page = admin.get('/?' + urllib.parse.urlencode(dict(site=site, type='thread', id=tid)))
            version = field(page.split('id="review-item"', 1)[1], 'version')
            admin.get('/', dict(csrf=csrf, action='moderate', site=site, type='thread', id=tid, version=version,
                                decision=decision, reason='请补充例子' if decision == 'reject' else ''))

        moderate('reject')
        check('请补充例子' in author.get(base + 'space-threads-1.html'), 'Missing rejection reason')
        resubmit = base + 'post.html?resubmit=' + str(tid)
        revision = field(author.get(resubmit), 'review_id')
        author.submit(resubmit, review_id=revision, resubmit_id=tid, **post)
        check(api('getThread', site, id=tid)['thread']['status'] == 'reviewing', site + ' resubmission')
        moderate('approve')
        guest_page = guest.get(thread)
        check(title in guest_page, site + ' approved post')
        check(title in guest.get(base + 'thread.php?id=' + str(tid)) and guest.path == thread, site + ' legacy thread link')
        member_page = reader.get(thread)
        check(post['hidden_content'] not in member_page, site + ' premature unlock')
        bootstrap_css = base + 'assets/css/bootstrap-4.6.1/bootstrap.min.css'
        font_awesome_css = base + 'assets/font-awesome/6.0.0/css/all.min.css'
        thread_styles = [base + 'assets/css/green.css', base + 'assets/css/forum.css', base + 'assets/css/forum-views.css',
                         base + 'assets/css/trust.css']
        for kind, page in [('guest', guest_page), ('signed-in', member_page)]:
            styles = stylesheet_hrefs(page)
            check(styles and styles[0] == bootstrap_css, site + ' local Bootstrap on ' + kind + ' thread')
            external = [path for path in styles if not path.startswith(base + 'assets/')]
            check(not external, site + ' unexpected external styles on ' + kind + ' thread')
        check(stylesheet_hrefs(guest_page) == [bootstrap_css, *thread_styles], site + ' guest local thread styles')
        check(stylesheet_hrefs(member_page) == [bootstrap_css, font_awesome_css, *thread_styles],
              site + ' signed-in local thread styles')
        check(member_page.count('/font-awesome/') == 1, site + ' signed-in thread stylesheet')
        reader.submit(thread, reply='1', content='这是一条真实流程中的测试回复。')
        unlocked = reader.get(thread)
        check(post['hidden_content'] in unlocked, site + ' reply unlock')
        check(stylesheet_hrefs(unlocked) == [bootstrap_css, font_awesome_css, *thread_styles],
              site + ' unlocked local thread styles')
        check(unlocked.count('/font-awesome/') == 1 and 'fa-unlock' in unlocked, site + ' unlocked thread icon')
        check('/assets/img/locked.gif' in guest_page and '/font-awesome/' not in guest_page
              and not re.search(r'class="[^"]*\bfa-', guest_page), site + ' guest thread without Font Awesome')
        member_styles = [base + 'assets/css/green.css', base + 'assets/css/forum.css',
                         base + 'assets/css/member-views.css', base + 'assets/css/trust.css']
        check(stylesheet_hrefs(guest.get(base + 'login.html')) == [bootstrap_css, font_awesome_css, *member_styles],
              site + ' local login styles')
        check(stylesheet_hrefs(guest.get(base + 'register.html')) == [bootstrap_css, font_awesome_css, *member_styles],
              site + ' local register styles')
        check(stylesheet_hrefs(author.get(base + 'post.html')) == [
            bootstrap_css, font_awesome_css, base + 'assets/css/toastui-editor.min.css',
            base + 'assets/css/green.css', base + 'assets/css/forum.css', base + 'assets/css/member-views.css',
            base + 'user/common/styles.css?v=2', base + 'assets/css/trust.css',
        ], site + ' local post styles')
        error_page = guest.get(thread_path(base, 999999999), expected=(404,))
        error_styles = stylesheet_hrefs(error_page)
        check(error_styles and error_styles[0] == font_awesome_css and all(path.startswith(base + 'assets/') for path in error_styles),
              site + ' local error styles')
        print('PASS', site, 'guest and signed-in thread stylesheets')
        results = reader.get(base + 'search.html?q=' + nonce)
        check(title in results and (site == 'zhongkao' or 'zhongkao 体验稿' not in results), site + ' search scope')
        check(f'href="{thread}"' in results, site + ' search result link')
        if site == dynamic:
            for n in range(20):
                reader.submit(thread, reply='1', content=f'回复分页回归验证记录第 {n + 2} 条。')
            second = thread_path(base, tid, 2)
            first_page = reader.get(thread)
            check(f'href="{second}"' in first_page and '全部回复 (21)' in first_page, 'Reply page 2 link and total')
            second_page = reader.get(second)
            check('全部回复 (21)' in second_page and '回复分页回归验证记录第 21 条' in second_page, 'Reply page 2')
            history = reader.get(base + 'space-replies-1.html')
            check(f'href="{base}space-replies-2.html"' in history, 'Reply history page 2 link')
            check('测试回复' in reader.get(base + 'space-replies-2.html'), 'Reply history')
            reply_id = int(re.search(r'id="reply-(\d+)"', second_page)[1])
            api('deleteReply', site, dict(id=reply_id))
            check('全部回复 (20)' in reader.get(thread), 'Deleted reply count')
        for endpoint in ('redirect.php', 'redirect.html', 'payment_return.php', 'payment-return.html', 'payment_notify.php'):
            guest.get(base + endpoint, expected=(403,))
        check_support_tabs(web_port, admin, site)
        support = base + 'support.html'
        receipt_page = guest.submit(support, action='create', topic='account', contact='trial@example.org',
                                    description='试用用户需要协助查询账号状态。')
        receipt = re.search(r'<code>([^<]+)</code>', receipt_page)
        check(receipt and '已受理' in guest.submit(support, action='lookup', receipt=receipt[1]), site + ' guest ticket')
        check('../support.html' in guest.get(base + 'legal/payment_refund_rules.html'), site + ' support instructions')
        for path in ('', 'login.html', 'register.html', 'support.html', 'local-checkout.html'):
            page = guest.get(base + path)
            for name in ('privacy_policy', 'terms_of_service', 'cookie_policy', 'copyright', 'contact', 'about'):
                check(f'href="{base}legal/{name}.html"' in page, site + ' trust link ' + path + ' ' + name)
        home = guest.get(base)
        check('开始练习' not in home, site + ' unseeded exercise')
        for kind, listing in [('home', home), ('category', category_page), ('search', results)]:
            styles = re.findall(r'<link rel="stylesheet" href="([^"]+)"', listing)
            check(styles and styles[0] == base + 'assets/css/bootstrap-4.6.1/bootstrap.min.css'
                  and all(path.startswith(base + 'assets/css/') for path in styles), site + ' local styles on ' + kind)
        check(f'href="{base}legal/about.html"' in author.get(base + 'user/index.php'), site + ' nested trust links')
        contact_page = guest.get(base + 'legal/contact.html')
        for topic in ('account', 'recover', 'refund', 'other'):
            link = f'../support.html?topic={topic}#create'
            check(link in contact_page, site + ' contact link ' + topic)
            check(f'value="{topic}" selected' in guest.get(support + '?topic=' + topic), site + ' support topic ' + topic)
        print('PASS', site, 'registration races, login, resubmission, moderation, unlock, search, guest support')
    passwords = {'zhongkao': pwd, dynamic: pwd}
    for changed in (dynamic, 'zhongkao'):
        new_password = 'Changed-' + secrets.token_hex(10)
        check('密码修改成功' in people[0].submit('/' + changed + '/space-settings-1.html', action='change_password',
              old_password=pwd, new_password=new_password, confirm_password=new_password), 'Password change ' + changed)
        passwords[changed] = new_password
        for site, value in passwords.items():
            browser = Browser(web_port)
            profile = '/' + site + '/space-profile-1.html'
            browser.submit('/' + site + '/login.html', username=names[0], password=value, login='1', redirect=profile)
            check(browser.path == profile and names[0] in browser.get(profile), 'Account scope ' + site)
    print('PASS independent passwords')
    for outcome, expected in [('failure', 'active'), ('success', 'revoked')]:
        guest = Browser(web_port)
        order = 'API-TEST-ORDER'
        page = guest.submit('/zhongkao/support.html', action='create', topic='refund', contact='trial@example.org',
                            description='重复付款，请核对原订单并处理退款。', order_id=order)
        ticket = re.search(r'<code>([^<]+)</code>', page)[1][:16]
        path = '/support.php?site=zhongkao&ticket=' + ticket
        detail = admin.get(path)
        form = dict(csrf=csrf, site='zhongkao', ticket=ticket, operator_ref='qa', evidence_ref='record-' + nonce,
                    order_id=order, provider='local', amount='2.01', verified_channel='1', verified_buyer='1')
        detail = admin.get(path, dict(form, action='start', revision=field(detail, 'revision')))
        form['refund_ref'] = re.search(r'<code>(SR[A-F0-9]+)</code>', detail)[1]
        detail = admin.get(path, dict(form, action='unknown', revision=field(detail, 'revision')))
        check(api('getOrder', 'zhongkao', order_id=order)['invite']['status'] == 'refund_hold', 'Hold lost')
        admin.get(path, dict(form, action=outcome, revision=field(detail, 'revision'), result_ref=outcome + nonce))
        check(api('getOrder', 'zhongkao', order_id=order)['invite']['status'] == expected, 'Refund result')
    print('PASS simulated support refund freeze, unknown, failure, retry and success')


if __name__ == '__main__':
    if len(sys.argv) != 7 or sys.argv[1] != '--isolated' or not re.fullmatch('forum-api-[a-f0-9]{16}', sys.argv[6]):
        sys.exit('Usage: test-forum.py --isolated WEB_PORT PLATFORM_PORT CONTEXT WEB_CONTAINER PROJECT')
    run(*sys.argv[2:])
