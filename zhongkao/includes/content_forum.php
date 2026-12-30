<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

function getAllActiveCategories(bool $withSlug = false, bool $withMetadata = true): ?array {
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }

    try {
        $slug = $withSlug ? 'c.slug,' : '';
        $metadata = $withMetadata ? 'c.description, c.seo_title, c.seo_description,' : '';
        return $pdo->query("
            SELECT c.id, $slug c.name, $metadata COUNT(t.id) AS thread_count
            FROM categories c
            LEFT JOIN threads t ON c.id = t.category_id AND t.status = 'normal'
            WHERE c.is_active = 1
            GROUP BY c.id
            ORDER BY c.sort_order ASC, c.id ASC
        ")->fetchAll();
    } catch (PDOException $e) {
        error_log('获取栏目失败: ' . $e->getMessage());
        return null;
    }
}

function getCategoryMetadata(int $category_id): ?array {
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT description, seo_title, seo_description FROM categories WHERE id = ? LIMIT 1");
        $stmt->execute([$category_id]);
        $row = $stmt->fetch();
        return $row === false ? ['description' => null, 'seo_title' => null, 'seo_description' => null] : $row;
    } catch (PDOException $e) {
        error_log('获取栏目详情失败: ' . $e->getMessage());
        return null;
    }
}

function getThreadListByCategory(int $category_id, int $page, int $per_page): ?array {
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT t.id, t.title, LEFT(t.content, 200) AS content,
                    t.reply_count, t.view_count, t.is_sticky, t.is_essence, t.created_at, u.username, u.avatar_url
                FROM threads t LEFT JOIN users u ON t.user_id = u.id
                WHERE t.category_id = ? AND t.status = 'normal'
                ORDER BY t.created_at DESC, t.id DESC LIMIT ? OFFSET ?");
        $stmt->execute([$category_id, $per_page, ($page - 1) * $per_page]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('获取栏目帖子失败: ' . $e->getMessage());
        return null;
    }
}

function threadBodyError(string $content): ?string {
    [$masked, $links] = maskForumMarkdownLinks($content);
    $text = trim(strtr(strip_tags($masked), array_map(static fn($link) => substr($link, 1, -1), $links)));
    if ($text === '') {
        return '帖子内容不能为空';
    }
    return mb_strlen($text, 'UTF-8') < 10 ? '帖子内容至少需要10个字符' : null;
}

/**
 * 创建帖子
 * @param string $title
 * @param string $content
 * @param string $hidden_content
 * @param int $user_id
 * @param int $category_id
 * @param array $options
 * @return array
 */
function createThread($title, $content, $hidden_content, $user_id, $category_id, array $options = []) {
    $pdo = getDatabase();
    if (!$pdo) {
        return ['success' => false, 'error' => '暂时无法提交，请保留已写的内容，稍后重试。'];
    }

    $title = trim((string)$title);
    if ($title === '') {
        return ['success' => false, 'error' => '标题不能为空'];
    }
    if (mb_strlen($title, 'UTF-8') > THREAD_TITLE_MAX_LENGTH) {
        return ['success' => false, 'error' => '标题长度不能超过' . THREAD_TITLE_MAX_LENGTH . '个字符'];
    }

    $content = trim((string)$content);
    $bodyError = threadBodyError($content);
    if ($bodyError !== null) {
        return ['success' => false, 'error' => $bodyError];
    }

    $hidden_content = trim((string)$hidden_content);
    if ($hidden_content === '') {
        $hidden_content = null;
    }

    $category_id = (int)$category_id;
    if ($category_id <= 0) {
        return ['success' => false, 'error' => '栏目选择无效'];
    }

    $user_id = (int)$user_id;
    if ($user_id <= 0) {
        return ['success' => false, 'error' => '用户信息无效'];
    }

    $resubmitId = (int)($options['resubmit_id'] ?? 0);

    $is_anonymous = !empty($options['is_anonymous']) ? 1 : 0;

    $tags = null;
    if (isset($options['tags'])) {
        if (is_array($options['tags'])) {
            $normalizedTags = array_values(array_filter(array_map('trim', $options['tags']), static function ($value) {
                return $value !== '';
            }));
            if (!empty($normalizedTags)) {
                $tags = json_encode($normalizedTags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } elseif (is_string($options['tags'])) {
            $tags = trim($options['tags']);
            if ($tags === '') {
                $tags = null;
            }
        }
    }
    if ($tags !== null && mb_strlen($tags, 'UTF-8') > 500) {
        $tags = mb_substr($tags, 0, 500, 'UTF-8');
    }

    $statusOverride = null;
    if (isset($options['status']) && in_array($options['status'], ['normal', 'reviewing', 'hidden', 'deleted'], true)) {
        $statusOverride = $options['status'];
    }

    $forceReview = !empty($options['force_review']);
    $skipReview = !empty($options['skip_review']);

    try {
        $pdo->beginTransaction();

        $userStmt = $pdo->prepare('SELECT id, username, status, role FROM users WHERE id = ? LIMIT 1');
        $userStmt->execute([$user_id]);
        $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$userRow) {
            $pdo->rollBack();
            return ['success' => false, 'error' => '用户不存在'];
        }
        if ($userRow['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'error' => '账号状态异常，无法发帖'];
        }

        $categoryStmt = $pdo->prepare('SELECT id, is_active FROM categories WHERE id = ? LIMIT 1');
        $categoryStmt->execute([$category_id]);
        $categoryRow = $categoryStmt->fetch(PDO::FETCH_ASSOC);
        if (!$categoryRow) {
            $pdo->rollBack();
            return ['success' => false, 'error' => '栏目不存在'];
        }
        if ((int)$categoryRow['is_active'] !== 1) {
            $pdo->rollBack();
            return ['success' => false, 'error' => '栏目已停用'];
        }

        $requiresReview = $forceReview;
        if ($statusOverride !== null) {
            $status = $statusOverride;
            $requiresReview = ($status === 'reviewing');
        } else {
            $isModerator = in_array($userRow['role'], ['admin', 'moderator'], true);
            if ($skipReview && $isModerator) {
                $requiresReview = false;
            } elseif (!$forceReview) {
                $requiresReview = !$isModerator;
            }
            $status = $requiresReview ? 'reviewing' : 'normal';
        }

        if ($resubmitId > 0) {
            $threadId = $resubmitId;
            $status = 'reviewing';
            $requiresReview = true;
            $prior = $pdo->prepare("SELECT category_id FROM threads WHERE id = ? AND user_id = ? AND status = 'rejected' FOR UPDATE");
            $prior->execute([$threadId, $user_id]);
            $previousCategory = $prior->fetchColumn();
            if (!$previousCategory) {
                $pdo->rollBack();
                return ['success' => false, 'error' => '稿件状态已改变，请返回我的帖子查看。'];
            }
            $update = $pdo->prepare("UPDATE threads SET title = ?, content = ?, hidden_content = ?, category_id = ?, status = 'reviewing'
                WHERE id = ? AND user_id = ? AND status = 'rejected'
                  AND (SELECT COALESCE(MAX(id), 0) FROM moderation_logs
                       WHERE content_type = 'thread' AND content_id = ? AND action = 'rejected') = ?");
            $update->execute([$title, $content, $hidden_content, $category_id, $threadId, $user_id, $threadId, $options['review_id'] ?? -1]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                return ['success' => false, 'error' => '审核结果已更新，请返回我的帖子查看。'];
            }
            if ((int)$previousCategory !== $category_id) {
                $pdo->prepare('UPDATE categories SET thread_count = IF(thread_count > 0, thread_count - 1, 0) WHERE id = ?')->execute([$previousCategory]);
                $pdo->prepare('UPDATE categories SET thread_count = thread_count + 1 WHERE id = ?')->execute([$category_id]);
            }
        } else {
            $insertStmt = $pdo->prepare('INSERT INTO threads (
                    title,
                    content,
                    hidden_content,
                    user_id,
                    category_id,
                    status,
                    is_anonymous,
                    tags
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $insertStmt->execute([
                $title,
                $content,
                $hidden_content,
                $user_id,
                $category_id,
                $status,
                $is_anonymous,
                $tags
            ]);

            $threadId = (int)$pdo->lastInsertId();

            $updateCategory = $pdo->prepare('UPDATE categories SET thread_count = thread_count + 1 WHERE id = ?');
            $updateCategory->execute([$category_id]);

            $userStats = $pdo->prepare('INSERT INTO user_stats (user_id, thread_count, reply_count, total_views, total_likes)
                VALUES (?, 1, 0, 0, 0)
                ON DUPLICATE KEY UPDATE thread_count = thread_count + 1, updated_at = CURRENT_TIMESTAMP');
            $userStats->execute([
                $userRow['id']
            ]);
        }

        if ($requiresReview) {
            $moderationStmt = $pdo->prepare('INSERT INTO moderation_logs (content_type, content_id, user_id, action, reason, old_status, new_status)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $moderationStmt->execute([
                'thread',
                $threadId,
                $user_id,
                'pending',
                $options['review_reason'] ?? null,
                $resubmitId > 0 ? 'rejected' : null,
                'reviewing'
            ]);
        }

        $operationDetails = [
            'status' => $status,
            'category_id' => $category_id,
            'has_hidden_content' => $hidden_content !== null,
            'is_anonymous' => (bool)$is_anonymous
        ];
        if ($tags !== null) {
            $operationDetails['tags_length'] = mb_strlen($tags, 'UTF-8');
        }
        $operationJson = json_encode($operationDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($operationJson === false) {
            $operationJson = null;
        }

        $operationStmt = $pdo->prepare('INSERT INTO operation_logs (user_id, username, action, target_type, target_id, details, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $operationStmt->execute([
            $user_id,
            $userRow['username'],
            $resubmitId > 0 ? 'resubmit_thread' : 'create_thread',
            'thread',
            $threadId,
            $operationJson,
            getClientIP(),
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500, 'UTF-8')
        ]);

        $pdo->commit();
        if ($requiresReview && function_exists('clearPendingTasksCache')) {
            clearPendingTasksCache();
        }

        writeLog('用户发帖成功', 'info', [
            'user_id' => $user_id,
            'thread_id' => $threadId,
            'category_id' => $category_id,
            'status' => $status
        ]);

        return [
            'success' => true,
            'thread_id' => $threadId,
            'status' => $status,
            'pending_review' => $requiresReview
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('创建帖子失败: ' . $e->getMessage());
        writeLog('用户发帖失败', 'error', [
            'user_id' => $user_id,
            'category_id' => $category_id,
            'error' => $e->getMessage()
        ]);
        return ['success' => false, 'error' => '发帖失败，请稍后重试'];
    }
}

/**
 * 检查用户是否已回复指定帖子
 * @param int $user_id 用户ID
 * @param int $thread_id 帖子ID
 * @return bool 是否已回复
 */
function hasUserReplied($user_id, $thread_id) {
    $pdo = getDatabase();
    if (!$pdo) {
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM replies WHERE user_id = ? AND thread_id = ? AND status = 'normal' LIMIT 1");
        $stmt->execute([$user_id, $thread_id]);
        return $stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        error_log('检查用户回复状态失败: ' . $e->getMessage());
        return false;
    }
}

/**
 * 获取帖子详情
 * @param int $thread_id 帖子ID
 * @param array|int|null $viewer 当前用户信息或ID，用于权限判断
 * @param bool $countView 仅读取回复权限时不增加浏览量
 * @return array|false|null 帖子详情，不可见时返回 false，读取失败时返回 null
 */
function getThreadDetail($thread_id, $viewer = null, bool $countView = true): array|false|null {
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }

    $viewerId = 0;
    $viewerRole = null;
    if (is_array($viewer)) {
        $viewerId = isset($viewer['id']) ? (int)$viewer['id'] : 0;
        $viewerRole = $viewer['role'] ?? null;
    } elseif ($viewer !== null) {
        $viewerId = (int)$viewer;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT t.*, u.id as author_id, u.user_id as author_user_id, u.username, u.avatar_url, c.name AS category_name, c.slug AS category_slug
            FROM threads t
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN categories c ON t.category_id = c.id
            WHERE t.id = ?
            LIMIT 1
        ");
        $stmt->execute([$thread_id]);
        $thread = $stmt->fetch();

        if (!$thread) {
            return false;
        }

        if ($viewerRole === null && $viewerId > 0) {
            $current = getCurrentUser();
            if ($current && (int)$current['id'] === $viewerId) {
                $viewerRole = $current['role'] ?? null;
            } else {
                $roleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
                $roleStmt->execute([$viewerId]);
                $viewerRole = $roleStmt->fetchColumn() ?: null;
            }
        }

        $isOwner = $viewerId > 0 && (int)$thread['user_id'] === $viewerId;
        $isModerator = $viewerRole !== null && in_array($viewerRole, ['admin', 'moderator'], true);

        if (in_array($thread['status'], ['reviewing', 'rejected'], true)) {
            if (!$isOwner && !$isModerator) {
                return false;
            }
        } elseif ($thread['status'] !== 'normal') {
            if (!$isModerator) {
                return false;
            }
        }

        if ($countView && $thread['status'] === 'normal') {
            $update_stmt = $pdo->prepare('UPDATE threads SET view_count = view_count + 1, updated_at = updated_at WHERE id = ?');
            $update_stmt->execute([$thread_id]);
            $thread['view_count']++;
        }

        return $thread;
    } catch (PDOException $e) {
        error_log('获取帖子详情失败: ' . $e->getMessage());
        return null;
    }
}

/**
 * 获取帖子回复列表
 * @param int $thread_id 帖子ID
 * @param int $page 页码
 * @param int $per_page 每页数量
 * @return array 回复数据
 */
function getThreadReplies($thread_id, $page = 1, $per_page = 20, $target_reply = 0) {
    $pdo = getDatabase();
    if (!$pdo) {
        return ['replies' => [], 'pages' => 0, 'total' => null, 'failed' => true];
    }
    
    try {
        // 获取总回复数
        $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM replies WHERE thread_id = ? AND status = 'normal'");
        $count_stmt->execute([$thread_id]);
        $total = (int)$count_stmt->fetchColumn();
        if ($total === 0) {
            return ['replies' => [], 'pages' => 0, 'total' => 0, 'current_page' => 1];
        }
        $total_pages = (int)ceil($total / $per_page);
        if ($target_reply > 0) {
            $position = $pdo->prepare("SELECT COUNT(*) FROM replies r
                JOIN replies target ON target.id = ? AND target.thread_id = r.thread_id AND target.status = 'normal'
                WHERE r.thread_id = ? AND r.status = 'normal'
                  AND (r.created_at, r.id) < (target.created_at, target.id)");
            $position->execute([$target_reply, $thread_id]);
            $page = intdiv((int)$position->fetchColumn(), $per_page) + 1;
        }
        $page = max(1, min($page, $total_pages));
        $offset = ($page - 1) * $per_page;
        
        // 获取回复列表
        $stmt = $pdo->prepare("
            SELECT r.id, r.user_id, r.status, r.content, r.created_at, u.username, u.avatar_url
            FROM replies r 
            LEFT JOIN users u ON r.user_id = u.id 
            WHERE r.thread_id = ? AND r.status = 'normal'
            ORDER BY r.created_at ASC, r.id ASC
            LIMIT ? OFFSET ?
        ");
        $stmt->execute([$thread_id, $per_page, $offset]);
        $replies = $stmt->fetchAll();
        
        return [
            'replies' => $replies,
            'pages' => $total_pages,
            'total' => $total,
            'current_page' => $page
        ];
    } catch (PDOException $e) {
        error_log('获取帖子回复失败: ' . $e->getMessage());
        return ['replies' => [], 'pages' => 0, 'total' => null, 'failed' => true];
    }
}

function recountThreadReplies(PDO $pdo, int $threadId): void {
    $stmt = $pdo->prepare("UPDATE threads SET reply_count = (
        SELECT COUNT(*) FROM replies WHERE thread_id = ? AND status = 'normal'
    ), updated_at = updated_at WHERE id = ?");
    $stmt->execute([$threadId, $threadId]);
}

/**
 * 添加回复
 * @param int $thread_id 帖子ID
 * @param int $user_id 用户ID
 * @param string $content 回复内容
 * @return array 操作结果
 */
function addReply($thread_id, $user_id, $content) {
    if (!is_string($content) || !hasForumText(strip_tags($content))) {
        return ['success' => false, 'error' => '回复内容不能为空'];
    }

    $pdo = getDatabase();
    if (!$pdo) {
        return ['success' => false, 'error' => '暂时无法提交，请保留已写的内容，稍后重试。'];
    }
    
    try {
        $pdo->beginTransaction();
        $thread_stmt = $pdo->prepare("SELECT id, is_locked, status FROM threads WHERE id = ? FOR UPDATE");
        $thread_stmt->execute([$thread_id]);
        $thread = $thread_stmt->fetch();
        if (!$thread || $thread['status'] !== 'normal' || $thread['is_locked']) {
            $pdo->rollBack();
            return ['success' => false, 'error' => !empty($thread['is_locked']) ? '帖子已被锁定，无法回复' : '帖子暂不可回复'];
        }

        // 插入回复
        $stmt = $pdo->prepare("
            INSERT INTO replies (thread_id, user_id, content, client_ip, created_at) 
            VALUES (?, ?, ?, ?, NOW())
        ");
        $result = $stmt->execute([$thread_id, $user_id, $content, getClientIP()]);
        
        if (!$result) {
            $pdo->rollBack();
            return ['success' => false, 'error' => '回复失败'];
        }
        
        $replyId = (int)$pdo->lastInsertId();
        $pdo->prepare(
            'UPDATE threads SET reply_count = reply_count + 1, updated_at = updated_at WHERE id = ?'
        )->execute([$thread_id]);

        // 提交事务
        $pdo->commit();
        
        writeLog("用户回复成功", 'info', ['user_id' => $user_id, 'thread_id' => $thread_id]);
        
        return ['success' => true, 'message' => '回复成功', 'reply_id' => $replyId];
        
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (PDOException) {
                // A dropped connection rolls back the uncommitted transaction server-side.
            }
        }
        error_log('添加回复失败: ' . $e->getMessage());
        writeLog("用户回复失败", 'error', ['user_id' => $user_id, 'thread_id' => $thread_id, 'error' => $e->getMessage()]);
        return ['success' => false, 'error' => '回复失败，请稍后重试'];
    }
}
