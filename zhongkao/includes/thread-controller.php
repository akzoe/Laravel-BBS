<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

// 获取帖子ID
$thread_id = intval($_GET['id'] ?? 0);
if (isset($_GET['external_id']) && in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)
    && explode('?', $_SERVER['REQUEST_URI'], 2)[0] === SUBDIR . '/thread.php') {
    $externalId = $_GET['external_id'];
    if (!is_string($externalId) || trim($externalId) === '' || mb_strlen($externalId) > 128) {
        showError('帖子不存在', 404);
    }
    $pdo = getDatabase();
    if (!$pdo) showError('暂时无法读取帖子，请稍后重试。', 503);
    try {
        $lookup = $pdo->prepare("SELECT id FROM threads WHERE external_id = ? AND status = 'normal'");
        $lookup->execute([$externalId]);
        $thread_id = (int)$lookup->fetchColumn();
    } catch (PDOException $e) {
        showError('暂时无法读取帖子，请稍后重试。', 503);
    }
}
if ($thread_id <= 0) {
    showError('帖子不存在', 404);
}
$page = max(1, intval($_GET['page'] ?? 1));
$previousPage = max(1, intval($_GET['prevpage'] ?? 1));
redirectLegacyForumUrl('/thread.php', threadUrl($thread_id, $page, $previousPage), ['id', 'page', 'prevpage', 'external_id']);

// 获取当前用户信息
$current_user = getCurrentUser();

// 获取帖子详情
$loadThread = static function (bool $countView) use ($thread_id, $current_user): array {
    $detail = getThreadDetail($thread_id, $current_user, $countView);
    if ($detail === null) {
        showError('暂时无法读取帖子，请稍后重试。', 503);
    }
    if ($detail === false) {
        showError('帖子不存在', 404);
    }
    return $detail;
};
$thread = $loadThread(true);

$is_logged_in = !empty($current_user);

// 检查用户是否已回复
$has_replied = false;
if ($is_logged_in) {
    $is_thread_author = (int)$current_user['id'] === (int)$thread['user_id'];
    $has_replied = $is_thread_author || hasUserReplied($current_user['id'], $thread_id);
}

$reply_error = '';
$reply_success = '';

// 处理编辑操作
$is_admin = ($current_user['role'] ?? '') === 'admin';
$is_author = ($is_logged_in && $current_user['id'] == $thread['user_id']);
$can_edit = $is_admin || ($is_author && in_array($thread['status'], ['normal', 'reviewing'], true));

// 定义登录URL
$threadLoginUrl = getSubdirPath('/login.html?callback=' . urlencode($_SERVER['REQUEST_URI']));

// 处理管理员操作
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action']) && $can_edit) {
    $admin_action = $_POST['admin_action'];
    $csrf_token = $_POST['csrf_token'] ?? null;
    if (!$is_admin && $admin_action !== 'edit_thread') {
        $reply_error = '只有管理员可以执行此操作';
    } elseif (!is_string($csrf_token) || !verifyCSRFToken($csrf_token)) {
        $reply_error = 'CSRF验证失败';
    } else {
        $pdo = getDatabase();
        
        switch ($admin_action) {
            case 'delete_thread':
                try {
                    $pdo->beginTransaction();
                    // 软删除只隐藏主题，恢复时沿用各回复原有的审核状态和计数。
                    $stmt = $pdo->prepare("UPDATE threads SET status = 'deleted' WHERE id = ?");
                    $stmt->execute([$thread_id]);
                    $pdo->commit();
                    if (function_exists('clearPendingTasksCache')) {
                        clearPendingTasksCache();
                    }
                    
                    writeLog("管理员删除帖子", 'info', ['admin' => $current_user['username'], 'thread_id' => $thread_id]);
                    redirect(forumHomeUrl() . '?msg=thread_deleted');
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $reply_error = '删除失败，请稍后重试';
                }
                break;
                
            case 'edit_thread':
                $title_validation = validateAndFilterInput($_POST['title'] ?? '', 'text', THREAD_TITLE_MAX_LENGTH);
                $content_validation = validateAndFilterInput($_POST['content'] ?? '', 'html', null);
                $editDraft = array_intersect_key(array_filter($_POST, 'is_string'), array_flip(['title', 'content', 'hidden_content']));
                $content = trim($editDraft['content'] ?? '');
                $hidden_content = trim($editDraft['hidden_content'] ?? '');
                
                if (!$title_validation['valid']) {
                    $reply_error = '标题' . $title_validation['error'];
                } elseif (trim($title_validation['data']) === '') {
                    $reply_error = '标题不能为空';
                } elseif (!$content_validation['valid']) {
                    $reply_error = '内容' . $content_validation['error'];
                } elseif (!$is_admin && ($bodyError = threadBodyError($content)) !== null) {
                    $reply_error = $bodyError;
                } else {
                    try {
                        $new_status = $is_admin ? $thread['status'] : 'reviewing';
                        $success_msg = $is_admin ? '帖子已更新' : '帖子已提交审核';
                        
                        // 只保存Markdown，不再保存HTML
                        $final_content_md = !empty($content) ? $content : $content_validation['data'];
                        
                        $stmt = $pdo->prepare("UPDATE threads SET title = ?, content = ?, hidden_content = ?, status = ?, updated_at = NOW() WHERE id = ? AND status = ? AND user_id = ?");
                        $stmt->execute([$title_validation['data'], $final_content_md, $hidden_content, $new_status, $thread_id, $thread['status'], $thread['user_id']]);
                        if ($stmt->rowCount() === 1) {
                            if (function_exists('clearPendingTasksCache')) {
                                clearPendingTasksCache();
                            }
                            $reply_success = $success_msg;
                            writeLog($is_admin ? '管理员编辑帖子' : '用户编辑帖子', 'info', ['user' => $current_user['username'], 'thread_id' => $thread_id]);
                            $thread = $loadThread(false);
                        } else {
                            $reply_error = '更新失败';
                        }
                    } catch (Exception $e) {
                        $reply_error = '更新失败，请稍后重试';
                    }
                }
                break;
                
            case 'delete_reply':
                $reply_id = filter_var($_POST['reply_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($reply_id === false) {
                    $reply_error = '无效的回复ID';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $lock = $pdo->prepare("SELECT id FROM threads WHERE id = ? FOR UPDATE");
                        $lock->execute([$thread_id]);
                        $lock->fetchColumn();
                        $stmt = $pdo->prepare("UPDATE replies SET status = 'deleted' WHERE id = ? AND thread_id = ? AND status <> 'deleted'");
                        $stmt->execute([$reply_id, $thread_id]);
                        if ($stmt->rowCount() === 1) {
                            recountThreadReplies($pdo, $thread_id);
                            $pdo->commit();
                            if (function_exists('clearPendingTasksCache')) {
                                clearPendingTasksCache();
                            }
                            $reply_success = '回复已删除';
                            writeLog('删除回复', 'info', ['user_id' => $current_user['id'], 'thread_id' => $thread_id, 'reply_id' => $reply_id]);
                        } else {
                            $pdo->rollBack();
                            $reply_error = '本帖没有可删除的这条回复';
                        }
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        writeLog('删除回复失败', 'error', ['thread_id' => $thread_id, 'reply_id' => $reply_id]);
                        $reply_error = '删除回复失败，请稍后重试';
                    }
                }
                break;

            case 'edit_reply':
                $reply_id = filter_var($_POST['reply_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $content_validation = validateAndFilterInput($_POST['content'] ?? '', 'text', null);

                if ($reply_id === false) {
                    $reply_error = '无效的回复ID';
                } elseif (!$content_validation['valid']) {
                    $reply_error = '内容' . $content_validation['error'];
                } else {
                    try {
                        $stmt = $pdo->prepare("UPDATE replies SET content = ?, updated_at = NOW() WHERE id = ? AND thread_id = ? AND status <> 'deleted'");
                        $stmt->execute([$content_validation['data'], $reply_id, $thread_id]);
                        if ($stmt->rowCount() === 1) {
                            $reply_success = '回复已更新';
                        } else {
                            $reply_error = '本帖没有可编辑的这条回复，或内容未改动';
                        }
                    } catch (PDOException $e) {
                        writeLog('编辑回复失败', 'error', ['thread_id' => $thread_id, 'reply_id' => $reply_id]);
                        $reply_error = '编辑回复失败，请稍后重试';
                    }
                }
                break;
        }
    }
}

// 处理回复提交
$replyDraft = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply']) && $is_logged_in) {
    $replyDraft = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf_token) || !verifyCSRFToken($csrf_token)) {
        $reply_error = '安全验证失败，请重新提交';
    } else {
        $content_validation = validateAndFilterInput($_POST['content'] ?? '', 'text', null);
        
        if (!$content_validation['valid']) {
            $reply_error = '回复内容' . $content_validation['error'];
        } else {
            $content = $content_validation['data'];
            $result = addReply($thread_id, $current_user['id'], $content);
            
            if ($result['success']) {
                $reply_success = $result['message'];
                redirect(threadUrl($thread_id, $page, $previousPage) . '?reply=success&reply_id=' . $result['reply_id'] . '#reply-' . $result['reply_id']);
            } else {
                $reply_error = $result['error'];
            }
        }
    }
}

$reply_data = getThreadReplies($thread_id, $page, 20, (int)($_GET['reply_id'] ?? 0));
$page = $reply_data['current_page'] ?? $page;
$threadUrl = threadUrl($thread_id, $page, $previousPage);
$thread['reply_count'] = $reply_data['total'] ?? $thread['reply_count'];
$replies = $reply_data['replies'];
$total_pages = $reply_data['pages'];

// 显示回复成功提示
if (($_GET['reply'] ?? '') === 'success' && $has_replied) {
    $reply_success = '回复成功！' . (trim((string) ($thread['hidden_content'] ?? '')) !== '' ? '现在您可以查看帖子中的隐藏内容了。' : '');
}
