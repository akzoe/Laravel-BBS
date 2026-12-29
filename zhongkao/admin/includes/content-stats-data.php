<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$period = $_GET['period'] ?? 'week';
if (!in_array($period, ['today', 'week', 'month', 'total'], true)) {
    $period = 'week';
}
$trend_period = $_GET['trend'] ?? ($period === 'month' ? 'month' : 'week');
if (!in_array($trend_period, ADMIN_TREND_PERIODS, true)) {
    $trend_period = 'week';
}

$business_stats = getBusinessStats($period);
$stats = $business_stats['system'];
$trend_data = $period === 'total' ? [] : getTrendData($trend_period);
$formatMetric = static function ($value, int $precision = 0, string $prefix = '', string $suffix = ''): string {
    return $value === null ? '不可用' : $prefix . number_format($value, $precision) . $suffix;
};
