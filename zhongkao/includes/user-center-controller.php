<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

if (!isLoggedIn()) {
    redirect(SUBDIR . '/login.html?redirect=' . urlencode($_SERVER['REQUEST_URI']));
}

$current_user = getCurrentUser();
$pdo = getDatabase();
if (!$current_user || !$pdo) {
    showError('暂时无法读取账号，请稍后重试。', 503);
}

$page_titles = [
    'profile' => '个人资料',
    'threads' => '我的帖子',
    'replies' => '我的回复',
    'notices' => '站内提醒',
    'settings' => '账户设置'
];
$page = $_GET['page'] ?? 'profile';
if (!is_string($page) || !isset($page_titles[$page])) {
    $page = 'profile';
}

$avatarChoices = ['默认' => null];
foreach (['青绿' => '#107960', '深蓝' => '#245492', '紫色' => '#70449b'] as $label => $color) {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><circle fill="' . $color . '" cx="20" cy="20" r="20"/><path fill="white" d="M20 6L32 30H8Z"/></svg>';
    $avatarChoices[$label] = 'data:image/svg+xml;base64,' . base64_encode($svg);
}

$message = '';
$error = '';
$action = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        http_response_code(403);
        $error = '表单已失效，请刷新后重试。';
    } else {
        try {
            require __DIR__ . '/../user/actions.php';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = '保存失败，请稍后重试。';
        }
    }
}

$loadFailed = false;
try {
    if ($page === 'profile') {
        $stmt = $pdo->prepare("SELECT
                (SELECT COUNT(*) FROM threads WHERE user_id = ? AND status = 'normal') AS thread_count,
                COUNT(*) AS reply_count,
                COUNT(DISTINCT CASE WHEN COALESCE(t.hidden_content, '') <> '' THEN r.thread_id END) AS unlocked_count
            FROM replies r JOIN threads t ON t.id = r.thread_id
            WHERE r.user_id = ? AND r.status = 'normal' AND t.status = 'normal'");
        $stmt->execute([$current_user['id'], $current_user['id']]);
        $user_stats = $stmt->fetch();
    } elseif (in_array($page, ['threads', 'replies', 'notices'], true)) {
        $replyPreviewOnly = $page === 'replies';
        require __DIR__ . '/user-' . $page . '-data.php';
    }
} catch (PDOException $e) {
    $loadFailed = true;
    writeLog('用户中心读取失败', 'error', ['page' => $page, 'user_id' => $current_user['id']]);
}
