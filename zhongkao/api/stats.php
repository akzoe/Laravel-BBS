<?php
define('MVP_INIT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

header('Cache-Control: private, no-store');
if (!isAdmin()) {
    api_json_response(['success' => false, 'error' => '权限不足'], 403);
}
$period = $_GET['period'] ?? 'total';
if (!in_array($period, ['total', 'today', 'yesterday', 'week', 'month_start', 'month'], true)) {
    api_json_response(['success' => false, 'error' => '无效的时间段参数'], 400);
}
$stats = getSystemStatsByPeriod($period);
$missing = array_keys($stats, null, true);
api_json_response([
    'success' => !$missing,
    'error' => $missing ? '部分统计不可用' : null,
    'unavailable' => $missing,
    'period' => $period,
    'data' => $stats,
], $missing ? 503 : 200);
