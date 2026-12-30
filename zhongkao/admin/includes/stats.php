<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

function getDashboardStats() {
    $cacheKey = 'dashboard_stats';
    $cached = function_exists('getFileCache') ? getFileCache($cacheKey) : false;
    if (is_array($cached) && ($cached['as_of'] ?? null) === gmdate('Y-m-d')) {
        return $cached;
    }
    $pdo = getDatabase();
    if (!$pdo) {
        return getDefaultDashboardStatsArray();
    }

    try {
        $today = gmdate('Y-m-d 00:00:00');
        $yesterday_start = gmdate('Y-m-d 00:00:00', time() - 86400);
        $yesterday_end = $today;
        
        // 优化：使用UNION ALL合并多个计数查询
        $payments = STATS_PAYMENT_FILTER;
        $sql = "
        SELECT
            'users_total' as metric, COUNT(*) as value FROM users
        UNION ALL
        SELECT 'users_today', COUNT(*) FROM users WHERE created_at >= ?
        UNION ALL
        SELECT 'users_yesterday', COUNT(*) FROM users WHERE created_at >= ? AND created_at < ?
        UNION ALL
        SELECT 'threads_total', COUNT(*) FROM threads WHERE status = 'normal'
        UNION ALL
        SELECT 'threads_today', COUNT(*) FROM threads WHERE created_at >= ? AND status = 'normal'
        UNION ALL
        SELECT 'threads_yesterday', COUNT(*) FROM threads WHERE created_at >= ? AND created_at < ? AND status = 'normal'
        UNION ALL
        SELECT 'replies_total', COUNT(*) FROM replies WHERE status = 'normal'
        UNION ALL
        SELECT 'replies_today', COUNT(*) FROM replies WHERE created_at >= ? AND status = 'normal'
        UNION ALL
        SELECT 'replies_yesterday', COUNT(*) FROM replies WHERE created_at >= ? AND created_at < ? AND status = 'normal'
        UNION ALL
        SELECT 'orders_total', COUNT(*) FROM payment_orders WHERE $payments
        UNION ALL
        SELECT 'orders_today', COUNT(*) FROM payment_orders WHERE paid_at >= ? AND $payments
        UNION ALL
        SELECT 'orders_yesterday', COUNT(*) FROM payment_orders WHERE paid_at >= ? AND paid_at < ? AND $payments
        UNION ALL
        SELECT 'invites_unused', COUNT(*) FROM invite_codes WHERE status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL
        UNION ALL
        SELECT 'invites_total', COUNT(*) FROM invite_codes
        UNION ALL
        SELECT 'invites_used', COUNT(*) FROM invite_codes WHERE status = 'used'";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $today,
            $yesterday_start, $yesterday_end,
            $today,
            $yesterday_start, $yesterday_end,
            $today,
            $yesterday_start, $yesterday_end,
            $today, $yesterday_start, $yesterday_end
        ]);

        // 收集结果
        $metrics = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $metrics[$row['metric']] = (int)$row['value'];
        }

        // 获取收入数据（需要SUM，单独查询）
        $revenueSql = "
        SELECT
            COALESCE(SUM(CASE WHEN paid_at >= ? THEN amount ELSE 0 END), 0) as revenue_today,
            COALESCE(SUM(amount), 0) as revenue_total,
            COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END), 0) as revenue_yesterday
        FROM payment_orders
        WHERE $payments AND status <> 'refunded'";

        $revenueStmt = $pdo->prepare($revenueSql);
        $revenueStmt->execute([$today, $yesterday_start, $yesterday_end]);
        $revenueRow = $revenueStmt->fetch(PDO::FETCH_ASSOC);

        // 构建统计数组
        $stats = [
            'as_of' => substr($today, 0, 10),
            'users' => [
                'total' => $metrics['users_total'] ?? 0,
                'today' => $metrics['users_today'] ?? 0,
                'yesterday' => $metrics['users_yesterday'] ?? 0,
                'growth_rate' => 0
            ],
            'threads' => [
                'total' => $metrics['threads_total'] ?? 0,
                'today' => $metrics['threads_today'] ?? 0,
                'yesterday' => $metrics['threads_yesterday'] ?? 0,
                'growth_rate' => 0
            ],
            'replies' => [
                'total' => $metrics['replies_total'] ?? 0,
                'today' => $metrics['replies_today'] ?? 0,
                'yesterday' => $metrics['replies_yesterday'] ?? 0,
                'growth_rate' => 0
            ],
            'orders' => [
                'total' => $metrics['orders_total'] ?? 0,
                'today' => $metrics['orders_today'] ?? 0,
                'yesterday' => $metrics['orders_yesterday'] ?? 0,
                'growth_rate' => 0
            ],
            'invites' => [
                'unused' => $metrics['invites_unused'] ?? 0,
                'total' => $metrics['invites_total'] ?? 0,
                'usage_rate' => 0
            ],
            'revenue' => [
                'today' => (float)$revenueRow['revenue_today'],
                'total' => (float)$revenueRow['revenue_total'],
                'growth_rate' => 0
            ]
        ];
        
        // 计算增长率
        $stats['users']['growth_rate'] = calculateGrowthRate(
            $stats['users']['today'], 
            $stats['users']['yesterday']
        );
        $stats['threads']['growth_rate'] = calculateGrowthRate(
            $stats['threads']['today'], 
            $stats['threads']['yesterday']
        );
        $stats['replies']['growth_rate'] = calculateGrowthRate(
            $stats['replies']['today'], 
            $stats['replies']['yesterday']
        );
        $stats['orders']['growth_rate'] = calculateGrowthRate(
            $stats['orders']['today'], 
            $stats['orders']['yesterday']
        );
        
        // 计算邀请码使用率
        $stats['invites']['usage_rate'] = $stats['invites']['total'] > 0
            ? round((($metrics['invites_used'] ?? 0) / $stats['invites']['total']) * 100, 1)
            : 0;
            
        // 计算收入增长率
        $stats['revenue']['growth_rate'] = calculateGrowthRate(
            $revenueRow['revenue_today'], 
            $revenueRow['revenue_yesterday']
        );
        
        // 缓存结果
        if (function_exists('setFileCache')) {
            setFileCache($cacheKey, $stats, defined('CACHE_TTL_STATS') ? CACHE_TTL_STATS : 300);
        }
        
        return $stats;
        
    } catch (PDOException $e) {
        writeLog('获取仪表盘统计失败', 'error', ['error' => $e->getMessage()]);
        return getDefaultDashboardStatsArray();
    }
}

/**
 * 获取最近活动
 * @param int $limit 数量限制
 * @return array
 */
function getRecentActivities($limit = 10) {
    $pdo = getDatabase();
    if (!$pdo) {
        return [];
    }
    
    try {
        $activities = [];
        
        // 最新用户（最多5个）
        $stmt = $pdo->prepare("SELECT id, username, created_at FROM users ORDER BY created_at DESC LIMIT 5");
        $stmt->execute();
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $user) {
            $activities[] = [
                'type' => 'user',
                'icon' => 'fa-user-plus',
                'color' => '#3498db',
                'title' => $user['username'] . ' 注册',
                'time' => $user['created_at'],
                'link' => '?page=users&search=' . urlencode($user['username'])
            ];
        }
        
        // 最新帖子（最多5个）
        $stmt = $pdo->prepare("SELECT id, title, created_at FROM threads ORDER BY created_at DESC LIMIT 5");
        $stmt->execute();
        $threads = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($threads as $thread) {
            $activities[] = [
                'type' => 'thread',
                'icon' => 'fa-comments',
                'color' => '#2ecc71',
                'title' => '发布帖子：' . mb_substr($thread['title'], 0, 20) . '...',
                'time' => $thread['created_at'],
                'link' => rtrim(SITE_URL, '/') . '/thread.php?id=' . $thread['id']
            ];
        }
        
        // 最新订单（最多5个）
        $stmt = $pdo->prepare("SELECT order_id, amount, paid_at FROM payment_orders WHERE status = 'paid' ORDER BY paid_at DESC LIMIT 5");
        $stmt->execute();
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orders as $order) {
            $activities[] = [
                'type' => 'order',
                'icon' => 'fa-shopping-cart',
                'color' => '#e74c3c',
                'title' => '订单 ' . $order['order_id'] . ' 完成（¥' . number_format($order['amount'], 2) . '）',
                'time' => $order['paid_at'],
                'link' => '?page=payments&search=' . urlencode($order['order_id'])
            ];
        }
        
        // 按时间排序
        usort($activities, function($a, $b) {
            return strtotime($b['time']) - strtotime($a['time']);
        });
        
        // 返回前N条
        return array_slice($activities, 0, $limit);
        
    } catch (PDOException $e) {
        writeLog('获取最近活动失败', 'error', ['error' => $e->getMessage()]);
        return [];
    }
}

/**
 * @return array{pending_threads:?int,pending_replies:?int}
 */
function pendingTasksCacheValue(): ?array {
    if (!function_exists('getFileCache') || !function_exists('pendingTasksCacheKey')) {
        return null;
    }
    $cached = getFileCache(pendingTasksCacheKey());
    if (!is_array($cached)
        || !array_key_exists('pending_threads', $cached)
        || !array_key_exists('pending_replies', $cached)
    ) {
        return null;
    }
    $threads = $cached['pending_threads'];
    $replies = $cached['pending_replies'];
    if (!is_int($threads) || $threads < 0 || !is_int($replies) || $replies < 0) {
        return null;
    }
    return ['pending_threads' => $threads, 'pending_replies' => $replies];
}

function loadPendingTasksLive(): array {
    $db = getDatabase();
    $threads = "threads WHERE status = 'reviewing'";
    $replies = "replies WHERE status = 'reviewing'";
    $row = statisticsRow($db, "SELECT (SELECT COUNT(*) FROM $threads) AS pending_threads,
                                     (SELECT COUNT(*) FROM $replies) AS pending_replies");
    if ($row !== null) {
        return [
            'pending_threads' => (int)$row['pending_threads'],
            'pending_replies' => (int)$row['pending_replies'],
        ];
    }

    // 单表不可用时保留另一项的计数。
    return [
        'pending_threads' => statisticsCount($db, $threads),
        'pending_replies' => statisticsCount($db, $replies),
    ];
}

function getPendingTasks(): array {
    $cacheKey = function_exists('pendingTasksCacheKey') ? pendingTasksCacheKey() : 'pending_tasks';
    $cacheUsable = function_exists('getFileCache')
        && function_exists('setFileCache')
        && function_exists('withFileCacheLock')
        && function_exists('siteFileCachePath')
        && siteFileCachePath($cacheKey) !== null;
    if (!$cacheUsable) {
        return loadPendingTasksLive();
    }

    $cached = pendingTasksCacheValue();
    if ($cached !== null) {
        return $cached;
    }

    return withFileCacheLock($cacheKey, static function () use ($cacheKey): array {
        $cached = pendingTasksCacheValue();
        if ($cached !== null) {
            return $cached;
        }
        $tasks = loadPendingTasksLive();
        $threads = $tasks['pending_threads'] ?? null;
        $replies = $tasks['pending_replies'] ?? null;
        if (is_int($threads) && $threads >= 0 && is_int($replies) && $replies >= 0) {
            $ttl = defined('CACHE_TTL_PENDING_TASKS') ? (int)CACHE_TTL_PENDING_TASKS : 30;
            if ($ttl > 0) {
                setFileCache($cacheKey, $tasks, $ttl);
            }
        }
        return $tasks;
    });
}

/**
 * 计算增长率辅助函数
 */
if (!function_exists('calculateGrowthRate')) {
    function calculateGrowthRate($today, $yesterday) {
        if ($yesterday > 0) {
            return round((($today - $yesterday) / $yesterday) * 100, 1);
        }
        return $today > 0 ? 100 : 0;
    }
}

/**
 * 默认统计数据
 */
if (!function_exists('getDefaultDashboardStatsArray')) {
    function getDefaultDashboardStatsArray() {
        if (function_exists('showErrorMessage')) {
            echo showErrorMessage('仪表盘统计暂时不可用，卡片中的零为占位值，请稍后刷新。');
        }
        return [
            'unavailable' => true,
            'users' => ['total' => 0, 'today' => 0, 'yesterday' => 0, 'growth_rate' => 0],
            'threads' => ['total' => 0, 'today' => 0, 'yesterday' => 0, 'growth_rate' => 0],
            'replies' => ['total' => 0, 'today' => 0, 'yesterday' => 0, 'growth_rate' => 0],
            'orders' => ['total' => 0, 'today' => 0, 'yesterday' => 0, 'growth_rate' => 0],
            'invites' => ['unused' => 0, 'total' => 0, 'usage_rate' => 0],
            'revenue' => ['today' => 0, 'total' => 0, 'growth_rate' => 0]
        ];
    }
}
