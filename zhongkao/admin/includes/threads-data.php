<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// 获取参数
$page_num = max(1, intval($_GET['page_num'] ?? 1));
$per_page = defined('ADMIN_ITEMS_PER_PAGE') ? ADMIN_ITEMS_PER_PAGE : 20;

$search = trim($_GET['search'] ?? '');
$filter_status = $_GET['status'] ?? '';
$filter_category = intval($_GET['category'] ?? 0);

$pdo = adminPageDatabase();

// 构建查询
$sql = " WHERE 1=1";
$params = [];

if ($search !== '') {
    $sql .= " AND (t.title LIKE ? OR t.id = ?)";
    $params[] = '%' . $search . '%';
    $params[] = is_numeric($search) ? intval($search) : 0;
}

// 状态过滤：默认排除已删除
if ($filter_status === '') {
    $sql .= " AND t.status != 'deleted'";
} elseif ($filter_status !== '') {
    $sql .= " AND t.status = ?";
    $params[] = $filter_status;
}

if ($filter_category > 0) {
    $sql .= " AND t.category_id = ?";
    $params[] = $filter_category;
}

// 获取总数
$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM threads t" . $sql);
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$page_num = max(1, min($page_num, (int)ceil($total / $per_page)));
$offset = ($page_num - 1) * $per_page;

// 获取数据
$stmt = $pdo->prepare("SELECT t.id, t.title, t.status, t.category_id, t.is_sticky, t.is_essence,
        t.is_locked, t.created_at, t.reply_count, u.username, c.name AS category_name
    FROM threads t
    LEFT JOIN users u ON t.user_id = u.id
    LEFT JOIN categories c ON t.category_id = c.id" . $sql . "
    ORDER BY t.created_at DESC, t.id DESC LIMIT ? OFFSET ?");
$stmt->execute([...$params, $per_page, $offset]);
$threads = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 获取栏目列表
$categories = [];
$cat_stmt = $pdo->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY sort_order");
$categories = $cat_stmt->fetchAll(PDO::FETCH_ASSOC);
