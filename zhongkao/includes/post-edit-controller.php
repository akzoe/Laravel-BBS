<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

// 检查管理员权限
if (!isAdmin()) {
    redirect(getSubdirPath('/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'])));
}

$thread_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$thread = null;
$error = '';
$success = '';

if ($thread_id > 0) {
    $pdo = getDatabase();
    if (!$pdo) {
        $error = '数据库连接失败';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
        $stmt->execute([$thread_id]);
        $thread = $stmt->fetch();
        
        if (!$thread) {
            $error = '帖子不存在';
        }
    }
}

// 处理表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $thread) {
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        showError('表单验证失败，请重新提交。', 403);
    }

    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $hidden_content = trim($_POST['hidden_content'] ?? '');
    $category_id = (int)($_POST['category_id'] ?? 0);
    
    if (empty($title)) {
        $error = '标题不能为空';
    } elseif (empty($content)) {
        $error = '内容不能为空';
    } else {
        try {
            $pdo = getDatabase();
            if (!$pdo) {
                $error = '数据库连接失败';
            } else {
                // 只保存Markdown（编辑器输出的就是Markdown格式）
                $stmt = $pdo->prepare("UPDATE threads SET title = ?, content = ?, hidden_content = ?, category_id = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$title, $content, $hidden_content, $category_id, $thread_id]);
                $success = '帖子更新成功';
                
                $stmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
                $stmt->execute([$thread_id]);
                $thread = $stmt->fetch();
            }
        } catch (Exception $e) {
            $error = '更新失败：' . $e->getMessage();
        }
    }
}

// 获取分类列表
$categories = [];
try {
    $pdo = getDatabase();
    if ($pdo) {
        $stmt = $pdo->query("SELECT id, name FROM categories ORDER BY name");
        $categories = $stmt->fetchAll();
    }
} catch (Exception $e) {
}
