<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
define('MVP_INIT', true);
require __DIR__ . '/platform/includes/support-actions.php';
require __DIR__ . '/../zhongkao/includes/support.php';

function check_support(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

function reject_support(callable $operation, string $case): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($case);
}

$order = [
    'order_id' => 'ORDER-100', 'status' => 'paid', 'code_status' => 'active', 'used_by' => null, 'used_at' => null,
    'amount' => '2.01', 'code_amount' => '2.01', 'provider' => 'wechat', 'trade_id' => 'TRADE-1',
    'payment_type' => 'wechat_pc', 'paid_at' => '2026-01-01 05:00:00', 'receipt_paid_at' => '2026-01-01 05:00:00',
];
$open = ['status' => 'open', 'topic' => 'refund', 'order_id' => null, 'claimed_order' => $order['order_id']];
$form = [
    'action' => 'start', 'order_id' => $order['order_id'], 'verified_channel' => '1', 'verified_buyer' => '1',
    'provider' => 'wechat', 'amount' => '2.01', 'trade_id' => 'TRADE-1',
];
check_support(support_verified_order($open, $form) === 'ORDER-100', '已核对申请');
check_support(support_verify_payment($order, $open, $form) === 'wechat', '已核对支付');
foreach (['verified_buyer' => '', 'verified_channel' => '', 'order_id' => 'OTHER'] as $key => $value) {
    reject_support(fn() => support_verified_order($open, [$key => $value] + $form), '申请核验 ' . $key);
}
foreach (['trade_id' => 'OTHER', 'amount' => '2.00', 'provider' => 'alipay'] as $key => $value) {
    reject_support(fn() => support_verify_payment($order, $open, [$key => $value] + $form), '支付核验 ' . $key);
}
check_support(!isset(support_actions(['topic' => 'account'] + $open)['start']), '账号求助不能退款');
check_support(!isset(support_actions($open)['recover']), '退款申请不能取码');
$recovery = support_transition($order, 'recover');
check_support($recovery === SupportPaymentTransition::Recovered && $recovery->refundState() === null, '未用码可以找回');
foreach (['start', 'recover'] as $action) {
    $used = ['code_status' => 'used', 'used_at' => '2026-01-01 05:01:00'] + $order;
    $manual = support_transition($used, $action);
    check_support($manual === SupportPaymentTransition::Manual && $manual->refundState() === null, '已用码转人工');
}
$start = support_transition($order, 'start');
check_support($start === SupportPaymentTransition::Pending && $start->refundState() === RefundState::Pending, '冻结原码');
$held = ['status' => 'refund_pending', 'code_status' => 'refund_hold'] + $order;
foreach (['recover', 'start'] as $action) {
    reject_support(fn() => support_transition($held, $action), '退款中禁止取码与再次申请');
}
$pending = ['status' => 'pending', 'order_id' => 'ORDER-100', 'refund_ref' => 'REF-1'] + $open;
$result = ['action' => 'success', 'refund_ref' => 'REF-1', 'result_ref' => 'RESULT-1'] + $form;
check_support(support_verified_order($pending, $result) === 'ORDER-100', '核对退款申请');
foreach (['refund_ref' => 'REF-2', 'result_ref' => ''] as $key => $value) {
    reject_support(fn() => support_verified_order($pending, [$key => $value] + $result), '退款核验 ' . $key);
}
check_support(!isset(support_actions($pending)['close']), '冻结中不得结案');
$unknown = support_transition($held, 'unknown');
check_support($unknown === SupportPaymentTransition::Unknown && $unknown->refundState() === null, '未知不改订单和码');
check_support(support_transition($held, 'failure')->refundState() === RefundState::Failed, '失败后恢复');
check_support(support_transition($held, 'success')->refundState() === RefundState::Succeeded, '成功后作废');
$allowed = ['refund_pending' => 'refund_hold', 'refunded' => 'revoked', 'paid' => 'active'];
foreach (RefundState::cases() as $state) {
    check_support($allowed[$state->value] === $state->inviteStatus(), '订单状态和原码状态不匹配');
}
check_support(support_actions(['status' => 'success'] + $pending) === [], '退款成功不能重复处理');
reject_support(fn() => support_transition(['status' => 'refunded', 'code_status' => 'revoked'] + $order, 'failure'), '已退款不能恢复');

$zero = ['claimed_order' => '0'] + $open;
check_support(support_verified_order($zero, ['order_id' => '0'] + $form) === '0', '订单号 0 可核对');
reject_support(fn() => support_verified_order($zero, $form), '订单号 0 不等于未提供');
check_support(support_verified_order(['claimed_order' => ''] + $open, $form) === 'ORDER-100', '未提供订单号可补录');

$utc = static fn() => gmdate('Y-m-d H:i:s');
if (class_exists(PDO\Sqlite::class)) {
    $db = new PDO\Sqlite('sqlite::memory:');
    $db->createFunction('UTC_TIMESTAMP', $utc);
} else {
    $db = new PDO('sqlite::memory:');
    $db->sqliteCreateFunction('UTC_TIMESTAMP', $utc);
}
$_SESSION = [];
$request = ['topic' => 'refund', 'contact' => 'test@example.org', 'order_id' => '0', 'description' => '查订单'];
try {
    support_submit($db, $request);
    throw new RuntimeException('缺表时应写入失败');
} catch (PDOException) {
    check_support(empty($_SESSION['support_requests']), '失败后应允许立即重试');
}
$db->exec('CREATE TABLE support_tickets(ticket_no, receipt_hash, topic, contact, description, claimed_order, created_at, updated_at)');
$before = time();
support_submit($db, $request);
$key = array_key_first($_SESSION['support_requests']);
$expiry = $_SESSION['support_requests'][$key];
check_support($expiry >= $before + 10 && $expiry <= time() + 10, '判重窗口应为 10 秒');
support_submit($db, ['order_id' => ''] + $request);
foreach (['contact', 'order_id', 'description'] as $name) {
    $padded = [$name => " \t" . $request[$name] . "\n"] + $request;
    reject_support(fn() => support_submit($db, $padded), "交错提交去重 $name");
}
check_support($db->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn() === 2, '重复申请未写入');
$_SESSION['support_requests'][$key] = time();
support_submit($db, $request);
check_support($db->query("SELECT COUNT(*) FROM support_tickets WHERE claimed_order = '0'")->fetchColumn() === 2,
    '判重窗口结束可重新提交');
echo "PASS support, normalized duplicates, retry and zero order ID\n";

final class SupportQueueProbe extends PDO
{
    public string $sql = '';

    public function __construct() {}

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $this->sql = $query;
        return new class extends PDOStatement {
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return [['ticket_no' => 'ABCDEF0123456789']];
            }
        };
    }
}

$queue = new SupportQueueProbe();
check_support(support_ticket_list($queue, 1) === [['ticket_no' => 'ABCDEF0123456789']], '工单队列结果');
$sql = preg_replace('/\s+/', ' ', $queue->sql);
check_support(substr_count($sql, 'FORCE INDEX (support_queue)') === 9
    && substr_count($sql, 'LIMIT 26') === 10
    && substr_count($sql, 'UNION ALL') === 8
    && str_contains($sql, "WHERE status NOT IN ('open', 'manual', 'pending', 'unknown', 'success', 'failure', 'recovered', 'closed')")
    && str_contains($sql, 'ORDER BY p.grp, t.id DESC LIMIT 26 OFFSET 0'),
    '工单队列应按状态范围合并并保留旧状态');
support_ticket_list($queue, 100);
$sql = preg_replace('/\s+/', ' ', $queue->sql);
check_support(substr_count($sql, 'LIMIT 2501') === 9 && str_contains($sql, 'LIMIT 26 OFFSET 2475'),
    '工单队列分页边界');
support_ticket_list($queue, 201);
check_support(str_contains($queue->sql, 'FORCE INDEX (support_queue)'), '深页切换过早');
support_ticket_list($queue, 202);
check_support(!str_contains($queue->sql, 'UNION ALL') && !str_contains($queue->sql, 'FORCE INDEX')
    && str_contains($queue->sql, 'ORDER BY status IN (') && str_contains($queue->sql, 'OFFSET 5025'),
    '深页应回退原查询');
echo "PASS support queue indexed pagination and deep-page fallback\n";
