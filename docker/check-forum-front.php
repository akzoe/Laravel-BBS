<?php
if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/example';
const THREAD_TITLE_MAX_LENGTH = 200;
const POSTS_PER_PAGE = 20;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/includes/forum-urls.php';
require __DIR__ . '/../zhongkao/includes/content_forum.php';

function checkForum(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

final class ForumFixture extends PDO {
    public array $calls = [];
    public string $state = 'idle';
    public function __construct(public array $responses) {}
    public function beginTransaction(): bool { $this->state = 'open'; return true; }
    public function lastInsertId(?string $name = null): string|false { return '61'; }
    public function inTransaction(): bool { return $this->state === 'open'; }
    public function commit(): bool { $this->state = 'committed'; return true; }
    public function rollBack(): bool { $this->state = 'rolled back'; return true; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }
    public function prepare(string $query, array $options = []): PDOStatement {
        if (!$this->responses) throw new PDOException('No more fixture rows');
        return new ForumStatement($this, $query, array_shift($this->responses));
    }
}

final class ForumStatement extends PDOStatement {
    public function __construct(private ForumFixture $fixture, private string $sql, private mixed $result) {}
    public function execute(?array $params = null): bool {
        $this->fixture->calls[] = [$this->sql, $params];
        checkForum(substr_count($this->sql, '?') === count($params ?? []), '参数数量不符');
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->result; }
    public function rowCount(): int { return $this->result; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->result; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->result; }
}

function isLoggedIn(): bool { return true; }
function isAdmin(): bool { return false; }
function validateCSRFToken(): bool { return true; }
function redirect(string $url): never { throw new RuntimeException($url, 302); }
function showError(string $error, int $code): never { throw new RuntimeException($error, $code); }
function getDatabase(): ?PDO { return $GLOBALS['pdo']; }
function getCurrentUser(): array { return ['id' => 9, 'username' => '示例作者', 'role' => 'user', 'status' => 'active']; }
function writeLog(...$args): void {}
function env($key, $default) { return $default; }

date_default_timezone_set('Asia/Shanghai');
checkForum(formatTime(gmdate('Y-m-d H:i:s')) === '刚刚', 'UTC 时间应按实际经过时间展示');
checkForum(formatTime(gmdate('Y-m-d H:i:s', time() - 4500)) === '1小时前', '相对时间不应重复计算时差');
$current_user = getCurrentUser();
$_GET = ['tab' => 'latest'];
$pdo = new ForumFixture([[], []]);
require __DIR__ . '/../zhongkao/includes/home-controller.php';
$directoryQueries = array_values(array_filter(array_column($pdo->calls, 0),
    static fn(string $sql): bool => (bool)preg_match('/FROM\s+categories\b/i', $sql)));
checkForum(!$homeLoadFailed && $all_categories === [] && count($directoryQueries) === 1
    && !preg_match('/description|seo_title|\*/i', $directoryQueries[0]), '首页只读取一次版块导航，跳过介绍和 SEO 字段');

$pdo = new ForumFixture([[['id' => 4, 'slug' => 's', 'name' => 'N', 'thread_count' => 0]],
    ['description' => 'D', 'seo_title' => 'T', 'seo_description' => 'S']]);
$nav = getAllActiveCategories(withSlug: true, withMetadata: false);
$meta = getCategoryMetadata(4);
checkForum($nav === [['id' => 4, 'slug' => 's', 'name' => 'N', 'thread_count' => 0]]
    && $meta === ['description' => 'D', 'seo_title' => 'T', 'seo_description' => 'S']
    && !preg_match('/description|seo_title|seo_description|\*/i', $pdo->calls[0][0])
    && str_contains($pdo->calls[1][0], 'SELECT description, seo_title, seo_description FROM categories WHERE id = ? LIMIT 1')
    && $pdo->calls[1][1] === [4], '版块页只读取当前版块的介绍和 SEO 字段');

$category = ['id' => 2, 'is_active' => 1];
$pdo = new ForumFixture([$current_user, $category, 1, 1, 1, 1, 1]);
$newPost = createThread('示例投稿', '普通用户首次投稿应该进入待审', '', 9, 2);
checkForum($newPost['thread_id'] === 61 && $newPost['pending_review'] && $pdo->calls[2][1][5] === 'reviewing', '普通用户首次投稿进入待审');
foreach ([1, 0] as $affected) {
    $pdo = new ForumFixture([$current_user, $category, 2, $affected, 1, 1]);
    $result = createThread('测试稿', '这是一篇可以重投的测试稿件', '', 9, 2, ['resubmit_id' => 31, 'review_id' => 88]);
    if (!$affected) {
        checkForum(!$result['success'] && $pdo->state === 'rolled back' && count($pdo->calls) === 4, '旧稿重投必须回滚');
        continue;
    }
    checkForum($result['pending_review'] && $result['thread_id'] === 31 && $pdo->state === 'committed', '重投应保留原编号并待审');
    checkForum(array_slice($pdo->calls[3][1], -4) === [31, 9, 31, 88], '重投应限定原稿、作者、审核轮次');
    checkForum($pdo->calls[4][1] === ['thread', 31, 9, 'pending', null, 'rejected', 'reviewing'], '重投应记录待审状态');
}

$pdo = new ForumFixture([['id' => 31, 'status' => 'normal', 'is_locked' => 1]]);
checkForum(!addReply(31, 9, '示例')['success'] && $pdo->state === 'rolled back', '锁帖不接受回复');

$rows = [['id' => 51, 'user_id' => 9, 'created_at' => '2026-12-17 11:00:00']];
$emptyCalls = $pageCalls = [];
foreach ([0, 51] as $target) {
    $pdo = new ForumFixture($target ? [0, 0, []] : [0, []]);
    $detail = getThreadReplies(31, 9, 20, $target);
    checkForum($detail === ['replies' => [], 'pages' => 0, 'total' => 0, 'current_page' => 1], '无公开回复应回到第一页');
    checkForum(str_contains($pdo->calls[0][0], "COUNT(*) FROM replies WHERE thread_id = ? AND status = 'normal'")
        && $pdo->calls[0][1] === [31], '应按本帖公开回复计数');
    $emptyCalls[] = count($pdo->calls);

    $pdo = new ForumFixture($target ? [21, 20, $rows] : [21, $rows]);
    $detail = getThreadReplies(31, $target ? 1 : 2, 20, $target);
    checkForum($detail === ['replies' => $rows, 'pages' => 2, 'total' => 21, 'current_page' => 2]
        && end($pdo->calls)[1] === [31, 20, 20], '翻页和定位都应取到第 2 页的第 21 条回复');
    $pageCalls[] = count($pdo->calls);
}
$pdo = new ForumFixture([]);
checkForum(getThreadReplies(31) === ['replies' => [], 'pages' => 0, 'total' => null, 'failed' => true], '计数失败不是空回复');
$replyCounts = 'getThreadReplies statements (page,target): empty=' . implode(',', $emptyCalls) . ' populated=' . implode(',', $pageCalls);
checkForum($emptyCalls === [1, 1] && $pageCalls === [2, 3], "仅空回复应省去定位和列表查询: $replyCounts");

$pdo = new ForumFixture([20, []]);
$detail = getThreadReplies(31, 2);
checkForum($detail['current_page'] === 1 && $detail['total'] === 20, '删到 20 条自动回第一页');
$_GET = ['p' => 2];
$pdo = new ForumFixture([21, [['id' => 51, 'thread_id' => 31]]]);
require __DIR__ . '/../zhongkao/includes/user-replies-data.php';
checkForum($data['total'] === 21 && $data['current'] === 2 && str_contains($pdo->calls[1][0], 'LIMIT 20 OFFSET 20'), '我的回复能翻到第 21 条');
$pdo = new ForumFixture([21, [['id' => 31, 'title' => '已拒稿件', 'is_sticky' => 0, 'is_essence' => 0, 'created_at' => '2026-12-17', 'reply_count' => 0, 'status' => 'rejected', 'reason' => '补上<例子>']]]);
require __DIR__ . '/../zhongkao/includes/user-threads-data.php';
ob_start();
require __DIR__ . '/../zhongkao/user/threads.php';
$html = ob_get_clean();
checkForum(str_contains($pdo->calls[1][0], 'LIMIT 20 OFFSET 20') && str_contains($html, '共 21 个帖子') && str_contains($html, '补上&lt;例子&gt;') && str_contains($html, '/example/post.html?resubmit=31'), '个人历史翻页及拒稿原因');

$page = 'threads';
$page_titles = ['threads' => '我的帖子'];
ob_start();
require __DIR__ . '/../zhongkao/user/common/pagination.php';
$html = ob_get_clean();
checkForum(str_contains($html, 'rel="prev" href="/example/space-threads-1.html"')
    && str_contains($html, 'aria-current="page">2</strong>') && !str_contains($html, 'rel="next"'), '创作中心末页应保留栏目和当前页');

checkForum(forumTopicPreview("## 自测\n\n先算一遍。\n\n## 参考答案\n\n答案是 9。") === '先算一遍。', '列表摘要不应提前显示后续段落的答案');
$topics = [[
    'id' => 31, 'title' => '标题<示例>', 'is_sticky' => 0, 'is_essence' => 0, 'created_at' => '2026-12-17',
    'content' => "## 练习目录\n\n1. [检查<括号>](thread.php?external_id=pack:example\n2. [换算](thread.php?external_id=pack:example:topic:template)",
    'username' => '作者', 'avatar_url' => null, 'reply_count' => 1, 'view_count' => 1234,
]];
$page = 3;
foreach ([['home', 'user', true], ['category', 'user', false], ['category', 'admin', true], ['search', 'user', false]] as [$listType, $role, $visible]) {
    $forumViewer = ['role' => $role];
    ob_start();
    require __DIR__ . '/../zhongkao/includes/forumdisplay-list.php';
    $html = ob_get_clean();
    $destination = threadUrl(31, 1, $listType === 'category' ? 3 : 1);
    checkForum(str_contains($html, $destination) && str_contains($html, '标题&lt;示例&gt;')
        && str_contains($html, '1,234 浏览') === $visible, "列表应保留来源页、转义标题并按权限显示浏览量 ($listType, $role)");
    checkForum(!str_contains($html, 'external_id=') && str_contains($html, '检查&lt;括号&gt; 换算') === ($listType !== 'search'),
        '列表摘要应保留链接文字、转义特殊字符，并隐藏完整或截断的链接地址');
}

$draft = ['title' => '投稿', 'content' => '这是一篇准备重投的测试正文', 'hidden_content' => "第一行\n第二行", 'category_id' => '2', 'review_id' => '88'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = ['resubmit' => '31'];
$_POST = $draft + ['submit_thread' => '', 'csrf_token' => 'test', 'resubmit_id' => '31'];
$pdo = new ForumFixture([$draft, [$category], $current_user, $category, 2, 1, 1, 1]);
try {
    require __DIR__ . '/../zhongkao/includes/post-controller.php';
    throw new RuntimeException('重投后没有跳转');
} catch (RuntimeException $e) {
    checkForum($e->getCode() === 302 && $e->getMessage() === '/example/thread-31-1-1.html', '重投后应回到本站原稿');
}
checkForum($pdo->calls[5][1][2] === "第一行\n第二行", '重投应保留多行隐藏内容');

$_GET = ['external_id' => 'pack:example:topic:template'];
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/example/thread.php';
$_SERVER['REQUEST_URI'] = '/example/thread.php?external_id=' . $_GET['external_id'];
$pdo = new ForumFixture([31]);
try {
    require __DIR__ . '/../zhongkao/includes/thread-controller.php';
    throw new RuntimeException('旧索引未跳转');
} catch (RuntimeException $e) {
    checkForum($e->getCode() === 302 && $e->getMessage() === '/example/thread-31-1-1.html' && count($pdo->calls) === 1, '索引应跳转到本站帖子且不重复增加浏览量');
}
checkForum(str_contains($pdo->calls[0][0], "status = 'normal'") && $pdo->calls[0][1] === [$_GET['external_id']], '索引只匹配已公开内容');
checkForum(str_contains(rawurldecode(renderMarkdown('[示例](thread.php?external_id=pack:example:topic:template)')), 'href="thread.php?external_id=pack:example:topic:template"'), 'Markdown 中的相对索引链接可用');
$pdo = new ForumFixture([[['external_id' => 'pack:example:topic:template', 'id' => 31]]]);
$links = forumThreadLinks(renderMarkdown('[示例](thread.php?external_id=pack:example:topic:template) [下架](thread.php?external_id=gone) [另一站](/other/thread.php?external_id=gone)'));
checkForum(str_contains($links, 'href="/example/thread-31-1-1.html"') && str_contains($links, 'href="thread.php?external_id=gone"')
    && str_contains($links, 'href="/other/thread.php?external_id=gone"') && count($pdo->calls) === 1
    && str_contains($pdo->calls[0][0], "status = 'normal'") && $pdo->calls[0][1] === ['pack:example:topic:template', 'gone'], '批量转换本站公开索引并保留原有备用链接');

$_GET = ['id' => 31, 'page' => 1, 'prevpage' => 3];
$_SERVER['REQUEST_URI'] = '/example/thread-31-1-3.html';
foreach ([503 => null, 404 => new ForumFixture([false])] as $expected => $pdo) {
    try {
        require __DIR__ . '/../zhongkao/includes/thread-controller.php';
        throw new RuntimeException('帖子读取失败应停止渲染');
    } catch (RuntimeException $e) {
        checkForum($e->getCode() === $expected, '帖子不可见和数据库故障应返回不同状态码');
    }
}
$pdo = new ForumFixture([['id' => 31, 'user_id' => 9, 'status' => 'normal', 'view_count' => 1, 'reply_count' => 0], 1, 0, []]);
require __DIR__ . '/../zhongkao/includes/thread-controller.php';
checkForum($threadUrl === '/example/thread-31-1-3.html' && $thread_id === 31 && $has_replied, '本站索引应打开原帖并保留作者权限和版块页码');

$_GET = ['page' => 'notices'];
$pdo = new ForumFixture([1, [['kind' => 'activity', 'created_at' => '2026-12-17', 'title' => '新消息', 'thread_id' => 31, 'reply_id' => 51, 'action' => 'new_reply']]]);
require __DIR__ . '/../zhongkao/includes/user-center-controller.php';
ob_start();
require __DIR__ . '/../zhongkao/user/notices.php';
$html = ob_get_clean();
checkForum(str_contains($html, '/example/thread-31-1-1.html?reply_id=51#reply-51'), '新回复应指向本站回复锚点');
checkForum(max(array_map('strlen', array_filter($avatarChoices))) <= 255, '头像应符合现有字段长度');

$_GET = ['page' => 'profile'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'update_profile', 'avatar' => '深蓝', 'csrf_token' => 'test'];
foreach ([null, $avatarChoices['深蓝']] as $stored) {
    $pdo = new ForumFixture([1, $stored, []]);
    require __DIR__ . '/../zhongkao/includes/user-center-controller.php';
    checkForum($stored === null ? ($message === '' && $pdo->state === 'rolled back') : ($current_user['avatar_url'] === $stored && $pdo->state === 'committed'), '头像读回一致才能报成功');
}

$_GET = ['q' => '摄影', 'page' => 2];
$pdo = new ForumFixture([]);
require __DIR__ . '/../zhongkao/includes/search-controller.php';
checkForum($searchFailed && $query === '摄影' && $page === 2 && http_response_code() === 503, '读取失败须保留搜索条件');
$pdo = new ForumFixture([0, []]);
checkForum(searchThreadsByTitle('摄影')['total'] === 0, '空结果应与读取失败区分');
$pdo = new ForumFixture([0, []]);
searchThreadsByTitle('折扣50%_!');
foreach ($pdo->calls as [$sql, $params]) {
    checkForum(str_contains($sql, "LIKE ? ESCAPE '!'") && $params[0] === '%折扣50!%!_!!%', '搜索计数与列表都应按原文匹配符号');
}
echo "PASS forum front fixtures\nPASS $replyCounts\n";
