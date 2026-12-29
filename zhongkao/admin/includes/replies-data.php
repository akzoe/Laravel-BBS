<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$page_num = max(1, intval($_GET['page_num'] ?? 1));
$per_page = ADMIN_ITEMS_PER_PAGE;
$search = trim($_GET['search'] ?? '');
$filter_status = $_GET['status'] ?? '';

$pdo = adminPageDatabase();
$sql = "FROM replies r LEFT JOIN users u ON r.user_id = u.id LEFT JOIN threads t ON r.thread_id = t.id WHERE 1=1";
$params = [];

if ($search !== '') {
    $sql .= " AND (r.content LIKE :content OR u.username LIKE :author OR t.title LIKE :title OR r.id = :search_id)";
    $params['content'] = $params['author'] = $params['title'] = '%' . $search . '%';
    $params['search_id'] = is_numeric($search) ? intval($search) : 0;
}

// 状态过滤：默认排除已删除
if ($filter_status === '') {
    $sql .= " AND r.status != 'deleted'";
} elseif ($filter_status !== '') {
    $sql .= " AND r.status = :status";
    $params['status'] = $filter_status;
}

$count_sql = "SELECT COUNT(*) " . $sql;
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$page_num = max(1, min($page_num, (int)ceil($total / $per_page)));
$offset = ($page_num - 1) * $per_page;

// 前缀含 '<' 或 NUL 时，strip_tags 可能需要后续内容才能凑满 50 字。
$reply_preview_length = 50;
$prefix = "SUBSTR(r.content, 1, $reply_preview_length)";
// SQLite 的 SUBSTR 遇 NUL 会提前结束。MySQL 按字节检查，避免排序规则忽略 NUL。
$needs_full_reply = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? "LENGTH($prefix) < $reply_preview_length OR INSTR($prefix, '<')"
    : "INSTR(CAST($prefix AS BINARY), '<') OR INSTR(CAST($prefix AS BINARY), CHAR(0))";
$sql = "SELECT r.id,
            CASE WHEN $needs_full_reply THEN r.content ELSE $prefix END AS content,
            r.thread_id, r.status, r.created_at, u.username, t.title AS thread_title
        $sql ORDER BY r.created_at DESC, r.id DESC LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($sql);
foreach ($params as $key => $value) $stmt->bindValue($key, $value);
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$replies = $stmt->fetchAll(PDO::FETCH_ASSOC);
