"""Run after check-admin-fixtures.php replies on disposable fixed sites."""
import argparse
import csv
import html
import io
import json
from pathlib import Path
import re
import runpy
import secrets
import sys
from urllib.parse import parse_qs, urlencode, urljoin, urlsplit


forum = runpy.run_path(str(Path(__file__).with_name('test-forum.py')))
Browser, check, field = (forum[key] for key in ('Browser', 'check', 'field'))
posted_thread_id, thread_path = (forum[key] for key in ('posted_thread_id', 'thread_path'))


def callback_link(page, target, destination):
    for link in re.findall(r'href="([^"]+)"', page):
        link = html.unescape(link)
        url = urlsplit(link)
        if link.startswith(target + '?') and parse_qs(url.query).get('callback') == [destination]:
            return link
    raise RuntimeError(f'{target} lost return path {destination}')


def register(browser, base, name, password, code, destination):
    start = browser.get(destination)
    path = callback_link(start, base + 'register.html', destination)
    page = browser.submit(path, register=1, username=name, password=password, confirm_password=password, invite_code=code)
    check('注册成功' in page, base + ' registration')
    login = callback_link(page, base + 'login.html', destination)
    form = browser.get(login)
    redirect = field(form, 'redirect')
    check(redirect == destination, base + ' login form lost destination')
    result = browser.get(login, dict(login=1, username=name, password=password, redirect=redirect,
                                     csrf_token=field(form, 'csrf_token')))
    check(browser.path == destination, base + ' login return')
    return result


class SiteAdmin:
    def __init__(self, browser, base):
        self.browser = browser
        self.path = base + 'admin/index.php'
        self.token = field(self.page('users'), 'csrf_token')

    def page(self, page, **params):
        return self.browser.get(self.path + '?' + urlencode(dict(page=page, **params)))

    def submit(self, action, ids=(), **params):
        fields = list(dict(action=action, csrf_token=self.token, **params).items())
        return self.browser.get(self.path, fields + [('ids[]', i) for i in ids])

    def act(self, action, success=True, **params):
        response = json.loads(self.submit(action, **params))
        check(response['success'] is success, f"{self.path} {action}: {response['message']}")
        return response


def moderation(api, admin, other, kind, ids, actor):
    pending, normal, rejected, stale = ids
    plural = 'threads' if kind == 'thread' else 'replies'

    def logs(i):
        return api('listModerationLogs', content_type=kind, content_id=i)['logs']

    def status(i):
        return api('get' + kind.title(), id=i)[kind]['status']

    check([status(i) for i in ids] == ['reviewing', 'normal', 'reviewing', 'reviewing'], kind + ' setup')
    admin.act('reject_' + kind, id=rejected, reason='请补上例子')
    check(logs(rejected)[0]['reason'] == '请补上例子', kind + ' rejection reason')
    old = admin.page(plural, status='reviewing')
    check(f"singleAction('approve_{kind}', {stale})" in html.unescape(old), kind + ' approval control')
    previous = [logs(i) for i in ids]
    other.act('delete_' + kind, id=stale)
    result = admin.act('approve_' + kind, success=False, id=stale)
    check(result['data']['count'] == 0, kind + ' stale approval')
    if kind == 'thread':
        result = admin.act('batch_approve_threads', ids=ids[:3])
        check(result['data'] == {'requested': 3, 'count': 1}, 'mixed thread count')
    else:
        admin.submit('batch_approve_replies', ids=ids[:3])
        check(parse_qs(urlsplit(admin.browser.path).query).get('message') == ['已审核通过 1 条。'], 'mixed reply count')
    check([status(i) for i in ids] == ['normal', 'normal', 'rejected', 'deleted'], kind + ' mixed approval')
    after = logs(pending)
    check(len(after) == len(previous[0]) + 1 and after[1:] == previous[0]
          and after[0]['action'] == 'approved' and int(after[0]['user_id']) == actor
          and after[0]['old_status'] == 'reviewing' and after[0]['new_status'] == 'normal', kind + ' approval log')
    check([logs(i) for i in ids[1:]] == previous[1:], kind + ' extra moderation logs')


def inconsistent_invites(api, admin):
    rows = api('listInviteCodes', status='inconsistent')['invites']
    codes = {'FLOWCHECKUSR', 'FLOWCHECKDAY'}
    check({row['code'] for row in rows} == codes, 'Platform invite filter')
    for action in ('recover', 'refund_start'):
        api('reviewOrder', dict(order_id='FLOW-CHECK', review_action=action, review_ref='R-987654',
                                verified_channel=True, verified_buyer=True), expected=(409,))
    order = api('getOrder', order_id='FLOW-CHECK')
    check(order['order']['status'] == 'paid' and order['invite']['status'] == 'inconsistent',
          'Order review changed or misreported an inconsistent invite')
    invites = api('getInviteStats')
    check(invites['by_status']['inconsistent'] == 2, 'Platform invite counts')
    dashboard = api('getDashboardStats')['stats']
    business = api('getBusinessStats', period='total')['stats']
    check(dashboard['invites_active'] == business['invites_active'] == invites['stats']['active']
          == int(admin.act('get_invite_stats')['data']['stats']['unused']), 'Active invite totals disagree')
    check(dashboard['orders_paid_total'] == business['paid_orders']
          and dashboard['revenue_total'] == business['net_revenue'], 'Dashboard refund totals')
    amounts = re.findall(r'<h3>([^<]+)</h3>', admin.page('payments'))
    check(amounts[1:3] == [f"{business['paid_orders']:,}", f"¥{business['net_revenue']:,.2f}"],
          'Site payment totals after refund')
    check(not api('exportInviteCodes', search_code='FLOWCHECK', status='active')['invites'], 'Platform active export')
    ids = [int(row['id']) for row in rows]
    for i in ids:
        api('deleteInviteCode', dict(id=i), expected=(409,))
        admin.act('delete_invite_code', success=False, id=i)
    check(api('batchDeleteInviteCodes', dict(ids=ids))['deleted'] == 0, 'Platform removed inconsistent invite')
    admin.submit('batch_delete_invite_codes', ids=ids)
    for i in ids:
        check(api('getInviteCode', id=i)['invite']['status'] == 'inconsistent', 'Inconsistent invite changed')
    page = admin.page('invites', status='inconsistent', page_num=99)
    csv_text = admin.submit('export_invite_codes', status='inconsistent')
    check(all(code in page and code in csv_text for code in codes) and csv_text.count('待核对') == 2,
          'Site inconsistent invite list and export')
    check('FLOWCHECK' not in admin.page('invites', status='active'), 'Invalid invite in active list')
    gifts = admin.act('generate_invite_codes', count=3)['data']['codes']
    check(len(set(gifts)) == 3, 'Unique site invites')
    gift_ids = [api('listInviteCodes', search_code=code)['invites'][0]['id'] for code in gifts]
    admin.act('delete_invite_code', id=gift_ids[0])
    admin.submit('batch_delete_invite_codes', ids=gift_ids[1:] + ids)
    for i in gift_ids:
        api('getInviteCode', expected=(404,), id=i)
    for i in ids:
        check(api('getInviteCode', id=i)['invite']['status'] == 'inconsistent', 'Mixed batch removed invalid code')
    print('PASS invite controls, filters, counts, exports and deletion protection')


def accounts(admin, uid, name, new_name):
    page = admin.page('users', search=name, page_num=999)
    check(f'<strong>{name}</strong>' in page, 'Expected test user on the last available page')
    check('>正常</span>' in page and '>未使用</span>' not in page, 'active user badge')
    check(f"singleAction('ban_user', {uid}," in html.unescape(page), 'missing ban button')
    admin.act('ban_user', id=uid)
    check(f"singleAction('unban_user', {uid})" in html.unescape(admin.page('users', search=uid)), 'ban readback')
    admin.act('unban_user', id=uid)
    check(f"singleAction('ban_user', {uid}," in html.unescape(admin.page('users', search=uid)), 'unban readback')
    admin.act('update_user', id=uid, username=new_name, status='active', role='user', credit_score=73)
    check(new_name in admin.page('users', search=uid), 'renamed user by id')
    result = admin.act('delete_user', success=False, id=uid)
    check('关联内容' in result['message'], 'author deletion needs an explanation')
    exported = admin.submit('export_data', type='users').lstrip('\ufeff')
    rows = list(csv.DictReader(io.StringIO(exported)))
    check([(r['用户名'], r['状态']) for r in rows if r['ID'] == str(uid)] == [(new_name, 'active')], 'author CSV')


def run(args):
    platform = Browser(args.platform_port)
    password = sys.stdin.readline().rstrip('\r\n')
    check(password, 'Expected isolated platform password on stdin')
    platform.get('/', dict(action='login', password=password, csrf=field(platform.get('/'), 'csrf')))
    csrf = json.loads(platform.get('/?api=getSession'))['csrf']

    def api(operation, body=None, expected=(200, 201), **params):
        path = '/?' + urlencode(dict(api=operation, site=site, **params))
        return json.loads(platform.get(path, body, expected, csrf if body is not None else None))

    site = 'zhongkao'
    marker = api('getThread', id=101)['thread']
    check(marker['title'] == 'API-TEST-THREAD' and marker['username'] == 'api_reader', 'Missing isolated fixtures')
    reply_ids = [5002, 5003, 5004, 5005]
    for i, suffix in zip(reply_ids, ['REVIEW', 'NORMAL', 'REVIEW2', 'BATCH']):
        row = api('getReply', id=i)['reply']
        check(row['content'] == 'FLOW-' + suffix and int(row['thread_id']) == 5001
              and row['status'] == ('normal' if i == 5003 else 'reviewing'), 'Need unused reply fixtures')
    nonce = secrets.token_hex(4)
    knowledge = runpy.run_path(str(Path(__file__).with_name('test-knowledge.py')))
    knowledge['dynamic'](platform, Browser(args.web_port), nonce)
    for site in ('zhongkao', 'sheying'):
        base = '/' + site + '/'
        guest = Browser(args.web_port)
        password = 'Flow-' + secrets.token_hex(10)
        codes = api('generateInviteCodes', dict(count=3))['codes']
        members = []
        for n, code in enumerate(codes):
            member = Browser(args.web_port)
            name = f'flow{n}{nonce}'
            register(member, base, name, password, code, base)
            users = api('listUsers', search=name)['users']
            check(len(users) == 1 and users[0]['username'] == name, site + ' new member')
            uid = int(users[0]['id'])
            if n < 2:
                api('updateUser', dict(id=uid, username=name, role='admin', status='active', credit_score=100))
            members.append((member, uid, name))
        admin, other = [SiteAdmin(m[0], base) for m in members[:2]]
        actor = members[0][1]
        author, uid, name = members[2]
        knowledge['exercise'](platform, admin, Browser(args.web_port), guest, base, site + nonce)
        logs_page = admin.page('logs')
        other_site = 'sheying' if site == 'zhongkao' else 'zhongkao'
        check(site + '-archive.log' in logs_page and other_site + '-archive.log' not in logs_page, site + ' log isolation')
        for log_name in ('empty', 'existing'):
            admin.act('compress_log', success=False, file=f'{site}-{log_name}.log')
        compressed = admin.act('compress_log', file=site + '-archive.log')['data']
        check(compressed['original_size'] == 180000 and 0 < compressed['compressed_size'] < 180000, 'Log compression')
        logs_page = admin.page('logs')
        check(all(f'<code>{site}-{name}</code>' in logs_page for name in ('empty.log', 'existing.log', 'existing.log.gz', 'archive.log.gz'))
              and f'<code>{site}-archive.log</code>' not in logs_page, 'Archive and original files after compression')
        page = admin.page('users')
        for asset, signature in [('css/styles.css', '--admin-primary:'), ('js/admin.js', 'function adminAjax(')]:
            path = base + 'admin/assets/' + asset
            check(path in page and signature in guest.get(path), site + ' ' + asset)
        for asset, signature in [
            ('assets/css/bootstrap-5.1.3/bootstrap.min.css', 'Bootstrap v5.1.3'),
            ('assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js', 'Bootstrap v5.1.3'),
        ]:
            path = base + asset
            check(path in page and signature in guest.get(path), site + ' admin ' + asset)
        css_path = base + 'assets/font-awesome/6.0.0/css/all.min.css'
        css = guest.get(css_path)
        check(css_path in page and 'Font Awesome Free 6.0.0' in css, site + ' admin Font Awesome stylesheet')
        font = base + 'assets/font-awesome/6.0.0/webfonts/fa-solid-900.woff2'
        sources = re.findall(r'url\(([^)]+)\)', css)
        check(any(urljoin(css_path, src.strip(" \t\"'")) == font for src in sources)
              and guest.get(font, binary=True).startswith(b'wOF2'),
              site + ' admin Font Awesome font')
        check('/admin/assets/bootstrap-' not in page and 's1.pstatp.com' not in page
              and 'cdnjs.cloudflare.com' not in page, site + ' admin nested asset paths or external CDN')
        chart = base + 'assets/js/chart.js-3.7.1/chart.min.js'
        dashboard = admin.page('dashboard')
        check(chart in dashboard and 'Chart.js v3.7.1' in guest.get(chart), site + ' admin chart')
        stats = admin.page('content_stats')
        check(chart in stats and '/admin/assets/chart.js-' not in stats and 's1.pstatp.com' not in stats,
              site + ' admin stats chart')
        if site == 'zhongkao':
            payments = admin.page('payments', status='pending', page_num=999)
            check('API-TEST-ORDER-FRESH' in payments and '>待支付</span>' in payments, 'pending payment badge')
            check('value="refund_pending"' in payments and 'value="cancelled"' in payments, 'order filters')
            inconsistent_invites(api, admin)
            moderation(api, admin, other, 'reply', reply_ids, actor)
            detail = guest.get(thread_path(base, 5001))
            check(set(re.findall(r'id="reply-(\d+)"', detail)) == {'5002', '5003'}
                  and int(api('getThread', id=5001)['thread']['reply_count']) == 2, 'mixed public replies')
            print('PASS mixed and stale reply approvals')
        slug = 'flow-' + nonce
        api('createCategory', dict(slug=slug, name='回归' + nonce))
        category = api('getCategory', slug=slug)['category']['id']
        category_path = base + f'forum-{category}-1.html'
        check('主题：0' in guest.get(category_path), site + ' initial category count')

        def dashboard_threads():
            values = re.findall(r'class="stat-value">([\d,]+)<', admin.page('dashboard'))
            return int(values[1].replace(',', ''))

        admin.act('clear_cache')
        before = dashboard_threads()
        titles = [f'{site} {nonce} 稿件{i}' for i in range(4)]
        titles[0] += ' 50%_!'
        ids = []
        stats_url = base + 'api/business_stats.php?period=total'
        pending = json.loads(admin.browser.get(stats_url))['stats']['operation_efficiency']['pending_threads']
        for title in titles:
            author.submit(base + 'post.html', submit_thread=1, title=title, category_id=category,
                          content='普通作者提交一篇完整的审核测试稿件。', hidden_content='解锁' + nonce)
            ids.append(posted_thread_id(base, author.path))
            if len(ids) == 1:
                stats = json.loads(admin.browser.get(stats_url))['stats']
                check(stats['operation_efficiency']['pending_threads'] == pending + 1, site + ' pending report')
                check(stats['revenue']['paid_orders'] == api('getBusinessStats', period='total')['stats']['paid_orders'],
                      site + ' site and platform payments')
                report = admin.browser.get(base + 'api/export_data.php', dict(type='report', period='total'), token=admin.token)
                check('paid_orders' in report and 'free_codes_used' in report, site + ' business report export')
        invalid = author.submit(thread_path(base, ids[0]), admin_action='edit_thread', title=titles[0],
                                content='短文', hidden_content='保留草稿')
        check('帖子内容至少需要10个字符' in invalid and '普通作者提交一篇完整的审核测试稿件。' in invalid,
              site + ' rejected short edit keeps original')
        admin.act('approve_thread', id=ids[1])
        moderation(api, admin, other, 'thread', ids, actor)
        edit_page = admin.browser.get(base + f'post_edit.php?id={ids[1]}')
        for asset in ('assets/js/jquery-3.5.1/jquery.slim.min.js', 'assets/js/popper.js-1.16.1/popper.min.js',
                      'assets/js/bootstrap-4.6.1/bootstrap.min.js'):
            check(base + asset in edit_page, site + ' editor ' + asset)
        check('s1.pstatp.com' not in edit_page and 'cdnjs.cloudflare.com' not in edit_page, site + ' editor external CDN')
        listing = guest.get(category_path)
        check('主题：2' in listing and all(title in listing for title in titles[:2]), site + ' category after approval')
        check(all(f'href="{thread_path(base, thread_id)}"' in listing for thread_id in ids[:2]), site + ' category thread links')
        check('刚刚' in listing or '分钟前' in listing, site + ' new thread timestamp')
        for old_path in (f'?category={category}', f'category.php?id={category}'):
            check(titles[0] in guest.get(base + old_path) and guest.path == category_path, site + ' legacy category URL')
        for tab in ('hot', 'latest'):
            check(titles[0] in guest.get(base + f'forum-{tab}-1.html'), site + ' home ' + tab)
        check(titles[0] in guest.get(base + f'forum-{category}-3.html'), site + ' category last page fallback')
        api('refreshSiteCache', {})
        check(dashboard_threads() == before + 2, site + ' platform cleared dashboard count')
        target = ids[0]
        detail = thread_path(base, target)
        form_token = field(author.get(detail), 'csrf_token')
        for desired, label in [(1, '锁帖'), (0, '解锁')]:
            listing = admin.page('threads', search=nonce)
            check(re.search(fr'data-lock-id="{target}" data-locked="{desired}">\s*{label}', listing), site + label)
            admin.act('toggle_lock', id=target, locked=desired)
            other.act('toggle_lock', success=False, id=target, locked=desired)
            check(('此帖已被锁定' in author.get(detail)) == bool(desired), site + ' lock readback')
            if desired:
                author.get(detail, dict(reply=1, content='旧页面的回复不能写入。', csrf_token=form_token))
                check(int(api('getThread', id=target)['thread']['reply_count']) == 0, site + ' locked reply')
        admin.act('toggle_lock', success=False, id=ids[2], locked=1)
        logs = api('listOperationLogs', action='toggle_lock')['logs']
        check(sum(int(row['target_id']) == target for row in logs) == 2, site + ' lock logs')
        search = author.get(base + 'search.html?q=' + nonce)
        check([title in search for title in titles] == [True, True, False, False], site + ' public search')
        check('没有找到相关帖子' in author.get(base + 'search.html?q=none' + nonce), site + ' empty search')
        literal = author.get(base + 'search.html?q=50%25_%21')
        check(titles[0] in literal and titles[1] not in literal, site + ' literal symbol match')
        for term in ('%25%25', '__'):
            check('没有找到相关帖子' in author.get(base + 'search.html?q=' + term), site + ' literal search')
        check('请输入搜索关键词' in author.get(base + 'search.html?q=+%E3%80%80'), site + ' whitespace search')
        check('输入不能为空' not in author.get(base + 'search.html?q=0'), site + ' numeric search')
        paths = [thread_path(base, i) for i in ids]
        for path in paths[2:]:
            guest.get(path, expected=(404,))
        check('请补上例子' in author.get(base + 'space-threads-1.html'), site + ' author history')
        profile = base + 'space-profile-1.html'
        author.submit(profile, action='update_profile', avatar='深蓝')
        check(re.search(r'name="avatar" value="深蓝"[^>]*\bchecked\b', author.get(profile)), site + ' avatar readback')
        accounts(admin, uid, name, 'edited' + nonce)
        admin.act('delete_thread', id=ids[1])
        admin.act('clear_cache')
        check(dashboard_threads() == before + 1, site + ' site cleared dashboard count')
        guest.get(paths[1], expected=(404,))
        trash = admin.page('threads', status='deleted', search=nonce)
        check(f"singleAction('restore_thread', {ids[1]}," in html.unescape(trash), site + ' restore control')
        admin.act('restore_thread', id=ids[1])
        check(titles[1] in guest.get(paths[1]), site + ' public after restore')
        author.submit(paths[1], reply=1, content='清空回收站时应一并清理此回复。')
        reply = int(re.search(r'id="reply-(\d+)"', guest.get(paths[1]))[1])
        admin.act('delete_thread', id=ids[1])
        check('主题：1' in guest.get(category_path), site + ' category after deletion')
        admin.act('empty_trash_threads')
        api('getThread', expected=(404,), id=ids[1])
        api('getReply', expected=(404,), id=reply)
        check(titles[0] in guest.get(paths[0]) and api('getUser', id=actor)['user']['username'] == members[0][2],
              site + ' trash affected unrelated rows')
        print('PASS', site, 'admin assets, mixed and stale thread approvals, logs, search, accounts, profile, restore, trash')
        if site != 'sheying':
            continue
        thread = paths[0]
        author.submit(base + 'post.html', submit_thread=1, title=titles[1], category_id=category,
                      content='用于比较最新回复排序的第二篇公开稿件。')
        newer = author.path
        admin.act('approve_thread', id=posted_thread_id(base, newer))
        for i in range(21):
            author.submit(thread, reply=1, content=f'分页回复记录第{i + 1}条。')
        detail_user = api('getUser', id=uid)['user']
        listed_user = api('listUsers', search='edited' + nonce)['users'][0]
        for user in (detail_user, listed_user):
            check(int(user['reply_count']) == 21 and int(user['thread_count']) == 2,
                  'user activity after trash and replies')
        from_category = thread_path(base, target, previous_page=2)
        second = thread_path(base, target, 2, previous_page=2)
        detail = guest.get(from_category)
        check(f'href="{second}"' in detail and f'href="{base}forum-{category}-2.html"' in detail,
              'Reply pagination and breadcrumb preserve the category page')
        check('分页回复记录第21条' in guest.get(second + '?page=1&id=0&external_id=unused')
              and f'/thread-{target}-2-1.html"' in guest.get(second), 'Thread URL controls ID, page and canonical link')
        last_reply = re.search(r'id="reply-(\d+)"', guest.get(second))[1]
        check('分页回复记录第21条' in guest.get(base + f'thread.php?id={target}&reply_id={last_reply}')
              and guest.path == thread + '?reply_id=' + last_reply, 'Legacy reply link keeps the target reply')
        check('分页回复记录第21条' in guest.get(base + f'thread.php?id={target}&page=2')
              and guest.path == thread_path(base, target, 2), 'Legacy reply pagination')
        reader = Browser(args.web_port)
        invite = admin.act('generate_invite_codes', count=1)['data']['codes'][0]
        duplicate = reader.submit(base + 'register.html', register=1, username=members[0][2],
                                  password=password, confirm_password=password, invite_code=invite)
        check('用户名已存在' in duplicate, 'Expected duplicate username to leave invite usable')
        landed = register(reader, base, 'reader' + nonce, password, invite, second)
        check('分页回复记录第21条' in landed and '解锁' + nonce not in landed, 'registration return to page 2')
        for source in ('detail', 'admin'):
            page = guest.get(second)
            last = re.findall(r'id="reply-(\d+)"', page)
            check(len(last) == 1 and '全部回复 (21)' in page and '全部回复 (21)' in guest.get(thread), source + ' before')
            if source == 'detail':
                form = admin.browser.get(second)
                check(f'name="reply_id" value="{last[0]}"' in form, 'detail deletion control')
                admin.browser.get(thread, dict(admin_action='delete_reply', reply_id=last[0], csrf_token=field(form, 'csrf_token')))
            else:
                admin.act('delete_reply', id=last[0])
            page = guest.get(second)
            check('全部回复 (20)' in page and len(re.findall(r'id="reply-(\d+)"', page)) == 20
                  and f'id="reply-{last[0]}"' not in page and int(api('getThread', id=ids[0])['thread']['reply_count']) == 20,
                  source + ' recount and page fallback')
            if source == 'detail':
                reader.submit(thread, reply=1, content='第二个账号补回第21条。')
                check('解锁' + nonce in reader.get(thread), 'reader unlock')
        check(int(api('getUser', id=uid)['user']['reply_count']) == 20, 'author reply count after deletion')
        check('解锁' + nonce not in reader.get(thread), 'deleted reply still unlocks content')
        reader.submit(newer, reply=1, content='这条回复应该排在最上面。')
        for _ in range(2):
            home = guest.get(base)
            check(home.index(titles[1]) < home.index(titles[0]), 'reading older thread changed sort order')
            guest.get(thread)
        print('PASS registration from page 2, detail and admin recount, unlock removal, latest replies order')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated', action='store_true', required=True)
    parser.add_argument('web_port', type=int)
    parser.add_argument('platform_port', type=int)
    run(parser.parse_args())
