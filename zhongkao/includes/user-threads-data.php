<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}
require_once __DIR__ . '/user-history-data.php';

$data = userHistoryPage(
    $pdo,
    "t.id, t.title, t.is_sticky, t.is_essence, t.status, t.created_at, t.reply_count, t.view_count,
     CASE WHEN t.status = 'rejected' THEN (
         SELECT m.reason FROM moderation_logs m
         WHERE m.content_type = 'thread' AND m.content_id = t.id AND m.action = 'rejected'
         ORDER BY m.id DESC LIMIT 1
     ) END AS reason",
    "FROM threads t WHERE t.user_id = ? AND t.status IN ('normal', 'reviewing', 'rejected', 'hidden')",
    [$current_user['id']],
    't.created_at DESC, t.id DESC',
    (int)env('USER_THREADS_PER_PAGE', 20)
);
