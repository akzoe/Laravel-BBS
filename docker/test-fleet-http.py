import re
import runpy
import sys
import time
from pathlib import Path


forum = runpy.run_path(str(Path(__file__).with_name('test-forum.py')))
Browser, check, field = (forum[key] for key in ('Browser', 'check', 'field'))


def check_coffee(web, home):
    for group, name, evidence in [('prepare', '资源推荐', '12 ÷ 20'), ('brew', '冲煮手法', '150 − 45'),
                                  ('milk', '奶泡技术', '下沉约 1 厘米搅动 12 秒'), ('taste', '常见误区', '12 克')]:
        section = home.split(f'id="board-{group}"', 1)[-1].split('<h2', 1)[0]
        links = {title: url for url, title in re.findall(
            r'<a href="(/coffee/forum-\d+-1\.html)">(?:(?!</a>).)*?<strong>([^<]+)</strong>', section, re.S)}
        check(f'id="board-{group}"' in home and name in links, group + ' missing ' + name)
        listing = web.get(links[name])
        practice = listing.split('aria-label="版块练习"', 1)[-1].split('</nav>', 1)[0]
        paths = re.findall(r'href="(/coffee/thread-\d+-1-1\.html)"', practice)
        check(len(set(paths)) == 3 and 'post.html?category_id=' in listing, name + ' practice and post links')
        exercise = web.get(paths[0])
        check(evidence in exercise and f'href="/coffee/#board-{group}"' in exercise, name + ' exercise')
        follow = re.search(r'下一步</h2>.*?href="(/coffee/thread-\d+-1-1\.html)"', exercise, re.S)
        check(follow and 'thread.php?external_id=' not in exercise, name + ' next step')
        web.get(follow[1])
        check('再想一步' in web.get(paths[1]) and '参考答案' in web.get(paths[2]), name + ' case and self-test')
    print('PASS coffee: four reader journeys from directory through practice and self-test')


def run(web_port, platform_port, size, phase):
    browser = Browser(platform_port)
    password = sys.stdin.readline().rstrip('\r\n')
    check(password, 'Missing isolated platform password')
    page = browser.get('/', dict(action='login', password=password, csrf=field(browser.get('/'), 'csrf')))
    sites = set(re.findall(r'href="/\?site=([a-z0-9-]+)#details">10[01] 笔', page))
    check(len(sites) == size, 'Incomplete dynamic order totals')
    if phase == 'offline':
        check('sheying · 后台汇总不可用' in page and f'后台读取成功 {size + 1} 站' in page, 'Missing outage notice')
        check('test-100' in browser.get('/?site=' + min(sites)), 'Healthy site unavailable')
        print('PASS one fixed database offline, affected site named, all dynamic sites readable')
        return
    check(f'后台读取成功 {size + 2} 站' in page and '以下站点或记录未计入总览' not in page, 'Missing site after restart')
    web = Browser(web_port)
    call = runpy.run_path(str(Path(__file__).with_name('test-knowledge.py')))['call']
    check(sites.issubset(call(browser, '/api/v1/sites')['sites']), 'Missing knowledge sites')
    check('coffee' in sites, 'Coffee missing from fleet')
    for slug in sorted(sites):
        settings = call(browser, f'/api/v1/sites/{slug}/settings')
        info = call(web, f'/{slug}/api/v1/site')
        check(settings['site'] == slug and settings['settings']['site_name']['value'] == info['site_name'],
              slug + ' platform and public site settings differ')
        check(call(web, f'/{slug}/api/v1/threads?per_page=1')['total'] > 0, slug + ' missing API content')
        home = web.get('/' + slug + '/')
        check(re.search(fr'href="/{slug}/thread-[1-9]\d*-1-1\.html"', home), slug + ' missing public posts')
        if slug == 'coffee':
            check_coffee(web, home)
    example = '/test-zhongkao/'
    lookup = example + 'thread.php?external_id=pack%3Azhongkao%3Azhongkao-t01%3A'
    web.get(lookup + 'template')
    exercise = web.path
    faq = web.get(lookup + 'faq')
    check(all(re.fullmatch(example + r'thread-[1-9]\d*-1-1\.html', path) for path in (web.path, exercise))
          and web.path != exercise and f'href="{exercise}"' in faq
          and 'href="thread.php?external_id=' not in faq, 'Imported FAQ and legacy link must stay on this site')
    print('PASS', size, 'dynamic homepages and order summaries after pool restart', flush=True)
    samples = {'overview': [], 'site': []}
    failures = []
    for n in range(3):
        for slug in sorted(sites):
            for kind, path in [('overview', '/'), ('site', '/?site=' + slug)]:
                start = time.monotonic()
                try:
                    body = browser.get(path)
                    if kind == 'overview':
                        check(f'后台读取成功 {size + 2} 站' in body and body.count('#details">10') == size, 'Missing totals')
                    else:
                        check('订单明细 · ' + slug in body and 'test-100' in body and 'id="site-settings"' in body, 'Missing order or settings')
                    elapsed = time.monotonic() - start
                except (OSError, RuntimeError) as error:
                    elapsed = float('inf')
                    detail = str(error) if isinstance(error, RuntimeError) else type(error).__name__
                    failures.append((n + 1, kind, slug, detail))
                samples[kind].append(elapsed)
        print('HTTP round', n + 1, 'complete', flush=True)
    for kind, times in samples.items():
        fast = sum(t <= 2 for t in times)
        p95 = sorted(times)[(95 * len(times) + 99) // 100 - 1]
        print(f'{kind}: {fast}/{len(times)} within 2s, p95 {p95:.3f}s, max {max(times):.3f}s')
    check(not failures, f'HTTP failures {failures[:3]}')
    check(all(sum(t <= 2 for t in times) >= 0.95 * len(times) for times in samples.values()), 'HTTP 2s target missed')


if __name__ == '__main__':
    if len(sys.argv) != 6 or sys.argv[1] != '--isolated' or sys.argv[4] not in ('10', '100') or sys.argv[5] not in ('offline', 'restored'):
        sys.exit(2)
    run(sys.argv[2], sys.argv[3], int(sys.argv[4]), sys.argv[5])
