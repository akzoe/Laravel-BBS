<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// 获取参数
$page_num = max(1, intval($_GET['page_num'] ?? 1));
$per_page = ADMIN_ITEMS_PER_PAGE;

// 搜索和筛选参数
$search = trim($_GET['search'] ?? '');
$filter_status = $_GET['status'] ?? '';
$filter_payment_type = $_GET['payment_type'] ?? '';

// 数据库连接
$pdo = adminPageDatabase();

// 构建基础查询
$sql = "FROM payment_orders WHERE 1=1";
$params = [];

// 添加搜索条件
if ($search !== '') {
    $sql .= " AND (order_id LIKE :search OR id = :search_id)";
    $params['search'] = '%' . $search . '%';
    $params['search_id'] = is_numeric($search) ? intval($search) : 0;
}

// 添加状态筛选
if ($filter_status !== '') {
    $sql .= " AND status = :status";
    $params['status'] = $filter_status;
}

// 添加支付方式筛选
if ($filter_payment_type !== '') {
    $sql .= " AND payment_type = :payment_type";
    $params['payment_type'] = $filter_payment_type;
}

// 获取总数
$count_sql = "SELECT COUNT(*) " . $sql;
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$page_num = max(1, min($page_num, (int)ceil($total / $per_page)));
$offset = ($page_num - 1) * $per_page;

// 获取数据
$sql = "SELECT id, order_id, payment_type, amount, status, paid_at, created_at " . $sql . " ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($sql);

// 绑定参数
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

$stmt->execute();
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 获取统计数据
$stats_stmt = $pdo->query("
    SELECT
        COUNT(*) as total,
        COUNT(CASE WHEN " . STATS_PAYMENT_FILTER . " THEN 1 END) as paid,
        COALESCE(SUM(CASE WHEN status IN ('paid','refund_pending') THEN amount END), 0) as revenue
    FROM payment_orders
");
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

// 获取支付方式列表（用于筛选）
$payment_types_stmt = $pdo->query("SELECT DISTINCT payment_type FROM payment_orders WHERE payment_type IS NOT NULL ORDER BY payment_type");
$payment_types = $payment_types_stmt->fetchAll(PDO::FETCH_COLUMN);
