<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/pilot';
const POSTS_PER_PAGE = 20;
const SITE = __DIR__ . '/../zhongkao';
require SITE . '/includes/output_helpers.php';
require SITE . '/includes/forum-urls.php';

function getDatabase(): PDO { return $GLOBALS['db']; }
function isLoggedIn(): bool { return true; }
function getCurrentUser(): array { return $GLOBALS['member']; }
function getSiteConfig(string $key): string { return $GLOBALS['brand']; }
function getCSRFTokenField(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
function writeLog(string $message): never { throw new RuntimeException($message); }

function sameView(mixed $actual, mixed $expected, string $case): void {
    if ($actual !== $expected) {
        throw new RuntimeException($case . ' actual/expected ' . json_encode([$actual, $expected], JSON_UNESCAPED_UNICODE));
    }
}

function view(string $template, array $data): DOMXPath {
    extract($data, EXTR_SKIP);
    ob_start();
    require SITE . '/' . $template . '.php';
    $html = ob_get_clean();
    $doc = new DOMDocument();
    $doc->loadHTML('<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($doc);
}

$member = ['id' => 9, 'role' => 'user', 'username' => '小林 & 木', 'avatar_url' => null,
    'status' => 'active', 'created_at' => '2026-12-18', 'last_login_at' => null, 'credit_score' => 7];
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE users(id INTEGER, user_id INTEGER, username TEXT, avatar_url TEXT);
    CREATE TABLE threads(id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER, status TEXT, is_sticky INTEGER,
        hidden_content TEXT, created_at TEXT, view_count INTEGER DEFAULT 0, reply_count INTEGER DEFAULT 0, is_essence INTEGER DEFAULT 0);
    CREATE TABLE replies(thread_id INTEGER, user_id INTEGER, status TEXT)");
$_GET = ['q' => " \t\u{3000}\u{00A0}"];
$_SERVER['REQUEST_METHOD'] = 'GET';
require SITE . '/includes/search-controller.php';
sameView([$query, $error_message !== ''], ['', true], 'empty Unicode search');
$insert = $db->prepare('INSERT INTO threads(id,title,user_id,status,is_sticky,hidden_content,created_at) VALUES (?,?,?,?,?,?,?)');
$reply = $db->prepare('INSERT INTO replies VALUES (?,?,?)');
$titles = ['练习100%', '练习100分', '练习A_B', '练习A1B', '练习!!', '练习!%', '练习C++'];
$published = [];
$owned = $replies = $unlocked = 0;
for ($id = 1; $id <= 173; ++$id) {
    $title = $titles[$id % count($titles)];
    $author = $id % 2 ? 9 : 10;
    $status = ['reviewing', 'deleted', 'normal', 'normal', 'normal'][$id % 5];
    $hidden = [null, '', '答案'][$id % 3];
    $sticky = (int)($id % 7 === 0);
    $date = '2026-12-1' . ($id % 4);
    $insert->execute([$id, $title, $author, $status, $sticky, $hidden, $date]);
    foreach ([[9, 'deleted'], [10, 'normal']] as [$user, $state]) $reply->execute([$id, $user, $state]);
    $n = $id % 4;
    for ($i = 0; $i < $n; ++$i) $reply->execute([$id, 9, 'normal']);
    if ($status !== 'normal') continue;
    $published[$id] = [$sticky, $date, $id];
    $owned += (int)($author === 9);
    $replies += $n;
    $unlocked += (int)($n > 0 && $hidden === '答案');
}
arsort($published);
foreach (['练习', '100%', 'A_B', '!!', '!%', 'C++', '无结果'] as $term) {
    $matches = array_values(array_filter(array_keys($published), fn($id) => str_contains($titles[$id % count($titles)], $term)));
    foreach ([1, 7, 20, 100] as $size) {
        $pages = array_chunk($matches, $size);
        foreach ([-1, 1, 2, 5, count($pages), 1000] as $requested) {
            $case = "search q=$term size=$size page=$requested";
            $result = searchThreadsByTitle($term, $requested, $size);
            $currentPage = max(1, min($requested, count($pages)));
            $pageCount = count($pages);
            sameView([$result['total'], $result['page'], $result['pages'], array_column($result['threads'], 'id')],
                [count($matches), $currentPage, $pageCount, $pages[$currentPage - 1] ?? []], $case);
            $pageLink = static fn(int $n) => '/search.html?q=' . rawurlencode($term) . '&page=' . $n;
            $dom = view('includes/forum-pages', compact('currentPage', 'pageCount', 'pageLink'));
            sameView($dom->evaluate('string(//*[@aria-current="page"])'), $pageCount > 1 ? (string)$currentPage : '', $case);
            foreach (['prev' => $currentPage - 1, 'next' => $currentPage + 1] as $rel => $to) {
                sameView($dom->evaluate("string(//a[@rel='$rel']/@href)"), $to >= 1 && $to <= $pageCount ? $pageLink($to) : '', $case);
            }
        }
    }
}

require SITE . '/includes/user-center-controller.php';
foreach ($avatarChoices as $name => $avatar) {
    $current_user['avatar_url'] = $avatar;
    $dom = view('user/profile', compact('current_user', 'avatarChoices', 'user_stats'));
    $stats = [];
    foreach ($dom->query('//*[@class="stat-number"]') as $node) $stats[] = (int)$node->textContent;
    sameView($stats, [$owned, $replies, $unlocked, 7], "profile $name");
    sameView($dom->query('//input[@checked]')->length, 1, $name);
    sameView($dom->evaluate('string(//input[@checked]/@value)'), $name, $name);
    sameView(strlen($avatar ?? '') <= 255, true, $name);
}

foreach (['guest', 'user', 'admin'] as $role) {
    $current_user = $role === 'guest' ? [] : array_replace($member, ['role' => $role]);
    $is_logged_in = (bool)$current_user;
    foreach (['摄影 & 光影', 'C++ "练习"'] as $brand) {
        $_SERVER['SCRIPT_NAME'] = SUBDIR . '/user/index.php';
        foreach (array_keys($page_titles) as $page) {
            $_GET['q'] = $brand;
            $dom = view('user/common/header', compact('current_user', 'page', 'page_titles'));
            sameView($dom->query('//link[@rel="stylesheet" and @href="/pilot/assets/font-awesome/6.0.0/css/all.min.css"]')->length,
                (int)($page === 'settings'), "Font Awesome $page");
            sameView($dom->query('//link[@rel="stylesheet" and starts-with(@href, "http")]')->length, 0, "对外样式 $page");
            sameView($dom->evaluate('string(//*[@class="forum-brand"]/span[2])'), $brand, $page);
            sameView($dom->evaluate('string(//input[@name="q"]/@value)'), $brand, $page);
            sameView($dom->query('//a[@href="/pilot/admin.php"]')->length, (int)($role === 'admin'), $role);
            sameView($dom->evaluate('string(//*[@id="nv"]//a[@aria-current])'),
                in_array($page, ['threads', 'replies'], true) ? '创作中心' : '个人中心', $page);
        }
    }
    foreach (['normal', 'reviewing', 'deleted'] as $status) {
        foreach ([0, 1] as $lock) {
            $thread = ['status' => $status, 'is_locked' => $lock, 'user_id' => 9];
            $dom = view('includes/viewthread-fastpost', compact('current_user', 'is_logged_in', 'thread') +
                ['forumBase' => SUBDIR, 'forumCallback' => 'post', 'threadLoginUrl' => '/login', 'threadUrl' => '/topic']);
            $canReply = $is_logged_in && !$lock && $status === 'normal';
            $case = "fastpost role=$role status=$status lock=$lock";
            sameView($dom->query('//form')->length, (int)$canReply, $case);
            if ($canReply) {
                $form = '//form[@method="post" and @action="/topic" and input[@name="csrf_token"] and textarea[@required]]';
                $button = $dom->query($form . '/button[@name="reply" and @type="submit"]')->item(0);
                sameView(in_array('forum-button', explode(' ', $button?->getAttribute('class') ?? ''), true), true, $case);
            }
        }
    }
}
$_SERVER['SCRIPT_NAME'] = SUBDIR . '/user/index.php';
$errorDom = view('includes/error', ['message' => 'fixture']);
$errorStyles = [];
foreach ($errorDom->query('//link[@rel="stylesheet"]') as $link) {
    $errorStyles[] = $link->getAttribute('href');
}
sameView($errorStyles[0] ?? '', '/pilot/assets/font-awesome/6.0.0/css/all.min.css', 'Font Awesome error');
sameView(array_values(array_filter($errorStyles, fn(string $href): bool => !str_starts_with($href, '/pilot/assets/'))),
    [], 'local error styles');
$GLOBALS['brand'] = 'Pilot';
$_SERVER['REQUEST_URI'] = '/pilot/index.php';
$footerDom = view('includes/footer', []);
$footerScripts = [];
foreach ($footerDom->query('//script[@src]') as $script) {
    $footerScripts[] = $script->getAttribute('src');
}
sameView($footerScripts, [
    '/pilot/assets/js/jquery-3.5.1/jquery.slim.min.js',
    '/pilot/assets/js/popper.js-1.16.1/popper.min.js',
    '/pilot/assets/js/bootstrap-4.6.1/bootstrap.min.js',
], 'local footer scripts');
sameView($footerDom->query('//script[starts-with(@src, "http") or starts-with(@src, "//")]')->length, 0, 'external footer scripts');
echo "PASS view properties: literal title search, pagination, profile, member navigation, Font Awesome, reply forms and local footer scripts\n";
