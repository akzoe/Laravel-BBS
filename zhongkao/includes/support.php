<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const SUPPORT_TOPICS = [
    'account' => '账号或登录求助', 'recover' => '找回邀请码', 'refund' => '申请退款', 'other' => '支付问题、投诉或其他',
];

final class SupportFieldError extends DomainException
{
    public function __construct(public string $field, string $message)
    {
        parent::__construct($message);
    }
}

function support_submit(PDO $db, array $form): string
{
    $topic = $form['topic'] ?? '';
    $contact = trim($form['contact'] ?? '');
    $description = trim($form['description'] ?? '');
    $order = trim($form['order_id'] ?? '');
    if (!isset(SUPPORT_TOPICS[$topic])) {
        throw new SupportFieldError('topic', '请选择求助类型。');
    }
    if (strlen($contact) > 254 || !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
        throw new SupportFieldError('contact', '请填写可收信的邮箱。');
    }
    if (!preg_match('/\A[A-Za-z0-9_.:-]{0,64}\z/', $order)) {
        throw new SupportFieldError('order_id', '订单号最多 64 位，可用字母、数字、点、冒号、横线和下划线。');
    }
    if (!preg_match('/\A.{1,1000}\z/us', $description)) {
        throw new SupportFieldError('description', '请填写问题说明，最多 1000 字。');
    }
    $request = hash('sha256', serialize([$topic, $order, $contact, $description]));
    $now = time();
    $recent = array_filter($_SESSION['support_requests'] ?? [], static fn(int $until): bool => $until > $now);
    if (isset($recent[$request])) {
        throw new DomainException('刚刚已提交过相同申请，请先查进度。');
    }
    $number = strtoupper(bin2hex(random_bytes(8)));
    $receipt = $number . '-' . bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO support_tickets
        (ticket_no, receipt_hash, topic, contact, description, claimed_order, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
        ->execute([$number, hash('sha256', $receipt, true), $topic, $contact, $description, $order]);
    $recent[$request] = $now + 10;
    $_SESSION['support_requests'] = $recent;
    return $receipt;
}

function support_progress(PDO $db, string $receipt): array
{
    $query = $db->prepare('SELECT t.ticket_no, t.created_at AS submitted, e.public_message, e.created_at
        FROM support_tickets t LEFT JOIN support_events e ON e.ticket_id = t.id
        WHERE t.ticket_no = ? AND t.receipt_hash = ? ORDER BY e.revision');
    $query->execute([substr($receipt, 0, 16), hash('sha256', $receipt, true)]);
    $rows = $query->fetchAll();
    if (!$rows) {
        throw new SupportFieldError('receipt', '未找到对应申请。请确认站点并粘贴完整的查询凭证。');
    }
    return $rows;
}
