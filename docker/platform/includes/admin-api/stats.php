<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_reporting_range(string $column, string $period): string
{
    return match ($period) {
        'today' => "$column >= UTC_DATE() AND $column < DATE_ADD(UTC_DATE(), INTERVAL 1 DAY)",
        'week' => "$column >= DATE_SUB(UTC_DATE(), INTERVAL 6 DAY) AND $column < DATE_ADD(UTC_DATE(), INTERVAL 1 DAY)",
        'month' => "$column >= DATE_SUB(UTC_DATE(), INTERVAL 29 DAY) AND $column < DATE_ADD(UTC_DATE(), INTERVAL 1 DAY)",
        default => '1=1',
    };
}

function platform_admin_stats_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['getDashboardStats', 'getContentStats', 'getBusinessStats'], true)) {
        if ($operation === 'getDashboardStats') {
            $stats = [];
            foreach (['users', 'threads', 'replies'] as $table) {
                $where = $table === 'users' ? '' : " WHERE status = 'normal'";
                $row = $db->query("SELECT COUNT(*) AS total,
                    COUNT(CASE WHEN created_at >= UTC_DATE() THEN 1 END) AS today,
                    COUNT(CASE WHEN created_at >= UTC_DATE() - INTERVAL 1 DAY AND created_at < UTC_DATE() THEN 1 END) AS yesterday
                    FROM $table$where")->fetch(PDO::FETCH_ASSOC);
                foreach ($row as $period => $value) {
                    $stats[$table . '_' . $period] = (int)$value;
                }
            }
            $orders = $db->query("SELECT COUNT(*) AS orders_paid_total,
                COUNT(CASE WHEN DATE(paid_at) = UTC_DATE() THEN 1 END) AS orders_paid_today,
                COUNT(CASE WHEN DATE(paid_at) = UTC_DATE() - INTERVAL 1 DAY THEN 1 END) AS orders_paid_yesterday,
                COALESCE(SUM(CASE WHEN status <> 'refunded' THEN amount END), 0) AS revenue_total,
                COALESCE(SUM(CASE WHEN status <> 'refunded' AND DATE(paid_at) = UTC_DATE() THEN amount END), 0) AS revenue_today,
                COALESCE(SUM(CASE WHEN status <> 'refunded' AND DATE(paid_at) = UTC_DATE() - INTERVAL 1 DAY THEN amount END), 0) AS revenue_yesterday
                FROM payment_orders WHERE status IN ('paid','refund_pending','refunded')")->fetch(PDO::FETCH_ASSOC);
            foreach ($orders as $key => $value) {
                $stats[$key] = str_starts_with($key, 'revenue_') ? (float)$value : (int)$value;
            }
            $invites = $db->query("SELECT COUNT(*) AS invites_total,
                COUNT(CASE WHEN status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL THEN 1 END) AS invites_active,
                COUNT(CASE WHEN status = 'used' THEN 1 END) AS invites_used,
                COUNT(CASE WHEN status = 'revoked' THEN 1 END) AS invites_revoked,
                COUNT(CASE WHEN status = 'refund_hold' THEN 1 END) AS invites_refund_hold
                FROM invite_codes")->fetch(PDO::FETCH_ASSOC);
            $stats += array_map('intval', $invites);
            platform_api_response(200, ['site' => $site, 'stats' => $stats]);
        }

        if ($operation === 'getContentStats') {
            $period = platform_api_period();
            $range = platform_reporting_range('created_at', $period);
            $thread_counts = ['normal' => 0, 'reviewing' => 0, 'rejected' => 0, 'deleted' => 0];
            $threads_total = 0;
            foreach ($db->query('SELECT status, COUNT(*) AS total FROM threads GROUP BY status')->fetchAll() as $row) {
                $status = (string) $row['status'];
                $count = (int) $row['total'];
                $threads_total += $count;
                if (array_key_exists($status, $thread_counts)) {
                    $thread_counts[$status] = $count;
                }
            }
            $reply_counts = ['normal' => 0, 'reviewing' => 0, 'rejected' => 0, 'deleted' => 0];
            $replies_total = 0;
            foreach ($db->query('SELECT status, COUNT(*) AS total FROM replies GROUP BY status')->fetchAll() as $row) {
                $status = (string) $row['status'];
                $count = (int) $row['total'];
                $replies_total += $count;
                if (array_key_exists($status, $reply_counts)) {
                    $reply_counts[$status] = $count;
                }
            }
            $total_views = (int) $db->query('SELECT COALESCE(SUM(view_count), 0) FROM threads')->fetchColumn();
            $premium_threads = (int) $db->query("SELECT COUNT(*) FROM threads WHERE status = 'normal' AND is_premium = 1")->fetchColumn();
            $new_threads = (int) $db->query('SELECT COUNT(*) FROM threads WHERE ' . $range)->fetchColumn();
            $new_replies = (int) $db->query('SELECT COUNT(*) FROM replies WHERE ' . $range)->fetchColumn();
            platform_api_response(200, [
                'site' => $site,
                'period' => $period,
                'stats' => [
                    'threads_total' => $threads_total,
                    'threads_normal' => $thread_counts['normal'],
                    'threads_reviewing' => $thread_counts['reviewing'],
                    'threads_rejected' => $thread_counts['rejected'],
                    'threads_deleted' => $thread_counts['deleted'],
                    'replies_total' => $replies_total,
                    'replies_normal' => $reply_counts['normal'],
                    'replies_reviewing' => $reply_counts['reviewing'],
                    'replies_rejected' => $reply_counts['rejected'],
                    'replies_deleted' => $reply_counts['deleted'],
                    'total_views' => $total_views,
                    'premium_threads' => $premium_threads,
                    'avg_replies_per_thread' => $threads_total > 0 ? round($replies_total / $threads_total, 2) : 0.0,
                    'new_threads' => $new_threads,
                    'new_replies' => $new_replies,
                ],
            ]);
        }

        if ($operation === 'getBusinessStats') {
            $period = platform_api_period();
            $created = platform_reporting_range('created_at', $period);
            $paid = platform_reporting_range('paid_at', $period);
            $used = platform_reporting_range('c.used_at', $period);
            $issued = platform_reporting_range('c.created_at', $period);
            $summary = platform_order_summary($db);
            $period_orders = $db->query("SELECT COUNT(*) AS payments,
                COALESCE(SUM(amount),0) AS received,
                COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount END),0) AS refunded,
                COALESCE(SUM(CASE WHEN status <> 'refunded' THEN amount END),0) AS net
                FROM payment_orders WHERE status IN ('paid','refund_pending','refunded') AND $paid")->fetch();
            $pending = $db->query("SELECT COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending,
                COUNT(CASE WHEN status = 'refund_pending' THEN 1 END) AS refund_pending FROM payment_orders")->fetch();
            $invites = $db->query("SELECT COUNT(CASE WHEN c.status = 'active' AND c.used_by IS NULL AND c.recipient_user_id IS NULL AND c.used_at IS NULL THEN 1 END) AS active_count,
                COUNT(CASE WHEN c.status = 'used' THEN 1 END) AS used_count,
                COUNT(CASE WHEN c.status = 'used' AND $used THEN 1 END) AS period_used,
                COUNT(CASE WHEN c.order_id IS NULL AND c.amount = 0 AND $issued THEN 1 END) AS free_issued,
                COUNT(CASE WHEN c.status = 'used' AND c.order_id IS NULL AND c.amount = 0 AND $used THEN 1 END) AS free_used,
                COUNT(DISTINCT CASE WHEN c.status = 'used' AND $used THEN u.id END) AS identified_users,
                COUNT(CASE WHEN c.status = 'used' AND u.id IS NULL AND $used THEN 1 END) AS unidentified_codes
                FROM invite_codes c LEFT JOIN users u ON u.user_id = c.recipient_user_id")->fetch();
            $login = platform_reporting_range('last_login_at', $period);
            $users = $db->query("SELECT COUNT(CASE WHEN $created THEN 1 END) AS new_count,
                COUNT(CASE WHEN last_login_at IS NOT NULL AND $login THEN 1 END) AS active_count FROM users")->fetch();
            platform_api_response(200, [
                'site' => $site,
                'period' => $period,
                'stats' => [
                    'total_orders' => (int)$summary['total'],
                    'paid_orders' => (int)$summary['payments'],
                    'pending_orders' => (int)$pending['pending'],
                    'refunded_orders' => (int)$summary['refunds'],
                    'refund_pending_orders' => (int)$pending['refund_pending'],
                    'gross_revenue' => (float)$summary['received'],
                    'refund_amount' => (float)$summary['refunded'],
                    'net_revenue' => (float)$summary['net'],
                    'total_revenue' => (float)$summary['net'],
                    'avg_order_value' => $summary['payments'] > 0 ? round($summary['received'] / $summary['payments'], 2) : 0.0,
                    'period_basis' => 'paid_at',
                    'timezone' => 'UTC',
                    'period_paid_orders' => (int)$period_orders['payments'],
                    'period_gross_revenue' => (float)$period_orders['received'],
                    'period_refund_amount' => (float)$period_orders['refunded'],
                    'period_revenue' => (float)$period_orders['net'],
                    'new_users' => (int)$users['new_count'],
                    'active_users' => (int)$users['active_count'],
                    'paying_users' => null,
                    'invites_active' => (int)$invites['active_count'],
                    'invites_used' => (int)$invites['used_count'],
                    'period_used_codes' => (int)$invites['period_used'],
                    'period_identified_users' => (int)$invites['identified_users'],
                    'period_unidentified_codes' => (int)$invites['unidentified_codes'],
                    'period_free_codes_issued' => (int)$invites['free_issued'],
                    'period_free_codes_used' => (int)$invites['free_used'],
                ],
            ]);
        }
    }
}
