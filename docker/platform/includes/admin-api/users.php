<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const PLATFORM_USER_SELECT = "SELECT u.id, u.user_id, u.username, u.role, u.status, u.credit_score,
    u.avatar_url, u.last_login_at, u.created_at,
    (SELECT COUNT(*) FROM threads t WHERE t.user_id = u.id AND t.status = 'normal') AS thread_count,
    (SELECT COUNT(*) FROM replies r JOIN threads t ON t.id = r.thread_id
        WHERE r.user_id = u.id AND r.status = 'normal' AND t.status = 'normal') AS reply_count,
    (SELECT COALESCE(SUM(t.view_count), 0) FROM threads t WHERE t.user_id = u.id AND t.status = 'normal') AS total_views";

function platform_user_detail(PDO $db, int $id): array
{
    $query = $db->prepare(PLATFORM_USER_SELECT . ', u.login_attempts, u.locked_until FROM users u WHERE u.id = ?');
    $query->execute([$id]);
    $user = $query->fetch();
    if ($user === false) {
        throw new DomainException('用户不存在。');
    }
    return $user;
}

function platform_api_ensure_user(PDO $db, int $id): array
{
    $query = $db->prepare('SELECT id, username, role, status FROM users WHERE id = ?');
    $query->execute([$id]);
    $user = $query->fetch();
    if ($user === false) {
        platform_api_response(404, ['error' => '本站没有这个用户。']);
    }
    if ($user['username'] === PLATFORM_ACTOR_USERNAME) {
        throw new DomainException('平台操作账号不能修改。');
    }
    return $user;
}

function platform_locked_user(PDO $db, int $id): array
{
    $query = $db->prepare('SELECT id, username, role, status FROM users WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    $user = $query->fetch();
    if ($user === false) {
        throw new DomainException('用户不存在。');
    }
    return $user;
}

function platform_user_has_references(PDO $db, int $id): bool
{
    $query = $db->prepare(
        'SELECT 1 FROM threads WHERE user_id = ?
         UNION ALL SELECT 1 FROM replies WHERE user_id = ?
         UNION ALL SELECT 1 FROM user_stats WHERE user_id = ?
         UNION ALL SELECT 1 FROM operation_logs WHERE user_id = ?
         UNION ALL SELECT 1 FROM moderation_logs WHERE user_id = ?
         LIMIT 1'
    );
    $query->execute([$id, $id, $id, $id, $id]);
    return $query->fetchColumn() !== false;
}

function platform_admin_user_read_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listUsers', 'getUser', 'exportUsers'], true)) {
        if ($operation === 'listUsers') {
            [$page, $per_page, $offset] = platform_api_page();
            $status = platform_api_filter('status', ['active', 'banned', 'pending']);
            $role = platform_api_filter('role', ['user', 'admin', 'moderator']);
            $search = platform_api_search('search');
            $where = [];
            $params = [];
            if ($status !== null) {
                $where[] = 'u.status = ?';
                $params[] = $status;
            }
            if ($role !== null) {
                $where[] = 'u.role = ?';
                $params[] = $role;
            }
            if ($search !== null) {
                $where[] = '(u.username LIKE ? OR u.id = ?)';
                $params[] = platform_api_like($search);
                $params[] = platform_api_search_id($search);
            }
            $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM users u' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                PLATFORM_USER_SELECT . ' FROM users u' . $where_sql . '
                 ORDER BY u.created_at DESC, u.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'users' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getUser') {
            $id = platform_api_query_id('id');
            try {
                $user = platform_user_detail($db, $id);
            } catch (DomainException $error) {
                platform_api_response(404, ['error' => '本站没有这个用户。']);
            }
            platform_api_response(200, ['site' => $site, 'user' => $user]);
        }

        if ($operation === 'exportUsers') {
            [$page, $per_page, $offset] = platform_api_export_page();
            $total = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $query = $db->prepare(
                'SELECT id, user_id, username, role, status, credit_score, last_login_at, created_at
                 FROM users ORDER BY id LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute();
            $users = $query->fetchAll();
            platform_api_response(200, [
                'site' => $site,
                'users' => $users,
                'count' => count($users),
                'total' => $total,
                'page' => $page,
                'per_page' => $per_page,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }
    }
}

function platform_admin_user_write_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['updateUser', 'banUser', 'unbanUser', 'batchBanUsers', 'deleteUser'], true)) {
        if ($operation === 'updateUser') {
            $input = platform_api_input([
                'id' => 'int',
                'username' => 'string',
                'role' => 'string',
                'status' => 'string',
                'credit_score' => 'int',
            ]);
            if ($input['id'] < 1) {
                throw new InvalidArgumentException();
            }
            $username = trim($input['username']);
            if (!preg_match('/\A[a-zA-Z0-9_]{3,20}\z/', $username)) {
                throw new InvalidArgumentException();
            }
            if (!in_array($input['role'], ['user', 'admin', 'moderator'], true)
                || !in_array($input['status'], ['active', 'banned', 'pending'], true)
                || abs($input['credit_score']) > 1000000) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_user($db, $input['id']);
            $actor = platform_actor_id($db);
            $user = platform_transact($db, function () use ($db, $input, $username, $actor) {
                platform_locked_user($db, $input['id']);
                $taken = $db->prepare('SELECT 1 FROM users WHERE username = ? AND id != ?');
                $taken->execute([$username, $input['id']]);
                if ($taken->fetchColumn() !== false) {
                    throw new DomainException('用户名已被占用。');
                }
                try {
                    $db->prepare('UPDATE users SET username = ?, role = ?, status = ?, credit_score = ? WHERE id = ?')
                        ->execute([$username, $input['role'], $input['status'], $input['credit_score'], $input['id']]);
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) === 1062) {
                        throw new DomainException('用户名已被占用。');
                    }
                    throw $e;
                }
                platform_log_operation($db, $actor, 'update_user', 'user', $input['id'], [
                    'username' => $username,
                    'role' => $input['role'],
                    'status' => $input['status'],
                    'credit_score' => $input['credit_score'],
                ]);
                return platform_user_detail($db, $input['id']);
            });
            platform_api_response(200, ['site' => $site, 'user' => $user]);
        }

        if ($operation === 'banUser' || $operation === 'unbanUser') {
            ['id' => $id] = platform_api_input(['id' => 'int']);
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            platform_api_ensure_user($db, $id);
            $actor = platform_actor_id($db);
            $user = platform_transact($db, function () use ($db, $id, $actor, $operation) {
                $locked = platform_locked_user($db, $id);
                if ($locked['username'] === PLATFORM_ACTOR_USERNAME) {
                    throw new DomainException('平台操作账号不能修改。');
                }
                if ($operation === 'banUser') {
                    if ($locked['role'] === 'admin') {
                        throw new DomainException('不能封禁管理员账号。');
                    }
                    if ($locked['status'] === 'banned') {
                        throw new DomainException('用户已封禁。');
                    }
                    $db->prepare("UPDATE users SET status = 'banned' WHERE id = ?")->execute([$id]);
                    platform_log_operation($db, $actor, 'ban_user', 'user', $id);
                } else {
                    if ($locked['status'] !== 'banned') {
                        throw new DomainException('用户不在封禁状态。');
                    }
                    $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$id]);
                    platform_log_operation($db, $actor, 'unban_user', 'user', $id);
                }
                return platform_user_detail($db, $id);
            });
            platform_api_response(200, ['site' => $site, 'user' => $user]);
        }

        if ($operation === 'batchBanUsers') {
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $updated = platform_transact($db, function () use ($db, $ids, $actor) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare(
                    "UPDATE users SET status = 'banned'
                     WHERE id IN ($placeholders) AND role != 'admin' AND status != 'banned' AND username != ?"
                );
                $query->execute([...$ids, PLATFORM_ACTOR_USERNAME]);
                $count = $query->rowCount();
                platform_log_operation($db, $actor, 'batch_ban_users', 'user', 0, [
                    'requested' => count($ids),
                    'updated' => $count,
                ]);
                return $count;
            });
            platform_api_response(200, ['site' => $site, 'requested' => count($ids), 'updated' => $updated]);
        }

        if ($operation === 'deleteUser') {
            ['id' => $id] = platform_api_input(['id' => 'int']);
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            // Reject referenced accounts before opening a transaction; the locked
            // transaction repeats the check so concurrent writes remain safe.
            $guard = $db->prepare(
                "SELECT u.id, u.username, u.role, u.status,
                    (EXISTS(SELECT 1 FROM threads WHERE user_id = u.id)
                     OR EXISTS(SELECT 1 FROM replies WHERE user_id = u.id)
                     OR EXISTS(SELECT 1 FROM user_stats WHERE user_id = u.id)
                     OR EXISTS(SELECT 1 FROM operation_logs WHERE user_id = u.id)
                     OR EXISTS(SELECT 1 FROM moderation_logs WHERE user_id = u.id)) AS has_references
                 FROM users u WHERE u.id = ?"
            );
            $guard->execute([$id]);
            $user = $guard->fetch();
            if ($user === false) {
                platform_api_response(404, ['error' => '本站没有这个用户。']);
            }
            if ($user['username'] === PLATFORM_ACTOR_USERNAME) {
                throw new DomainException('平台操作账号不能修改。');
            }
            if ($user['role'] === 'admin') {
                throw new DomainException('不能删除管理员账号。');
            }
            if ((int) $user['has_references'] !== 0) {
                throw new DomainException('用户仍有关联内容或日志，不能删除。');
            }
            $actor = platform_actor_id($db);
            platform_transact($db, function () use ($db, $id, $actor) {
                $locked = platform_locked_user($db, $id);
                if ($locked['role'] === 'admin') {
                    throw new DomainException('不能删除管理员账号。');
                }
                if (platform_user_has_references($db, $id)) {
                    throw new DomainException('用户仍有关联内容或日志，不能删除。');
                }
                $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                platform_log_operation($db, $actor, 'delete_user', 'user', $id);
            });
            platform_api_response(200, ['site' => $site, 'id' => $id, 'deleted' => true]);
        }
    }
}
