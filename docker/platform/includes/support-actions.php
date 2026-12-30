<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require_once __DIR__ . '/refund-state.php';

const SUPPORT_STATES = [
    'open' => '待核实', 'manual' => '人工跟进', 'pending' => '退款中', 'unknown' => '退款待确认',
    'success' => '退款成功', 'failure' => '退款失败', 'recovered' => '已取码', 'closed' => '已结案',
];

function support_ticket_list(PDO $db, int $page): array
{
    $offset = ($page - 1) * 25;
    // At deep offsets, probing every status with a large LIMIT costs more than one sorted scan.
    if ($offset > 5000) {
        return $db->query("SELECT ticket_no, topic, status, updated_at FROM support_tickets
            ORDER BY status IN ('success','failure','recovered','closed'), id DESC LIMIT 26 OFFSET " . $offset)->fetchAll();
    }
    $limit = $offset + 26;
    $parts = [];
    $openStatuses = ['open', 'manual', 'pending', 'unknown'];
    $closedStatuses = ['success', 'failure', 'recovered', 'closed'];
    foreach ([$openStatuses, $closedStatuses] as $group => $statuses) {
        foreach ($statuses as $status) {
            $parts[] = "(SELECT id, $group AS grp FROM support_tickets FORCE INDEX (support_queue)
                WHERE status = " . $db->quote($status) . " ORDER BY id DESC LIMIT $limit)";
        }
    }
    $known = implode(', ', array_map([$db, 'quote'], [...$openStatuses, ...$closedStatuses]));
    $parts[] = "(SELECT id, 0 AS grp FROM support_tickets FORCE INDEX (support_queue)
        WHERE status NOT IN ($known) ORDER BY id DESC LIMIT $limit)";
    return $db->query('SELECT t.ticket_no, t.topic, t.status, t.updated_at
        FROM (' . implode(' UNION ALL ', $parts) . ') p
        JOIN support_tickets t ON t.id = p.id
        ORDER BY p.grp, t.id DESC LIMIT 26 OFFSET ' . $offset)->fetchAll();
}

function support_actions(array $ticket): array
{
    if (in_array($ticket['status'], ['pending', 'unknown'], true)) {
        return ['unknown' => '结果未知，继续冻结', 'success' => '全额退款成功，作废原码', 'failure' => '确认退款失败，恢复原码'];
    }
    if (!in_array($ticket['status'], ['open', 'manual'], true)) {
        return [];
    }
    $actions = ['reply' => '回复并继续跟进', 'close' => '回复并结案'];
    if ($ticket['order_id'] !== null) {
        return $actions;
    }
    if ($ticket['topic'] === 'other' && $ticket['claimed_order'] !== '') {
        $actions['void_uncreated'] = '渠道已确认未建单，核销过期订单';
    }
    if ($ticket['topic'] === 'recover') {
        $actions['recover'] = '核验后取码';
    } elseif ($ticket['topic'] === 'refund') {
        $actions['start'] = '核验后冻结邀请码，准备全额退款';
    }
    return $actions;
}

function support_ref(string $value, int $max = 96): string
{
    if (strlen($value) > $max || !preg_match('/\A[A-Za-z0-9_.:-]+\z/', $value)) {
        throw new DomainException('请填写有效编号，仅用字母、数字、点、冒号、下划线和横线。');
    }
    return $value;
}

function support_verify_payment(array $order, array $ticket, array $form): string
{
    $type = $order['payment_type'];
    $local = in_array($type, ['fixture', 'local_checkout'], true);
    $provider = $local ? 'local' : $order['provider'];
    if ($form['provider'] !== $provider || $order['amount'] !== $form['amount'] || $order['amount'] === '0.00'
        || !preg_match('/\A[0-9]{1,8}\.[0-9]{2}\z/', $order['amount'])
        || !$order['paid_at'] || ($order['code_status'] !== null && $order['amount'] !== $order['code_amount'])) {
        throw new DomainException('请核实收款渠道、实付金额、付款时间和原码金额。');
    }
    if ($local) {
        if ($order['trade_id'] !== null || ($type === 'local_checkout' && !$order['local_receipt'])) {
            throw new DomainException('模拟订单凭据不匹配。');
        }
    } elseif (!in_array($provider, ['wechat', 'alipay'], true) || !str_starts_with($type, $provider . '_')
        || !$order['receipt_paid_at'] || !$order['trade_id'] || $order['trade_id'] !== ($form['trade_id'] ?? '')) {
        throw new DomainException('请按渠道账单核实原支付交易流水。');
    }
    if ($ticket['order_id'] !== null && ($ticket['order_id'] !== $order['order_id'] || $ticket['provider'] !== $provider
        || $ticket['trade_id'] !== $order['trade_id'] || $ticket['amount'] !== $order['amount'])) {
        throw new DomainException('原交易与工单记录不符，请人工查账。');
    }
    return $provider;
}

enum SupportPaymentTransition: string
{
    case Manual = 'manual';
    case Recovered = 'recovered';
    case Pending = 'pending';
    case Unknown = 'unknown';
    case Success = 'success';
    case Failure = 'failure';

    public function refundState(): ?RefundState
    {
        return match ($this) {
            self::Pending => RefundState::Pending,
            self::Success => RefundState::Succeeded,
            self::Failure => RefundState::Failed,
            self::Manual, self::Recovered, self::Unknown => null,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::Manual => '已转人工复核，未退款或更改账号。',
            self::Recovered => '核验通过，请通过已核验的联系方式向客服领取原码。',
            self::Pending => '原码已冻结，等待渠道退款结果。',
            self::Unknown => '退款结果待确认，原码继续冻结。',
            self::Success => '已核对全额退款成功，原码已作废。请查收原支付账户。',
            self::Failure => '已核对退款失败，原码已恢复，可继续使用。',
        };
    }
}

function support_transition(array $order, string $action): SupportPaymentTransition
{
    if ($order['status'] === 'paid' && in_array($action, ['recover', 'start'], true)) {
        if ($order['code_status'] === 'used' || $order['used_by'] !== null || isset($order['recipient_user_id']) || $order['used_at'] !== null) {
            return SupportPaymentTransition::Manual;
        }
        if ($order['code_status'] === 'active') {
            return $action === 'recover' ? SupportPaymentTransition::Recovered : SupportPaymentTransition::Pending;
        }
    } elseif ($order['status'] === 'refund_pending' && $order['code_status'] === 'refund_hold'
        && $order['used_by'] === null && !isset($order['recipient_user_id']) && $order['used_at'] === null) {
        return match ($action) {
            'unknown' => SupportPaymentTransition::Unknown,
            'success' => SupportPaymentTransition::Success,
            'failure' => SupportPaymentTransition::Failure,
            default => throw new DomainException('该订单正在退款，请按原工单跟进。'),
        };
    }
    throw new DomainException('订单或原码状态不支持本次操作，请核实后再试。');
}

function support_verified_order(array $ticket, array $form): string
{
    $action = $form['action'];
    $result = in_array($action, ['unknown', 'success', 'failure'], true);
    if (($form['verified_channel'] ?? '') !== '1' || (!$result && ($form['verified_buyer'] ?? '') !== '1')) {
        throw new DomainException('须先核对购买者凭证和渠道记录。');
    }
    $id = support_ref($form['order_id'] ?? '', 64);
    if (($ticket['claimed_order'] !== '' && $ticket['claimed_order'] !== $id)
        || ($result && ($ticket['order_id'] !== $id || !$ticket['refund_ref'] || $ticket['refund_ref'] !== ($form['refund_ref'] ?? '')))) {
        throw new DomainException('本站订单号或退款申请号与工单不符。');
    }
    if (!isset($form['provider'], $form['amount'])) {
        throw new DomainException('请核对收款渠道和实付金额。');
    }
    if (in_array($action, ['success', 'failure'], true)) {
        support_ref($form['result_ref'] ?? '');
    }
    return $id;
}

// Only after independent merchant confirmation. A timeout or a single
// not-found response is not proof that an outstanding payment cannot settle.
function support_void_uncreated(PDO $db, array &$ticket, array $form): void
{
    $id = support_verified_order($ticket, $form);
    if (($form['verified_uncreated'] ?? '') !== '1' || ($form['trade_id'] ?? '') !== '') {
        throw new DomainException('须取得渠道确认未建单且不可能继续扣款的记录。');
    }
    $query = $db->prepare("SELECT p.order_id, p.payment_type, p.amount FROM payment_orders p
        JOIN live_payment_receipts r ON r.order_id = p.order_id
        LEFT JOIN invite_codes i ON i.order_id = p.order_id
        WHERE p.order_id = ? AND p.status = 'pending' AND p.paid_at IS NULL AND i.id IS NULL
          AND r.provider IS NULL AND r.trade_id IS NULL AND r.paid_at IS NULL
          AND p.created_at + INTERVAL 5 MINUTE <= UTC_TIMESTAMP() FOR UPDATE");
    $query->execute([$id]);
    $order = $query->fetch();
    if (!$order || $order['order_id'] !== $id || $order['amount'] !== $form['amount']
        || !in_array($form['provider'], ['alipay', 'wechat'], true)
        || !str_starts_with($order['payment_type'], $form['provider'] . '_')) {
        throw new DomainException('订单不符合核销条件，请人工查账。');
    }
    $db->prepare("UPDATE payment_orders SET status = 'cancelled' WHERE order_id = ? AND status = 'pending'")
        ->execute([$id]);
    $ticket['order_id'] = $id;
    $ticket['provider'] = $form['provider'];
    $ticket['amount'] = $order['amount'];
}

function support_payment_action(PDO $db, array &$ticket, array $form): array
{
    $action = $form['action'];
    $id = support_verified_order($ticket, $form);
    $query = $db->prepare('SELECT p.order_id, p.payment_type, p.status, p.amount, p.paid_at,
            r.provider, r.trade_id, r.paid_at AS receipt_paid_at, l.order_id AS local_receipt, i.id AS code_id, i.status AS code_status,
            i.used_by, i.recipient_user_id, i.used_at, i.amount AS code_amount
        FROM payment_orders p LEFT JOIN live_payment_receipts r ON r.order_id = p.order_id
        LEFT JOIN local_checkout_receipts l ON l.order_id = p.order_id
        LEFT JOIN invite_codes i ON i.order_id = p.order_id WHERE p.order_id = ? FOR UPDATE');
    $query->execute([$id]);
    $order = $query->fetch();
    if (!$order || $order['order_id'] !== $id) {
        throw new DomainException('本站未查到对应订单和原码，请人工核对交付记录。');
    }
    $provider = support_verify_payment($order, $ticket, $form);
    $replacement = $order['code_id'] === null;
    if ($replacement) {
        if ($provider === 'local' || $order['status'] !== 'paid' || !in_array($action, ['recover', 'start'], true)
            || ($form['verified_undelivered'] ?? '') !== '1') {
            throw new DomainException('缺少原码。须核实未交付、未使用并留存凭据，情况不明请转人工跟进。');
        }
        $prior = $db->prepare('SELECT 1 FROM support_tickets WHERE order_id = ? LIMIT 1 FOR UPDATE');
        $prior->execute([$id]);
        if ($prior->fetchColumn()) {
            throw new DomainException('原单已有售后记录，请先人工核对历史交付和退款情况。');
        }
        // The locked order and unique invite_codes.order_id serialize this with buyer redelivery.
        $db->prepare("INSERT INTO invite_codes (code, order_id, amount, status, created_at)
                      VALUES (?, ?, ?, 'active', UTC_TIMESTAMP())")
            ->execute([strtoupper(bin2hex(random_bytes(12))), $id, $order['amount']]);
        $order['code_id'] = (int) $db->lastInsertId();
        $order['code_status'] = 'active';
    }
    $transition = support_transition($order, $action);
    $ticket['order_id'] = $id;
    $ticket['provider'] = $provider;
    $ticket['trade_id'] = $order['trade_id'];
    $ticket['amount'] = $order['amount'];
    if ($transition === SupportPaymentTransition::Pending) {
        $ticket['refund_ref'] = 'SR' . strtoupper(bin2hex(random_bytes(14)));
    } elseif ($transition === SupportPaymentTransition::Success || $transition === SupportPaymentTransition::Failure) {
        $ticket['result_ref'] = $form['result_ref'];
    }
    $refund = $transition->refundState();
    if ($refund !== null) {
        change_platform_refund_state($db, $id, (int) $order['code_id'], $refund);
    }
    $released = null;
    if ($transition === SupportPaymentTransition::Recovered) {
        $query = $db->prepare('SELECT code FROM invite_codes WHERE id = ?');
        $query->execute([$order['code_id']]);
        $released = $query->fetchColumn();
    }
    $message = ($provider === 'local' ? '【模拟演练，无真实资金往来】' : '') . $transition->message();
    if ($replacement) {
        $message = $action === 'recover' ? '核验通过，请通过已核验的联系方式向客服领取补发码。' : '补发码已冻结，等待渠道退款结果。';
    }
    return [$transition->value, $message, $released, $replacement ? 'replace_' . $action : $action];
}

function support_handle(PDO $db, string $number, array $form): ?string
{
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT * FROM support_tickets WHERE ticket_no = ? FOR UPDATE');
        $query->execute([$number]);
        $ticket = $query->fetch();
        $action = $form['action'] ?? '';
        if (!$ticket || (string) $ticket['revision'] !== ($form['revision'] ?? '') || !isset(support_actions($ticket)[$action])) {
            throw new DomainException('工单已变化或不能执行此操作，请刷新并核对进度。');
        }
        $operator = support_ref($form['operator_ref'] ?? '', 64);
        $evidence = support_ref($form['evidence_ref'] ?? '');
        if ($action === 'void_uncreated') {
            support_void_uncreated($db, $ticket, $form);
            $state = 'closed';
            $message = '渠道已确认未建单，过期订单已取消，可重新购买。';
            $released = null;
        } elseif (in_array($action, ['reply', 'close'], true)) {
            $state = $action === 'close' ? 'closed' : 'manual';
            $reply = trim($form['reply'] ?? '');
            if (!preg_match('/\A.{1,500}\z/us', $reply)) {
                throw new DomainException('请填写给申请人的回复，最多 500 字。');
            }
            $message = ($action === 'close' ? '已结案。' : '客服跟进中。') . $reply;
            $released = null;
        } else {
            [$state, $message, $released, $action] = support_payment_action($db, $ticket, $form);
        }
        $db->prepare('UPDATE support_tickets SET status = ?, revision = revision + 1, updated_at = UTC_TIMESTAMP(),
                order_id = ?, provider = ?, trade_id = ?, amount = ?, refund_ref = ?, result_ref = ? WHERE id = ?')
            ->execute([$state, $ticket['order_id'], $ticket['provider'], $ticket['trade_id'], $ticket['amount'],
                $ticket['refund_ref'], $ticket['result_ref'], $ticket['id']]);
        $db->prepare('INSERT INTO support_events (ticket_id, revision, action, operator_ref, evidence_ref, public_message, created_at)
                VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$ticket['id'], $ticket['revision'] + 1, $action, $operator, $evidence, $message]);
        $db->commit();
        return $released;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('该渠道结果编号已记录，请复核原单。');
        }
        throw $e;
    }
}
