<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

// 检查用户登录状态
$current_user = getCurrentUser();
$is_logged_in = !empty($current_user);

// 如果未登录，重定向到登录页
if (!$is_logged_in && !isLoggedIn()) {
    $redirect_url = urlencode($_SERVER['REQUEST_URI']);
    header('Location: ' . getSubdirPath('/login.html?redirect=' . $redirect_url));
    exit;
}

// 获取搜索参数
$query = is_string($_GET['q'] ?? null) ? (preg_replace('/^\s+|\s+$/u', '', $_GET['q']) ?? '') : '';
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = POSTS_PER_PAGE;

// 搜索结果
$search_results = [];
$total_results = 0;
$total_pages = 0;
$error_message = '';

$searchFailed = !$is_logged_in;
if (!$searchFailed && isset($_GET['q']) && $query === '') {
    $error_message = '请输入搜索关键词。';
} elseif (!$searchFailed && $query !== '') {
    $filtered_query = validateAndFilterInput($query, 'text', 100, ['allow_empty' => true]);
    
    $min_length = env('SEARCH_MIN_LENGTH', 2);
    
    if (!$filtered_query['valid']) {
        $error_message = $filtered_query['error'] ?: '搜索关键词包含不安全内容，请重新输入';
    } elseif (mb_strlen($filtered_query['data'], 'UTF-8') < $min_length) {
        $error_message = '搜索关键词至少需要' . $min_length . '个字符';
    } elseif (mb_strlen($filtered_query['data'], 'UTF-8') > 100) {
        $error_message = '搜索关键词不能超过100个字符';
    } else {
        $search_data = searchThreadsByTitle($filtered_query['data'], $page, $per_page);
        if ($search_data === null) {
            $searchFailed = true;
        } else {
            $search_results = $search_data['threads'];
            $total_results = $search_data['total'];
            $total_pages = $search_data['pages'];
            $page = $search_data['page'];
            $query = $filtered_query['data'];
        }
    }
}

if ($searchFailed) {
    http_response_code(503);
    $error_message = '暂时无法加载搜索结果，已保留关键词。';
}

function searchThreadsByTitle($query, $page = 1, $per_page = POSTS_PER_PAGE) {
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }
    $search_term = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM threads t WHERE t.status = 'normal' AND t.title LIKE ? ESCAPE '!'");
        $stmt->execute([$search_term]);
        $total = (int)$stmt->fetchColumn();
        $pages = (int)ceil($total / $per_page);
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $per_page;
        
        $stmt = $pdo->prepare("SELECT t.id, t.title, t.view_count, t.reply_count, t.created_at, t.is_sticky, t.is_essence, u.user_id, u.username, u.avatar_url FROM threads t LEFT JOIN users u ON t.user_id = u.id WHERE t.status = 'normal' AND t.title LIKE ? ESCAPE '!' ORDER BY t.is_sticky DESC, t.created_at DESC, t.id DESC LIMIT ? OFFSET ?");
        $stmt->execute([$search_term, $per_page, $offset]);
        
        $threads = $stmt->fetchAll();
        return compact('threads', 'total', 'pages', 'page');
        
    } catch (PDOException $e) {
        writeLog("搜索帖子失败", 'error', ['error' => $e->getMessage()]);
        return null;
    }
}
