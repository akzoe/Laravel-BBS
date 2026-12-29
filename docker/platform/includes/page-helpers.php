<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post_value(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

function redirect_platform(string $path = '/'): void
{
    header('Location: ' . $path, true, 303);
    exit;
}

function stop_platform(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function platform_form_fields(string $action, string $site = ''): void
{
    ?>
    <input type="hidden" name="csrf" value="<?= escape_html($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="<?= escape_html($action) ?>">
    <?php if ($site !== ''): ?>
        <input type="hidden" name="site" value="<?= escape_html($site) ?>">
    <?php endif;
}

function platform_page_number(string $key): int
{
    $page = filter_var($_GET[$key] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    if ($page === false) {
        stop_platform(400, '页码无效。');
    }
    return $page;
}

function platform_pages(string $label, array $params, string $key, int $page, int $pages, string $anchor): void
{
    if ($pages <= 1) {
        return;
    }
    ?>
    <nav class="inline" aria-label="<?= escape_html($label) ?>">
        <?php if ($page > 1): ?>
            <a href="/?<?= escape_html(http_build_query($params + [$key => $page - 1])) ?>#<?= $anchor ?>">上一页</a>
        <?php endif; ?>
        <span>第 <?= $page ?> 页，共 <?= $pages ?> 页</span>
        <?php if ($page < $pages): ?>
            <a href="/?<?= escape_html(http_build_query($params + [$key => $page + 1])) ?>#<?= $anchor ?>">下一页</a>
        <?php endif; ?>
    </nav>
    <?php
}

function platform_activity_summary(PDO $db): array
{
    return $db->query(
        "SELECT (SELECT COUNT(*) FROM threads WHERE status = 'reviewing') AS pending_threads,
                (SELECT COUNT(*) FROM replies WHERE status = 'reviewing') AS pending_replies,
                COUNT(*) AS used_codes, COUNT(DISTINCT u.id) AS recipients,
                COUNT(*) - COUNT(u.id) AS unidentified,
                COUNT(CASE WHEN c.order_id IS NULL AND c.amount = 0 THEN 1 END) AS used_gifts
         FROM invite_codes c
         LEFT JOIN live_payment_receipts r ON r.order_id = c.order_id
         LEFT JOIN users u ON u.username = c.used_by AND (r.purchase_id IS NULL OR r.purchase_id <> BINARY c.used_by)
         WHERE c.status = 'used'"
    )->fetch();
}

function platform_review_queue(PDO $db, string $type, int $offset): array
{
    $source = $type === 'thread' ? 'title FROM threads' : 'LEFT(content, 80) AS title FROM replies';
    return $db->query(
        "SELECT id, created_at, $source WHERE status = 'reviewing' ORDER BY created_at, id LIMIT 20 OFFSET " . $offset
    )->fetchAll();
}

function platform_submit_review(PDO $db, string $site, string $type, int $id): string
{
    $decision = post_value('decision');
    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException('请选择通过或拒绝。');
    }
    $target = $decision === 'approve' ? 'normal' : 'rejected';
    $args = [$db, $id, $target, $decision . '_' . $type, post_value('reason'), $site, post_value('version')];
    $item = $type === 'thread' ? platform_moderate_thread(...$args) : platform_moderate_reply(...$args);
    $name = $type === 'thread' ? '帖子' : '回复';
    return $site . ' 的' . $name . ' #' . $id . ($item['status'] === 'normal' ? ' 已通过。' : ' 已拒绝。');
}
