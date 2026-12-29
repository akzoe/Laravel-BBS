import getpass
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import sys
import urllib.error
import urllib.parse
import urllib.request


def check_statuses(rows, prefix, groups):
    for status, suffixes in groups.items():
        for suffix in suffixes:
            name = prefix + suffix
            if rows.get(name, {}).get('status') != status:
                raise RuntimeError(f'Missing or invalid fixture {name} ({status})')


def run(port, password_stdin=False, preflight=False):
    base = f'http://127.0.0.1:{port}/'
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    token = ''
    ready = False
    passed = set()

    def call(query, expected, payload=None):
        if payload is not None and not ready:
            raise RuntimeError('Cannot write before fixture checks pass')
        data = None if payload is None else json.dumps(payload).encode()
        headers = {}
        if data is not None:
            headers = {'Content-Type': 'application/json', 'X-CSRF-Token': token}
        try:
            response = client.open(urllib.request.Request(base + query, data, headers), timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            if response.code != expected:
                raise RuntimeError(f'{query}: expected {expected}, got {response.code}')
            result = json.load(response)
            if 200 <= response.code < 300:
                passed.add(urllib.parse.parse_qs(query[1:])['api'][0])
            return result

    def active(value):
        return str(value) in ('1', 'True')

    def review_ref():
        return 'R-' + str(secrets.randbelow(900000000) + 100000000)

    def review(order_id, action, reference):
        return call('?api=reviewOrder&site=zhongkao', 200, {
            'order_id': order_id,
            'review_action': action,
            'review_ref': reference,
            'verified_channel': True,
            'verified_buyer': True,
        })

    def order_detail(order_id):
        return call(f'?api=getOrder&site=zhongkao&order_id={order_id}', 200)

    def require_ghost():
        ghost = next((row for row in call('?api=listUsers&site=zhongkao&search=api_ghost&per_page=10', 200)['users'] if row.get('username') == 'api_ghost'), None)
        if ghost is None:
            print('Missing fixture api_ghost. No API writes sent.', file=sys.stderr)
            raise SystemExit(3)
        return ghost

    if not preflight:
        call('?api=listSites', 401)
        call('?api=getInviteStats&site=zhongkao', 401)
    with client.open(base, timeout=30) as response:
        form_token = re.search(r'name="csrf" value="([0-9a-f]+)"', response.read().decode())[1]
    password = sys.stdin.readline().rstrip('\r\n') if password_stdin else getpass.getpass('Isolated platform password: ')
    if not password:
        raise RuntimeError('Missing isolated platform password')
    login = urllib.parse.urlencode({'action': 'login', 'csrf': form_token, 'password': password}).encode()
    with client.open(base, login, timeout=30):
        pass
    if preflight:
        require_ghost()
        return
    listed = call('?api=listSites', 200)
    session_info = call('?api=getSession', 200)
    if session_info.get('authenticated') is not True or session_info.get('csrf') != listed['csrf']:
        raise RuntimeError('Session check failed')
    if listed.get('site_errors') or sorted(listed['sites']) != ['sheying', 'zhongkao']:
        raise RuntimeError('Expected a fresh isolated platform with two fixed sites')
    if call('?api=listOrders&site=sheying', 200)['total'] != 0:
        raise RuntimeError('Photography database must start empty')

    orders = call('?api=listOrders&site=zhongkao&per_page=5', 200)
    if orders['site'] != 'zhongkao' or orders['total'] < 1 or not orders['orders']:
        raise RuntimeError('Order list failed')
    all_orders = call('?api=listAllOrders', 200)
    order_id = os.environ.get('ADMIN_API_TEST_ORDER_ID', 'API-TEST-ORDER')
    success_order = os.environ.get('ADMIN_API_TEST_SUCCESS_ORDER_ID', order_id + '-SUCCESS')
    recover_order = os.environ.get('ADMIN_API_TEST_RECOVER_ORDER_ID', order_id + '-RECOVER')
    if all_orders.get('partial') or not any(row.get('site') == 'zhongkao' and row.get('order_id') == order_id for row in all_orders['orders']):
        raise RuntimeError('All-site order list missed fixture order')
    call(f'?api=getOrder&site=sheying&order_id={order_id}', 404)

    threads = call('?api=listThreads&site=zhongkao&search=API-TEST-THREAD&per_page=10', 200)
    thread = next((row for row in threads['threads'] if row.get('title') == 'API-TEST-THREAD'), None)
    if thread is None or threads['site'] != 'zhongkao' or threads['total'] < 1:
        raise RuntimeError('Thread list failed')
    thread_detail = call(f"?api=getThread&site=zhongkao&id={thread['id']}", 200)['thread']
    if thread_detail.get('content') != 'API-TEST thread content' or thread_detail.get('hidden_content') != 'API-TEST hidden content':
        raise RuntimeError('Thread detail failed')
    call('?api=getThread&site=zhongkao&id=0', 400)
    call(f"?api=getThread&site=sheying&id={thread['id']}", 404)

    replies = call(f"?api=listReplies&site=zhongkao&thread_id={thread['id']}&per_page=10", 200)
    reply = next((row for row in replies['replies'] if row.get('content_excerpt') == 'API-TEST reply content'), None)
    if reply is None or replies['site'] != 'zhongkao' or replies['total'] < 1:
        raise RuntimeError('Reply list failed')
    reply_detail = call(f"?api=getReply&site=zhongkao&id={reply['id']}", 200)['reply']
    if reply_detail.get('content') != 'API-TEST reply content' or reply_detail.get('thread_title') != 'API-TEST-THREAD':
        raise RuntimeError('Reply detail failed')
    call('?api=getReply&site=zhongkao&id=0', 400)
    call(f"?api=getReply&site=sheying&id={reply['id']}", 404)

    users = call('?api=listUsers&site=zhongkao&search=api_reader&per_page=10', 200)
    user = next((row for row in users['users'] if row.get('username') == 'api_reader'), None)
    if user is None or users['site'] != 'zhongkao' or users['total'] < 1 or 'password' in user:
        raise RuntimeError('User list failed')
    user_detail = call(f"?api=getUser&site=zhongkao&id={user['id']}", 200)['user']
    if user_detail.get('username') != 'api_reader' or 'password' in user_detail:
        raise RuntimeError('User detail failed')
    call('?api=getUser&site=zhongkao&id=0', 400)
    call(f"?api=getUser&site=sheying&id={user['id']}", 404)

    invites = call('?api=listInviteCodes&site=zhongkao&status=used&search_code=APIREAD&per_page=10', 200)
    invite = next((row for row in invites['invites'] if row.get('code') == 'APIREADCODE1'), None)
    if invite is None or invites['site'] != 'zhongkao' or invites['total'] < 1:
        raise RuntimeError('Invite list failed')
    invite_detail = call(f"?api=getInviteCode&site=zhongkao&id={invite['id']}", 200)['invite']
    if invite_detail.get('code') != 'APIREADCODE1' or invite_detail.get('status') != 'used':
        raise RuntimeError('Invite detail failed')
    call('?api=getInviteCode&site=zhongkao&id=0', 400)
    call(f"?api=getInviteCode&site=sheying&id={invite['id']}", 404)

    op_logs = call('?api=listOperationLogs&site=zhongkao&action=api_test_action&per_page=10', 200)
    op_log = next((row for row in op_logs['logs'] if row.get('action') == 'api_test_action' and row.get('username') == 'api_reader'), None)
    if op_log is None or op_logs['site'] != 'zhongkao' or op_logs['total'] < 1:
        raise RuntimeError('Operation log list failed')
    op_detail = call(f"?api=getOperationLog&site=zhongkao&id={op_log['id']}", 200)['log']
    if op_detail.get('target_type') != 'thread' or op_detail.get('username') != 'api_reader':
        raise RuntimeError('Operation log detail failed')
    call('?api=getOperationLog&site=zhongkao&id=0', 400)
    call(f"?api=getOperationLog&site=sheying&id={op_log['id']}", 404)
    call('?api=listOperationLogs&site=zhongkao&action=BAD', 400)

    mod_logs = call(f'?api=listModerationLogs&site=zhongkao&content_type=thread&content_id={thread["id"]}&per_page=10', 200)
    mod_log = next((row for row in mod_logs['logs'] if row.get('action') == 'approved' and row.get('content_id') == thread['id']), None)
    if mod_log is None or mod_logs['site'] != 'zhongkao' or mod_logs['total'] < 1:
        raise RuntimeError('Moderation log list failed')
    mod_detail = call(f"?api=getModerationLog&site=zhongkao&id={mod_log['id']}", 200)['log']
    if mod_detail.get('content_type') != 'thread' or mod_detail.get('new_status') != 'normal':
        raise RuntimeError('Moderation log detail failed')
    call('?api=getModerationLog&site=zhongkao&id=0', 400)
    call(f"?api=getModerationLog&site=sheying&id={mod_log['id']}", 404)
    call('?api=listModerationLogs&site=zhongkao&content_type=BAD', 400)

    write_threads = call('?api=listThreads&site=zhongkao&search=API-TEST-WRITE&per_page=50', 200)['threads']
    write_trashed = call('?api=listThreads&site=zhongkao&search=API-TEST-WRITE&status=deleted&per_page=50', 200)['threads']
    write_by_title = {row['title']: row for row in write_threads + write_trashed}
    check_statuses(write_by_title, 'API-TEST-WRITE-', {
        'reviewing': ('REVIEW', 'REVIEW2', 'BATCH1'), 'normal': ('NORMAL', 'BATCHDEL'),
        'deleted': ('TRASH1', 'TRASH2'),
    })
    review_id = write_by_title['API-TEST-WRITE-REVIEW']['id']
    review2_id = write_by_title['API-TEST-WRITE-REVIEW2']['id']
    normal_id = write_by_title['API-TEST-WRITE-NORMAL']['id']
    batch1_id = write_by_title['API-TEST-WRITE-BATCH1']['id']
    batchdel_id = write_by_title['API-TEST-WRITE-BATCHDEL']['id']
    trash1_id = write_by_title['API-TEST-WRITE-TRASH1']['id']
    trash2_id = write_by_title['API-TEST-WRITE-TRASH2']['id']
    trash_replies = call(f'?api=listReplies&site=zhongkao&thread_id={trash1_id}&per_page=10', 200)
    if len(trash_replies['replies']) != 1:
        raise RuntimeError('Trash reply fixture not found')
    trash_reply_id = trash_replies['replies'][0]['id']

    call(f'?api=getThread&site=sheying&id={review_id}', 404)
    call(f'?api=getThread&site=sheying&id={trash1_id}', 404)
    categories = call('?api=listCategories&site=zhongkao', 200)['categories']
    active_category = next((row for row in categories if active(row['is_active'])), None)
    if active_category is None:
        raise RuntimeError('No active category for create thread')

    reply_rows = call('?api=listReplies&site=zhongkao&search=API-TEST-WRITE-REPLY&per_page=50', 200)['replies']
    reply_trashed = call('?api=listReplies&site=zhongkao&search=API-TEST-WRITE-REPLY&status=deleted&per_page=50', 200)['replies']
    reply_by_content = {row['content_excerpt']: row for row in reply_rows + reply_trashed}
    check_statuses(reply_by_content, 'API-TEST-WRITE-REPLY-', {
        'reviewing': ('REVIEW', 'REVIEW2', 'BATCH'), 'normal': ('NORMAL',), 'deleted': ('TRASH1', 'TRASH2'),
    })
    if any(row['thread_id'] != thread['id'] for row in reply_by_content.values()):
        raise RuntimeError('Wrong parent thread for test replies')
    rr = reply_by_content['API-TEST-WRITE-REPLY-REVIEW']['id']
    rr2 = reply_by_content['API-TEST-WRITE-REPLY-REVIEW2']['id']
    rb = reply_by_content['API-TEST-WRITE-REPLY-BATCH']['id']
    rn = reply_by_content['API-TEST-WRITE-REPLY-NORMAL']['id']
    rt1 = reply_by_content['API-TEST-WRITE-REPLY-TRASH1']['id']
    rt2 = reply_by_content['API-TEST-WRITE-REPLY-TRASH2']['id']

    ghost_row = require_ghost()
    ghost_id = ghost_row['id']
    actor_row = next((row for row in call('?api=listUsers&site=zhongkao&search=__platform_admin_actor__&per_page=10', 200)['users'] if row.get('username') == '__platform_admin_actor__'), None)
    if actor_row is None:
        raise RuntimeError('platform actor fixture not found')
    actor_id = actor_row['id']
    reader_id = user['id']

    fixture_invites = call('?api=exportInviteCodes&site=zhongkao&search_code=API-TEST', 200)
    invite_by_code = {row['code']: row for row in fixture_invites['invites']}
    for needed in ('API-TEST-CODE-FREE', 'API-TEST-CODE-1', 'API-TEST-CODE-LINKED'):
        if needed not in invite_by_code:
            raise RuntimeError('Export invite fixtures not found')
    free_id = invite_by_code['API-TEST-CODE-FREE']['id']
    order_linked_id = invite_by_code['API-TEST-CODE-1']['id']
    used_invite = next((row for row in call('?api=exportInviteCodes&site=zhongkao&search_code=APIREAD', 200)['invites'] if row['code'] == 'APIREADCODE1'), None)
    if used_invite is None:
        raise RuntimeError('Used invite fixture not found')

    if (user['status'], user['role'], ghost_row['status'], ghost_row['role']) != ('active', 'user', 'active', 'user'):
        raise RuntimeError('Expected active reader and ghost accounts')
    if (actor_row['status'], actor_row['role'], actor_row['credit_score']) != ('banned', 'user', 0):
        raise RuntimeError('Invalid platform actor')
    if used_invite['used_by'] != 'api_reader' or thread['user_id'] != reader_id or reply['user_id'] != reader_id:
        raise RuntimeError('Reader ownership mismatch')
    if invite_by_code['API-TEST-CODE-FREE']['order_id'] is not None:
        raise RuntimeError('Free code must have no order')
    check_statuses(invite_by_code, 'API-TEST-CODE-', {
        'active': ('1', 'SUCCESS', 'RECOVER', 'FREE', 'LINKED'),
    })
    expected_orders = {
        order_id: ('paid', '1'), success_order: ('paid', 'SUCCESS'), recover_order: ('paid', 'RECOVER'),
        'API-TEST-ORDER-EXPIRED': ('pending', None), 'API-TEST-ORDER-FRESH': ('pending', None),
        'API-TEST-ORDER-LINKED': ('pending', 'LINKED'),
    }
    if len(expected_orders) != 6 or orders['total'] != len(expected_orders):
        raise RuntimeError('Expected only the six isolated orders')
    for fixture_id, (status, suffix) in expected_orders.items():
        detail = order_detail(fixture_id)
        if detail['order']['payment_type'] != 'fixture' or detail['order']['status'] != status:
            raise RuntimeError(f'Invalid fixture order {fixture_id}')
        linked = detail['invite']
        if suffix is None:
            if linked is not None:
                raise RuntimeError(f'Unexpected invite for {fixture_id}')
        elif not linked or linked['id'] != invite_by_code['API-TEST-CODE-' + suffix]['id']:
            raise RuntimeError(f'Wrong invite for {fixture_id}')

    template = call('?api=getSiteTemplate', 200)['template']
    template_categories = [{'slug': row['slug'], 'name': row['name']} for row in template['categories']]
    if not template['site_name'] or not template['invite_code_price'] or not template_categories:
        raise RuntimeError('Missing isolated site template')

    ready = True
    slug = 'api-check-' + secrets.token_hex(8)
    call('?api=createSite', 403, {'site': slug})
    token = listed['csrf']
    if call('?api=createSite', 201, {'site': slug})['site'] != slug:
        raise RuntimeError('Wrong created site')
    if 'error' not in call('?api=createSite', 409, {'site': slug}):
        raise RuntimeError('Duplicate site accepted')
    if slug not in call('?api=listSites', 200)['sites']:
        raise RuntimeError('Created site not listed')
    details = call(f'?api=getSite&site={slug}', 200)
    if details['site'] != slug or not details['settings']['site_name']:
        raise RuntimeError('Created site settings not found')
    if details['settings']['sales_enabled'] is not False:
        raise RuntimeError('New site must start with sales disabled')
    settings = call(f'?api=updateSiteSettings&site={slug}', 200, {
        'name': 'API 验收站',
        'invite_code_price': '3.50',
        'sales_enabled': False,
    })['settings']
    if settings['site_name'] != 'API 验收站' or settings['invite_code_price'] != '3.50' or settings['sales_enabled'] is not False:
        raise RuntimeError('Site settings were not updated')

    category = {'slug': 'api-cat', 'name': 'API 验收栏目'}
    call(f'?api=createCategory&site={slug}', 201, category)
    found = call(f'?api=getCategory&site={slug}&slug=api-cat', 200)['category']
    renamed = call(f'?api=updateCategory&site={slug}', 200, {'id': found['id'], 'name': 'API 验收栏目改'})['category']
    if renamed['name'] != 'API 验收栏目改' or not active(renamed['is_active']):
        raise RuntimeError('Category rename failed')
    disabled = call(f'?api=updateCategory&site={slug}', 200, {'id': found['id'], 'name': 'API 验收栏目改', 'is_active': False})['category']
    if disabled['name'] != 'API 验收栏目改' or active(disabled['is_active']):
        raise RuntimeError('Category status update failed')
    extra = {'slug': 'api-del', 'name': '待删除栏目'}
    call(f'?api=createCategory&site={slug}', 201, extra)
    extra_id = call(f'?api=getCategory&site={slug}&slug=api-del', 200)['category']['id']
    if not call(f'?api=deleteCategory&site={slug}', 200, {'id': extra_id})['deleted']:
        raise RuntimeError('Category was not deleted')
    call(f'?api=getCategory&site={slug}&slug=api-del', 404)
    own = call(f'?api=listCategories&site={slug}', 200)
    sibling = call('?api=listCategories&site=zhongkao', 200)
    if own['site'] != slug or not any(row['slug'] == 'api-cat' and row['name'] == 'API 验收栏目改' for row in own['categories']):
        raise RuntimeError('Updated category not found in target site')
    if any(row['slug'] == 'api-cat' for row in sibling['categories']):
        raise RuntimeError('Category appeared in another site')
    call(f'?api=getCategory&site={slug}&slug[]=invalid', 400)

    updated_template = call('?api=updateSiteTemplate', 200, {
        'site_name': 'API 模板站',
        'invite_code_price': '4.50',
        'categories': [{'slug': 'api-template', 'name': 'API 模板栏目'}],
    })['template']
    if updated_template['site_name'] != 'API 模板站' or updated_template['invite_code_price'] != '4.50' or updated_template['categories'] != [{'slug': 'api-template', 'name': 'API 模板栏目'}]:
        raise RuntimeError('Site template was not updated')
    call('?api=updateSiteTemplate', 400, {'site_name': 'x', 'invite_code_price': '1.00', 'categories': 'bad'})
    call('?api=updateSiteTemplate', 200, {
        'site_name': template['site_name'],
        'invite_code_price': template['invite_code_price'],
        'categories': template_categories,
    })
    restored_template = call('?api=getSiteTemplate', 200)['template']
    if restored_template['site_name'] != template['site_name'] or restored_template['invite_code_price'] != template['invite_code_price'] or restored_template['categories'] != template_categories:
        raise RuntimeError('Site template was not restored')

    main_ref = review_ref()
    started = review(order_id, 'refund_start', main_ref)
    if started['action'] != 'refund_start' or 'notice' not in started or 'invite_code' in started:
        raise RuntimeError('Refund start response failed')
    pending = order_detail(order_id)
    if pending['order']['status'] != 'refund_pending' or pending['invite']['status'] != 'refund_hold':
        raise RuntimeError('Refund start did not freeze order and code')
    unknown = review(order_id, 'refund_unknown', main_ref)
    if unknown['action'] != 'refund_unknown' or 'notice' not in unknown:
        raise RuntimeError('Refund unknown response failed')
    still_pending = order_detail(order_id)
    if still_pending['order']['status'] != 'refund_pending' or still_pending['invite']['status'] != 'refund_hold':
        raise RuntimeError('Refund unknown did not keep order frozen')
    finished = review(order_id, 'refund_failure', main_ref)
    if finished['action'] != 'refund_failure' or 'notice' not in finished:
        raise RuntimeError('Refund failure response failed')
    restored = order_detail(order_id)
    if restored['order']['status'] != 'paid' or restored['invite']['status'] != 'active':
        raise RuntimeError('Refund failure did not restore order and code')

    success_ref = review_ref()
    review(success_order, 'refund_start', success_ref)
    success = review(success_order, 'refund_success', success_ref)
    if success['action'] != 'refund_success' or 'notice' not in success:
        raise RuntimeError('Refund success response failed')
    refunded = order_detail(success_order)
    if refunded['order']['status'] != 'refunded' or refunded['invite']['status'] != 'revoked':
        raise RuntimeError('Refund success did not close order and code')

    recover_ref = review_ref()
    recovered = review(recover_order, 'recover', recover_ref)
    if recovered['action'] != 'recover' or 'notice' not in recovered or not recovered.get('invite_code'):
        raise RuntimeError('Recover response failed')
    after_recover = order_detail(recover_order)
    if after_recover['order']['status'] != 'paid' or after_recover['invite']['status'] != 'active':
        raise RuntimeError('Recover changed order or code state')

    invite_stats = call('?api=getInviteStats&site=zhongkao', 200)
    stats = invite_stats.get('stats', {})
    by_status = invite_stats.get('by_status', {})
    if invite_stats.get('site') != 'zhongkao' or stats.get('total', 0) < 4:
        raise RuntimeError('Invite stats total failed')
    if stats.get('used', 0) < 1 or stats.get('active', 0) < 2 or stats.get('revoked', 0) < 1:
        raise RuntimeError('Invite stats status counts failed')
    if by_status.get('used', 0) < 1 or stats.get('used_by_count', 0) < 1 or not isinstance(invite_stats.get('usage_trend'), list):
        raise RuntimeError('Invite stats detail failed')
    sibling_stats = call('?api=getInviteStats&site=sheying', 200)
    if sibling_stats.get('site') != 'sheying' or 'stats' not in sibling_stats:
        raise RuntimeError('Sibling invite stats failed')

    dashboard = call('?api=getDashboardStats&site=zhongkao', 200)
    dstats = dashboard.get('stats', {})
    if dashboard.get('site') != 'zhongkao' or dstats.get('users_total', 0) < 1 or dstats.get('threads_total', 0) < 1 or dstats.get('invites_active', 0) < 2:
        raise RuntimeError('Dashboard stats failed')

    content = call('?api=getContentStats&site=zhongkao&period=total', 200)
    cstats = content.get('stats', {})
    if content.get('site') != 'zhongkao' or content.get('period') != 'total' or cstats.get('threads_total', 0) < 1 or cstats.get('replies_total', 0) < 1 or cstats.get('new_threads', 0) < 1:
        raise RuntimeError('Content stats failed')
    call('?api=getContentStats&site=zhongkao&period=bad', 400)

    business = call('?api=getBusinessStats&site=zhongkao&period=total', 200)
    bstats = business.get('stats', {})
    if business.get('site') != 'zhongkao' or bstats.get('paid_orders', 0) < 2 or bstats.get('refunded_orders', 0) < 1 or bstats.get('new_users', 0) < 1 or bstats.get('invites_used', 0) < 1:
        raise RuntimeError('Business stats failed')
    call('?api=getBusinessStats&site=zhongkao&period=bad', 400)

    call('?api=approveThread&site=sheying', 404, {'id': review_id})
    call('?api=deleteThread&site=sheying', 404, {'id': trash1_id})
    call('?api=emptyTrashThreads&site=sheying', 409, {'ids': [trash1_id]})

    author_id = user['id']
    created = call('?api=createThread&site=zhongkao', 201, {
        'category_id': active_category['id'],
        'user_id': author_id,
        'title': 'API-TEST-WRITE-CREATED',
        'content': 'API-TEST created thread content',
        'hidden_content': 'API-TEST created hidden',
        'tags': 'api-test',
    })['thread']
    created_id = created['id']
    if created.get('status') != 'normal':
        raise RuntimeError('Created thread status failed')
    created_detail = call(f"?api=getThread&site=zhongkao&id={created_id}", 200)['thread']
    if created_detail.get('hidden_content') != 'API-TEST created hidden' or created_detail.get('username') != 'api_reader':
        raise RuntimeError('Created thread detail failed')
    call('?api=createThread&site=zhongkao', 400, {'category_id': active_category['id'], 'user_id': author_id, 'title': 'API-TEST-WRITE-BAD', 'content': 'short'})
    call('?api=createThread&site=zhongkao', 409, {'category_id': active_category['id'], 'user_id': 99999999, 'title': 'API-TEST-WRITE-BADUSER', 'content': 'API-TEST bad user content'})
    call('?api=createThread&site=zhongkao', 400, {'category_id': 0, 'user_id': author_id, 'title': 'API-TEST-WRITE-BADCAT', 'content': 'API-TEST bad category content'})

    updated = call('?api=updateThread&site=zhongkao', 200, {
        'id': created_id,
        'title': 'API-TEST-WRITE-CREATED-2',
        'hidden_content': 'API-TEST updated hidden',
        'tags': 'api-test-2',
    })['thread']
    if updated.get('title') != 'API-TEST-WRITE-CREATED-2' or updated.get('hidden_content') != 'API-TEST updated hidden':
        raise RuntimeError('Update thread failed')
    call('?api=updateThread&site=zhongkao', 400, {'id': created_id})
    call('?api=updateThread&site=zhongkao', 400, {'id': created_id, 'title': ''})
    call(f"?api=getThread&site=sheying&id={created_id}", 404)
    call(f"?api=updateThread&site=sheying&id={created_id}", 404, {'id': created_id, 'title': 'API-TEST-WRITE-X'})

    approved = call('?api=approveThread&site=zhongkao', 200, {'id': review_id})['thread']
    if approved.get('status') != 'normal':
        raise RuntimeError('Approve thread failed')
    call('?api=approveThread&site=zhongkao', 409, {'id': review_id})
    call('?api=approveThread&site=zhongkao', 409, {'id': normal_id})
    call('?api=approveThread&site=zhongkao', 400, {'id': 0})
    call('?api=approveThread&site=zhongkao', 404, {'id': 99999999})
    actor_mods = call(f'?api=listModerationLogs&site=zhongkao&content_type=thread&content_id={review_id}&per_page=10', 200)
    if not any(row.get('action') == 'approved' and row.get('username') == '__platform_admin_actor__' for row in actor_mods['logs']):
        raise RuntimeError('Approve moderation log missing')
    actor_ops = call('?api=listOperationLogs&site=zhongkao&action=approve_thread&per_page=10', 200)
    if not any(row.get('username') == '__platform_admin_actor__' for row in actor_ops['logs']):
        raise RuntimeError('Approve operation log missing')

    rejected = call('?api=rejectThread&site=zhongkao', 200, {'id': review2_id})['thread']
    if rejected.get('status') != 'rejected':
        raise RuntimeError('Reject thread failed')
    call('?api=rejectThread&site=zhongkao', 409, {'id': review2_id})

    deleted = call('?api=deleteThread&site=zhongkao', 200, {'id': normal_id})['thread']
    if deleted.get('status') != 'deleted':
        raise RuntimeError('Delete thread failed')
    call('?api=deleteThread&site=zhongkao', 409, {'id': normal_id})
    restored = call('?api=restoreThread&site=zhongkao', 200, {'id': normal_id})['thread']
    if restored.get('status') != 'normal':
        raise RuntimeError('Restore thread failed')
    call('?api=restoreThread&site=zhongkao', 409, {'id': normal_id})

    batch = call('?api=batchApproveThreads&site=zhongkao', 200, {'ids': [batch1_id, review2_id, batch1_id]})
    if batch.get('requested') != 2 or batch.get('updated') != 1:
        raise RuntimeError('Batch approve count failed')
    batch1 = call(f"?api=getThread&site=zhongkao&id={batch1_id}", 200)['thread']
    if batch1.get('status') != 'normal':
        raise RuntimeError('Batch approve did not publish thread')
    review2 = call(f"?api=getThread&site=zhongkao&id={review2_id}", 200)['thread']
    if review2.get('status') != 'rejected':
        raise RuntimeError('Batch approve touched rejected thread')
    call('?api=batchApproveThreads&site=zhongkao', 400, {})
    call('?api=batchApproveThreads&site=zhongkao', 400, {'ids': []})
    call('?api=batchApproveThreads&site=zhongkao', 400, {'ids': 'bad'})
    skipped = call('?api=batchApproveThreads&site=zhongkao', 200, {'ids': [99999999]})
    if skipped.get('updated') != 0:
        raise RuntimeError('Batch approve should skip missing threads')

    batchdel = call('?api=batchDeleteThreads&site=zhongkao', 200, {'ids': [batchdel_id, created_id]})
    if batchdel.get('updated') != 2:
        raise RuntimeError('Batch delete count failed')
    for target in (batchdel_id, created_id):
        row = call(f"?api=getThread&site=zhongkao&id={target}", 200)['thread']
        if row.get('status') != 'deleted':
            raise RuntimeError('Batch delete did not trash thread')
    call('?api=batchDeleteThreads&site=zhongkao', 400, {'ids': []})

    emptied = call('?api=emptyTrashThreads&site=zhongkao', 200, {'ids': [trash1_id, trash2_id]})
    if emptied.get('deleted') != 2 or sorted(emptied.get('thread_ids', [])) != sorted([trash1_id, trash2_id]):
        raise RuntimeError('Empty trash failed')
    call(f"?api=getThread&site=zhongkao&id={trash1_id}", 404)
    call(f"?api=getReply&site=zhongkao&id={trash_reply_id}", 404)
    call('?api=emptyTrashThreads&site=zhongkao', 409, {'ids': [trash1_id]})
    call('?api=emptyTrashThreads&site=zhongkao', 409, {'ids': [review_id]})
    call('?api=emptyTrashThreads&site=zhongkao', 400, {'ids': []})
    call('?api=emptyTrashThreads&site=zhongkao', 400, {})

    call(f'?api=getReply&site=sheying&id={rr}', 404)
    call(f'?api=getReply&site=sheying&id={rn}', 404)
    call(f'?api=getReply&site=sheying&id={rt1}', 404)
    call('?api=approveReply&site=sheying', 404, {'id': rr})
    call('?api=deleteReply&site=sheying', 404, {'id': rn})
    call('?api=emptyTrashReplies&site=sheying', 409, {'ids': [rt1]})

    approved_r = call('?api=approveReply&site=zhongkao', 200, {'id': rr})['reply']
    if approved_r.get('status') != 'normal':
        raise RuntimeError('Approve reply failed')
    call('?api=approveReply&site=zhongkao', 409, {'id': rr})
    call('?api=approveReply&site=zhongkao', 409, {'id': rn})
    call('?api=approveReply&site=zhongkao', 400, {'id': 0})
    call('?api=approveReply&site=zhongkao', 404, {'id': 99999999})

    rejected_r = call('?api=rejectReply&site=zhongkao', 200, {'id': rr2})['reply']
    if rejected_r.get('status') != 'rejected':
        raise RuntimeError('Reject reply failed')
    call('?api=rejectReply&site=zhongkao', 409, {'id': rr2})

    deleted_r = call('?api=deleteReply&site=zhongkao', 200, {'id': rn})['reply']
    if deleted_r.get('status') != 'deleted':
        raise RuntimeError('Delete reply failed')
    call('?api=deleteReply&site=zhongkao', 409, {'id': rn})

    rbatch = call('?api=batchApproveReplies&site=zhongkao', 200, {'ids': [rb, rr2, rb]})
    if rbatch.get('requested') != 2 or rbatch.get('updated') != 1:
        raise RuntimeError('Batch approve replies count failed')
    rb_row = call(f"?api=getReply&site=zhongkao&id={rb}", 200)['reply']
    if rb_row.get('status') != 'normal':
        raise RuntimeError('Batch approve reply did not publish')
    call('?api=batchApproveReplies&site=zhongkao', 400, {})
    call('?api=batchApproveReplies&site=zhongkao', 400, {'ids': []})
    rskipped = call('?api=batchApproveReplies&site=zhongkao', 200, {'ids': [99999999]})
    if rskipped.get('updated') != 0:
        raise RuntimeError('Batch approve replies should skip missing')

    remptied = call('?api=emptyTrashReplies&site=zhongkao', 200, {'ids': [rt1, rt2]})
    if remptied.get('deleted') != 2 or sorted(remptied.get('reply_ids', [])) != sorted([rt1, rt2]):
        raise RuntimeError('Empty trash replies failed')
    call(f"?api=getReply&site=zhongkao&id={rt1}", 404)
    call('?api=emptyTrashReplies&site=zhongkao', 409, {'ids': [rt1]})
    call('?api=emptyTrashReplies&site=zhongkao', 409, {'ids': [rr]})
    call('?api=emptyTrashReplies&site=zhongkao', 400, {'ids': []})
    call('?api=emptyTrashReplies&site=zhongkao', 400, {})

    call('?api=updateUser&site=zhongkao', 400, {'id': ghost_id})
    call('?api=updateUser&site=zhongkao', 400, {'id': 0, 'username': 'api_ghost', 'role': 'user', 'status': 'active', 'credit_score': 100})
    call('?api=updateUser&site=zhongkao', 400, {'id': ghost_id, 'username': 'x', 'role': 'user', 'status': 'active', 'credit_score': 100})
    call('?api=updateUser&site=zhongkao', 400, {'id': ghost_id, 'username': 'api_ghost', 'role': 'superuser', 'status': 'active', 'credit_score': 100})
    call('?api=updateUser&site=zhongkao', 400, {'id': ghost_id, 'username': 'api_ghost', 'role': 'user', 'status': 'active', 'credit_score': 2000000})
    call('?api=updateUser&site=zhongkao', 404, {'id': 99999999, 'username': 'api_ghost', 'role': 'user', 'status': 'active', 'credit_score': 100})
    call('?api=updateUser&site=zhongkao', 409, {'id': actor_id, 'username': 'api_ghost', 'role': 'user', 'status': 'active', 'credit_score': 100})
    call('?api=updateUser&site=zhongkao', 409, {'id': ghost_id, 'username': 'api_reader', 'role': 'user', 'status': 'active', 'credit_score': 100})

    promoted = call('?api=updateUser&site=zhongkao', 200, {'id': ghost_id, 'username': 'api_ghost', 'role': 'admin', 'status': 'active', 'credit_score': 50})['user']
    if promoted.get('role') != 'admin' or promoted.get('credit_score') != 50:
        raise RuntimeError('Update user to admin failed')
    call('?api=banUser&site=zhongkao', 409, {'id': ghost_id})
    call('?api=deleteUser&site=zhongkao', 409, {'id': ghost_id})
    demoted = call('?api=updateUser&site=zhongkao', 200, {'id': ghost_id, 'username': 'api_ghost', 'role': 'user', 'status': 'active', 'credit_score': 88})['user']
    if demoted.get('role') != 'user' or demoted.get('credit_score') != 88 or demoted.get('status') != 'active':
        raise RuntimeError('Update user failed')

    call('?api=banUser&site=zhongkao', 400, {})
    call('?api=banUser&site=zhongkao', 400, {'id': 0})
    call('?api=banUser&site=zhongkao', 404, {'id': 99999999})
    call('?api=banUser&site=zhongkao', 409, {'id': actor_id})
    banned = call('?api=banUser&site=zhongkao', 200, {'id': ghost_id})['user']
    if banned.get('status') != 'banned':
        raise RuntimeError('Ban user failed')
    call('?api=banUser&site=zhongkao', 409, {'id': ghost_id})
    unbanned = call('?api=unbanUser&site=zhongkao', 200, {'id': ghost_id})['user']
    if unbanned.get('status') != 'active':
        raise RuntimeError('Unban user failed')
    call('?api=unbanUser&site=zhongkao', 409, {'id': ghost_id})
    call('?api=unbanUser&site=zhongkao', 404, {'id': 99999999})

    bbu = call('?api=batchBanUsers&site=zhongkao', 200, {'ids': [ghost_id, actor_id, 99999999]})
    if bbu.get('requested') != 3 or bbu.get('updated') != 1:
        raise RuntimeError('Batch ban users count failed')
    ghost_row = call(f"?api=getUser&site=zhongkao&id={ghost_id}", 200)['user']
    if ghost_row.get('status') != 'banned':
        raise RuntimeError('Batch ban did not ban ghost')
    actor_row = call(f"?api=getUser&site=zhongkao&id={actor_id}", 200)['user']
    if actor_row.get('status') != 'banned' or actor_row.get('role') != 'user' or actor_row.get('credit_score') != 0:
        raise RuntimeError('Platform actor was modified')
    call('?api=batchBanUsers&site=zhongkao', 400, {})
    call('?api=batchBanUsers&site=zhongkao', 400, {'ids': []})

    call('?api=banUser&site=zhongkao', 200, {'id': reader_id})
    reader_banned = call(f"?api=getUser&site=zhongkao&id={reader_id}", 200)['user']
    if reader_banned.get('status') != 'banned':
        raise RuntimeError('Ban reader failed')
    call('?api=unbanUser&site=zhongkao', 200, {'id': reader_id})
    reader_active = call(f"?api=getUser&site=zhongkao&id={reader_id}", 200)['user']
    if reader_active.get('status') != 'active':
        raise RuntimeError('Unban reader failed')

    call('?api=deleteUser&site=zhongkao', 400, {})
    call('?api=deleteUser&site=zhongkao', 400, {'id': 0})
    call('?api=deleteUser&site=zhongkao', 404, {'id': 99999999})
    call('?api=deleteUser&site=zhongkao', 409, {'id': actor_id})
    call('?api=deleteUser&site=zhongkao', 409, {'id': reader_id})
    deleted_user = call('?api=deleteUser&site=zhongkao', 200, {'id': ghost_id})
    if deleted_user.get('deleted') is not True:
        raise RuntimeError('Delete user failed')
    call(f"?api=getUser&site=zhongkao&id={ghost_id}", 404)
    call('?api=deleteUser&site=zhongkao', 404, {'id': ghost_id})

    gen = call('?api=generateInviteCodes&site=zhongkao', 201, {'count': 3})
    gen_codes = gen.get('codes', [])
    if gen.get('count') != 3 or len(gen_codes) != 3 or len(set(gen_codes)) != 3:
        raise RuntimeError('Generate invite codes failed')
    if any(re.fullmatch(r'[0-9A-F]{10}', c) is None for c in gen_codes):
        raise RuntimeError('Generated code format failed')
    call('?api=generateInviteCodes&site=zhongkao', 400, {})
    call('?api=generateInviteCodes&site=zhongkao', 400, {'count': 0})
    call('?api=generateInviteCodes&site=zhongkao', 400, {'count': 101})
    call('?api=generateInviteCodes&site=zhongkao', 400, {'count': 'x'})

    call('?api=deleteInviteCode&site=zhongkao', 400, {})
    call('?api=deleteInviteCode&site=zhongkao', 400, {'id': 0})
    call('?api=deleteInviteCode&site=zhongkao', 404, {'id': 99999999})
    call('?api=deleteInviteCode&site=zhongkao', 409, {'id': order_linked_id})
    call('?api=deleteInviteCode&site=zhongkao', 409, {'id': used_invite['id']})
    call('?api=deleteInviteCode&site=zhongkao', 200, {'id': free_id})
    call(f"?api=getInviteCode&site=zhongkao&id={free_id}", 404)

    gen_rows = []
    for code in gen_codes:
        rows = call(f'?api=exportInviteCodes&site=zhongkao&search_code={code}', 200)['invites']
        match = next((row for row in rows if row['code'] == code), None)
        if match is None:
            raise RuntimeError('Generated invite not found')
        gen_rows.append(match)
    if any(row['status'] != 'active' or row['order_id'] is not None for row in gen_rows):
        raise RuntimeError('Generated invite state failed')
    bdel = call('?api=batchDeleteInviteCodes&site=zhongkao', 200, {'ids': [gen_rows[0]['id'], gen_rows[1]['id'], order_linked_id, 99999999]})
    if bdel.get('requested') != 4 or bdel.get('deleted') != 2:
        raise RuntimeError('Batch delete invites count failed')
    call('?api=batchDeleteInviteCodes&site=zhongkao', 400, {})
    call('?api=batchDeleteInviteCodes&site=zhongkao', 400, {'ids': []})
    call('?api=deleteInviteCode&site=zhongkao', 200, {'id': gen_rows[2]['id']})
    call(f"?api=getInviteCode&site=zhongkao&id={gen_rows[2]['id']}", 404)

    ex = call('?api=exportInviteCodes&site=zhongkao&status=active&search_code=API-TEST', 200)
    if ex.get('site') != 'zhongkao' or ex.get('exported') != len(ex.get('invites', [])):
        raise RuntimeError('Export invite codes failed')
    if any(row['status'] != 'active' or 'API-TEST' not in row['code'] for row in ex['invites']):
        raise RuntimeError('Export invite filter failed')
    empty_export = call('?api=exportInviteCodes&site=zhongkao&date_from=2000-01-01&date_to=2000-01-02', 200)
    if empty_export.get('total') != 0 or empty_export.get('invites') != []:
        raise RuntimeError('Export invite date filter failed')
    call('?api=exportInviteCodes&site=zhongkao&status=BAD', 400)
    call('?api=exportInviteCodes&site=zhongkao&date_from=2024-13-01', 400)
    ex_page1 = call('?api=exportInviteCodes&site=zhongkao&search_code=API-TEST&per_page=2&page=1', 200)
    ex_page2 = call('?api=exportInviteCodes&site=zhongkao&search_code=API-TEST&per_page=2&page=2', 200)
    if ex_page1.get('per_page') != 2 or ex_page1.get('page') != 1 or len(ex_page1.get('invites', [])) != 2:
        raise RuntimeError('Export invite pagination failed')
    if {row['id'] for row in ex_page1['invites']} & {row['id'] for row in ex_page2['invites']}:
        raise RuntimeError('Export invite pages overlap')
    call('?api=exportInviteCodes&site=zhongkao&per_page=0', 400)
    call('?api=exportInviteCodes&site=zhongkao&per_page=1001', 400)

    exp_users = call('?api=exportUsers&site=zhongkao', 200)
    if exp_users.get('site') != 'zhongkao' or exp_users.get('count') != len(exp_users.get('users', [])):
        raise RuntimeError('Export users failed')
    if any('password' in row for row in exp_users['users']):
        raise RuntimeError('Export users leaked password')
    if not any(row['username'] == 'api_reader' for row in exp_users['users']):
        raise RuntimeError('Export users missing fixture')
    exp_users_p2 = call('?api=exportUsers&site=zhongkao&per_page=1&page=2', 200)
    if exp_users_p2.get('per_page') != 1 or exp_users_p2.get('page') != 2 or len(exp_users_p2.get('users', [])) != 1:
        raise RuntimeError('Export users pagination failed')
    call('?api=exportUsers&site=zhongkao&per_page=1001', 400)

    expired_cleanup = call('?api=cleanupExpiredOrders&site=zhongkao', 200, {})
    if expired_cleanup.get('deleted', 0) < 1:
        raise RuntimeError('Cleanup expired orders failed')
    call('?api=getOrder&site=zhongkao&order_id=API-TEST-ORDER-EXPIRED', 404)
    call('?api=getOrder&site=zhongkao&order_id=API-TEST-ORDER-FRESH', 200)
    call('?api=getOrder&site=zhongkao&order_id=API-TEST-ORDER-LINKED', 200)
    linked_invite = next((row for row in call('?api=exportInviteCodes&site=zhongkao&search_code=API-TEST-CODE-LINKED', 200)['invites'] if row['code'] == 'API-TEST-CODE-LINKED'), None)
    if linked_invite is None:
        raise RuntimeError('Linked invite was removed')
    call('?api=cleanupExpiredOrders&site=zhongkao', 400, {'unexpected': 1})

    dl = call('?api=downloadLogs&site=zhongkao&log_type=operation&action=api_test_action', 200)
    if dl.get('log_type') != 'operation' or dl.get('count') != len(dl.get('logs', [])) or not dl['logs']:
        raise RuntimeError('Download operation logs failed')
    if any(row['action'] != 'api_test_action' for row in dl['logs']):
        raise RuntimeError('Download operation logs filter failed')
    dlm = call('?api=downloadLogs&site=zhongkao&log_type=moderation&content_type=thread&action=approved', 200)
    if not dlm['logs'] or any(row['action'] != 'approved' or row['content_type'] != 'thread' for row in dlm['logs']):
        raise RuntimeError('Download moderation logs failed')
    dl_page = call('?api=downloadLogs&site=zhongkao&log_type=operation&per_page=1&page=1', 200)
    if dl_page.get('per_page') != 1 or dl_page.get('page') != 1 or len(dl_page.get('logs', [])) != 1:
        raise RuntimeError('Download logs pagination failed')
    call('?api=downloadLogs&site=zhongkao', 400)
    call('?api=downloadLogs&site=zhongkao&log_type=bad', 400)
    call('?api=downloadLogs&site=zhongkao&log_type=operation&action=BAD', 400)

    rc = call('?api=refreshSiteCache&site=zhongkao', 200, {})
    if rc.get('cleared', 0) < 2:
        raise RuntimeError('Refresh site cache failed')
    call('?api=refreshSiteCache&site=zhongkao', 200, {})
    call('?api=refreshSiteCache&site=zhongkao', 400, {'unexpected': 1})

    call('?api=listThreads&site=zhongkao&status=bad', 400)
    call('?api=listUsers&site=zhongkao&role=bad', 400)
    call('?api=listInviteCodes&site=zhongkao&status=BAD', 400)

    if not call('?api=logout', 200, {})['logged_out']:
        raise RuntimeError('Logout failed')
    call('?api=listSites', 401)

    registry = Path(__file__).with_name('platform') / 'includes' / 'admin-api.php'
    expected = re.findall(r"^\s*'([a-zA-Z]+)' => '(?:GET|POST)',", registry.read_text(encoding='utf-8'), re.M)
    if len(expected) < 60 or set(expected) != passed:
        raise RuntimeError(f'Operation coverage mismatch: {sorted(set(expected) ^ passed)}')
    print('PASS:', *expected)


if __name__ == '__main__':
    flags = sys.argv[3:]
    allowed = {'--password-stdin', '--preflight'}
    if len(sys.argv) < 3 or sys.argv[1] != '--isolated' or len(flags) != len(set(flags)) or not set(flags) <= allowed:
        raise SystemExit('Usage: python3 docker/test-admin-api.py --isolated PORT [--password-stdin] [--preflight]')
    run(int(sys.argv[2]), '--password-stdin' in flags, '--preflight' in flags)
