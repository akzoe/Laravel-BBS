<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

const ADMIN_TREND_PERIODS = ['week', 'month', 'current_month', 'last_month'];

function trendCacheKey(string $period, ?int $days = null): string {
    return "trend_data_{$period}_{$days}";
}

/**
 * 获取趋势数据（按日期分组） - 优化版
 * @param string $period 时间周期
 * @param int $days 天数（默认根据周期自动计算）
 * @return array 趋势数据
 */
function getTrendData($period = 'week', $days = null) {
    $unavailable = ['dates' => [], 'users' => [], 'threads' => [], 'replies' => [], 'orders' => [], 'unavailable' => true];
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $cacheKey = trendCacheKey($period, $days);
    $cached = function_exists('getFileCache') ? getFileCache($cacheKey) : false;
    if (is_array($cached) && ($cached['as_of'] ?? null) === $today->format('Y-m-d')) {
        return $cached;
    }
    $pdo = getDatabase();
    if (!$pdo) {
        return $unavailable;
    }

    $end = $today;
    if ($days === null && $period === 'last_month') {
        $start = $today->modify('first day of last month');
        $end = $today->modify('last day of last month');
    } elseif ($days === null && $period === 'current_month') {
        $start = $today->modify('first day of this month');
    } else {
        $days ??= match ($period) {
            'today' => 1,
            'week' => 7,
            default => 30,
        };
        $start = $today->modify('-' . max(0, (int)$days - 1) . ' days');
    }
    $start_date = $start->format('Y-m-d');
    $end_date = $end->format('Y-m-d');
    $dates = [];
    for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
        $dates[] = $day->format('Y-m-d');
    }

    try {
        // 优化：使用UNION ALL批量查询所有数据
        $sql = "
        SELECT 
            'user' as type,
            DATE(created_at) as date,
            COUNT(*) as cnt
        FROM users
        WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
        GROUP BY DATE(created_at)
        
        UNION ALL
        
        SELECT 
            'thread' as type,
            DATE(created_at) as date,
            COUNT(*) as cnt
        FROM threads
        WHERE status = 'normal'
        AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
        GROUP BY DATE(created_at)
        
        UNION ALL
        
        SELECT 
            'reply' as type,
            DATE(created_at) as date,
            COUNT(*) as cnt
        FROM replies
        WHERE status = 'normal'
        AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
        GROUP BY DATE(created_at)
        
        UNION ALL
        
        SELECT 
            'order' as type,
            DATE(paid_at) as date,
            COUNT(*) as cnt
        FROM payment_orders
        WHERE status IN ('paid','refund_pending','refunded')
        AND paid_at >= ? AND paid_at < DATE_ADD(?, INTERVAL 1 DAY)
        GROUP BY DATE(paid_at)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $start_date, $end_date,
            $start_date, $end_date,
            $start_date, $end_date,
            $start_date, $end_date
        ]);
        
        // 整理数据
        $counts = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[$row['type']][$row['date']] = (int)$row['cnt'];
        }
        
        // 构建返回数据
        $data = [
            'as_of' => $today->format('Y-m-d'),
            'dates' => [],
            'users' => [],
            'threads' => [],
            'replies' => [],
            'orders' => []
        ];
        
        foreach ($dates as $date) {
            $data['dates'][] = $date;
            $data['users'][] = $counts['user'][$date] ?? 0;
            $data['threads'][] = $counts['thread'][$date] ?? 0;
            $data['replies'][] = $counts['reply'][$date] ?? 0;
            $data['orders'][] = $counts['order'][$date] ?? 0;
        }
        
        // 缓存结果（1小时）
        if (function_exists('setFileCache')) {
            setFileCache($cacheKey, $data, defined('CACHE_TTL_TREND') ? CACHE_TTL_TREND : 3600);
        }
        
        return $data;
        
    } catch (PDOException $e) {
        writeLog('获取趋势数据失败', 'error', ['error' => $e->getMessage()]);
        return $unavailable;
    }
}
