<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_actor_id(PDO $db): int
{
    $query = $db->prepare('SELECT id FROM users WHERE username = ?');
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $query->execute([PLATFORM_ACTOR_USERNAME]);
        $id = $query->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $user_id = platform_next_user_id($db);
        try {
            $db->prepare(
                "INSERT INTO users (user_id, username, password, role, status, credit_score)
                 VALUES (?, ?, '!', 'user', 'banned', 0)"
            )->execute([$user_id, PLATFORM_ACTOR_USERNAME]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
        }
    }
    throw new RuntimeException('无法登记平台操作账号。');
}

function platform_log_operation(PDO $db, int $actor_id, string $action, string $target_type, int $target_id, array $details = []): void
{
    $encoded = json_encode($details + ['via' => 'platform_api'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->prepare(
        'INSERT INTO operation_logs (user_id, username, action, target_type, target_id, details, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $actor_id,
        PLATFORM_ACTOR_USERNAME,
        $action,
        $target_type,
        $target_id,
        $encoded === false ? null : $encoded,
        $_SERVER['REMOTE_ADDR'] ?? '',
        mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500, 'UTF-8'),
    ]);
}

function platform_log_moderation(PDO $db, int $actor_id, string $content_type, int $content_id, string $action, string $old_status, string $new_status): void
{
    platform_log_moderation_batch($db, $actor_id, $content_type, [$content_id], $action, $old_status, $new_status);
}

/**
 * Rows share the database statement timestamp. Keep the locking read's order for log IDs.
 *
 * @param non-empty-list<int> $content_ids At most 100 targets per request.
 */
function platform_log_moderation_batch(
    PDO $db, int $actor_id, string $content_type, array $content_ids, string $action, string $old_status, string $new_status
): void {
    $rows = implode(', ', array_fill(0, count($content_ids), '(?, ?, ?, ?, ?, ?)'));
    $params = [];
    foreach ($content_ids as $id) {
        array_push($params, $content_type, $id, $actor_id, $action, $old_status, $new_status);
    }
    $db->prepare(
        'INSERT INTO moderation_logs (content_type, content_id, user_id, action, old_status, new_status)
         VALUES ' . $rows
    )->execute($params);
}

function platform_transact(PDO $db, callable $fn): mixed
{
    $db->beginTransaction();
    try {
        $result = $fn();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
