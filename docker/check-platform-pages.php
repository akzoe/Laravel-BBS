<?php

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
define('MVP_INIT', true);
const PLATFORM_ACTOR_USERNAME = 'reviewer';
$platformCacheClears = [];
function platform_clear_pending_tasks_cache(PDO $db, string $site): void
{
    global $platformCacheClears;
    $platformCacheClears[] = $site;
}
require __DIR__ . '/platform/includes/admin-api/audit.php';
require __DIR__ . '/platform/includes/platform-settings.php';
require __DIR__ . '/platform/includes/admin-api/query.php';
require __DIR__ . '/platform/includes/admin-api/logs.php';
require __DIR__ . '/platform/includes/platform-categories.php';
require __DIR__ . '/platform/includes/admin-api/orders.php';
require __DIR__ . '/platform/includes/admin-api/threads.php';
require __DIR__ . '/platform/includes/admin-api/replies.php';
require __DIR__ . '/platform/includes/admin-api/invites.php';
require __DIR__ . '/platform/includes/page-helpers.php';

function check_platform(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class PlatformFixture extends PDO
{
    public array $values = [];
    public bool $corrupt = false;
    public array $item = ['id' => 1, 'content' => '原稿', 'status' => 'reviewing'];
    public array $reviews = [];
    private ?array $original = null;

    public function __construct(public int $size) {}
    public function inTransaction(): bool { return $this->original !== null; }
    public function beginTransaction(): bool { $this->original = $this->values; return true; }
    public function commit(): bool { $this->original = null; return true; }
    public function rollBack(): bool { $this->values = $this->original; return $this->commit(); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        return $this->prepare($query);
    }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            public function __construct(private PlatformFixture $db, private string $sql) {}
            public function execute(?array $params = null): bool
            {
                if (str_contains($this->sql, 'INSERT INTO site_settings')) {
                    [$name, $price, $sales] = $params;
                    $this->db->values = [
                        'invite_code_price' => ['setting_value' => $this->db->corrupt ? '0' : $price, 'setting_type' => 'number'],
                        'sales_enabled' => ['setting_value' => $sales, 'setting_type' => 'boolean'],
                        'site_name' => ['setting_value' => $name, 'setting_type' => 'string'],
                    ];
                } elseif (str_contains($this->sql, 'INSERT INTO moderation_logs')) {
                    $this->db->reviews[] = $params;
                } elseif (str_contains($this->sql, 'SET status = ?')) {
                    $this->db->item['status'] = $params[0];
                }
                return true;
            }
            public function fetchColumn(int $column = 0): mixed
            {
                return str_contains($this->sql, 'FROM users') ? 10 : $this->db->item['status'];
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): array
            {
                return str_contains($this->sql, 'FROM payment_orders') ? ['total' => $this->db->size] : $this->db->item;
            }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                if ($mode === (PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC)) {
                    return $this->db->values;
                }
                check_platform((bool) preg_match('/LIMIT (\d+) OFFSET (\d+)/', $this->sql, $match), '订单查询没有分页');
                $ids = array_slice(range($this->db->size, 1), (int) $match[2], (int) $match[1]);
                return array_map(fn($id) => ['order_id' => $id], $ids);
            }
        };
    }
}

function platform_db(stdClass $site): PDO
{
    $size = $site->size;
    if ($size < 0) {
        throw new RuntimeException('offline');
    }
    return new PlatformFixture($size);
}

function pool_site_errors(): array { return ['bad' => '损坏']; }
function platform_api_response(int $status, array $body): void { $GLOBALS['page_result'] = $body; }

$sites = array_map(static fn (int $size) => (object) ['size' => $size], ['z' => 2, 'a' => 101, 'offline' => -1]);
$keys = [];
foreach ([1, 2] as $page) {
    $_GET = ['page' => (string) $page, 'per_page' => '100'];
    platform_admin_all_orders('listAllOrders', $sites);
    check_platform($page_result['total'] === 103 && $page_result['pages'] === 2, '订单总数错误');
    check_platform($page_result['partial'] && isset($page_result['site_errors']['bad'], $page_result['site_errors']['offline']), '故障站未报告');
    foreach ($page_result['orders'] as $order) {
        $keys[] = $order['site'] . $order['order_id'];
    }
}
check_platform(count($keys) === 103 && count(array_unique($keys)) === 103 && array_slice($keys, -3) === ['a1', 'z2', 'z1'], '跨站分页丢失或重复');

$db = new PlatformFixture(0);
$old = read_site_settings($db, 'a');
$first = save_site_settings($db, '甲', '2.01', '0', 'a', $old['version']);
foreach (['conflict' => DomainException::class, 'corrupt' => RuntimeException::class] as $case => $expected) {
    $db->corrupt = $case === 'corrupt';
    try {
        save_site_settings($db, '乙', '19.99', '1', 'a', ($db->corrupt ? $first : $old)['version']);
        throw new LogicException('写入应失败');
    } catch (Throwable $e) {
        check_platform($e instanceof $expected && !$db->inTransaction() && read_site_settings($db, 'a') === $first, '设置冲突或回滚错误');
    }
}
foreach (['thread', 'reply'] as $type) {
    $db = new PlatformFixture(0);
    $_POST = ['decision' => 'reject', 'reason' => '请补充出处', 'version' => platform_review_version('a', $type, $db->item)];
    $db->item['content'] = '改稿';
    try {
        platform_submit_review($db, 'a', $type, 1);
        throw new LogicException('改稿后仍可用旧页面审核');
    } catch (DomainException $e) {
        check_platform($db->reviews === [], '改稿后错误记录审核');
    }
    $_POST['version'] = platform_review_version('a', $type, $db->item);
    $clearsBefore = count($platformCacheClears);
    foreach (['b', 'a', 'a'] as $step => $site) {
        try {
            platform_submit_review($db, $site, $type, 1);
            check_platform($step === 1, '跨站或重复审核成功');
        } catch (DomainException $e) {
            check_platform($step !== 1, '本站审核失败');
        }
    }
    check_platform($db->reviews === [[$type, 1, 10, '请补充出处']] && $db->item['status'] === 'rejected', '拒绝原因或状态错误');
    check_platform(count($platformCacheClears) === $clearsBefore + 1 && end($platformCacheClears) === 'a',
        '平台审核成功后未清除本站待审核缓存');
}
echo "PASS platform pagination, partial results, settings rollback and moderation (no database)\n";

$inviteDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$inviteDb->exec("CREATE TABLE invite_codes(
    id INTEGER PRIMARY KEY, code TEXT, order_id TEXT, amount TEXT, status TEXT,
    used_by TEXT, used_at TEXT, created_at TEXT, recipient_user_id INTEGER)");
$inviteInsert = $inviteDb->prepare('INSERT INTO invite_codes VALUES (?, ?, NULL, ?, ?, ?, ?, ?, NULL)');
foreach ([
    [1, 'A1', '0.00', 'active', null, null, '2026-01-01 00:00:00'],
    [2, 'A2', '0.00', 'active', 'alice', null, '2026-01-02 00:00:00'],
    [3, 'A3', '0.00', 'active', null, '2026-01-03 00:00:00', '2026-01-03 00:00:00'],
    [4, 'A4', '0.00', 'active', 'alice', '2026-01-04 00:00:00', '2026-01-04 00:00:00'],
    [5, 'U5', '2.00', 'used', 'alice', '2026-01-05 00:00:00', '2026-01-05 00:00:00'],
    [6, 'U6', '2.00', 'used', '', '2026-01-06 00:00:00', '2026-01-06 00:00:00'],
    [7, 'R7', '0.00', 'revoked', 'bob', null, '2026-01-07 00:00:00'],
    [8, 'H8', '2.00', 'refund_hold', null, null, '2026-01-08 00:00:00'],
] as $row) {
    $inviteInsert->execute($row);
}
$inviteDb->exec("INSERT INTO invite_codes VALUES (9, 'A9', NULL, '0.00', 'active', NULL, NULL, '2026-01-09', 7)");
$filterCases = [
    'active' => [1],
    'inconsistent' => [9, 4, 3, 2],
    'used' => [6, 5],
    'revoked' => [7],
    'refund_hold' => [8],
    'expired' => [],
    'inactive' => [],
];
foreach ($filterCases as $status => $expectedIds) {
    $_GET = ['status' => $status, 'page' => '1', 'per_page' => '100'];
    platform_admin_invite_read_ops('listInviteCodes', $inviteDb, 'a');
    check_platform(
        array_column($page_result['invites'], 'id') === $expectedIds
            && $page_result['total'] === count($expectedIds)
            && array_column($page_result['invites'], 'status') === array_fill(0, count($expectedIds), $status),
        "邀请码状态筛选 {$status} 错误"
    );
}
$_GET = ['status' => 'used'];
platform_admin_invite_read_ops('exportInviteCodes', $inviteDb, 'a');
check_platform(array_column($page_result['invites'], 'id') === [6, 5] && $page_result['total'] === 2
    && $page_result['exported'] === 2, '邀请码状态导出错误');
$inviteDb->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username);
    INSERT INTO users VALUES (1,'reviewer');
    CREATE TABLE operation_logs(user_id INTEGER, username, action, target_type, target_id INTEGER, details, ip_address, user_agent)");
$platform_test_input = ['ids' => [1, 9]];
platform_admin_invite_write_ops('batchDeleteInviteCodes', $inviteDb, 'a');
unset($platform_test_input);
check_platform($page_result['deleted'] === 1 && $inviteDb->query('SELECT id FROM invite_codes WHERE id IN (1,9)')->fetchColumn() === 9,
    '已有领用账号的码不能按未使用码删除');
echo "PASS platform invite status filters preserve effective status and ordering\n";

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE threads(id INTEGER PRIMARY KEY, title TEXT);
    CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT);
    CREATE TABLE replies(id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, content TEXT,
        status TEXT, created_at TEXT, updated_at TEXT);
    INSERT INTO threads VALUES(1, '标题');
    INSERT INTO users VALUES(1, '作者')");
$insert = $db->prepare("INSERT INTO replies VALUES(?, ?, 1, ?, ?, '2026-01-01', '2026-01-02')");
$prefix = str_repeat('字', 199) . '📝';
$content = $prefix . str_repeat('尾', 19790) . 'needle';
foreach (range(1, 100) as $id) {
    $insert->execute([$id, 1, $content, 'reviewing']);
}
$insert->execute([101, 1, $content, 'deleted']);
$insert->execute([102, 2, $content, 'reviewing']);
$insert->execute([103, 1, $prefix, 'reviewing']);

$_GET = ['thread_id' => '1', 'status' => 'reviewing', 'search' => 'needle', 'per_page' => '100'];
memory_reset_peak_usage();
$start = memory_get_usage();
platform_admin_reply_read_ops('listReplies', $db, 'a');
$peak = memory_get_peak_usage() - $start;
check_platform($page_result['total'] === 100 && array_column($page_result['replies'], 'id') === range(100, 1),
    '回复全文检索、筛选或排序错误');
foreach ($page_result['replies'] as $row) {
    check_platform(array_keys($row) === ['id', 'thread_id', 'thread_title', 'user_id', 'username',
        'status', 'created_at', 'updated_at', 'content_excerpt'] && $row['content_excerpt'] === $prefix,
        '回复摘要字段顺序或字符边界错误');
}
// The page contains about 6 MB of bodies, but only 60 KB of excerpts.
check_platform($peak < 2_000_000, "listReplies loaded full replies (peak increase $peak bytes)");
$_GET = ['id' => '1'];
platform_admin_reply_read_ops('getReply', $db, 'a');
$detail = platform_reply_detail($db, 1);
check_platform($page_result['reply'] === $detail && $detail['content'] === $content, '回复详情丢失正文');
$db->exec("UPDATE replies SET content = content || '改' WHERE id = 1");
check_platform(platform_review_version('a', 'reply', $detail) !== platform_review_version('a', 'reply', platform_reply_detail($db, 1)),
    '摘要之后的改稿没有改变审核版本');
echo "PASS listReplies bounded excerpts, full-text filter, detail and review version (peak increase $peak bytes)\n";

function platform_api_input(array $spec): array
{
    if (isset($GLOBALS['platform_test_input'])) {
        return $GLOBALS['platform_test_input'];
    }
    // Already de-duplicated by the API. Include missing and non-reviewing IDs.
    return ['ids' => [3, 2, 99, 6, 4, 5, 1]];
}

final class BatchApprovalStatement extends PDOStatement
{
    public static array $audit_sizes = [];

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if (str_contains($this->queryString, 'INSERT INTO moderation_logs')) {
            self::$audit_sizes[] = $this->rowCount();
        }
        return $ok;
    }
}

final class ReplyModerationStatement extends PDOStatement
{
    public static array $queries = [];

    public function execute(?array $params = null): bool
    {
        self::$queries[] = [$this->queryString, $params];
        return parent::execute($params);
    }
}

foreach (['thread' => 'threads', 'reply' => 'replies'] as $type => $table) {
    $db = new class('sqlite::memory:') extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            // Give the locking read a fixed order different from the request in SQLite.
            return parent::prepare(str_replace([' FOR UPDATE', 'UPDATE threads t SET'],
                [' ORDER BY id DESC', 'UPDATE threads AS t SET'], $query), $options);
        }
    };
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BatchApprovalStatement::class]);
    $db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username);
        INSERT INTO users VALUES (10, 'reviewer');
        CREATE TABLE threads(id INTEGER PRIMARY KEY, status, reply_count INTEGER DEFAULT 1, updated_at);
        INSERT INTO threads(id, status) VALUES (1,'reviewing'),(2,'normal'),(3,'reviewing'),
            (4,'rejected'),(5,'reviewing'),(6,'deleted');
        CREATE TABLE replies(id INTEGER PRIMARY KEY, status, thread_id INTEGER);
        INSERT INTO replies SELECT id, status, 1 FROM threads;
        CREATE TABLE moderation_logs(id INTEGER PRIMARY KEY, content_type, content_id INTEGER, user_id INTEGER,
            action, old_status, new_status, reason, created_at DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE operation_logs(user_id INTEGER, username, action, target_type, target_id INTEGER, details, ip_address, user_agent)");
    $write = "platform_admin_{$type}_write_ops";
    $operation = 'batchApprove' . ucfirst($table);
    $statuses = fn() => $db->query("SELECT status FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $reply_count = fn() => $db->query('SELECT reply_count FROM threads WHERE id = 1')->fetchColumn();
    $before = $statuses();
    foreach (['moderation_logs' => 'WHEN NEW.content_id = 3', 'operation_logs' => ''] as $log => $when) {
        $db->exec("CREATE TRIGGER fail_mid_batch BEFORE INSERT ON $log $when
            BEGIN SELECT RAISE(ABORT, 'injected audit failure'); END");
        try {
            $write($operation, $db, 'a');
            throw new LogicException("缺少 $log 仍提交 $table");
        } catch (PDOException $e) {
            check_platform(str_contains($e->getMessage(), 'injected audit failure') && !$db->inTransaction()
                && $statuses() === $before && $reply_count() === 1
                && !$db->query('SELECT COUNT(*) FROM moderation_logs')->fetchColumn()
                && !$db->query('SELECT COUNT(*) FROM operation_logs')->fetchColumn(), "$table $log 回滚错误");
        }
        $db->exec('DROP TRIGGER fail_mid_batch');
    }
    BatchApprovalStatement::$audit_sizes = [];
    foreach ([3, 0] as $updated) {
        $clearsBefore = count($platformCacheClears);
        $write($operation, $db, 'a');
        check_platform(!$db->inTransaction() && $page_result === ['site' => 'a', 'requested' => 7, 'updated' => $updated]
            && $statuses() === ['normal', 'normal', 'normal', 'rejected', 'normal', 'deleted']
            && $reply_count() === ($type === 'reply' ? 4 : 1), "$table 审核或重试结果错误");
        check_platform(count($platformCacheClears) === $clearsBefore + ($updated > 0 ? 1 : 0),
            "$table 批量审核清除缓存次数错误");
    }
    check_platform(BatchApprovalStatement::$audit_sizes === [3], "$table 批量审核应一次写入三条审核日志");
    $logs = $db->query('SELECT content_type, content_id, user_id, action, old_status, new_status, reason
        FROM moderation_logs ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    check_platform($logs === array_map(fn($id) => [$type, $id, 10, 'approved', 'reviewing', 'normal', null], [5, 3, 1]),
        "$table 审核日志内容或顺序错误");
    $ops = $db->query('SELECT user_id, username, action, target_type, target_id, details FROM operation_logs')->fetchAll(PDO::FETCH_NUM);
    check_platform($ops === [[10, 'reviewer', $type === 'thread' ? 'batchApproveThreads' : 'batch_approve_replies', $type, 0,
        '{"requested":7,"updated":3,"via":"platform_api"}']], "$table 批量操作日志错误");
    echo "PASS $operation one audit insert, locked order, rollback and stale retry\n";
}

$replyDb = new class('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$replyDb->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ReplyModerationStatement::class]);
$replyDb->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username);
    INSERT INTO users VALUES (10, 'reviewer');
    CREATE TABLE categories(id INTEGER PRIMARY KEY, slug, name);
    INSERT INTO categories VALUES (1, 'test', '测试');
    CREATE TABLE threads(id INTEGER PRIMARY KEY, title, content, hidden_content, tags, external_id,
        category_id INTEGER, user_id INTEGER, status, reply_count INTEGER, view_count INTEGER DEFAULT 0,
        is_anonymous INTEGER DEFAULT 0, is_locked INTEGER DEFAULT 0, is_sticky INTEGER DEFAULT 0,
        is_essence INTEGER DEFAULT 0, is_premium INTEGER DEFAULT 0, created_at, updated_at);
    INSERT INTO threads(id,title,status,reply_count,updated_at) VALUES
        (1,'一','normal',1,'2026-01-01'),(2,'二','normal',1,'2026-01-01'),
        (3,'三','normal',0,'2026-01-01');
    CREATE TABLE replies(id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, content TEXT,
        status TEXT, created_at TEXT, updated_at TEXT);
    INSERT INTO replies VALUES
        (1,1,10,'正常一','normal','2026-01-01','2026-01-01'),
        (2,1,10,'待审二','reviewing','2026-01-01','2026-01-01'),
        (3,1,10,'拒绝三','rejected','2026-01-01','2026-01-01'),
        (4,1,10,'待审四','reviewing','2026-01-01','2026-01-01'),
        (5,2,10,'待审五','reviewing','2026-01-01','2026-01-01'),
        (6,2,10,'回收站六','deleted','2026-01-01','2026-01-01'),
        (7,2,10,'正常七','normal','2026-01-01','2026-01-01'),
        (8,3,10,'待审八','reviewing','2026-01-01','2026-01-01'),
        (9,3,10,'待审九','reviewing','2026-01-01','2026-01-01'),
        (10,3,10,'拒绝十','rejected','2026-01-01','2026-01-01');
    CREATE TABLE moderation_logs(id INTEGER PRIMARY KEY, content_type, content_id INTEGER, user_id INTEGER,
        action, old_status, new_status, reason, created_at DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE operation_logs(id INTEGER PRIMARY KEY, user_id INTEGER, username, action, target_type, target_id INTEGER,
        details, ip_address, user_agent, created_at DEFAULT CURRENT_TIMESTAMP)");
$replyCounts = fn() => $replyDb->query('SELECT reply_count FROM threads ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$deltaQueries = fn() => array_values(array_filter(ReplyModerationStatement::$queries,
    fn($query) => str_contains($query[0], 'reply_count = reply_count + CASE id')));

$GLOBALS['platform_test_input'] = ['ids' => [2, 7, 2, 99, 4, 6, 3, 5]];
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('batchApproveReplies', $replyDb, 'a');
$queries = $deltaQueries();
check_platform($page_result === ['site' => 'a', 'requested' => 8, 'updated' => 3]
    && $replyCounts() === [3, 2, 0]
    && count($queries) === 1 && $queries[0][1] === [1, 2, 2, 1, 1, 2]
    && substr_count($queries[0][0], '?') === 6,
    'platform mixed duplicate batch approval counts');
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('batchApproveReplies', $replyDb, 'a');
check_platform($page_result['updated'] === 0 && $replyCounts() === [3, 2, 0] && $deltaQueries() === [],
    'platform stale batch retry must not change counts');

$GLOBALS['platform_test_input'] = ['ids' => [6]];
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('emptyTrashReplies', $replyDb, 'a');
check_platform($page_result['deleted'] === 1 && $replyCounts() === [3, 2, 0] && $deltaQueries() === [],
    'platform empty trash must not adjust counts');

$GLOBALS['platform_test_input'] = ['id' => 8, 'reason' => '请补充出处'];
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('rejectReply', $replyDb, 'a');
check_platform($page_result['reply']['status'] === 'rejected' && $replyCounts() === [3, 2, 0] && $deltaQueries() === [],
    'platform reject must not adjust counts');

$GLOBALS['platform_test_input'] = ['id' => 10];
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('deleteReply', $replyDb, 'a');
check_platform($page_result['reply']['status'] === 'deleted' && $replyCounts() === [3, 2, 0] && $deltaQueries() === [],
    'platform deleting non-public reply must not adjust counts');

$GLOBALS['platform_test_input'] = ['id' => 1];
ReplyModerationStatement::$queries = [];
platform_admin_reply_write_ops('deleteReply', $replyDb, 'a');
$queries = $deltaQueries();
check_platform($page_result['reply']['status'] === 'deleted' && $replyCounts() === [2, 2, 0]
    && count($queries) === 1 && $queries[0][1] === [1, -1, 1]
    && substr_count($queries[0][0], '?') === 3,
    'platform deleting public reply must decrement count');

$version = platform_review_version('a', 'reply', platform_reply_detail($replyDb, 9));
$replyDb->exec("UPDATE replies SET content = '改稿' WHERE id = 9");
$staleRejected = false;
try {
    platform_moderate_reply($replyDb, 9, 'normal', 'approve_reply', '', 'a', $version);
} catch (DomainException) {
    $staleRejected = true;
}
check_platform($staleRejected && $replyCounts() === [2, 2, 0]
    && $replyDb->query('SELECT status FROM replies WHERE id = 9')->fetchColumn() === 'reviewing',
    'platform stale version must not approve or count reply');
$version = platform_review_version('a', 'reply', platform_reply_detail($replyDb, 9));
platform_moderate_reply($replyDb, 9, 'normal', 'approve_reply', '', 'a', $version);
check_platform($replyCounts() === [2, 2, 1], 'platform fresh version approval count');
$retryRejected = false;
try {
    platform_moderate_reply($replyDb, 9, 'normal', 'approve_reply', '', 'a', $version);
} catch (DomainException) {
    $retryRejected = true;
}
check_platform($retryRejected && $replyCounts() === [2, 2, 1], 'platform stale approval retry must be idempotent');

$replyDb->exec("INSERT INTO replies VALUES
    (11,3,10,'待审十一','reviewing','2026-01-01','2026-01-01'),
    (12,3,10,'待审十二','reviewing','2026-01-01','2026-01-01')");
$replyDb->exec("CREATE TRIGGER fail_reply_delta BEFORE UPDATE OF reply_count ON threads WHEN OLD.id = 3
    BEGIN SELECT RAISE(ABORT, 'injected reply delta failure'); END");
$GLOBALS['platform_test_input'] = ['ids' => [11, 12]];
$deltaFailed = false;
try {
    platform_admin_reply_write_ops('batchApproveReplies', $replyDb, 'a');
} catch (PDOException $error) {
    $deltaFailed = str_contains($error->getMessage(), 'injected reply delta failure');
}
$replyDb->exec('DROP TRIGGER fail_reply_delta');
check_platform($deltaFailed && !$replyDb->inTransaction() && $replyCounts() === [2, 2, 1]
    && $replyDb->query('SELECT status FROM replies WHERE id IN (11,12) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        === ['reviewing', 'reviewing']
    && (int)$replyDb->query("SELECT COUNT(*) FROM moderation_logs WHERE content_id IN (11,12)")->fetchColumn() === 0,
    'platform delta failure must roll back statuses and audit');

$GLOBALS['platform_test_input'] = ['id' => 3];
platform_admin_thread_write_ops('deleteThread', $replyDb, 'a');
check_platform($page_result['thread']['status'] === 'deleted' && $replyCounts() === [2, 2, 1],
    'platform deleting thread must preserve reply visibility and count');
platform_admin_thread_write_ops('restoreThread', $replyDb, 'a');
check_platform($page_result['thread']['status'] === 'normal' && $replyCounts() === [2, 2, 1],
    'platform restoring thread must preserve reply visibility and count');
$replyDb->exec("INSERT INTO threads(id,title,status,reply_count,updated_at) VALUES (5,'五','normal',1,'2026-01-01');
    INSERT INTO replies VALUES (13,5,10,'正常十三','normal','2026-01-01','2026-01-01')");
$GLOBALS['platform_test_input'] = ['ids' => [5]];
platform_admin_thread_write_ops('batchDeleteThreads', $replyDb, 'a');
check_platform($page_result['updated'] === 1 && $replyCounts() === [2, 2, 1, 1]
    && $replyDb->query('SELECT status FROM threads WHERE id = 5')->fetchColumn() === 'deleted',
    'platform batch thread delete must preserve reply count');
platform_admin_thread_write_ops('emptyTrashThreads', $replyDb, 'a');
check_platform($page_result['deleted'] === 1
    && (int)$replyDb->query('SELECT COUNT(*) FROM threads WHERE id = 5')->fetchColumn() === 0
    && (int)$replyDb->query('SELECT COUNT(*) FROM replies WHERE thread_id = 5')->fetchColumn() === 0,
    'platform thread trash must remove replies with thread');

ReplyModerationStatement::$queries = [];
platform_adjust_reply_counts($replyDb, [1 => 0, 2 => 0]);
check_platform($deltaQueries() === [], 'platform zero deltas must not update threads');

echo "PASS platform reply moderation mixed transitions, exact counts, rollback and stale retries\n";

$replyDb->exec("INSERT INTO threads(id,status,reply_count) VALUES (20,'reviewing',0),(21,'reviewing',0),(22,'reviewing',0);
    INSERT INTO replies(id,thread_id,status) VALUES (20,1,'reviewing'),(21,1,'reviewing')");
foreach (['thread', 'reply'] as $type) {
    $write = "platform_admin_{$type}_write_ops";
    foreach (['approve' => 20, 'reject' => 21] as $decision => $id) {
        $operation = $decision . ucfirst($type);
        $GLOBALS['platform_test_input'] = ['id' => $id];
        $clearsBefore = count($platformCacheClears);
        $write($operation, $replyDb, 'pilot');
        check_platform(array_slice($platformCacheClears, $clearsBefore) === ['pilot'], "$operation cleared the wrong site cache");
    }
}
echo "PASS platform single thread and reply decisions clear only the selected site's pending cache\n";

$GLOBALS['platform_test_input'] = ['ids' => [22]];
platform_admin_thread_write_ops('batchApproveThreads', $replyDb, 'a');
unset($GLOBALS['platform_test_input']);
foreach (['listOperationLogs', 'downloadLogs'] as $operation) {
    foreach (['batchApproveThreads', 'batchDeleteThreads', 'batch_approve_replies'] as $action) {
        $_GET = ['action' => $action, 'log_type' => 'operation'];
        platform_admin_log_ops($operation, $replyDb, 'a');
        check_platform(array_column($page_result['logs'], 'action') === [$action], "$operation failed to filter $action");
    }
    foreach (['action' => 'BAD', 'target_type' => 'batchApproveThreads'] as $field => $value) {
        $_GET = [$field => $value, 'log_type' => 'operation'];
        try {
            platform_admin_log_ops($operation, $replyDb, 'a');
            throw new LogicException("$operation accepted invalid $field");
        } catch (InvalidArgumentException) {}
    }
}
foreach (['listModerationLogs', 'downloadLogs'] as $operation) {
    $_GET = ['action' => 'batchApproveThreads', 'log_type' => 'moderation'];
    try {
        platform_admin_log_ops($operation, $replyDb, 'a');
        throw new LogicException("$operation accepted an operation-only moderation action");
    } catch (InvalidArgumentException) {}
}
echo "PASS platform operation log list and export filter recorded batch actions\n";

$slugs = array_map(fn($i) => "category-$i", range(1, 100));
$names = array_map(fn($i) => "栏目 $i", range(1, 100));
$blanks = array_fill(0, 4, '');
$categories = platform_default_categories([...$slugs, ...$blanks], [...$names, ...$blanks]);
check_platform(array_column($categories, 'slug') === $slugs && array_column($categories, 'name') === $names,
    'Default category form must preserve 100 populated rows and skip four blank rows');
foreach ([
    [[...$slugs, 'extra'], [...$names, '超限']],
    [[...$slugs, ...$blanks, ''], [...$names, ...$blanks, '']],
    [['extra'], ['']],
    [[''], ['缺少标识']],
] as [$invalidSlugs, $invalidNames]) {
    try {
        platform_default_categories($invalidSlugs, $invalidNames);
        throw new LogicException('Default categories accepted an extra or incomplete row');
    } catch (InvalidArgumentException) {}
}
echo "PASS platform default category form blank rows and populated limit\n";
