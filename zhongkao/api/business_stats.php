<?php
define('MVP_INIT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

header('Cache-Control: private, no-store');
if (!isAdmin()) {
    api_json_response(['success' => false, 'error' => '权限不足'], 403);
}

$period = $_GET['period'] ?? 'today';
if (!in_array($period, ['today', 'yesterday', 'week', 'month', 'month_start', 'total'], true)) {
    api_json_response(['success' => false, 'error' => '无效的时间段参数'], 400);
}

$stats = getBusinessStats($period);
$ok = !$stats['unavailable'];
api_json_response([
    'success' => $ok,
    'error' => $ok ? null : '部分统计不可用',
    'period' => $period,
    'stats' => $stats,
    'timestamp' => time(),
    'formatted_time' => date('Y-m-d H:i:s'),
], $ok ? 200 : 503);
