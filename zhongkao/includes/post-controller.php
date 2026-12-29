<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

// 检查用户登录
if (!isLoggedIn()) {
    redirect(getSubdirPath('/login.html?redirect=' . urlencode($_SERVER['REQUEST_URI'])));
}

$current_user = getCurrentUser();
$error = '';
if (!$current_user) {
    showError('暂时无法读取账号，请稍后重试。', 503);
}
$resubmitId = 0;
$draft = [];
if (isset($_GET['resubmit']) || isset($_POST['resubmit_id']) || isset($_POST['review_id'])) {
    $resubmitId = filter_var($_GET['resubmit'] ?? $_POST['resubmit_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$resubmitId || (isset($_POST['resubmit_id']) && (string)$resubmitId !== $_POST['resubmit_id'])) {
        showError('稿件编号不一致，请返回我的帖子重新打开。', 400);
    }
}

// 获取可用栏目列表
$pdo = getDatabase();
$categories = [];
if (!$pdo) showError('暂时无法读取投稿信息，请稍后重试。', 503);
try {
    if ($resubmitId) {
        $stmt = $pdo->prepare("SELECT t.title, t.content, t.hidden_content, t.category_id, m.reason, COALESCE(m.id, 0) AS review_id
            FROM threads t LEFT JOIN moderation_logs m ON m.id = (
                SELECT MAX(id) FROM moderation_logs WHERE content_type = 'thread' AND content_id = t.id AND action = 'rejected'
            ) WHERE t.id = ? AND t.user_id = ? AND t.status = 'rejected'");
        $stmt->execute([$resubmitId, $current_user['id']]);
        $draft = $stmt->fetch();
        if (!$draft) showError('未找到可重投的稿件，请返回我的帖子查看。', 404);
    }
    $stmt = $pdo->query("SELECT id, name, slug FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
    $categories = $stmt->fetchAll();
} catch (PDOException $e) {
    showError('暂时无法读取稿件或栏目，请稍后重试。', 503);
}

$postFields = array_filter($_POST, 'is_string') + $draft;
if (!$resubmitId && $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['category_id'])) {
    $preferred = filter_var($_GET['category_id'], FILTER_VALIDATE_INT);
    if ($preferred && in_array($preferred, array_column($categories, 'id'), true)) {
        $postFields['category_id'] = $preferred;
    }
}
$postTitle = $resubmitId ? '修改并重投' : '发新帖';

// 处理发帖提交
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_thread'])) {
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        $error = '安全验证失败，请重新提交';
    } else {
        $title_validation = validateAndFilterInput($_POST['title'] ?? '', 'text', THREAD_TITLE_MAX_LENGTH);
        $content_validation = validateAndFilterInput($_POST['content'] ?? '', 'html', null);
        $hidden_content_validation = validateAndFilterInput($_POST['hidden_content'] ?? '', 'html', null, ['allow_empty' => true]);
        $category_validation = validateAndFilterInput($_POST['category_id'] ?? '', 'int');

        if (!$title_validation['valid']) {
            $error = '标题' . $title_validation['error'];
        } elseif (!$content_validation['valid']) {
            $error = '内容' . $content_validation['error'];
        } elseif (!$hidden_content_validation['valid']) {
            $error = '隐藏内容' . $hidden_content_validation['error'];
        } elseif (!$category_validation['valid']) {
            $error = '请选择发帖版块。';
        } else {
            $title = $title_validation['data'];
            $content = $content_validation['data'];
            $hidden_content = $hidden_content_validation['data'];
            $category_id = $category_validation['data'];

            $result = createThread(
                $title,
                $content,
                $hidden_content,
                $current_user['id'],
                $category_id,
                [
                    'resubmit_id' => $resubmitId,
                    'review_id' => filter_var($_POST['review_id'] ?? '', FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                ]
            );

            if ($result['success']) {
                redirect(threadUrl($result['thread_id']));
            } else {
                $error = $result['error'];
            }
        }
    }
}
