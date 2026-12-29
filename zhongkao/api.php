<?php
require_once 'config.php';
require_once 'includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json_response(['success' => false, 'message' => '只支持POST请求'], 405);
}

$action = $_POST['action'] ?? '';

try {
    switch ($action) {
        case 'get_thread_details':
            $thread_id = intval($_POST['thread_id'] ?? 0);

            if ($thread_id <= 0) {
                api_json_response(['success' => false, 'message' => '无效的帖子ID']);
            }

            session_start();
            if (!isset($_SESSION['user_id'])) {
                api_json_response(['success' => false, 'message' => '未登录']);
            }

            $pdo = getDatabase();
            if ($pdo === null) {
                api_json_response(['success' => false, 'message' => '服务器错误']);
            }
            $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();

            if (!$user || $user['role'] !== 'admin') {
                api_json_response(['success' => false, 'message' => '权限不足']);
            }

            $stmt = $pdo->prepare("
                SELECT t.id, t.title, t.content, t.hidden_content,
                       t.user_id, u.username, t.category_id, t.view_count, t.reply_count, 
                       t.status, t.is_sticky, t.is_essence, t.is_locked, t.created_at, t.updated_at
                FROM threads t
                LEFT JOIN users u ON t.user_id = u.id
                WHERE t.id = ?
            ");
            $stmt->execute([$thread_id]);
            $thread = $stmt->fetch();

            if (!$thread) {
                api_json_response(['success' => false, 'message' => '帖子不存在']);
            }

            api_json_response([
                'success' => true,
                'thread' => $thread
            ]);

        default:
            api_json_response(['success' => false, 'message' => '未知操作']);
    }
} catch (Exception $e) {
    error_log('API Error: ' . $e->getMessage());
    api_json_response(['success' => false, 'message' => '服务器错误']);
}
