<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/trial-site';
const SITE_URL = 'https://forum.example.org' . SUBDIR;
const FRONT = __DIR__ . '/../zhongkao';
require FRONT . '/includes/forum-urls.php';
require FRONT . '/includes/http_helpers.php';
$_SERVER['HTTP_HOST'] = parse_url(SITE_URL, PHP_URL_HOST);
require FRONT . '/includes/output_helpers.php';

function expectFront(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, "前台地址错误 · $message\n");
        exit(1);
    }
}

function getSiteConfig(string $key): string { return '演示站'; }
function getCurrentUser(): ?array { return null; }
function redirect(string $url): never { throw new RuntimeException($url, 302); }

function renderLinks(bool $member): array
{
    $_SERVER['SCRIPT_NAME'] = SUBDIR . ($member ? '/user/index.php' : '/search-result.php');
    $_SERVER['REQUEST_URI'] = $member ? memberUrl('replies', 2) : SUBDIR . '/search.html?q=C%2B%2B&page=2';
    ob_start();
    if ($member) {
        $current_user = ['username' => '示例', 'avatar_url' => '', 'created_at' => '2026-01-01', 'role' => 'user'];
        $page = 'replies';
        $page_titles = [$page => '我的回复'];
        require FRONT . '/user/common/header.php';
        require FRONT . '/user/common/sidebar.php';
        require FRONT . '/user/common/footer.php';
    } else {
        require FRONT . '/includes/forum-header.php';
        require FRONT . '/includes/forum-footer.php';
    }
    $dom = new DOMDocument();
    $dom->loadHTML(ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $links = [];
    foreach ((new DOMXPath($dom))->query('//@href | //@src | //@action') as $attribute) {
        $url = $attribute->value;
        if (str_starts_with($url, '#') || str_starts_with($url, 'https://')) continue;
        $path = parse_url($url, PHP_URL_PATH);
        expectFront(is_string($path) && str_starts_with($path, SUBDIR . '/')
            && !in_array('..', explode('/', rawurldecode($path)), true), "链接越出本站 $url");
        if (in_array($path, [SUBDIR . '/login.html', SUBDIR . '/register.html'], true)) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            expectFront(($query['callback'] ?? null) === $_SERVER['REQUEST_URI'], "回跳参数丢失 $url");
        }
        $links[] = $path;
    }
    return $links;
}

foreach ([false, true] as $member) {
    $links = renderLinks($member);
    $account = $member
        ? ['logout.html', 'space-replies-1.html', 'space-notices-1.html', 'space-settings-1.html']
        : ['login.html', 'register.html'];
    foreach (['', 'search.html', 'post.html', 'support.html', 'space-profile-1.html', 'space-threads-1.html',
        'forum-latest-1.html', 'forum-hot-1.html', 'legal/contact.html', ...$account] as $path) {
        expectFront(in_array(SUBDIR . '/' . $path, $links, true), "缺少 $path");
    }
}

expectFront(forumHomeUrl() === SUBDIR . '/' && forumHomeUrl('replies', 2) === SUBDIR . '/forum-replies-2.html', '首页翻页');
expectFront(forumUrl(8, 2) === SUBDIR . '/forum-8-2.html' && memberUrl('replies', 2) === SUBDIR . '/space-replies-2.html', '版块或会员翻页');
expectFront(forumCanonicalUrl(threadUrl(31, 3)) === SITE_URL . '/thread-31-3-1.html', '帖子规范地址');

$_GET = ['id' => 31, 'page' => 3, 'prevpage' => 2, 'reply_id' => 91];
$_SERVER['REQUEST_URI'] = SUBDIR . '/thread.php?' . http_build_query($_GET);
foreach (['GET', 'HEAD', 'POST'] as $method) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $target = null;
    try {
        redirectLegacyForumUrl('/thread.php', threadUrl(31, 3, 2), ['id', 'page', 'prevpage']);
    } catch (RuntimeException $e) {
        if ($e->getCode() !== 302) throw $e;
        $target = $e->getMessage();
    }
    expectFront($target === ($method === 'POST' ? null : SUBDIR . '/thread-31-3-2.html?reply_id=91'), "旧帖 $method 跳转");
}
echo "PASS · 子站导航、会员入口、登录回跳和旧帖地址\n";

$rules = file_get_contents(FRONT . '/.htaccess');
preg_match_all('~^\s*RewriteRule\s+(\S+)\s+%\{ENV:FORUM_BASE\}/(\S+)~m', $rules, $rewrites, PREG_SET_ORDER);
$roundTrips = 0;
foreach ([1, 2, 9, 10, 100, 2147483647] as $page) {
    $routes = [];
    foreach (['profile', 'threads', 'replies', 'notices', 'settings'] as $section) {
        $routes[] = [memberUrl($section, $page), 'user.php', ['page' => $section, 'p' => $page]];
    }
    foreach (['hot', 'latest', 'replies'] as $tab) {
        if ($page !== 1 || $tab !== 'replies') {
            $routes[] = [forumHomeUrl($tab, $page), 'index.php', compact('tab', 'page')];
        }
    }
    foreach ([1, 19, 1000, 2147483647] as $id) {
        $routes[] = [forumUrl($id, $page), 'category.php', compact('id', 'page')];
        foreach ([1, 12, 101] as $prevpage) {
            $routes[] = [threadUrl($id, $page, $prevpage), 'thread.php', compact('id', 'page', 'prevpage')];
        }
    }
    foreach ($routes as [$url, $script, $params]) {
        expectFront(str_starts_with($url, SUBDIR . '/') && forumCanonicalUrl($url) === 'https://forum.example.org' . $url, $url);
        foreach ([$url, forumCanonicalUrl($url)] as $address) {
            $callback = $address . '?q=' . rawurlencode('中文 + &') . '#reply';
            expectFront(validateCallbackUrl($callback, SUBDIR) === $callback, "回跳丢失 $callback");
        }
        $name = substr($url, strlen(SUBDIR) + 1);
        $matches = [];
        foreach ($rewrites as [, $pattern, $target]) {
            $uri = preg_replace("~$pattern~", str_replace('%{QUERY_STRING}&', '', $target), $name, 1, $count);
            if ($count) $matches[] = $uri;
        }
        expectFront($matches === [$script . '?' . http_build_query($params)], "路由往返 $url " . json_encode($matches));
        ++$roundTrips;
    }
}

foreach (['GET', 'HEAD', 'POST', 'PUT', 'DELETE'] as $method) {
    foreach (['/thread.php', '/thread-9-1-1.html', '/other/thread.php'] as $path) {
        foreach ([[], ['q' => '中 文 +&%', 'reply_id' => '0'], ['filter' => ['a', 'b']]] as $extra) {
            $_GET = ['id' => 9, 'page' => 1, 'prevpage' => 1] + $extra;
            $_SERVER['REQUEST_METHOD'] = $method;
            $_SERVER['REQUEST_URI'] = SUBDIR . $path . '?' . http_build_query($_GET);
            $actual = null;
            try {
                redirectLegacyForumUrl('/thread.php', threadUrl(9), ['id', 'page', 'prevpage']);
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 302) throw $e;
                $actual = $e->getMessage();
            }
            $expected = $path === '/thread.php' && in_array($method, ['GET', 'HEAD'], true);
            expectFront(($actual !== null) === $expected, "$method $path " . json_encode($extra));
            if ($expected) {
                parse_str(parse_url($actual, PHP_URL_QUERY) ?? '', $query);
                expectFront(parse_url($actual, PHP_URL_PATH) === threadUrl(9) && $query === $extra, $actual);
            }
        }
    }
}
echo "PASS $roundTrips route round trips, 45 legacy redirect cases\n";
