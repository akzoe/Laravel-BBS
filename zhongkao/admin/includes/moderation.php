<?php
defined('ADMIN_INIT') || exit;

function adminContentIds($values): array
{
    if (!is_array($values) || !$values) {
        throw new InvalidArgumentException('请选择要操作的记录。');
    }
    $ids = [];
    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            throw new InvalidArgumentException('记录编号无效。');
        }
        $ids[$id] = $id;
    }
    return array_values($ids);
}

function adminAdjustReplyCounts(PDO $pdo, array $deltas): void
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
        $pdo->prepare(
            'UPDATE threads SET reply_count = reply_count + CASE id ' . implode(' ', $cases) . '
             END, updated_at = updated_at WHERE id IN (' . $marks . ')'
        )->execute([...$params, ...array_keys($chunk)]);
    }
}

function adminInsertModerationLogs(
    PDO $pdo,
    string $type,
    array $targets,
    int $actor,
    string $action,
    ?string $reason,
    string $status
): void {
    foreach (array_chunk($targets, 500) as $chunk) {
        $rows = implode(',', array_fill(0, count($chunk), "(?, ?, ?, ?, ?, 'reviewing', ?)"));
        $params = [];
        foreach ($chunk as $target) {
            array_push($params, $type, (int)$target, $actor, $action, $reason, $status);
        }
        $insert = $pdo->prepare(
            "INSERT INTO moderation_logs
                (content_type, content_id, user_id, action, reason, old_status, new_status)
             VALUES $rows"
        );
        if (!$insert->execute($params)) {
            throw new RuntimeException('写入审核记录失败。');
        }
    }
}

function adminChangeContentStatus(PDO $pdo, string $type, string $action, int $actor, array $input): array
{
    $batch = str_starts_with($action, 'batch_');
    $ids = adminContentIds($batch ? ($input['ids'] ?? []) : [$input['id'] ?? null]);
    $reply = $type === 'reply';
    $table = $reply ? 'replies' : 'threads';
    $fields = $reply ? 'id, thread_id, status' : 'id';
    $status = match ($action) {
        'approve_thread', 'approve_reply', 'batch_approve_threads', 'batch_approve_replies' => 'normal',
        'reject_thread', 'reject_reply' => 'rejected',
        'delete_thread', 'delete_reply', 'batch_delete_threads', 'batch_delete_replies' => 'deleted',
        'restore_thread' => 'normal',
    };
    $moderating = $status !== 'deleted' && $action !== 'restore_thread';
    $condition = $moderating ? "status = 'reviewing'"
        : ($action === 'restore_thread' ? "status = 'deleted'" : "status <> 'deleted'");
    $reason = null;
    if ($status === 'rejected') {
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($reason === '' || mb_strlen($reason, 'UTF-8') > 255) {
            throw new InvalidArgumentException('请填写 1 到 255 字的拒绝原因。');
        }
    }

    $pdo->beginTransaction();
    try {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $select = $pdo->prepare("SELECT $fields FROM $table WHERE id IN ($marks) AND $condition ORDER BY id FOR UPDATE");
        $select->execute($ids);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        $targets = array_column($rows, 'id');
        $count = count($targets);
        if ($count) {
            $marks = implode(',', array_fill(0, $count, '?'));
            $update = $pdo->prepare("UPDATE $table SET status = ? WHERE id IN ($marks) AND $condition");
            $update->execute([$status, ...$targets]);
            if ($update->rowCount() !== $count) {
                throw new RuntimeException('记录状态已变更。');
            }
            if ($moderating) {
                adminInsertModerationLogs(
                    $pdo,
                    $type,
                    $targets,
                    $actor,
                    $status === 'normal' ? 'approved' : 'rejected',
                    $reason,
                    $status
                );
            }
            if ($reply) {
                $deltas = [];
                foreach ($rows as $row) {
                    $delta = (int)($status === 'normal') - (int)($row['status'] === 'normal');
                    if ($delta !== 0) {
                        $threadId = (int)$row['thread_id'];
                        $deltas[$threadId] = ($deltas[$threadId] ?? 0) + $delta;
                    }
                }
                adminAdjustReplyCounts($pdo, $deltas);
            }
            logAdminAction($action, $type, $batch ? 0 : $targets[0], ['requested' => count($ids), 'count' => $count]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    if ($count > 0 && function_exists('clearPendingTasksCache')) {
        clearPendingTasksCache();
    }
    $verb = match ($status) {
        'deleted' => '删除',
        'rejected' => '拒绝',
        default => $action === 'restore_thread' ? '恢复' : '审核通过',
    };
    $message = $count ? "已{$verb} {$count} 条。" : '处理 0 条，记录不存在或状态已变更，请刷新核对。';
    return [$batch || $count > 0, $message, ['count' => $count, 'requested' => count($ids)]];
}

function adminEmptyTrash(PDO $pdo, string $type): int
{
    $reply = $type === 'reply';
    $table = $reply ? 'replies' : 'threads';
    $fields = 'id';
    $pdo->beginTransaction();
    try {
        $rows = $pdo->query("SELECT $fields FROM $table WHERE status = 'deleted' ORDER BY id FOR UPDATE")
            ->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_column($rows, 'id');
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            if (!$reply) {
                $pdo->prepare("DELETE FROM replies WHERE thread_id IN ($marks)")->execute($chunk);
            }
            $stmt = $pdo->prepare("DELETE FROM $table WHERE id IN ($marks) AND status = 'deleted'");
            $stmt->execute($chunk);
            if ($stmt->rowCount() !== count($chunk)) {
                throw new RuntimeException('回收站内容已变更。');
            }
        }
        if ($ids) {
            logAdminAction('empty_trash_' . $table, $type, 0, ['count' => count($ids), $type . '_ids' => $ids]);
        }
        $pdo->commit();
        $count = count($ids);
        if ($count > 0 && function_exists('clearPendingTasksCache')) {
            clearPendingTasksCache();
        }
        return $count;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function adminContentAction(PDO $pdo, string $type, string $action, int $actor): void
{
    $trash = str_starts_with($action, 'empty_trash_');
    $data = null;
    try {
        if ($trash) {
            $count = adminEmptyTrash($pdo, $type);
            $success = $count > 0;
            $message = $count ? "已清空回收站，共删除 {$count} 条。" : '回收站为空。';
            $data = ['count' => $count];
        } else {
            [$success, $message, $data] = adminChangeContentStatus($pdo, $type, $action, $actor, $_POST);
        }
    } catch (InvalidArgumentException $error) {
        $success = false;
        $message = $error->getMessage();
    } catch (Throwable $error) {
        writeLog('管理内容失败', 'error', ['action' => $action, 'error' => $error->getMessage()]);
        $success = false;
        $message = '操作失败，请刷新后重试。';
    }
    if ($type === 'reply' && ($trash || $action === 'batch_approve_replies')) {
        $path = '?page=replies' . ($trash ? '&status=deleted' : '');
        header('Location: ' . $path . ($success ? '&message=' : '&error=') . urlencode($message));
        exit;
    }
    jsonResponse($success, $message, $data);
}
