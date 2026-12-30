<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_thread_detail(PDO $db, int $id): array
{
    $query = $db->prepare(
        'SELECT t.id, t.title, t.content, t.hidden_content, t.tags, t.external_id,
                t.category_id, c.slug AS category_slug, c.name AS category_name,
                t.user_id, u.username, t.status, t.reply_count, t.view_count,
                t.is_anonymous, t.is_locked, t.is_sticky, t.is_essence, t.is_premium,
                t.created_at, t.updated_at
         FROM threads t
         LEFT JOIN users u ON t.user_id = u.id
         LEFT JOIN categories c ON t.category_id = c.id
         WHERE t.id = ?'
    );
    $query->execute([$id]);
    $thread = $query->fetch();
    if ($thread === false) {
        throw new DomainException('帖子不存在。');
    }
    return $thread;
}

function platform_api_ensure_thread(PDO $db, int $id): void
{
    $query = $db->prepare('SELECT 1 FROM threads WHERE id = ?');
    $query->execute([$id]);
    if ($query->fetchColumn() === false) {
        platform_api_response(404, ['error' => '本站没有这个帖子。']);
    }
}

function platform_locked_thread_status(PDO $db, int $id): string
{
    $query = $db->prepare('SELECT status FROM threads WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    $status = $query->fetchColumn();
    if ($status === false) {
        throw new DomainException('帖子不存在。');
    }
    return (string) $status;
}

function platform_review_version(string $site, string $type, array $item): string
{
    return hash('sha256', serialize([$site, $type, $item]));
}

function platform_record_review(PDO $db, int $actor, string $type, int $id, string $target, string $reason): void
{
    if ($target === 'normal') {
        platform_log_moderation($db, $actor, $type, $id, 'approved', 'reviewing', 'normal');
        return;
    }
    $reason = trim($reason);
    if ($target !== 'rejected' || !preg_match('/\A.{1,255}\z/us', $reason) || !preg_match('/[^\p{Z}\p{C}]/u', $reason)) {
        throw new InvalidArgumentException('请填写 1 到 255 个字符的拒绝原因。');
    }
    $db->prepare(
        "INSERT INTO moderation_logs (content_type, content_id, user_id, action, old_status, new_status, reason)
         VALUES (?, ?, ?, 'rejected', 'reviewing', 'rejected', ?)"
    )->execute([$type, $id, $actor, $reason]);
}

function platform_moderate_thread(
    PDO $db, int $id, string $target, string $log_action, string $reason = '', string $site = '', ?string $version = null
): array {
    $thread = platform_transact($db, function () use ($db, $id, $target, $log_action, $reason, $site, $version) {
        $status = platform_locked_thread_status($db, $id);
        if ($status !== 'reviewing') {
            throw new DomainException('帖子不在待审核状态。');
        }
        if ($version !== null && !hash_equals(platform_review_version($site, 'thread', platform_thread_detail($db, $id)), $version)) {
            throw new DomainException('帖子已变更。请重新查看详情后再审核。');
        }
        $actor = platform_actor_id($db);
        platform_record_review($db, $actor, 'thread', $id, $target, $reason);
        $db->prepare('UPDATE threads SET status = ? WHERE id = ?')->execute([$target, $id]);
        platform_log_operation($db, $actor, $log_action, 'thread', $id);
        return platform_thread_detail($db, $id);
    });
    if (function_exists('platform_clear_pending_tasks_cache')) {
        platform_clear_pending_tasks_cache($db, $site);
    }
    return $thread;
}

function platform_admin_thread_read_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listThreads', 'getThread'], true)) {
        if ($operation === 'listThreads') {
            [$page, $per_page, $offset] = platform_api_page();
            $status = platform_api_filter('status', ['normal', 'reviewing', 'rejected', 'deleted']);
            $category_id = platform_api_optional_id('category_id');
            $search = platform_api_search('search');
            $where = [];
            $params = [];
            if ($status === null) {
                $where[] = "t.status != 'deleted'";
            } else {
                $where[] = 't.status = ?';
                $params[] = $status;
            }
            if ($category_id !== null) {
                $where[] = 't.category_id = ?';
                $params[] = $category_id;
            }
            if ($search !== null) {
                $where[] = '(t.title LIKE ? OR t.id = ?)';
                $params[] = platform_api_like($search);
                $params[] = platform_api_search_id($search);
            }
            $where_sql = ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM threads t' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT t.id, t.title, t.category_id, c.slug AS category_slug, c.name AS category_name,
                        t.user_id, u.username, t.status, t.reply_count, t.view_count,
                        t.is_anonymous, t.is_locked, t.is_sticky, t.is_essence, t.is_premium,
                        t.created_at, t.updated_at
                 FROM threads t
                 LEFT JOIN users u ON t.user_id = u.id
                 LEFT JOIN categories c ON t.category_id = c.id' . $where_sql . '
                 ORDER BY t.created_at DESC, t.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'threads' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getThread') {
            $id = platform_api_query_id('id');
            $query = $db->prepare(
                'SELECT t.id, t.title, t.content, t.hidden_content, t.tags, t.external_id,
                        t.category_id, c.slug AS category_slug, c.name AS category_name,
                        t.user_id, u.username, t.status, t.reply_count, t.view_count,
                        t.is_anonymous, t.is_locked, t.is_sticky, t.is_essence, t.is_premium,
                        t.created_at, t.updated_at
                 FROM threads t
                 LEFT JOIN users u ON t.user_id = u.id
                 LEFT JOIN categories c ON t.category_id = c.id
                 WHERE t.id = ?'
            );
            $query->execute([$id]);
            $thread = $query->fetch();
            if ($thread === false) {
                platform_api_response(404, ['error' => '本站没有这个帖子。']);
            }
            platform_api_response(200, ['site' => $site, 'thread' => $thread]);
        }
    }
}

function platform_admin_thread_write_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['createThread', 'updateThread', 'approveThread', 'rejectThread', 'deleteThread', 'restoreThread', 'batchApproveThreads', 'batchDeleteThreads', 'emptyTrashThreads'], true)) {
        if ($operation === 'createThread') {
            $input = platform_api_input([
                'category_id' => 'int',
                'user_id' => 'int',
                'title' => 'string',
                'content' => 'string',
                'hidden_content' => ['type' => 'string', 'required' => false],
                'tags' => ['type' => 'string', 'required' => false],
            ]);
            if ($input['category_id'] < 1 || $input['user_id'] < 1) {
                throw new InvalidArgumentException();
            }
            $title = trim($input['title']);
            if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
                throw new InvalidArgumentException();
            }
            $content = trim($input['content']);
            if ($content === '' || mb_strlen(strip_tags($content), 'UTF-8') < 10) {
                throw new InvalidArgumentException();
            }
            $hidden = isset($input['hidden_content']) ? trim($input['hidden_content']) : '';
            $hidden = $hidden === '' ? null : $hidden;
            $tags = isset($input['tags']) ? trim($input['tags']) : '';
            $tags = $tags === '' ? null : $tags;
            if ($tags !== null && mb_strlen($tags, 'UTF-8') > 500) {
                $tags = mb_substr($tags, 0, 500, 'UTF-8');
            }
            $thread_id = platform_transact($db, function () use ($db, $input, $title, $content, $hidden, $tags) {
                $user = $db->prepare('SELECT id, username, status FROM users WHERE id = ?');
                $user->execute([$input['user_id']]);
                $author = $user->fetch();
                if ($author === false) {
                    throw new DomainException('用户不存在。');
                }
                if ($author['status'] !== 'active') {
                    throw new DomainException('用户不是 active 状态。');
                }
                $category = $db->prepare('SELECT id, is_active FROM categories WHERE id = ?');
                $category->execute([$input['category_id']]);
                $cat = $category->fetch();
                if ($cat === false) {
                    throw new DomainException('栏目不存在。');
                }
                if ((int) $cat['is_active'] !== 1) {
                    throw new DomainException('栏目已停用。');
                }
                $db->prepare(
                    "INSERT INTO threads (title, content, hidden_content, user_id, category_id, status, is_anonymous, tags)
                     VALUES (?, ?, ?, ?, ?, 'normal', 0, ?)"
                )->execute([$title, $content, $hidden, $input['user_id'], $input['category_id'], $tags]);
                $thread_id = (int) $db->lastInsertId();
                $db->prepare('UPDATE categories SET thread_count = thread_count + 1 WHERE id = ?')->execute([$input['category_id']]);
                $db->prepare(
                    'INSERT INTO user_stats (user_id, thread_count, reply_count, total_views, total_likes)
                     VALUES (?, 1, 0, 0, 0)
                     ON DUPLICATE KEY UPDATE thread_count = thread_count + 1, updated_at = CURRENT_TIMESTAMP'
                )->execute([$input['user_id']]);
                $details = json_encode([
                    'status' => 'normal',
                    'category_id' => $input['category_id'],
                    'has_hidden_content' => $hidden !== null,
                    'via' => 'platform_api',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $db->prepare(
                    'INSERT INTO operation_logs (user_id, username, action, target_type, target_id, details, ip_address, user_agent)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $input['user_id'],
                    $author['username'],
                    'create_thread',
                    'thread',
                    $thread_id,
                    $details === false ? null : $details,
                    $_SERVER['REMOTE_ADDR'] ?? '',
                    mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500, 'UTF-8'),
                ]);
                return $thread_id;
            });
            platform_api_response(201, ['site' => $site, 'thread' => platform_thread_detail($db, $thread_id)]);
        }

        if ($operation === 'updateThread') {
            $input = platform_api_input([
                'id' => 'int',
                'title' => ['type' => 'string', 'required' => false],
                'content' => ['type' => 'string', 'required' => false],
                'hidden_content' => ['type' => 'string', 'required' => false],
                'category_id' => ['type' => 'int', 'required' => false],
                'tags' => ['type' => 'string', 'required' => false],
            ]);
            if ($input['id'] < 1) {
                throw new InvalidArgumentException();
            }
            $fields = [];
            foreach (['title', 'content', 'hidden_content', 'category_id', 'tags'] as $field) {
                if (array_key_exists($field, $input)) {
                    $fields[] = $field;
                }
            }
            if ($fields === []) {
                throw new InvalidArgumentException();
            }
            $title = null;
            if (array_key_exists('title', $input)) {
                $title = trim($input['title']);
                if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
                    throw new InvalidArgumentException();
                }
            }
            $content = null;
            if (array_key_exists('content', $input)) {
                $content = trim($input['content']);
                if ($content === '' || mb_strlen(strip_tags($content), 'UTF-8') < 10) {
                    throw new InvalidArgumentException();
                }
            }
            $hidden_set = array_key_exists('hidden_content', $input);
            $hidden = $hidden_set ? trim($input['hidden_content']) : null;
            $tags_set = array_key_exists('tags', $input);
            $tags = $tags_set ? trim($input['tags']) : null;
            if ($tags !== null && mb_strlen($tags, 'UTF-8') > 500) {
                $tags = mb_substr($tags, 0, 500, 'UTF-8');
            }
            if (array_key_exists('category_id', $input) && $input['category_id'] < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_thread($db, $input['id']);
            $actor = platform_actor_id($db);
            $thread = platform_transact($db, function () use ($db, $input, $actor, $fields, $title, $content, $hidden_set, $hidden, $tags_set, $tags) {
                platform_locked_thread_status($db, $input['id']);
                $sets = [];
                $params = [];
                if ($title !== null) {
                    $sets[] = 'title = ?';
                    $params[] = $title;
                }
                if ($content !== null) {
                    $sets[] = 'content = ?';
                    $params[] = $content;
                }
                if ($hidden_set) {
                    $sets[] = 'hidden_content = ?';
                    $params[] = $hidden === '' ? null : $hidden;
                }
                if ($tags_set) {
                    $sets[] = 'tags = ?';
                    $params[] = $tags === '' ? null : $tags;
                }
                if (array_key_exists('category_id', $input)) {
                    $category = $db->prepare('SELECT id, is_active FROM categories WHERE id = ?');
                    $category->execute([$input['category_id']]);
                    $cat = $category->fetch();
                    if ($cat === false) {
                        throw new DomainException('栏目不存在。');
                    }
                    if ((int) $cat['is_active'] !== 1) {
                        throw new DomainException('栏目已停用。');
                    }
                    $sets[] = 'category_id = ?';
                    $params[] = $input['category_id'];
                }
                $sets[] = 'updated_at = NOW()';
                $params[] = $input['id'];
                $db->prepare('UPDATE threads SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
                platform_log_operation($db, $actor, 'update_thread', 'thread', $input['id'], ['fields' => $fields]);
                return platform_thread_detail($db, $input['id']);
            });
            platform_api_response(200, ['site' => $site, 'thread' => $thread]);
        }

        if ($operation === 'approveThread' || $operation === 'rejectThread') {
            $spec = ['id' => 'int'];
            if ($operation === 'rejectThread') {
                $spec['reason'] = ['type' => 'string', 'required' => false];
            }
            $input = platform_api_input($spec);
            $id = $input['id'];
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_thread($db, $id);
            $thread = $operation === 'approveThread'
                ? platform_moderate_thread($db, $id, 'normal', 'approve_thread', '', $site)
                : platform_moderate_thread($db, $id, 'rejected', 'reject_thread', $input['reason'] ?? '未通过审核，请核对发帖规则。', $site);
            platform_api_response(200, ['site' => $site, 'thread' => $thread]);
        }

        if ($operation === 'deleteThread' || $operation === 'restoreThread') {
            ['id' => $id] = platform_api_input(['id' => 'int']);
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_thread($db, $id);
            $actor = platform_actor_id($db);
            $thread = platform_transact($db, function () use ($db, $id, $actor, $operation) {
                $status = platform_locked_thread_status($db, $id);
                if ($operation === 'deleteThread') {
                    if ($status === 'deleted') {
                        throw new DomainException('帖子已在回收站。');
                    }
                    $db->prepare("UPDATE threads SET status = 'deleted' WHERE id = ?")->execute([$id]);
                    platform_log_operation($db, $actor, 'delete_thread', 'thread', $id);
                } else {
                    if ($status !== 'deleted') {
                        throw new DomainException('只能恢复回收站中的帖子。');
                    }
                    $db->prepare("UPDATE threads SET status = 'normal' WHERE id = ?")->execute([$id]);
                    platform_log_operation($db, $actor, 'restore_thread', 'thread', $id);
                }
                return platform_thread_detail($db, $id);
            });
            if (function_exists('platform_clear_pending_tasks_cache')) {
                platform_clear_pending_tasks_cache($db, $site);
            }
            platform_api_response(200, ['site' => $site, 'thread' => $thread]);
        }

        if ($operation === 'batchApproveThreads' || $operation === 'batchDeleteThreads') {
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $updated = platform_transact($db, function () use ($db, $ids, $actor, $operation) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                if ($operation === 'batchApproveThreads') {
                    $query = $db->prepare(
                        "SELECT id FROM threads WHERE id IN ($placeholders) AND status = 'reviewing' FOR UPDATE"
                    );
                } else {
                    $query = $db->prepare(
                        "SELECT id FROM threads WHERE id IN ($placeholders) AND status != 'deleted' FOR UPDATE"
                    );
                }
                $query->execute($ids);
                $targets = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
                if ($targets === []) {
                    return 0;
                }
                $target_placeholders = implode(',', array_fill(0, count($targets), '?'));
                $status = $operation === 'batchApproveThreads' ? 'normal' : 'deleted';
                $db->prepare("UPDATE threads SET status = ? WHERE id IN ($target_placeholders)")
                    ->execute([$status, ...$targets]);
                if ($operation === 'batchApproveThreads') {
                    platform_log_moderation_batch($db, $actor, 'thread', $targets, 'approved', 'reviewing', 'normal');
                }
                platform_log_operation($db, $actor, $operation, 'thread', 0, [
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

        if ($operation === 'emptyTrashThreads') {
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $deleted = platform_transact($db, function () use ($db, $ids, $actor) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare("SELECT id, status FROM threads WHERE id IN ($placeholders) FOR UPDATE");
                $query->execute($ids);
                $rows = $query->fetchAll();
                $found = [];
                foreach ($rows as $row) {
                    $found[(int) $row['id']] = (string) $row['status'];
                }
                foreach ($ids as $id) {
                    if (!isset($found[$id])) {
                        throw new DomainException('有帖子不存在。');
                    }
                    if ($found[$id] !== 'deleted') {
                        throw new DomainException('只能清理回收站中的帖子。');
                    }
                }
                $target_placeholders = implode(',', array_fill(0, count($ids), '?'));
                $db->prepare("DELETE FROM replies WHERE thread_id IN ($target_placeholders)")->execute($ids);
                $db->prepare("DELETE FROM threads WHERE id IN ($target_placeholders)")->execute($ids);
                platform_log_operation($db, $actor, 'empty_trash_threads', 'thread', 0, ['count' => count($ids)]);
                return $ids;
            });
            if ($deleted && function_exists('platform_clear_pending_tasks_cache')) {
                platform_clear_pending_tasks_cache($db, $site);
            }
            platform_api_response(200, ['site' => $site, 'deleted' => count($deleted), 'thread_ids' => $deleted]);
        }
    }
}
