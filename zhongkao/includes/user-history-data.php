<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

function userHistoryPage(PDO $pdo, string $fields, string $from, array $params, string $order, int $perPage): array {
    $perPage = min(100, max(1, $perPage));
    $count = $pdo->prepare("SELECT COUNT(*) $from");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = (int)ceil($total / $perPage);
    $current = max(1, min((int)($_GET['p'] ?? 1), $pages));
    $offset = ($current - 1) * $perPage;
    $stmt = $pdo->prepare("SELECT $fields $from ORDER BY $order LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $items = $stmt->fetchAll();
    return compact('items', 'current', 'pages', 'total');
}

function userHistoryUrl(int $threadId, int $replyId = 0): string {
    $url = threadUrl($threadId);
    return $replyId ? $url . '?reply_id=' . $replyId . '#reply-' . $replyId : $url;
}
