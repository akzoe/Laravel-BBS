<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}
require_once __DIR__ . '/user-history-data.php';

$uid = (int)$current_user['id'];
$data = userHistoryPage(
    $pdo,
    'events.*',
    "FROM (
        SELECT 'thread' AS kind, m.id AS event_id, m.created_at, m.action, m.reason,
               t.id AS thread_id, t.title, 0 AS reply_id
        FROM threads t
        JOIN (
            SELECT content_id, MAX(id) AS mid
            FROM moderation_logs
            WHERE content_type = 'thread'
              AND content_id IN (SELECT id FROM (SELECT DISTINCT id FROM threads WHERE user_id = ?) own_threads)
            GROUP BY content_id
        ) latest ON latest.content_id = t.id
        JOIN moderation_logs m ON m.id = latest.mid
        WHERE t.user_id = ? AND t.status IN ('normal', 'rejected')
          AND m.action IN ('approved', 'rejected') AND m.new_status = t.status
        UNION ALL
        SELECT 'reply', m.id, m.created_at, m.action, m.reason, t.id, t.title, r.id
        FROM replies r JOIN threads t ON t.id = r.thread_id
        JOIN (
            SELECT content_id, MAX(id) AS mid
            FROM moderation_logs
            WHERE content_type = 'reply'
              AND content_id IN (SELECT id FROM (SELECT DISTINCT id FROM replies WHERE user_id = ?) own_replies)
            GROUP BY content_id
        ) latest ON latest.content_id = r.id
        JOIN moderation_logs m ON m.id = latest.mid
        WHERE r.user_id = ? AND t.status = 'normal' AND r.status IN ('normal', 'rejected', 'hidden')
          AND m.action IN ('approved', 'rejected') AND m.new_status = r.status
        UNION ALL
        SELECT 'activity', r.id, r.created_at, 'new_reply', NULL, t.id, t.title, r.id
        FROM (
            SELECT c.thread_id, c.is_own, c.first_reply_at,
                   CASE WHEN c.is_own THEN NULL ELSE (
                       SELECT MIN(m.id)
                       FROM replies m
                       WHERE m.thread_id = c.thread_id
                         AND m.user_id = ?
                         AND m.status = 'normal'
                         AND m.created_at = c.first_reply_at
                   ) END AS first_id
            FROM (
                SELECT thread_id, MAX(is_own) AS is_own, MIN(first_reply_at) AS first_reply_at
                FROM (
                    SELECT id AS thread_id, 1 AS is_own, NULL AS first_reply_at
                    FROM threads WHERE user_id = ? AND status = 'normal'
                    UNION ALL
                    SELECT thread_id, 0 AS is_own, created_at AS first_reply_at
                    FROM replies WHERE user_id = ? AND status = 'normal'
                ) candidates
                GROUP BY thread_id
            ) c
        ) cand
        JOIN threads t ON t.id = cand.thread_id AND t.status = 'normal'
        JOIN replies r ON r.thread_id = t.id AND r.status = 'normal' AND r.user_id <> ?
        WHERE cand.is_own
           OR r.created_at > cand.first_reply_at
           OR (r.created_at = cand.first_reply_at AND cand.first_id < r.id)
    ) events",
    [$uid, $uid, $uid, $uid, $uid, $uid, $uid, $uid],
    'events.created_at DESC, events.event_id DESC, events.kind',
    20
);
