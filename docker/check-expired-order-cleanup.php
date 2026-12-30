<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
define('ADMIN_INIT', true);

function cleanup_expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class CleanupResponse extends RuntimeException
{
    public function __construct(public int $status, public array $body)
    {
        parent::__construct('cleanup response');
    }
}

final class CleanupStatement extends PDOStatement
{
    public array $params = [];

    public function __construct(private int $affected)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class CleanupDatabase extends PDO
{
    public bool $active = false;
    public int $commits = 0;
    public int $rollbacks = 0;
    public function inTransaction(): bool { return $this->active; }
    public function beginTransaction(): bool { return $this->active = true; }
    public function commit(): bool { ++$this->commits; $this->active = false; return true; }
    public function rollBack(): bool { ++$this->rollbacks; $this->active = false; return true; }
    public array $queries = [];
    public array $statements = [];

    public function __construct(private int $affected)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return $this->statements[] = new CleanupStatement($this->affected);
    }
}

function cleanup_assert_query(string $sql, string $label): void
{
    $flat = preg_replace('/\s+/', ' ', trim($sql));
    cleanup_expect(is_string($flat), "{$label} 查询无法读取");
    foreach ([
        "(po.status = 'cancelled' OR (po.status = 'pending' AND po.payment_type = 'fixture'))",
        'po.paid_at IS NULL',
        'po.created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        'NOT EXISTS (SELECT 1 FROM invite_codes ic WHERE ic.order_id = po.order_id)',
        'NOT EXISTS (SELECT 1 FROM local_checkout_receipts r WHERE r.order_id = po.order_id)',
        'NOT EXISTS (SELECT 1 FROM live_payment_receipts lr WHERE lr.order_id = po.order_id)',
        'NOT EXISTS (SELECT 1 FROM support_tickets st WHERE st.order_id = po.order_id)',
        'NOT EXISTS (SELECT 1 FROM support_tickets sc WHERE sc.claimed_order = po.order_id)',
        'NOT EXISTS (SELECT 1 FROM local_platform_order_reviews rv WHERE rv.order_id = po.order_id)',
    ] as $condition) {
        cleanup_expect(str_contains($flat, $condition), "{$label} 缺少条件：{$condition}");
    }
    cleanup_expect(
        preg_match('/support_tickets\s+\w+\s+WHERE\s+\w+\.order_id\s*=\s*po\.order_id\s+OR\b/i', $flat) !== 1,
        "{$label} 工单条件仍使用无法稳定走两个索引的 OR"
    );
}

function cleanup_matching_orders(string $sql): array
{
    $query = preg_replace(
        '/\ADELETE\s+\w+\s+FROM\s+payment_orders\s+\w+\s+WHERE\s+/i',
        '',
        trim($sql),
        1
    );
    cleanup_expect(is_string($query), '无法提取清理条件');
    $query = str_replace(
        'DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        "DATETIME('now', '-1 hour')",
        $query
    );
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('
        CREATE TABLE payment_orders (
            order_id TEXT PRIMARY KEY, status TEXT NOT NULL, payment_type TEXT NOT NULL,
            paid_at TEXT, created_at TEXT NOT NULL
        );
        CREATE TABLE invite_codes (order_id TEXT);
        CREATE TABLE local_checkout_receipts (order_id TEXT);
        CREATE TABLE live_payment_receipts (order_id TEXT);
        CREATE TABLE support_tickets (order_id TEXT, claimed_order TEXT NOT NULL);
        CREATE TABLE local_platform_order_reviews (order_id TEXT);
    ');
    $old = '2000-01-01 00:00:00';
    $fresh = gmdate('Y-m-d H:i:s');
    $orders = $db->prepare(
        'INSERT INTO payment_orders (order_id, status, payment_type, paid_at, created_at)
         VALUES (?, ?, ?, ?, ?)'
    );
    foreach ([
        ['delete-cancelled', 'cancelled', 'alipay_pc', null, $old],
        ['delete-pending', 'pending', 'fixture', null, $old],
        ['fresh', 'pending', 'fixture', null, $fresh],
        ['paid-at', 'cancelled', 'alipay_pc', $old, $old],
        ['invite', 'cancelled', 'alipay_pc', null, $old],
        ['local', 'cancelled', 'alipay_pc', null, $old],
        ['live', 'cancelled', 'alipay_pc', null, $old],
        ['ticket-order', 'cancelled', 'alipay_pc', null, $old],
        ['ticket-claimed', 'cancelled', 'alipay_pc', null, $old],
        ['review', 'cancelled', 'alipay_pc', null, $old],
        ['pending-other', 'pending', 'alipay_pc', null, $old],
    ] as $row) {
        $orders->execute($row);
    }
    foreach ([
        'invite_codes' => 'invite',
        'local_checkout_receipts' => 'local',
        'live_payment_receipts' => 'live',
        'local_platform_order_reviews' => 'review',
    ] as $table => $order) {
        $db->prepare("INSERT INTO $table (order_id) VALUES (?)")->execute([$order]);
    }
    $ticket = $db->prepare('INSERT INTO support_tickets (order_id, claimed_order) VALUES (?, ?)');
    $ticket->execute(['ticket-order', '']);
    $ticket->execute([null, 'ticket-claimed']);
    $rows = $db->query(
        "SELECT po.order_id FROM payment_orders po WHERE $query ORDER BY po.order_id"
    )->fetchAll(PDO::FETCH_COLUMN);
    return $rows;
}

$siteDatabase = new CleanupDatabase(7);
$GLOBALS['cleanup_site_database'] = $siteDatabase;
$GLOBALS['cleanup_site_log'] = null;

function getDatabase(): PDO
{
    return $GLOBALS['cleanup_site_database'];
}

function logAdminAction(string $action, ?string $targetType, ?int $targetId, array $details = []): bool
{
    if (!$GLOBALS['audit_ok']) return false;
    cleanup_expect(getDatabase()->inTransaction(), '审计必须和删除在同一事务');
    $GLOBALS['cleanup_site_log'] = [$action, $targetType, $targetId, $details];
    return true;
}

function jsonResponse(bool $success, string $message = '', mixed $data = null): never
{
    throw new CleanupResponse(200, compact('success', 'message', 'data'));
}

function writeLog(string $message, string $level, array $context): void {}

$_POST = ['action' => 'clear_expired_orders'];
$GLOBALS['audit_ok'] = false;
try {
    require __DIR__ . '/../zhongkao/admin/actions/system_actions.php';
    throw new RuntimeException('审计失败未返回');
} catch (CleanupResponse $response) {
    cleanup_expect(!$response->body['success'] && $siteDatabase->rollbacks === 1 && $siteDatabase->commits === 0
        && !$siteDatabase->active && $GLOBALS['cleanup_site_log'] === null, '审计失败未回滚');
}
$GLOBALS['audit_ok'] = true;
$siteDatabase->queries = $siteDatabase->statements = [];
try {
    require __DIR__ . '/../zhongkao/admin/actions/system_actions.php';
    throw new RuntimeException('站点清理接口未返回');
} catch (CleanupResponse $response) {
    cleanup_expect($response->body === [
        'success' => true,
        'message' => '成功清除过期订单',
        'data' => ['count' => 7],
    ], '站点清理响应不符');
}
cleanup_expect($siteDatabase->commits === 1 && !$siteDatabase->active, '重试未提交');
cleanup_expect(count($siteDatabase->queries) === 1, '站点清理应只执行一条删除语句');
cleanup_expect($siteDatabase->statements[0]->params === [], '站点清理不应传日期参数');
cleanup_assert_query($siteDatabase->queries[0], '站点清理');
$expectedCleanup = ['delete-cancelled', 'delete-pending'];
cleanup_expect(
    cleanup_matching_orders($siteDatabase->queries[0]) === $expectedCleanup,
    '站点清理语义不符'
);

function platform_api_input(array $spec): array
{
    cleanup_expect($spec === [], '平台清理不应接受输入字段');
    return [];
}

function platform_actor_id(PDO $db): int
{
    return 42;
}

function platform_transact(PDO $db, callable $fn): mixed
{
    return $fn();
}

function platform_log_operation(
    PDO $db,
    int $actor_id,
    string $action,
    string $target_type,
    int $target_id,
    array $details = []
): void {
    $GLOBALS['cleanup_platform_log'] = [$actor_id, $action, $target_type, $target_id, $details];
}

function platform_api_response(int $status, array $body): never
{
    throw new CleanupResponse($status, $body);
}

require __DIR__ . '/platform/includes/admin-api/orders.php';

$platformDatabase = new CleanupDatabase(9);
$GLOBALS['cleanup_platform_log'] = null;
try {
    platform_admin_order_ops('cleanupExpiredOrders', $platformDatabase, 'zhongkao');
    throw new RuntimeException('平台清理接口未返回');
} catch (CleanupResponse $response) {
    cleanup_expect($response->status === 200
        && $response->body === ['site' => 'zhongkao', 'deleted' => 9], '平台清理响应不符');
}
cleanup_expect(count($platformDatabase->queries) === 1, '平台清理应只执行一条删除语句');
cleanup_expect($platformDatabase->statements[0]->params === [], '平台清理不应传日期参数');
cleanup_assert_query($platformDatabase->queries[0], '平台清理');
cleanup_expect(
    cleanup_matching_orders($platformDatabase->queries[0]) === $expectedCleanup,
    '平台清理语义不符'
);
cleanup_expect($GLOBALS['cleanup_platform_log'] === [
    42, 'cleanup_expired_orders', 'payment_order', 0, ['deleted' => 9],
], '平台清理审计记录不符');

echo "PASS expired-order cleanup site/platform predicates, result, audit and query count\n";
