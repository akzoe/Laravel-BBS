<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_reply_detail(PDO $db, int $id): array
{
    $query = $db->prepare(
        'SELECT r.id, r.thread_id, t.title AS thread_title, r.user_id, u.username,
                r.content, r.status, r.created_at, r.updated_at
         FROM replies r
         LEFT JOIN users u ON r.user_id = u.id
         LEFT JOIN threads t ON r.thread_id = t.id
         WHERE r.id = ?'
    );
    $query->execute([$id]);
    $reply = $query->fetch();
    if ($reply === false) {
        throw new DomainException('回复不存在。');
    }
    return $reply;
}

function platform_api_ensure_reply(PDO $db, int $id): void
{
    $query = $db->prepare('SELECT 1 FROM replies WHERE id = ?');
    $query->execute([$id]);
    if ($query->fetchColumn() === false) {
        platform_api_response(404, ['error' => '本站没有这个回复。']);
    }
}

function platform_locked_reply(PDO $db, int $id): array
{
    $query = $db->prepare('SELECT status, thread_id FROM replies WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    $reply = $query->fetch();
    if ($reply === false) {
        throw new DomainException('回复不存在。');
    }
    return $reply;
}

function platform_adjust_reply_counts(PDO $db, array $deltas): void
{
    $deltas = array_filter(array_map('intval', $deltas));
    if ($deltas === []) {
        return;
    }
    ksort($deltas, SORT_NUMERIC);
    foreach (array_chunk($deltas, 500, true) as $chunk) {
        $cases = [];
        $params = [];
        foreach ($chunk as $threadId => $delta) {
            $cases[] = 'WHEN ? THEN ?';
            array_push($params, $threadId, $delta);
        }
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare(
            'UPDATE threads SET reply_count = reply_count + CASE id ' . implode(' ', $cases) . '
             END, updated_at = updated_at WHERE id IN (' . $marks . ')'
        )->execute([...$params, ...array_keys($chunk)]);
    }
}

function platform_moderate_reply(
    PDO $db, int $id, string $target, string $log_action, string $reason = '', string $site = '', ?string $version = null
): array {
    $reply = platform_transact($db, function () use ($db, $id, $target, $log_action, $reason, $site, $version) {
        $reply = platform_locked_reply($db, $id);
        $status = (string) $reply['status'];
        if ($status !== 'reviewing') {
            throw new DomainException('回复不在待审核状态。');
        }
        if ($version !== null && !hash_equals(platform_review_version($site, 'reply', platform_reply_detail($db, $id)), $version)) {
            throw new DomainException('回复已变更。请重新查看详情后再审核。');
        }
        $actor = platform_actor_id($db);
        platform_record_review($db, $actor, 'reply', $id, $target, $reason);
        $db->prepare('UPDATE replies SET status = ? WHERE id = ?')->execute([$target, $id]);
        $delta = (int)($target === 'normal') - (int)($status === 'normal');
        if ($delta !== 0) {
            platform_adjust_reply_counts($db, [(int) $reply['thread_id'] => $delta]);
        }
        platform_log_operation($db, $actor, $log_action, 'reply', $id);
        return platform_reply_detail($db, $id);
    });
    if (function_exists('platform_clear_pending_tasks_cache')) {
        platform_clear_pending_tasks_cache($db, $site);
    }
    return $reply;
}

function platform_admin_reply_read_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listReplies', 'getReply'], true)) {
        if ($operation === 'listReplies') {
            [$page, $per_page, $offset] = platform_api_page();
            $status = platform_api_filter('status', ['normal', 'reviewing', 'rejected', 'deleted']);
            $thread_id = platform_api_optional_id('thread_id');
            $search = platform_api_search('search');
            $where = [];
            $params = [];
            if ($status === null) {
                $where[] = "r.status != 'deleted'";
            } else {
                $where[] = 'r.status = ?';
                $params[] = $status;
            }
            if ($thread_id !== null) {
                $where[] = 'r.thread_id = ?';
                $params[] = $thread_id;
            }
            if ($search !== null) {
                $where[] = '(r.content LIKE ? OR u.username LIKE ? OR t.title LIKE ? OR r.id = ?)';
                $like = platform_api_like($search);
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = platform_api_search_id($search);
            }
            $where_sql = ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare(
                'SELECT COUNT(*) FROM replies r
                 LEFT JOIN users u ON r.user_id = u.id
                 LEFT JOIN threads t ON r.thread_id = t.id' . $where_sql
            );
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT r.id, r.thread_id, t.title AS thread_title, r.user_id, u.username,
                        r.status, r.created_at, r.updated_at, SUBSTR(r.content, 1, 200) AS content_excerpt
                 FROM replies r
                 LEFT JOIN users u ON r.user_id = u.id
                 LEFT JOIN threads t ON r.thread_id = t.id' . $where_sql . '
                 ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'replies' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getReply') {
            $id = platform_api_query_id('id');
            $query = $db->prepare(
                'SELECT r.id, r.thread_id, t.title AS thread_title, r.user_id, u.username,
                        r.content, r.status, r.created_at, r.updated_at
                 FROM replies r
                 LEFT JOIN users u ON r.user_id = u.id
                 LEFT JOIN threads t ON r.thread_id = t.id
                 WHERE r.id = ?'
            );
            $query->execute([$id]);
            $reply = $query->fetch();
            if ($reply === false) {
                platform_api_response(404, ['error' => '本站没有这个回复。']);
            }
            platform_api_response(200, ['site' => $site, 'reply' => $reply]);
        }
    }
}

function platform_admin_reply_write_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['approveReply', 'rejectReply', 'deleteReply', 'batchApproveReplies', 'emptyTrashReplies'], true)) {
        if ($operation === 'approveReply' || $operation === 'rejectReply') {
            $spec = ['id' => 'int'];
            if ($operation === 'rejectReply') {
                $spec['reason'] = ['type' => 'string', 'required' => false];
            }
            $input = platform_api_input($spec);
            $id = $input['id'];
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_reply($db, $id);
            $reply = $operation === 'approveReply'
                ? platform_moderate_reply($db, $id, 'normal', 'approve_reply', '', $site)
                : platform_moderate_reply($db, $id, 'rejected', 'reject_reply', $input['reason'] ?? '未通过审核，请核对发帖规则。', $site);
            platform_api_response(200, ['site' => $site, 'reply' => $reply]);
        }

        if ($operation === 'deleteReply') {
            ['id' => $id] = platform_api_input(['id' => 'int']);
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_reply($db, $id);
            $actor = platform_actor_id($db);
            $reply = platform_transact($db, function () use ($db, $id, $actor) {
                $locked = platform_locked_reply($db, $id);
                $status = (string) $locked['status'];
                if ($status === 'deleted') {
                    throw new DomainException('回复已在回收站。');
                }
                $db->prepare("UPDATE replies SET status = 'deleted' WHERE id = ?")->execute([$id]);
                if ($status === 'normal') {
                    platform_adjust_reply_counts($db, [(int) $locked['thread_id'] => -1]);
                }
                platform_log_operation($db, $actor, 'delete_reply', 'reply', $id);
                return platform_reply_detail($db, $id);
            });
            if (function_exists('platform_clear_pending_tasks_cache')) {
                platform_clear_pending_tasks_cache($db, $site);
            }
            platform_api_response(200, ['site' => $site, 'reply' => $reply]);
        }

        if ($operation === 'batchApproveReplies') {
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $updated = platform_transact($db, function () use ($db, $ids, $actor) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare(
                    "SELECT id, thread_id FROM replies WHERE id IN ($placeholders) AND status = 'reviewing' FOR UPDATE"
                );
                $query->execute($ids);
                $rows = $query->fetchAll();
                $targets = array_map('intval', array_column($rows, 'id'));
                if ($targets === []) {
                    return 0;
                }
                $target_placeholders = implode(',', array_fill(0, count($targets), '?'));
                $db->prepare("UPDATE replies SET status = 'normal' WHERE id IN ($target_placeholders)")->execute($targets);
                $deltas = [];
                foreach ($rows as $row) {
                    $threadId = (int) $row['thread_id'];
                    $deltas[$threadId] = ($deltas[$threadId] ?? 0) + 1;
                }
                platform_adjust_reply_counts($db, $deltas);
                platform_log_moderation_batch($db, $actor, 'reply', $targets, 'approved', 'reviewing', 'normal');
                platform_log_operation($db, $actor, 'batch_approve_replies', 'reply', 0, [
                    'requested' => count($ids),
                    'updated' => count($targets),
                ]);
                return count($targets);
            });
            if ($updated > 0 && function_exists('platform_clear_pending_tasks_cache')) {
                platform_clear_pending_tasks_cache($db, $site);
            }
            platform_api_response(200, ['site' => $site, 'requested' => count($ids), 'updated' => $updated]);
        }

        if ($operation === 'emptyTrashReplies') {
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $deleted = platform_transact($db, function () use ($db, $ids, $actor) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare("SELECT id, status FROM replies WHERE id IN ($placeholders) FOR UPDATE");
                $query->execute($ids);
                $rows = $query->fetchAll();
                $found = [];
                foreach ($rows as $row) {
                    $found[(int) $row['id']] = (string) $row['status'];
                }
                foreach ($ids as $id) {
                    if (!isset($found[$id])) {
                        throw new DomainException('有回复不存在。');
                    }
                    if ($found[$id] !== 'deleted') {
                        throw new DomainException('只能清理回收站中的回复。');
                    }
                }
                $target_placeholders = implode(',', array_fill(0, count($ids), '?'));
                $db->prepare("DELETE FROM replies WHERE id IN ($target_placeholders)")->execute($ids);
                platform_log_operation($db, $actor, 'empty_trash_replies', 'reply', 0, ['count' => count($ids)]);
                return $ids;
            });
            if ($deleted && function_exists('platform_clear_pending_tasks_cache')) {
                platform_clear_pending_tasks_cache($db, $site);
            }
            platform_api_response(200, ['site' => $site, 'deleted' => count($deleted), 'reply_ids' => $deleted]);
        }
    }
}
