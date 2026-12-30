<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/platform/includes/support-actions.php';
require __DIR__ . '/platform/includes/order-review.php';

function refundExpect(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

$count = 0;
foreach (['paid', 'pending', 'cancelled', 'refunded', 'refund_pending'] as $status) {
    foreach (['active', 'used', 'refund_hold', 'revoked'] as $code) {
        foreach ([null, 9] as $by) {
            foreach ([null, '2026-01-01'] as $at) {
                $order = ['status' => $status, 'code_status' => $code, 'used_by' => $by, 'used_at' => $at];
                $used = $code === 'used' || $by !== null || $at !== null;
                $allowed = match (true) {
                    $status === 'paid' && $used => ['recover' => 'manual', 'start' => 'manual'],
                    $status === 'paid' && $code === 'active' => ['recover' => 'recovered', 'start' => 'pending'],
                    $status === 'refund_pending' && $code === 'refund_hold' && !$used =>
                        ['unknown' => 'unknown', 'success' => 'success', 'failure' => 'failure'],
                    default => [],
                };
                foreach (['start', 'recover', 'unknown', 'success', 'failure'] as $action) {
                    try {
                        $result = support_transition($order, $action)->value;
                    } catch (DomainException) {
                        $result = null;
                    }
                    refundExpect($result === ($allowed[$action] ?? null), json_encode([$order, $action, $result]));
                    ++$count;
                }
            }
        }
    }
}

final class RefundDatabase extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(
            ['p.created_at + INTERVAL 5 MINUTE', ' FOR UPDATE', 'UTC_TIMESTAMP()', 'ON DUPLICATE KEY UPDATE action = VALUES(action)'],
            ["datetime(p.created_at, '+5 minutes')", '', 'CURRENT_TIMESTAMP', 'ON CONFLICT(order_id, review_ref, action) DO NOTHING'],
            $query
        ), $options);
    }

    public function snapshot(): array
    {
        $rows = [];
        foreach (['payment_orders', 'invite_codes', 'support_tickets', 'support_events', 'local_platform_order_reviews'] as $table) {
            $rows[$table] = $this->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    public function reject(callable $operation, string $case, bool $fault = false): void
    {
        $before = $this->snapshot();
        try {
            $operation();
        } catch (DomainException|PDOException $e) {
            if ($fault ? !str_contains($e->getMessage(), 'injected') : !($e instanceof DomainException)) throw $e;
            refundExpect(!$this->inTransaction() && $before === $this->snapshot(), "$case partial write");
            return;
        }
        throw new RuntimeException("$case unexpectedly accepted");
    }
}

$traces = 0;
foreach ([0, 1, 2, 7] as $waits) {
    foreach (['success', 'failure'] as $end) {
        $db = new RefundDatabase('sqlite::memory:');
        $db->exec(<<<'SQL'
            CREATE TABLE payment_orders(order_id TEXT PRIMARY KEY, status, amount, payment_type, paid_at);
            CREATE TABLE invite_codes(id INTEGER PRIMARY KEY, order_id, code, status, amount, used_by, used_at, recipient_user_id);
            CREATE TABLE live_payment_receipts(order_id, provider, trade_id, paid_at);
            CREATE TABLE local_checkout_receipts(order_id);
            CREATE TABLE local_platform_order_reviews(id INTEGER PRIMARY KEY, order_id, review_ref, action, UNIQUE(order_id, review_ref, action));
            CREATE TABLE support_tickets(id INTEGER PRIMARY KEY, ticket_no, topic, claimed_order, status,
                revision, updated_at, order_id, provider, trade_id, amount, refund_ref, result_ref);
            CREATE TABLE support_events(ticket_id, revision, action, operator_ref, evidence_ref, public_message, created_at);
            INSERT INTO support_tickets(id, ticket_no, topic, claimed_order, status, revision) VALUES (1,'T','refund','S','open',0);
            INSERT INTO payment_orders VALUES ('S','paid','2.01','fixture','2026-01-01'), ('P','paid','2.01','fixture','2026-01-01');
            INSERT INTO invite_codes VALUES (42,'S','first','active','2.01',NULL,NULL,NULL), (97,'P','second','active','2.01',NULL,NULL,NULL);
        SQL);
        $ref = null;
        foreach (['start', ...array_fill(0, $waits, 'unknown'), $end] as $revision => $action) {
            $case = "waits=$waits end=$end step=$revision action=$action";
            $form = ['action' => $action, 'revision' => (string)$revision, 'operator_ref' => 'op', 'evidence_ref' => 'ev',
                'verified_channel' => '1', 'verified_buyer' => '1', 'order_id' => 'S', 'amount' => '2.01',
                'provider' => 'local', 'refund_ref' => $ref, 'result_ref' => 'result'];
            $support = fn() => support_handle($db, 'T', $form);
            $review = fn() => platform_order_review($db, 'P', 'review', "refund_$action");
            foreach (['support_events' => $support, 'local_platform_order_reviews' => $review] as $table => $operation) {
                $db->exec("CREATE TRIGGER fail BEFORE INSERT ON $table BEGIN SELECT RAISE(ABORT,'injected'); END");
                $db->reject($operation, "$case $table", true);
                $db->exec('DROP TRIGGER fail');
            }
            $before = $db->snapshot();
            $support();
            $after = $db->snapshot();
            foreach (['payment_orders', 'invite_codes'] as $table) {
                refundExpect($before[$table][1] === $after[$table][1], "$case other order changed");
            }
            $db->reject($support, "$case stale revision");
            $review();
            $state = $db->snapshot();
            $ticket = $state['support_tickets'][0];
            $ref ??= $ticket['refund_ref'];
            refundExpect($ref && $ref === $ticket['refund_ref'] && $ticket['revision'] === $revision + 1
                && count($state['support_events']) === $revision + 1 && $ticket['status'] === ($action === 'start' ? 'pending' : $action),
                "$case ticket");
            [$payment, $invite] = match ($action) {
                'success' => ['refunded', 'revoked'],
                'failure' => ['paid', 'active'],
                default => ['refund_pending', 'refund_hold'],
            };
            refundExpect(array_column($state['payment_orders'], 'status') === [$payment, $payment]
                && array_column($state['invite_codes'], 'status') === [$invite, $invite], "$case state mismatch");
            if ($invite === 'refund_hold') {
                if ($revision === 0) record_platform_review($db, 'S', $ref, 'refund_start');
                $db->reject(fn() => platform_order_review($db, 'S', $ref, 'refund_failure'), "$case ticket ownership");
                $db->reject(fn() => platform_order_review($db, 'P', 'other', 'refund_success'), "$case wrong ref");
            } else {
                $db->reject($review, "$case replay");
                $db->reject(fn() => platform_order_review($db, 'P', 'review', 'refund_start'), "$case reuse");
            }
        }
        ++$traces;
    }
}
$db->exec("UPDATE payment_orders SET status='paid'; UPDATE invite_codes SET recipient_user_id=7, status='active';
    INSERT INTO support_tickets(ticket_no,topic,claimed_order,status,revision) VALUES ('partial','recover','S','open',0)");
$partial = ['order_id' => 'S', 'action' => 'recover', 'revision' => '0'] + $form;
refundExpect(support_handle($db, 'partial', $partial) === null
    && $db->query("SELECT status FROM support_tickets WHERE ticket_no='partial'")->fetchColumn() === 'manual', 'recipient requires manual review');
$db->reject(fn() => platform_order_review($db, 'P', 'partial', 'refund_start'), 'recipient cannot start refund');
$db->exec("ALTER TABLE invite_codes ADD COLUMN created_at TEXT;
    CREATE UNIQUE INDEX invite_order ON invite_codes(order_id)");
foreach (['recover' => 'active', 'start' => 'refund_hold'] as $action => $expected) {
    $topic = $action === 'start' ? 'refund' : 'recover';
    $db->exec("INSERT INTO payment_orders VALUES ('$action','paid','2.01','wechat_pc','2026-01-01');
        INSERT INTO live_payment_receipts VALUES ('$action','wechat','$action','2026-01-01');
        INSERT INTO support_tickets(ticket_no, topic, claimed_order, status, revision) VALUES ('$action','$topic','$action','open',0)");
    $form = ['action' => $action, 'revision' => '0', 'operator_ref' => 'op', 'evidence_ref' => 'doc',
        'verified_channel' => '1', 'verified_buyer' => '1', 'order_id' => $action, 'amount' => '2.01',
        'provider' => 'wechat', 'trade_id' => $action, 'verified_undelivered' => '1'];
    foreach (['verified_undelivered' => '', 'verified_buyer' => '', 'amount' => '0.01', 'trade_id' => 'wrong'] as $key => $bad) {
        $db->reject(fn() => support_handle($db, $action, [$key => $bad] + $form), "missing code $key");
    }
    $db->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON support_events BEGIN SELECT RAISE(ABORT,'injected'); END");
    $operation = fn() => support_handle($db, $action, $form);
    $db->reject($operation, 'missing code audit', true);
    $db->exec('DROP TRIGGER fail_audit');
    $released = $operation();
    $row = $db->query("SELECT * FROM invite_codes WHERE order_id = '$action'")->fetch();
    $event = $db->query('SELECT * FROM support_events ORDER BY rowid DESC LIMIT 1')->fetch();
    refundExpect($row['status'] === $expected && $row['amount'] === '2.01' && $row['code'] !== ''
        && $released === ($action === 'recover' ? $row['code'] : null)
        && $event['action'] === 'replace_' . $action && !str_contains($event['public_message'], $row['code']), 'missing code resolution');
    $db->reject($operation, 'missing code replay');
    if ($action === 'recover') {
        $db->exec("DELETE FROM invite_codes WHERE order_id='recover';
            INSERT INTO support_tickets(ticket_no, topic, claimed_order, status, revision) VALUES ('new','recover','recover','open',0)");
        $db->reject(fn () => support_handle($db, 'new', $form), 'prior compensation cannot be repeated');
    }
}
$db->exec("ALTER TABLE payment_orders ADD COLUMN created_at TEXT;
    INSERT INTO payment_orders VALUES ('M','pending','2.01','wechat_pc',NULL,CURRENT_TIMESTAMP);
    INSERT INTO live_payment_receipts(order_id) VALUES ('M');
    INSERT INTO support_tickets(ticket_no,topic,claimed_order,status,revision) VALUES ('M','other','M','open',0)");
$void = ['action' => 'void_uncreated', 'verified_uncreated' => '1', 'trade_id' => '', 'order_id' => 'M'] + $form;
$cancel = fn () => support_handle($db, 'M', $void);
$db->reject($cancel, 'not expired');
$db->exec("UPDATE payment_orders SET created_at='2020-01-01' WHERE order_id='M'");
foreach (['verified_uncreated' => '', 'verified_channel' => '', 'verified_buyer' => '', 'order_id' => 'S', 'amount' => '2.02'] as $key => $bad) {
    $db->reject(fn() => support_handle($db, 'M', [$key => $bad] + $void), "void $key");
}
$db->exec("UPDATE live_payment_receipts SET trade_id='late' WHERE order_id='M'");
$db->reject($cancel, 'late payment');
$db->exec("UPDATE live_payment_receipts SET trade_id=NULL WHERE order_id='M'");
$cancel();
refundExpect($db->query("SELECT status FROM payment_orders WHERE order_id='M'")->fetchColumn() === 'cancelled'
    && $db->query("SELECT action FROM support_events ORDER BY rowid DESC LIMIT 1")->fetchColumn() === 'void_uncreated', 'verified void');
$db->reject($cancel, 'void replay');
echo "PASS refunds: $count transitions, $traces paired support and platform traces with rollback\n";
