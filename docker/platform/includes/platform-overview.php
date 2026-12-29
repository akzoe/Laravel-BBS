<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const PLATFORM_OVERVIEW_BATCH_SIZE = 32;

function platform_overview_pool_database(stdClass $site): ?string
{
    if (!function_exists('pool_admin_entry')
        || (array) $site !== (array) pool_admin_entry($site->database)) {
        return null;
    }
    return preg_match('/\Asite[a-f0-9]{24}\z/', $site->database) === 1 ? $site->database : null;
}

function platform_overview_union_sql(array $databases, callable $branch): string
{
    $parts = [];
    foreach ($databases as $database) {
        if (!is_string($database) || !preg_match('/\Asite[a-f0-9]{24}\z/', $database)) {
            throw new RuntimeException('站点池数据库名无效。');
        }
        $parts[] = $branch($database);
    }
    if ($parts === []) {
        throw new RuntimeException('站点池批量汇总查询为空。');
    }
    return implode(' UNION ALL ', $parts);
}

function platform_overview_batch_fetch(PDO $pool, string $sql): array
{
    $query = $pool->prepare($sql);
    if ($query === false || !$query->execute()) {
        throw new RuntimeException('站点池批量汇总查询失败。');
    }
    try {
        return $query->fetchAll(PDO::FETCH_ASSOC);
    } finally {
        $query->closeCursor();
    }
}

/**
 * @return array{name: ?string, summary: ?array} name is kept when settings
 *         load but the later summary query fails, matching the per-site loop.
 */
function platform_overview_read_site(stdClass $site, string $slug, ?PDO &$pool): array
{
    $name = null;
    try {
        $db = platform_summary_db($site, $pool);
        $settings = read_site_settings($db, $slug);
        $name = $settings['site_name'];
        $summary = platform_order_summary($db) + platform_activity_summary($db);
        return [
            'name' => $name,
            'summary' => $summary,
        ];
    } catch (RuntimeException $e) {
        $pool = null;
        error_log('Forum platform: read unavailable for ' . $slug);
        return ['name' => $name, 'summary' => null];
    }
}

/**
 * Fetch names and summaries for one bounded chunk of pool sites through one
 * shared admin connection. Database identifiers are validated before they are
 * quoted. The first query mirrors every aggregate the overview renders; invite
 * detail is queried only for sites that actually have used codes.
 *
 * @param array<string, string> $chunk slug => database
 * @return array<string, array{name: string, summary: array}>
 */
function platform_overview_batch_chunk(array $chunk, ?PDO &$pool): array
{
    if ($chunk === []) {
        return [];
    }
    $databaseToSlug = [];
    foreach ($chunk as $slug => $database) {
        if (!is_string($database)
            || !preg_match('/\Asite[a-f0-9]{24}\z/', $database)
            || isset($databaseToSlug[$database])) {
            throw new RuntimeException('站点池数据库名无效。');
        }
        $databaseToSlug[$database] = $slug;
    }
    $databases = array_keys($databaseToSlug);
    if ($pool === null) {
        $pool = platform_db(pool_admin_entry($databases[0]));
    }

    $names = $summaries = $active = [];
    $sql = platform_overview_union_sql($databases, static fn (string $database): string =>
        "SELECT '$database' AS site_database,
                COUNT(*) AS total,
                COALESCE(SUM(amount), 0.00) AS total_amount,
                COUNT(CASE WHEN status IN ('paid', 'refund_pending', 'refunded') THEN 1 END) AS payments,
                COALESCE(SUM(CASE WHEN status IN ('paid', 'refund_pending', 'refunded') THEN amount END), 0.00) AS received,
                COUNT(CASE WHEN status = 'refunded' THEN 1 END) AS refunds,
                COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount END), 0.00) AS refunded,
                COALESCE(SUM(CASE WHEN status IN ('paid', 'refund_pending') THEN amount END), 0.00) AS net,
                (SELECT COUNT(*) FROM `$database`.threads WHERE status = 'reviewing') AS pending_threads,
                (SELECT COUNT(*) FROM `$database`.replies WHERE status = 'reviewing') AS pending_replies,
                (SELECT COUNT(*) FROM `$database`.invite_codes WHERE status = 'used') AS used_codes,
                (SELECT setting_value FROM `$database`.site_settings
                  WHERE setting_key = 'site_name' LIMIT 1) AS setting_site_name
         FROM `$database`.payment_orders"
    );
    foreach (platform_overview_batch_fetch($pool, $sql) as $row) {
        $database = $row['site_database'] ?? null;
        if (!is_string($database) || !isset($databaseToSlug[$database])) {
            throw new RuntimeException('站点池总览汇总结果无效。');
        }
        $slug = $databaseToSlug[$database];
        if (isset($summaries[$slug])) {
            throw new RuntimeException('站点池总览汇总结果重复。');
        }
        $name = $row['setting_site_name'] ?? '';
        $names[$slug] = $name === '' ? $slug : $name;
        $usedCodes = (int) $row['used_codes'];
        $summaries[$slug] = [
            'total' => $row['total'],
            'total_amount' => $row['total_amount'],
            'payments' => $row['payments'],
            'received' => $row['received'],
            'refunds' => $row['refunds'],
            'refunded' => $row['refunded'],
            'net' => $row['net'],
            'pending_threads' => (int) $row['pending_threads'],
            'pending_replies' => (int) $row['pending_replies'],
            'used_codes' => $usedCodes,
            'recipients' => 0,
            'unidentified' => 0,
            'used_gifts' => 0,
        ];
        if ($usedCodes > 0) {
            $active[$database] = $slug;
        }
    }
    if (count($summaries) !== count($databases)) {
        throw new RuntimeException('站点池总览汇总结果不完整。');
    }

    if ($active !== []) {
        $sql = platform_overview_union_sql(array_keys($active), static fn (string $database): string =>
            "SELECT '$database' AS site_database,
                    COUNT(*) AS used_codes,
                    COUNT(DISTINCT u.id) AS recipients,
                    COUNT(*) - COUNT(u.id) AS unidentified,
                    COUNT(CASE WHEN c.order_id IS NULL AND c.amount = 0 THEN 1 END) AS used_gifts
             FROM `$database`.invite_codes c
             LEFT JOIN `$database`.live_payment_receipts r ON r.order_id = c.order_id
             LEFT JOIN `$database`.users u ON u.username = c.used_by
                  AND (r.purchase_id IS NULL OR r.purchase_id <> BINARY c.used_by)
             WHERE c.status = 'used'"
        );
        $details = [];
        foreach (platform_overview_batch_fetch($pool, $sql) as $row) {
            $database = $row['site_database'] ?? null;
            if (!is_string($database) || !isset($active[$database]) || isset($details[$database])) {
                throw new RuntimeException('站点池用码汇总结果无效。');
            }
            $details[$database] = $row;
        }
        foreach ($active as $database => $slug) {
            if (!isset($details[$database])) {
                throw new RuntimeException('站点池用码汇总结果不完整。');
            }
            $row = $details[$database];
            $summary = $summaries[$slug];
            $summary['used_codes'] = (int) $row['used_codes'];
            $summary['recipients'] = (int) $row['recipients'];
            $summary['unidentified'] = (int) $row['unidentified'];
            $summary['used_gifts'] = (int) $row['used_gifts'];
            $summaries[$slug] = $summary;
        }
    }

    $results = [];
    foreach ($chunk as $slug => $database) {
        $results[$slug] = ['name' => $names[$slug], 'summary' => $summaries[$slug]];
    }
    return $results;
}

/**
 * @param array<string, stdClass> $sites
 * @param array<string, string> $site_names
 * @param array<string, string> $site_errors
 * @return array<string, array>
 */
function platform_overview_all_sites(array $sites, array &$site_names, array &$site_errors): array
{
    $readings = [];
    $namesRead = [];
    $readErrors = [];
    $eligible = [];
    $pool = null;

    foreach ($sites as $slug => $site) {
        $database = isset($site_errors[$slug]) ? null : platform_overview_pool_database($site);
        if ($database !== null) {
            $eligible[$slug] = $database;
            continue;
        }
        $reading = platform_overview_read_site($site, $slug, $pool);
        if ($reading['name'] !== null) {
            $namesRead[$slug] = $reading['name'];
        }
        if ($reading['summary'] === null) {
            $readErrors[$slug] = '后台汇总不可用。';
        } else {
            $readings[$slug] = $reading;
        }
    }

    if (count($eligible) < 2) {
        foreach ($eligible as $slug => $database) {
            $reading = platform_overview_read_site($sites[$slug], $slug, $pool);
            if ($reading['name'] !== null) {
                $namesRead[$slug] = $reading['name'];
            }
            if ($reading['summary'] === null) {
                $readErrors[$slug] = '后台汇总不可用。';
            } else {
                $readings[$slug] = $reading;
            }
        }
    } else {
        foreach (array_chunk($eligible, PLATFORM_OVERVIEW_BATCH_SIZE, true) as $chunk) {
            try {
                foreach (platform_overview_batch_chunk($chunk, $pool) as $slug => $reading) {
                    $readings[$slug] = $reading;
                    $namesRead[$slug] = $reading['name'];
                }
            } catch (RuntimeException $e) {
                $pool = null;
                foreach ($chunk as $slug => $database) {
                    $reading = platform_overview_read_site($sites[$slug], $slug, $pool);
                    if ($reading['name'] !== null) {
                        $namesRead[$slug] = $reading['name'];
                    }
                    if ($reading['summary'] === null) {
                        $readErrors[$slug] = '后台汇总不可用。';
                    } else {
                        $readings[$slug] = $reading;
                    }
                }
            }
        }
    }

    $summaries = [];
    foreach ($sites as $slug => $site) {
        if (isset($namesRead[$slug])) {
            $site_names[$slug] = $namesRead[$slug];
        }
        if (isset($readings[$slug])) {
            $summaries[$slug] = $readings[$slug]['summary'];
        }
        if (isset($readErrors[$slug])) {
            $site_errors[$slug] = $readErrors[$slug];
        }
    }
    return $summaries;
}
