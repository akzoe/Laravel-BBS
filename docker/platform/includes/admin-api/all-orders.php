<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const PLATFORM_ALL_ORDERS_BATCH_SIZE = 32;

function platform_all_orders_pool_database(stdClass $site): ?string
{
    if (!function_exists('pool_admin_entry')
        || (array) $site !== (array) pool_admin_entry($site->database)) {
        return null;
    }
    return preg_match('/\Asite[a-f0-9]{24}\z/', $site->database) === 1 ? $site->database : null;
}

function platform_all_orders_batch_fetch(PDO $pool, string $sql): array
{
    $query = $pool->prepare($sql);
    if ($query === false || !$query->execute()) {
        throw new RuntimeException('站点池批量订单查询失败。');
    }
    try {
        return $query->fetchAll(PDO::FETCH_ASSOC);
    } finally {
        $query->closeCursor();
    }
}

function platform_all_orders_summary(array $row): array
{
    return [
        'total' => $row['total'],
        'total_amount' => $row['total_amount'],
        'payments' => $row['payments'],
        'received' => $row['received'],
        'refunds' => $row['refunds'],
        'refunded' => $row['refunded'],
        'net' => $row['net'],
    ];
}

function platform_all_orders_row(array $row): array
{
    return [
        'order_id' => $row['order_id'],
        'payment_type' => $row['payment_type'],
        'device_type' => $row['device_type'],
        'amount' => $row['amount'],
        'status' => $row['status'],
        'paid_at' => $row['paid_at'],
        'created_at' => $row['created_at'],
    ];
}

/**
 * Read one bounded run of pool sites through shared UNION ALL queries.
 *
 * @param array<string, string> $chunk slug => database
 * @return array{0: int, 1: int, 2: array, 3: array}
 */
function platform_admin_all_orders_batch_chunk(
    array $chunk,
    PDO $pool,
    int $offset,
    int $total,
    array $orders,
    array $summaries,
    int $perPage
): array {
    $databaseToSlug = [];
    foreach ($chunk as $slug => $database) {
        if (!is_string($database)
            || !preg_match('/\Asite[a-f0-9]{24}\z/', $database)
            || isset($databaseToSlug[$database])) {
            throw new RuntimeException('站点池订单数据库名无效。');
        }
        $databaseToSlug[$database] = $slug;
    }

    $parts = [];
    foreach ($chunk as $database) {
        $parts[] = "SELECT '$database' AS site_database,
                           COUNT(*) AS total,
                           COALESCE(SUM(amount), 0.00) AS total_amount,
                           COUNT(CASE WHEN status IN ('paid','refund_pending','refunded') THEN 1 END) AS payments,
                           COALESCE(SUM(CASE WHEN status IN ('paid','refund_pending','refunded') THEN amount END), 0.00) AS received,
                           COUNT(CASE WHEN status = 'refunded' THEN 1 END) AS refunds,
                           COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount END), 0.00) AS refunded,
                           COALESCE(SUM(CASE WHEN status IN ('paid','refund_pending') THEN amount END), 0.00) AS net
                    FROM `$database`.payment_orders";
    }
    $batchSummaries = [];
    foreach (platform_all_orders_batch_fetch($pool, implode(' UNION ALL ', $parts)) as $row) {
        $database = $row['site_database'] ?? null;
        if (!is_string($database)
            || !isset($databaseToSlug[$database])
            || isset($batchSummaries[$database])) {
            throw new RuntimeException('站点池批量订单汇总结果无效。');
        }
        $batchSummaries[$database] = platform_all_orders_summary($row);
    }
    if (count($batchSummaries) !== count($chunk)) {
        throw new RuntimeException('站点池批量订单汇总结果不完整。');
    }

    $nextOffset = $offset;
    $nextTotal = $total;
    $plannedOrders = count($orders);
    $plans = [];
    foreach ($chunk as $slug => $database) {
        if (!isset($batchSummaries[$database])) {
            throw new RuntimeException('站点池批量订单汇总结果不完整。');
        }
        $summary = $batchSummaries[$database];
        $size = (int) $summary['total'];
        if ($nextOffset < $size && $plannedOrders < $perPage) {
            $limit = $perPage - $plannedOrders;
            $expected = min($limit, $size - $nextOffset);
            $plans[$slug] = [
                'database' => $database,
                'limit' => $limit,
                'offset' => $nextOffset,
                'expected' => $expected,
            ];
            $plannedOrders += $expected;
        }
        $nextOffset = max(0, $nextOffset - $size);
        $nextTotal += $size;
        $summaries[$slug] = $summary;
    }

    $rowsBySlug = [];
    if ($plans !== []) {
        $parts = [];
        foreach ($plans as $slug => $plan) {
            $database = $plan['database'];
            $limit = $plan['limit'];
            $rowOffset = $plan['offset'];
            $parts[] = "(SELECT '$database' AS site_database,
                                id AS all_orders_sort_id,
                                order_id, payment_type, device_type, amount, status, paid_at, created_at
                         FROM `$database`.payment_orders
                         ORDER BY id DESC
                         LIMIT $limit OFFSET $rowOffset)";
        }
        $planDatabases = [];
        foreach ($plans as $slug => $plan) {
            $planDatabases[$plan['database']] = $slug;
        }
        foreach (platform_all_orders_batch_fetch($pool, implode(' UNION ALL ', $parts)) as $row) {
            $database = $row['site_database'] ?? null;
            if (!is_string($database) || !isset($planDatabases[$database])) {
                throw new RuntimeException('站点池批量订单明细结果无效。');
            }
            $slug = $planDatabases[$database];
            $sort = $row['all_orders_sort_id'] ?? null;
            if (!is_int($sort) && !(is_string($sort) && preg_match('/\A[0-9]+\z/', $sort))) {
                throw new RuntimeException('站点池批量订单排序编号无效。');
            }
            $rowsBySlug[$slug][] = [
                'sort' => (int) $sort,
                'row' => platform_all_orders_row($row),
            ];
        }
        foreach ($plans as $slug => $plan) {
            $siteRows = $rowsBySlug[$slug] ?? [];
            if (count($siteRows) !== $plan['expected']) {
                throw new RuntimeException('站点池批量订单明细结果不完整。');
            }
            usort($siteRows, static fn (array $left, array $right): int => $right['sort'] <=> $left['sort']);
            foreach ($siteRows as $siteRow) {
                $orders[] = ['site' => $slug] + $siteRow['row'];
            }
        }
    }

    return [$nextOffset, $nextTotal, $orders, $summaries];
}

/**
 * Exact per-site order read used for non-pool sites and batch fallback.
 */
function platform_admin_all_orders_read_site(
    stdClass $site,
    string $slug,
    ?PDO &$pool,
    int &$offset,
    int &$total,
    array &$orders,
    array &$summaries,
    array &$errors,
    int $perPage
): void {
    try {
        $db = platform_summary_db($site, $pool);
        $summary = platform_order_summary($db);
        $size = (int) $summary['total'];
        if ($offset < $size && count($orders) < $perPage) {
            $rows = platform_order_rows($db, $perPage - count($orders), $offset);
            foreach ($rows as $row) {
                $orders[] = ['site' => $slug] + $row;
            }
        }
        $offset = max(0, $offset - $size);
        $total += $size;
        $summaries[$slug] = $summary;
    } catch (RuntimeException $e) {
        $pool = null;
        $errors[$slug] = '订单读取失败。';
    }
}
