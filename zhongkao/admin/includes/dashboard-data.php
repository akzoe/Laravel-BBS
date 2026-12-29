<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// 获取统计数据
$dashboard_stats = getDashboardStats();
$pending_unavailable = in_array(null, $pending_tasks, true);
$recent_activities = getRecentActivities(10);

// 获取趋势周期参数
$trend_period = $_GET['trend'] ?? 'week';
if (!in_array($trend_period, ADMIN_TREND_PERIODS, true)) {
    $trend_period = 'week';
}

// 获取趋势数据
$trend_data = getTrendData($trend_period);
