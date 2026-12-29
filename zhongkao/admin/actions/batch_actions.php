<?php
require_once __DIR__ . '/../includes/action-bootstrap.php';

if (($_POST['action'] ?? '') !== 'export_data' || ($_POST['type'] ?? '') !== 'users') {
    jsonResponse(false, '不支持的导出类型');
}
$pdo = getDatabase();
if (!$pdo) jsonResponse(false, '数据库连接失败');

$stmt = $pdo->query("SELECT id, username, role, status, created_at FROM users ORDER BY id");
$filename = 'export_' . date('Y-m-d_His') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
$output = fopen('php://output', 'wb');
fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, ['ID', '用户名', '角色', '状态', '注册时间'], ',', '"', '');
$count = 0;
while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
    fputcsv($output, $row, ',', '"', '');
    $count++;
}
fclose($output);
logAdminAction('export_data', 'system', 0, ['type' => 'users', 'count' => $count]);
exit;
