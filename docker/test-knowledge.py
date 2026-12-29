"""HTTP acceptance for the disposable forum workflow fixtures."""
import json
import secrets
import urllib.error
import urllib.request


def call(browser, path, method='GET', data=None, token='', expected=200):
    request = urllib.request.Request(browser.origin + path, method=method,
        data=None if data is None else json.dumps(data).encode(),
        headers={'Content-Type': 'application/json', 'X-CSRF-Token': token})
    try:
        response = browser.client.open(request, timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        if response.status != expected or response.headers.get_content_type() != 'application/json':
            raise RuntimeError(f'{method} {path} expected JSON {expected}, got {response.status} {response.headers.get_content_type()}')
        return json.load(response)


def check_sales(platform, admin, guest, site, csrf, local_csrf):
    local = f'/{site}/api/v1'
    central = (platform, f'/api/v1/sites/{site}/settings', csrf)
    onsite = (admin.browser, local + '/admin/settings', local_csrf)
    legacy = '/?api=getSite&site=' + site
    price = call(platform, legacy)['settings']['invite_code_price']
    item = call(platform, central[1] + '/sales_enabled')
    for enabled, writer in [(False, central), (True, central), (False, onsite)]:
        browser, path, token = writer
        item = call(browser, path + '/sales_enabled', 'PATCH',
                    {'value': enabled, 'version': item['version']}, token)
        assert item['value'] is enabled, (site, 'PATCH sales_enabled', enabled, item['value'])
        for client, endpoint, _ in (central, onsite):
            listed = call(client, endpoint)['settings']['sales_enabled']
            detail = call(client, endpoint + '/sales_enabled')
            for source, record in [('list', listed), ('detail', detail)]:
                assert record['value'] is enabled and record == item, (endpoint, source, 'sales_enabled', enabled)
        assert call(platform, legacy)['settings']['sales_enabled'] is enabled, (site, 'getSite', enabled)
        offer = call(guest, local + '/checkout')['offer']
        expected = {'price': price, 'methods': ['local_checkout']} if enabled else {'price': None, 'methods': []}
        assert offer == expected, (site, 'checkout', expected, offer)
    print('PASS sales_enabled', site, 'off/on/off, both admins and checkout')


def exercise(platform, admin, reader, guest, base, marker):
    site = base.strip('/')
    api = '/api/v1'
    local = base + 'api/v1'
    root = api + '/sites/' + site
    csrf = call(platform, api + '/session')['csrf']
    assert site in call(platform, api + '/sites')['sites']
    assert site in call(platform, api + '/operations/listSites')['sites']
    assert '知识库管理' in platform.get('/?knowledge=1&site=' + site)
    assert 'kb-panel' in admin.page('knowledge')
    call(platform, api + '/sites/nonexistent/settings', expected=404)
    call(guest, local + '/admin/settings', expected=401)
    first = call(reader, local + '/session')
    assert first['user'] is None and call(reader, local + '/checkout')['orders'] == []
    code = call(platform, api + '/operations/generateInviteCodes?site=' + site, 'POST', {'count': 1}, csrf, 201)['codes'][0]
    credentials = {'username': 'kb' + secrets.token_hex(6), 'password': secrets.token_hex(16)}
    call(reader, local + '/register', 'POST', dict(credentials, confirm_password=credentials['password'],
        invite_code=code), first['csrf'], 201)
    login = call(reader, local + '/login', 'POST', credentials, first['csrf'])
    assert login['csrf'] != first['csrf']
    call(reader, local + '/admin/categories', expected=403)
    call(guest, local + '/threads?search=test', expected=401)
    call(guest, local + '/threads', 'POST', {}, expected=401)
    call(platform, root + '/settings', 'POST', {}, expected=403)
    call(platform, root + '/categories', 'PUT', {}, csrf, 405)
    local_csrf = call(admin.browser, local + '/admin/session')['csrf']
    settings = call(platform, root + '/settings')['settings']
    assert isinstance(settings, dict)
    for key, value in {'site_name': '摄影测试站', 'invite_code_price': '9.90', 'sales_enabled': False}.items():
        item = settings.get(key) or call(platform, root + '/settings', 'POST',
            {'key': key, 'value': value}, csrf, 201)
        path = root + '/settings/' + key
        call(platform, path, 'DELETE', {'version': item['version']}, csrf, 409)
        assert call(platform, path) == item, (site, key, 'platform read after rejected delete')
        assert call(admin.browser, local + '/admin/settings/' + key) == item, (site, key, 'admin read after rejected delete')
    check_sales(platform, admin, guest, site, csrf, local_csrf)
    key = 'site_keywords'
    path = root + '/settings/' + key
    if key in settings:
        call(platform, path, 'DELETE', {'version': settings[key]['version']}, csrf)
    item = call(platform, root + '/settings', 'POST', {'key': key, 'value': marker}, csrf, 201)
    call(platform, root + '/settings', 'POST', {'key': key, 'value': marker}, csrf, 409)
    change = {'version': item['version'], 'value': marker + '-2'}
    changed = call(admin.browser, local + '/admin/settings/' + key, 'PATCH', change, local_csrf)
    call(platform, path, 'PATCH', change, csrf, 409)
    assert call(guest, local + '/site')[key] == marker + '-2'
    assert 'name="keywords" content="' + marker + '-2"' in guest.get(base)
    call(platform, path, 'DELETE', {'version': changed['version']}, csrf)
    if key in settings:
        call(platform, root + '/settings', 'POST', {'key': key, 'value': settings[key]['value']}, csrf, 201)

    cat = root + '/categories'
    slug = 'kb-' + marker
    category = call(platform, cat, 'POST', {'slug': slug, 'name': marker, 'sort_order': -2}, csrf, 201)
    cid = category['id']
    cat_path = cat + '/' + str(cid)
    category = call(platform, cat_path, 'PATCH', {'name': '知识栏目', 'seo_title': marker, 'version': category['version']}, csrf)
    assert any(c['name'] == '知识栏目' for c in call(guest, local + '/categories')['categories'])
    assert '<title>' + marker + ' - ' in guest.get(base + f'forum-{cid}-1.html')
    spare = call(platform, cat, 'POST', {'slug': slug + '-tmp', 'name': '临时'}, csrf, 201)
    call(platform, cat + '/' + str(spare['id']), 'DELETE', {'version': spare['version']}, csrf)
    threads = root + '/threads'
    payload = {'category_id': cid, 'title': '知识内容' + marker, 'content': '公开正文示例足够十个字符。', 'hidden_content': '内部' + marker}
    call(platform, threads, 'POST', dict(payload, status='normal'), csrf, 422)
    category = call(platform, cat_path, 'PATCH', {'version': category['version'], 'is_active': False}, csrf)
    call(platform, threads, 'POST', payload, csrf, 409)
    category = call(platform, cat_path, 'PATCH', {'version': category['version'], 'is_active': True}, csrf)
    published = call(platform, threads, 'POST', payload, csrf, 201)
    tid = str(published['id'])
    path = threads + '/' + tid
    public = local + '/threads/' + tid
    assert call(guest, local + '/threads?category_id=' + str(cid))['total'] == 1
    preview = call(guest, public)
    assert preview['username'] == '平台编辑' and 'hidden_content' not in preview
    assert '平台编辑' in guest.get(base + f'thread-{tid}-1-1.html')
    assert 'hidden_content' not in call(reader, public)
    token = call(reader, local + '/session')['csrf']
    call(reader, public + '/replies', 'POST', {'content': '试读回复'}, token, 201)
    assert call(reader, public)['hidden_content'] == payload['hidden_content']
    before = call(platform, path)['view_count']
    assert call(guest, public + '/replies')['total'] == 1
    assert call(platform, path)['view_count'] == before
    update = {'title': '修改后' + marker, 'version': published['version'], 'is_locked': True}
    updated = call(admin.browser, local + '/admin/threads/' + tid, 'PATCH', update, local_csrf)
    call(platform, path, 'PATCH', update, csrf, 409)
    call(reader, public + '/replies', 'POST', {'content': '锁定后'}, token, 409)
    assert call(guest, public)['title'] == update['title']
    call(platform, cat_path, 'DELETE', {'version': category['version']}, csrf, 409)
    deleted = call(platform, path, 'DELETE', {'version': updated['version']}, csrf)
    call(guest, public, expected=404)
    call(platform, path + '/restore', 'POST', {'version': deleted['version']}, csrf)
    assert call(guest, public)['title'] == update['title']
    pending = call(reader, local + '/threads', 'POST', payload, token, 201)
    assert pending['status'] == 'reviewing'
    call(guest, local + '/threads/' + str(pending['thread_id']), expected=404)
    assert call(reader, local + '/me/threads')['total'] == 1
    assert call(reader, local + '/me/replies')['total'] == 1
    assert 'items' in call(reader, local + '/me/notices')
    call(reader, local + '/logout', 'POST', {}, token)
    call(reader, local + '/me/replies', expected=401)
    token = call(guest, local + '/session')['csrf']
    ticket = {'topic': 'other', 'contact': 'test@example.org', 'description': '隔离环境测试'}
    receipt = call(guest, local + '/support', 'POST', ticket, token, 201)
    call(guest, local + '/support', 'POST', ticket, token, 409)
    call(guest, local + '/support', 'POST', dict(ticket, description=ticket['description'] + ' '), token, 409)
    assert call(guest, local + '/support/lookup', 'POST', receipt, token)['events']
    other = 'sheying' if site == 'zhongkao' else 'zhongkao'
    assert not any(c['slug'] == slug for c in call(platform, api + '/sites/' + other + '/categories')['categories'])
    print('PASS Laravel', site, 'settings, categories, threads, session, visibility, moderation, version and isolation')


def dynamic(platform, guest, marker):
    api = '/api/v1'
    site = 'knowledge-' + marker
    csrf = call(platform, api + '/session')['csrf']
    call(platform, api + '/sites', 'POST', {'site': site}, csrf, 201)
    root = api + '/sites/' + site
    public = '/' + site + api
    category = call(platform, root + '/categories', 'POST', {'slug': 'test', 'name': '动态栏目'}, csrf, 201)
    data = {'title': '动态内容', 'content': '一次性测试知识库公开内容。', 'category_id': category['id']}
    post = call(platform, root + '/threads', 'POST', data, csrf, 201)
    assert call(guest, public + '/threads/' + str(post['id']))['title'] == data['title']
    call(guest, public + '/admin/settings', expected=404)
    print('PASS Laravel dynamic site publication and isolation')
