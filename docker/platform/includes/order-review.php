<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require_once __DIR__ . '/refund-state.php';

const ORDER_REVIEW_ACTIONS = [
    'recover' => '人工核验后取回原码',
    'refund_start' => '开始模拟退款并冻结未用码',
    'refund_unknown' => '记录退款待确认并保持冻结',
    'refund_success' => '确认模拟退款成功并作废原码',
    'refund_failure' => '确认模拟退款失败并恢复原码',
];

function latest_platform_refund_ref(PDO $db, string $order_id): ?string
{
    $query = $db->prepare(
        "SELECT review_ref FROM local_platform_order_reviews WHERE order_id = ? AND action = 'refund_start'
         ORDER BY id DESC LIMIT 1"
    );
    $query->execute([$order_id]);
    $reference = $query->fetchColumn();
    return $reference === false ? null : $reference;
}

function record_platform_review(PDO $db, string $order_id, string $reference, string $action): void
{
    $db->prepare(
        'INSERT INTO local_platform_order_reviews (order_id, review_ref, action) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE action = VALUES(action)'
    )->execute([$order_id, $reference, $action]);
}

function platform_review_recorded(PDO $db, string $order_id, string $reference, string $action): bool
{
    $query = $db->prepare(
        'SELECT 1 FROM local_platform_order_reviews WHERE order_id = ? AND review_ref = ? AND action = ?'
    );
    $query->execute([$order_id, $reference, $action]);
    return $query->fetchColumn() !== false;
}

function platform_order_review(PDO $db, string $order_id, string $reference, string $action): array
{
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT order_id, status, payment_type FROM payment_orders WHERE order_id = ? FOR UPDATE');
        $query->execute([$order_id]);
        $order = $query->fetch();
        if (!$order) {
            throw new DomainException('在此站找不到该订单。');
        }
        $order_id = $order['order_id'];
        if ($order['payment_type'] !== 'fixture') {
            $query = $db->prepare('SELECT 1 FROM local_checkout_receipts WHERE order_id = ?');
            $query->execute([$order_id]);
            if (!$query->fetchColumn()) {
                throw new DomainException('仅可审核本地模拟订单。');
            }
        }

        $query = $db->prepare('SELECT id, status, used_by, recipient_user_id, used_at FROM invite_codes WHERE order_id = ? FOR UPDATE');
        $query->execute([$order_id]);
        $invite = $query->fetch();
        if (!$invite) {
            throw new DomainException('该订单没有原码。');
        }

        if (in_array($invite['status'], ['active', 'refund_hold'], true)
            && ($invite['used_by'] !== null || $invite['recipient_user_id'] !== null || $invite['used_at'] !== null)) {
            throw new DomainException('原码有使用记录，状态待核对。');
        }

        if ($order['status'] === 'refund_pending') {
            $ticket = $db->prepare("SELECT 1 FROM support_tickets WHERE order_id = ? AND status IN ('pending', 'unknown')");
            $ticket->execute([$order_id]);
            if ($ticket->fetchColumn()) {
                throw new DomainException('这笔退款由售后工单处理，请在原工单中确认结果。');
            }
        }
        $code = null;
        $event = $action;
        if ($order['status'] === 'paid' && $invite['status'] === 'used' && in_array($action, ['recover', 'refund_start'], true)) {
            $event = $action === 'recover' ? 'recover_used' : 'refund_used';
            $notice = $action === 'recover' ? '原码已使用。不显示原码或注册人。' : '已登记人工复核。没有退款，也没有修改会员账号。';
        } elseif ($action === 'recover') {
            if ($order['status'] !== 'paid' || $invite['status'] !== 'active') {
                throw new DomainException('订单或原码状态不允许取回。');
            }
            $query = $db->prepare('SELECT code FROM invite_codes WHERE id = ?');
            $query->execute([$invite['id']]);
            $code = $query->fetchColumn();
            $notice = '已记录人工核验。请只向通过核验的购买者交付原码。';
        } elseif ($action === 'refund_start') {
            if ($order['status'] === 'refund_pending' && $invite['status'] === 'refund_hold'
                && latest_platform_refund_ref($db, $order_id) === $reference) {
                $notice = '退款已在模拟处理中，原码保持冻结。';
            } elseif ($order['status'] === 'paid' && $invite['status'] === 'active') {
                if (platform_review_recorded($db, $order_id, $reference, $action)) {
                    throw new DomainException('该审核编号已用于本订单的一次退款，请使用新编号。');
                }
                change_platform_refund_state($db, $order_id, (int) $invite['id'], RefundState::Pending);
                $notice = '已开始模拟退款，原码已冻结。';
            } else {
                throw new DomainException('订单或原码状态不允许开始退款。');
            }
        } else {
            if ($order['status'] !== 'refund_pending' || $invite['status'] !== 'refund_hold'
                || latest_platform_refund_ref($db, $order_id) !== $reference) {
                throw new DomainException('没有与此审核编号匹配的待确认退款。');
            }
            $notice = match ($action) {
                'refund_unknown' => '已记录退款待确认。原码保持冻结。',
                'refund_success' => '已记录模拟退款成功。原码已作废。',
                'refund_failure' => '已记录模拟退款失败。原码已恢复。',
            };
            if ($action === 'refund_success') {
                change_platform_refund_state($db, $order_id, (int) $invite['id'], RefundState::Succeeded);
            } elseif ($action === 'refund_failure') {
                change_platform_refund_state($db, $order_id, (int) $invite['id'], RefundState::Failed);
            }
        }
        record_platform_review($db, $order_id, $reference, $event);
        $db->commit();
        return [$notice, $code];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
