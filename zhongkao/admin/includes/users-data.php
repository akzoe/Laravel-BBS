<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// 获取参数
$page_num = max(1, intval($_GET['page_num'] ?? 1));
$per_page = ADMIN_ITEMS_PER_PAGE;

$search = trim($_GET['search'] ?? '');
$filter_status = $_GET['status'] ?? '';
$filter_role = $_GET['role'] ?? '';

// 构建查询
$pdo = adminPageDatabase();
$sql = "FROM users WHERE 1=1";
$params = [];

if ($search !== '') {
    $sql .= " AND (username LIKE :search OR id = :search_id)";
    $params['search'] = '%' . $search . '%';
    $params['search_id'] = ctype_digit($search) ? $search : 0;
}

if ($filter_status !== '') {
    $sql .= " AND status = :status";
    $params['status'] = $filter_status;
}

if ($filter_role !== '') {
    $sql .= " AND role = :role";
    $params['role'] = $filter_role;
}

// 获取总数
$count_sql = "SELECT COUNT(*) " . $sql;
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$page_num = max(1, min($page_num, (int)ceil($total / $per_page)));
$offset = ($page_num - 1) * $per_page;

// 获取数据
$sql = "SELECT id, username, role, status, credit_score, created_at " . $sql . " ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($sql);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
