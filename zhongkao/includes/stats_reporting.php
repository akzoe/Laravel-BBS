<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 解析统计时间范围
 * @param string $period
 * @return array{start:?string,end:?string}
 */
function resolveStatisticsRange($period) {
    $now = new DateTime('now', new DateTimeZone('UTC'));
    $period = strtolower((string)$period);

    switch ($period) {
        case 'today':
            $start = (clone $now)->setTime(0, 0, 0);
            $end = (clone $start)->modify('+1 day');
            break;
        case 'yesterday':
            $end = (clone $now)->setTime(0, 0, 0);
            $start = (clone $end)->modify('-1 day');
            break;
        case 'week':
        case 'month':
        case 'month_start':
        case 'quarter':
        case 'year':
            $end = (clone $now)->setTime(0, 0)->modify('+1 day');
            $start = (clone $end)->modify(match ($period) {
                'week' => '-7 days',
                'month' => '-30 days',
                'quarter' => '-3 months',
                'year' => '-1 year',
                'month_start' => '-1 day',
            });
            if ($period === 'month_start') {
                $start->modify('first day of this month');
            }
            break;
        case 'total':
        default:
            return ['start' => null, 'end' => null];
    }

    return [
        'start' => isset($start) ? $start->format('Y-m-d H:i:s') : null,
        'end' => isset($end) ? $end->format('Y-m-d H:i:s') : null,
    ];
}

/**
 * 构建时间范围条件
 * @param string $column
 * @param array $range
 * @param array $params
 * @param bool $hasWhere
 * @return string
 */
function buildRangeWhereClause($column, array $range, array &$params, $hasWhere = false) {
    $conditions = [];
    if (!empty($range['start'])) {
        $conditions[] = "$column >= ?";
        $params[] = $range['start'];
    }
    if (!empty($range['end'])) {
        $conditions[] = "$column < ?";
        $params[] = $range['end'];
    }

    if (empty($conditions)) {
        return '';
    }

    return ($hasWhere ? ' AND ' : ' WHERE ') . implode(' AND ', $conditions);
}

const STATS_PAYMENT_FILTER = "status IN ('paid','refund_pending','refunded')";

function statisticsRow(?PDO $db, string $sql, array $params = []): ?array {
    if (!$db) {
        return null;
    }
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        error_log('统计查询不可用 ' . $e->getCode());
        return null;
    }
}

function statisticsCount(?PDO $db, string $sql, array $range = [], string $column = 'created_at'): ?int {
    $params = [];
    $where = buildRangeWhereClause($column, $range, $params, true);
    $row = statisticsRow($db, 'SELECT COUNT(*) AS cnt FROM ' . $sql . $where, $params);
    return $row === null ? null : (int)$row['cnt'];
}

function computeSystemStats(array $range) {
    $db = getDatabase();
    return contentStatistics($db, $range) + [
        'orders' => statisticsCount($db, 'payment_orders WHERE ' . STATS_PAYMENT_FILTER, $range, 'paid_at'),
    ];
}

function contentStatistics(?PDO $db, array $range): array {
    return [
        'threads' => statisticsCount($db, "threads WHERE status = 'normal'", $range),
        'replies' => statisticsCount($db, "replies WHERE status = 'normal'", $range),
        'users' => statisticsCount($db, 'users WHERE 1=1', $range),
    ];
}

function getSystemStatsByPeriod($period) {
    return computeSystemStats(resolveStatisticsRange($period));
}

function statisticsRatio($value, $total, int $scale = 1): ?float {
    if ($value === null || $total === null) {
        return null;
    }
    return $total > 0 ? round($scale * $value / $total, 2) : 0.0;
}

function paymentStatistics(?PDO $db, array $range): array {
    $params = [];
    $where = buildRangeWhereClause('paid_at', $range, $params, true);
    $row = statisticsRow($db, "SELECT COUNT(*) AS paid_orders,
        COALESCE(SUM(amount),0) AS gross_revenue,
        COUNT(CASE WHEN status = 'refunded' THEN 1 END) AS refunded_orders,
        COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount ELSE 0 END),0) AS refund_amount,
        COALESCE(SUM(CASE WHEN status <> 'refunded' THEN amount ELSE 0 END),0) AS net_revenue
        FROM payment_orders WHERE " . STATS_PAYMENT_FILTER . $where, $params);
    $stats = [];
    foreach (['paid_orders','gross_revenue','refunded_orders','refund_amount','net_revenue'] as $key) {
        $stats[$key] = $row === null ? null : (str_ends_with($key, '_orders') ? (int)$row[$key] : (float)$row[$key]);
    }
    $stats['total_revenue'] = $stats['net_revenue'];
    $stats['avg_order_value'] = statisticsRatio($stats['gross_revenue'], $stats['paid_orders']);
    return $stats;
}

function inviteUsageStatistics(?PDO $db, array $range): array {
    $params = [];
    $where = buildRangeWhereClause('c.used_at', $range, $params, true);
    $row = statisticsRow($db, "SELECT COUNT(*) AS used_codes,
        COUNT(CASE WHEN c.order_id IS NULL AND c.amount = 0 THEN 1 END) AS free_codes_used,
        COUNT(DISTINCT u.id) AS identified_users,
        COUNT(CASE WHEN u.id IS NULL THEN 1 END) AS unidentified_codes
        FROM invite_codes c LEFT JOIN users u ON u.username = c.used_by
            AND c.used_by NOT REGEXP '^[0-9a-fA-F]{32}$'
        WHERE c.status = 'used'" . $where, $params);
    return [
        'used_codes' => $row === null ? null : (int)$row['used_codes'],
        'free_codes_used' => $row === null ? null : (int)$row['free_codes_used'],
        'free_codes_issued' => statisticsCount($db, 'invite_codes WHERE order_id IS NULL AND amount = 0', $range),
        'identified_users' => $row === null ? null : (int)$row['identified_users'],
        'unidentified_codes' => $row === null ? null : (int)$row['unidentified_codes'],
    ];
}

function getBusinessStats($period = 'total') {
    $db = getDatabase();
    $range = resolveStatisticsRange($period);
    $revenue = paymentStatistics($db, $range);
    $system = contentStatistics($db, $range);
    $system['orders'] = $revenue['paid_orders'];
    $usage = inviteUsageStatistics($db, $range);
    $premium = statisticsCount($db, "threads WHERE status = 'normal' AND is_premium = 1", $range);
    $credits = statisticsRow($db, "SELECT COALESCE(AVG(credit_score),0) AS average FROM users WHERE status != 'banned'");
    $pendingThreads = statisticsCount($db, "threads WHERE status = 'reviewing'");
    $pendingReplies = statisticsCount($db, "replies WHERE status = 'reviewing'");
    $moderation = statisticsRow($db, "SELECT COUNT(*) AS reviewed,
        COUNT(CASE WHEN status = 'normal' THEN 1 END) AS approved
        FROM threads WHERE status IN ('normal','rejected')");
    $params = [];
    $where = buildRangeWhereClause('created_at', $range, $params, true);
    $activity = statisticsRow($db, "SELECT COUNT(DISTINCT user_id) AS active_users FROM (
        SELECT user_id FROM threads WHERE status = 'normal' $where
        UNION ALL SELECT user_id FROM replies WHERE status = 'normal' $where
        ) AS activity", array_merge($params, $params));
    $stats = [
        'system' => $system,
        'revenue' => $revenue,
        'user_value' => ['total_users' => $system['users']] + $usage,
        'content_quality' => [
            'total_threads' => $system['threads'],
            'premium_threads' => $premium,
            'premium_rate' => statisticsRatio($premium, $system['threads'], 100),
            'avg_replies_per_thread' => statisticsRatio($system['replies'], $system['threads']),
        ],
        'credit_economy' => ['avg_user_credits' => $credits ? round((float)$credits['average'], 2) : null],
        'operation_efficiency' => [
            'pending_threads' => $pendingThreads,
            'pending_replies' => $pendingReplies,
            'approval_rate' => $moderation ? statisticsRatio($moderation['approved'], $moderation['reviewed'], 100) : null,
            'active_users' => $activity ? (int)$activity['active_users'] : null,
        ],
    ];
    $unavailable = [];
    foreach ($stats as $group => $metrics) {
        foreach ($metrics as $key => $value) {
            if ($value === null) {
                $unavailable[] = "$group.$key";
            }
        }
    }
    $stats['unavailable'] = $unavailable;
    $stats['user_value']['paying_users'] = null;
    $stats['user_value']['paying_users_reason'] = '订单未记录付款账号';
    $stats['range'] = $range + ['timezone' => 'UTC'];
    $stats['revenue']['basis'] = 'paid_at';
    return $stats;
}
