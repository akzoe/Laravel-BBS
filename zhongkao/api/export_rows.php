<?php
defined('MVP_INIT') || exit;

function exportSpreadsheetCell($value): string {
    $text = (string)$value;
    return preg_match('/^\s*[=+@-]/u', $text) && !is_numeric($text) ? "'" . $text : $text;
}

function exportPageNumber($value, int $min): int {
    if ((!is_int($value) && !is_string($value)) ||
        filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]) === false) {
        throw new InvalidArgumentException('分页参数无效');
    }
    return (int)$value;
}

function exportReportRows(PDO $db, array $range): array {
    $metrics = [
        'new_users' => statisticsCount($db, 'users WHERE 1=1', $range),
        'new_threads' => statisticsCount($db, "threads WHERE status = 'normal'", $range),
        'active_users' => statisticsCount($db, 'users WHERE last_login_at IS NOT NULL', $range, 'last_login_at'),
    ] + paymentStatistics($db, $range) + inviteUsageStatistics($db, $range);
    if (in_array(null, $metrics, true)) {
        throw new RuntimeException();
    }
    $rows = [];
    foreach ($metrics as $key => $value) {
        $rows[] = ['metric' => $key, 'value' => $value];
    }
    return $rows;
}

function exportDataPage(PDO $db, array $input): array {
    $limit = min(2000, exportPageNumber($input['limit'] ?? 500, 1));
    $offset = exportPageNumber($input['offset'] ?? 0, 0);
    $type = $input['type'] ?? '';
    $period = $input['period'] ?? (in_array($type, ['revenue', 'report'], true) ? 'month' : 'total');
    if ($type === 'report') {
        $period = match ($input['reportType'] ?? $period) {
            'daily' => 'today', 'weekly' => 'week', 'monthly' => 'month',
            'quarterly' => 'quarter', 'yearly' => 'year',
            default => $input['reportType'] ?? $period,
        };
    }
    if (!in_array($period, ['total', 'all', 'today', 'yesterday', 'week', 'month', 'month_start', 'quarter', 'year'], true)) {
        throw new InvalidArgumentException('无效的时间段');
    }
    $range = resolveStatisticsRange($period);
    $dateColumn = 't.created_at';
    if ($type === 'report') {
        $columns = ['metric', 'value'];
        $data = exportReportRows($db, $range);
        $total = count($data);
        $rows = array_slice($data, $offset, $limit);
    } else {
        if ($type === 'orders' || $type === 'revenue') {
            $from = 'payment_orders t WHERE 1=1';
            $allowed = [
                'order_id' => 't.order_id', 'amount' => 't.amount', 'status' => 't.status',
                'payment_method' => 't.payment_type', 'created_at' => 't.created_at', 'paid_at' => 't.paid_at',
                'refund_amount' => "CASE WHEN t.status = 'refunded' THEN t.amount ELSE 0 END",
                'net_revenue' => "CASE WHEN t.status IN ('paid','refund_pending') THEN t.amount ELSE 0 END",
            ];
            if ($type === 'revenue') {
                $dateColumn = 't.paid_at';
                $from .= ' AND ' . STATS_PAYMENT_FILTER;
            }
        } elseif ($type === 'users') {
            $allowed = [
                'id' => 't.id', 'user_id' => 't.user_id', 'username' => 't.username', 'role' => 't.role',
                'status' => 't.status', 'credit_score' => 't.credit_score',
                'created_at' => 't.created_at', 'last_login_at' => 't.last_login_at',
            ];
            $from = 'users t WHERE ' . match ($input['userType'] ?? 'all') {
                'all' => '1=1',
                'active' => 't.last_login_at >= DATE_SUB(UTC_DATE(), INTERVAL 29 DAY)',
                'new' => 't.created_at >= DATE_SUB(UTC_DATE(), INTERVAL 29 DAY)',
                'paying' => throw new InvalidArgumentException('订单未记录付款账号，无法按付款人筛选'),
                default => throw new InvalidArgumentException('用户类型无效'),
            };
        } elseif ($type === 'content') {
            $allowed = [
                'thread_id' => 't.id', 'title' => 't.title', 'author' => 'u.username',
                'status' => 't.status', 'views' => 't.view_count', 'replies' => 't.reply_count',
                'is_locked' => 't.is_locked', 'is_essence' => 't.is_essence',
                'is_premium' => 't.is_premium', 'created_at' => 't.created_at',
            ];
            $from = 'threads t LEFT JOIN users u ON t.user_id = u.id WHERE ' . match ($input['contentType'] ?? 'all') {
                'all' => "t.status <> 'deleted'",
                'deleted' => "t.status = 'deleted'",
                'premium' => "t.status <> 'deleted' AND t.is_premium = 1",
                'featured' => "t.status <> 'deleted' AND t.is_essence = 1",
                'popular' => "t.status <> 'deleted' AND t.view_count >= 100",
                default => throw new InvalidArgumentException('内容类型无效'),
            };
        } else {
            throw new InvalidArgumentException('导出类型无效');
        }

        $fields = $input['fields'] ?? [];
        if (!is_array($fields)) {
            throw new InvalidArgumentException('导出字段无效');
        }
        $select = [];
        foreach ($fields ?: array_keys($allowed) as $field) {
            $key = is_string($field) ? strtolower(trim($field)) : '';
            if (!isset($allowed[$key])) {
                throw new InvalidArgumentException('不支持该导出字段');
            }
            $select[$key] = $allowed[$key] . ' AS `' . $key . '`';
        }
        $columns = array_keys($select);
        $params = [];
        $from .= buildRangeWhereClause($dateColumn, $range, $params, true);
        $count = $db->prepare('SELECT COUNT(*) FROM ' . $from);
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $stmt = $db->prepare('SELECT ' . implode(', ', $select) . ' FROM ' . $from .
            " ORDER BY $dateColumn DESC, t.id DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    $next = $rows && $offset + count($rows) < $total ? $offset + count($rows) : null;
    return compact('columns', 'rows', 'limit', 'offset', 'total', 'next');
}
