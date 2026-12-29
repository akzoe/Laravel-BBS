<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}
require_once __DIR__ . '/user-history-data.php';

// 网页显示前 100 字，第 101 字用于判断是否加省略号。me/replies 默认返回全文。
$replyContent = 'r.content';
if ($replyPreviewOnly ?? false) {
    // SQLite 的 SUBSTR 遇 NUL 会截断，短前缀保留原文。
    $replyContent = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'CASE WHEN LENGTH(r.content) < 101 THEN r.content ELSE SUBSTR(r.content, 1, 101) END AS content'
        : 'SUBSTR(r.content, 1, 101) AS content';
}
$data = userHistoryPage(
    $pdo,
    "r.id, $replyContent, r.status, r.thread_id, r.created_at,
     CASE WHEN t.status = 'normal' THEN t.title END AS thread_title",
    "FROM replies r JOIN threads t ON t.id = r.thread_id
     WHERE r.user_id = ? AND r.status <> 'deleted'",
    [$current_user['id']],
    'r.created_at DESC, r.id DESC',
    (int)env('USER_REPLIES_PER_PAGE', 20)
);
