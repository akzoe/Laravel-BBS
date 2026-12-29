<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const ADMIN_INIT = true;
const MVP_INIT = true;
const ADMIN_ITEMS_PER_PAGE = 6;
const SITE_URL = 'https://forum.invalid';
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/admin/common/render.php';

function adminPageDatabase(): PDO { return $GLOBALS['db']; }
function adminCSRFField(): string { return ''; }

$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT);
    CREATE TABLE threads(id INTEGER PRIMARY KEY, title TEXT);
    CREATE TABLE replies(id INTEGER PRIMARY KEY, user_id INTEGER, thread_id INTEGER, content TEXT, status TEXT, created_at TEXT);
    INSERT INTO users VALUES (1, '作者');
    INSERT INTO threads VALUES (1, '主题')");
$bodies = [
    1 => str_repeat("中🙂e\u{0301}", 5000) . '末尾关键词',
    2 => str_repeat('甲', 49) . '<b>乙</b>' . str_repeat('丙', 100),
    3 => str_repeat('丁', 49) . "\0戊" . str_repeat('己', 100),
    4 => '1 < 2 ' . str_repeat('庚', 100),
    5 => str_repeat('辛', 49) . "e\u{0301}<b>后文</b>\0",
    6 => '<i>短回复</i>',
    7 => '第二页',
    8 => '已删除的末尾关键词',
];
$insert = $db->prepare('INSERT INTO replies VALUES (?, 1, 1, ?, ?, ?)');
foreach ($bodies as $id => $body) {
    $status = [1 => 'reviewing', 8 => 'deleted'][$id] ?? 'normal';
    $insert->execute([$id, $body, $status, $id === 7 ? '2026-01-01' : '2026-01-02']);
}

$_GET = ['page' => 'replies'];
ob_start();
require __DIR__ . '/../zhongkao/admin/pages/replies.php';
$html = ob_get_clean();
if ($total !== 7 || array_column($replies, 'id') !== [6, 5, 4, 3, 2, 1]) {
    throw new RuntimeException('回复列表默认过滤、总数或排序错误');
}
foreach ($replies as $row) {
    $id = $row['id'];
    $body = $bodies[$id];
    $expected = mb_substr(strip_tags($body), 0, 50) . '...';
    if (!str_contains($html, "<td>$expected</td>")) throw new RuntimeException("回复 $id 预览变化");
    $projected = in_array($id, [1, 5], true) ? mb_substr($body, 0, 50) : $body;
    if ($row['content'] !== $projected) throw new RuntimeException("回复 $id 正文截取错误");
}
foreach ([
    [['page_num' => 99], 7, [7]],
    [['search' => '末尾关键词'], 1, [1]],
    [['search' => '末尾关键词', 'status' => 'deleted'], 1, [8]],
    [['search' => '作者', 'status' => 'reviewing'], 1, [1]],
] as [$_GET, $expectedTotal, $ids]) {
    require __DIR__ . '/../zhongkao/admin/includes/replies-data.php';
    if ($total !== $expectedTotal || array_column($replies, 'id') !== $ids) {
        throw new RuntimeException('回复全文搜索、状态过滤或翻页错误');
    }
}
echo "PASS · 单站回复管理预览、全文搜索、过滤和分页\n";
