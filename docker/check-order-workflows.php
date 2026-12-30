<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MVP_INIT', true);
require __DIR__ . '/../zhongkao/includes/live_checkout.php';
require __DIR__ . '/platform/includes/support-actions.php';

const DB_NAME = 'sample_forum';
const SUBDIR = '/sample';
const ORDER_ID = '1234567890abcdef1234567890abcdef';
const TICKET_NO = 'ABCDEF0123456789';

function workflow_check(bool $ok, string $case): void
{
    if (!$ok) {
        throw new LogicException($case);
    }
}

function generateInviteCode(): string
{
    static $count = 0;
    return 'SAMPLE-' . ++$count;
}

function writeLog(string $message, string $level, array $context): void
{
    $GLOBALS['workflow_error'] = $context['error'];
}

final class WorkflowSample extends PDO
{
    public array $order = [
        'order_id' => ORDER_ID, 'payment_type' => 'wechat_official', 'amount' => '2.30', 'status' => 'paid',
        'paid_at' => '2026-12-17 00:04:00', 'receipt_paid_at' => '2026-12-17 00:06:00',
        'provider' => 'wechat', 'trade_id' => 'TRADE-1', 'code_id' => null, 'code' => null,
        'code_status' => null, 'code_amount' => null, 'used_by' => null, 'used_at' => null,
    ];
    public array $ticket = [
        'id' => 17, 'status' => 'open', 'topic' => 'recover', 'claimed_order' => ORDER_ID, 'revision' => 0,
        'order_id' => null, 'provider' => null, 'trade_id' => null, 'amount' => null, 'refund_ref' => null, 'result_ref' => null,
    ];
    public array $events = [];
    public bool $failEvent = false;
    public int $rollbacks = 0;
    private ?array $before = null;

    public function __construct(private string $digest) {}
    public function state(): array { return [$this->order, $this->ticket, $this->events]; }
    public function lastInsertId(?string $name = null): string { return (string) $this->order['code_id']; }
    public function branch(): self
    {
        workflow_check(!$this->inTransaction(), '只能复制已提交的状态');
        $copy = new self($this->digest);
        [$copy->order, $copy->ticket, $copy->events] = $this->state();
        return $copy;
    }
    public function inTransaction(): bool { return $this->before !== null; }
    public function beginTransaction(): bool
    {
        workflow_check(!$this->inTransaction(), '上一笔事务未结束');
        $this->before = $this->state();
        return true;
    }
    public function commit(): bool
    {
        workflow_check($this->inTransaction(), '重复提交');
        $this->before = null;
        return true;
    }
    public function rollBack(): bool
    {
        [$this->order, $this->ticket, $this->events] = $this->before;
        ++$this->rollbacks;
        $this->before = null;
        return true;
    }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            private mixed $result;
            public function __construct(private WorkflowSample $db, private string $sql) {}
            public function execute(?array $params = null): bool
            {
                $this->result = $this->db->run($this->sql, $params);
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->result; }
            public function fetchColumn(int $column = 0): mixed { return $this->result; }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->result; }
        };
    }
    public function run(string $sql, array $args): mixed
    {
        workflow_check($this->inTransaction(), '订单或工单操作脱离事务');
        $order = &$this->order;
        $ticket = &$this->ticket;
        if (str_starts_with($sql, 'SELECT 1 FROM invite_codes')) {
            return $args === [$order['code']] ? 1 : false;
        }
        if (str_starts_with($sql, 'SELECT order_id FROM live_payment_receipts')) {
            return $args === [$order['provider'], $order['trade_id']] ? ORDER_ID : false;
        }
        if (str_starts_with($sql, 'SELECT code FROM invite_codes')) {
            workflow_check($args === [$order['code_id']], '找回的不是原码');
            return $order['code'];
        }
        if (str_starts_with($sql, 'SELECT')) {
            if (str_starts_with($sql, 'SELECT 1 FROM support_tickets')) {
                workflow_check(str_contains($sql, 'FOR UPDATE') || str_contains($sql, 'LOCK IN SHARE MODE'), '未锁定售后记录');
                return $ticket['order_id'] === $args[0];
            }
            workflow_check(str_contains($sql, 'FOR UPDATE'), '处理前未锁定原记录');
            if (str_contains($sql, 'FROM support_tickets')) {
                workflow_check($args === [TICKET_NO], '工单号错误');
                return $ticket;
            }
            if (str_contains($sql, 'AS invite_status')) {
                workflow_check(str_contains($sql, 'r.receipt_digest = UNHEX(?)') && $args[1] === ORDER_ID, '补发未限定购买者与原单');
                return $args[0] === $this->digest ? [['invite_status' => $order['code_status']] + $order] : [];
            }
            workflow_check($args === [ORDER_ID] && str_contains($sql, 'payment_orders'), '查错订单');
            return $order;
        }
        if (str_starts_with($sql, 'INSERT INTO invite_codes')) {
            workflow_check($order['code'] === null && $args[1] === ORDER_ID && str_contains($sql, "'active'"), '重复补发或关联错单');
            [$order['code'], , $order['code_amount']] = $args;
            $order['code_id'] = 31;
            $order['code_status'] = 'active';
        } elseif (str_starts_with($sql, 'UPDATE payment_orders')) {
            workflow_check($args[1] === ORDER_ID, '更新错订单');
            $order['status'] = $args[0];
        } elseif (str_starts_with($sql, 'UPDATE invite_codes')) {
            workflow_check($args[1] === $order['code_id'], '更新错邀请码');
            $order['code_status'] = $args[0];
        } elseif (str_starts_with($sql, 'UPDATE support_tickets')) {
            workflow_check($args[7] === $ticket['id'] && str_contains($sql, 'revision = revision + 1'), '未更新原工单版本');
            [$ticket['status'], $ticket['order_id'], $ticket['provider'], $ticket['trade_id'], $ticket['amount'],
                $ticket['refund_ref'], $ticket['result_ref']] = $args;
            ++$ticket['revision'];
        } elseif (str_starts_with($sql, 'INSERT INTO support_events')) {
            if ($this->failEvent) {
                throw new PDOException('模拟处理记录写入失败');
            }
            workflow_check(array_slice($args, 0, 2) === [$ticket['id'], $ticket['revision']], '处理记录版本错误');
            workflow_check(array_slice($args, 3, 2) === ['OP-7', 'DOC-12'], '缺少经办人或核验记录');
            foreach ([$order['code'], $order['trade_id'], $args[3], $args[4]] as $internal) {
                workflow_check(!str_contains($args[5], $internal), '公开进度含内部数据');
            }
            $this->events[] = $args;
        } else {
            throw new LogicException('未预期的写入 ' . $sql);
        }
        return true;
    }
}

function workflow_reject(WorkflowSample $db, callable $operation, string $expected, string $case): void
{
    $before = $db->state();
    $rollbacks = $db->rollbacks;
    $GLOBALS['workflow_error'] = null;
    try {
        $operation();
    } catch (Throwable $error) {
        $actual = $GLOBALS['workflow_error'] ?? $error::class;
        workflow_check($actual === $expected, "$case 发生意外错误 $actual");
        workflow_check(!$db->inTransaction() && $db->rollbacks === $rollbacks + 1 && $db->state() === $before, "$case 未完整回滚");
        return;
    }
    throw new LogicException("$case 应拒绝操作");
}

$_COOKIE[LIVE_PAYMENT_RECEIPT_COOKIE] = str_repeat('1', 64);
$db = new WorkflowSample(live_checkout_receipt_digest());
$proof = ['order_id' => ORDER_ID, 'provider' => 'wechat', 'trade_id' => 'TRADE-1', 'method' => 'wechat_official', 'cents' => 230];
$form = ['order_id' => ORDER_ID, 'provider' => 'wechat', 'trade_id' => 'TRADE-1', 'amount' => '2.30',
    'operator_ref' => 'OP-7', 'evidence_ref' => 'DOC-12', 'verified_channel' => '1', 'verified_buyer' => '1', 'revision' => '0'];
$recover = ['action' => 'recover'] + $form;
$_COOKIE[LIVE_PAYMENT_RECEIPT_COOKIE] = str_repeat('2', 64);
workflow_reject($db, fn() => live_checkout_redeliver($db, ORDER_ID), '付款凭据待核对，请联系人工客服。', '非原浏览器补码');
$_COOKIE[LIVE_PAYMENT_RECEIPT_COOKIE] = str_repeat('1', 64);
// Both serializations of the order lock must return one and the same invite.
$staffFirst = $db->branch();
$replacement = support_handle($staffFirst, TICKET_NO, ['verified_undelivered' => '1'] + $recover);
live_checkout_redeliver($staffFirst, ORDER_ID);
workflow_check($replacement && $staffFirst->order['code'] === $replacement && count($staffFirst->events) === 1,
    '客服先补发后买家不可另发');
$staffFirst->order['code'] = $staffFirst->order['code_id'] = $staffFirst->order['code_status'] = null;
workflow_reject($staffFirst, fn() => live_checkout_redeliver($staffFirst, ORDER_ID),
    '已有售后或领用记录，请联系人工客服核对交付情况。', '客服补发后丢失原码不能自助另发');
live_checkout_redeliver($db, ORDER_ID);
$code = $db->order['code'];
workflow_check($code && $db->order['code_amount'] === '2.30', '补发缺码未保留原金额');
live_checkout_redeliver($db, ORDER_ID);
$refund = $db->branch();
workflow_check(support_handle($db, TICKET_NO, $recover) === $code && $db->ticket['status'] === 'recovered', '客服未返回同一码');
workflow_check($db->order === $refund->order && count($db->events) === 1, '找回改变了原单或缺少处理记录');
workflow_reject($db, fn() => support_handle($db, TICKET_NO, $recover), DomainException::class, '重复领取');

$used = $refund->branch();
$used->order['used_by'] = 'buyer-2';
workflow_check(support_handle($used, TICKET_NO, $recover) === null && $used->ticket['status'] === 'manual'
    && $used->order['used_by'] === 'buyer-2', '原码有使用人时应转人工，不得交付或改绑');

$db = $refund;
$db->ticket['topic'] = 'refund';
workflow_check(support_handle($db, TICKET_NO, ['action' => 'start'] + $form) === null, '冻结时返回原码');
$ref = $db->ticket['refund_ref'];
workflow_check($ref && $db->ticket['status'] === 'pending' && $db->ticket['amount'] === '2.30', '退款未保留申请号或原金额');
$unknown = ['revision' => '1', 'action' => 'unknown', 'refund_ref' => $ref] + $form;
support_handle($db, TICKET_NO, $unknown);
workflow_reject($db, fn() => support_handle($db, TICKET_NO, $unknown), DomainException::class, '过期的工单版本');
workflow_check($db->ticket['status'] === 'unknown' && $db->order['status'] === 'refund_pending'
    && $db->order['code_status'] === 'refund_hold', '结果未知时丢失冻结状态');
$held = $db->state();
live_checkout_settle($db, $proof);
workflow_check($db->state() === $held, '迟到通知解冻原码');
workflow_reject($db, fn() => live_checkout_redeliver($db, ORDER_ID), '付款凭据待核对，请联系人工客服。', '退款中补码');
workflow_reject($db, fn() => live_checkout_settle($db, ['cents' => 229] + $proof), 'Invalid payment receipt', '重复通知少一分');
workflow_reject($db, fn() => live_checkout_settle($db, ['trade_id' => 'TRADE-2'] + $proof), 'Conflicting payment receipt', '原单不同流水');

foreach (['failure' => ['paid', 'active', $code], 'success' => ['refunded', 'revoked', null]] as $action => $expected) {
    $sample = $db->branch();
    $result = ['action' => $action, 'revision' => '2', 'result_ref' => 'RESULT-1'] + $unknown;
    $sample->failEvent = true;
    workflow_reject($sample, fn() => support_handle($sample, TICKET_NO, $result), PDOException::class, '处理记录写入失败');
    $sample->failEvent = false;
    workflow_check(support_handle($sample, TICKET_NO, $result) === null, '登记结果时返回原码');
    live_checkout_settle($sample, $proof);
    $buyer = live_checkout_buyer_state(['invite_status' => $sample->order['code_status']] + $sample->order);
    workflow_check([$buyer['status'], $buyer['invite_status'], $buyer['code']] === $expected, "退款 $action 后又收到通知，买家状态错误");
    workflow_check($sample->ticket['status'] === $action && $sample->ticket['refund_ref'] === $ref
        && $sample->ticket['result_ref'] === 'RESULT-1' && array_column($sample->events, 2) === ['start', 'unknown', $action], '退款记录不完整');
    workflow_reject($sample, fn() => support_handle($sample, TICKET_NO, ['revision' => '3'] + $result), DomainException::class, '重复确认退款');
}
echo "PASS order workflows: redelivery, recovery, late notifications, refund rollback and retry\n";
