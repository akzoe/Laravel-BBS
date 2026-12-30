<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/stats_reporting.php';
require __DIR__ . '/../zhongkao/api/export_rows.php';

function getDatabase(): PDO { return $GLOBALS['db']; }

function sameMetric(mixed $actual, mixed $expected, string $case): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("$case: " . json_encode(compact('expected', 'actual')));
    }
}

foreach (['Pacific/Kiritimati', 'America/Adak', 'Asia/Kathmandu'] as $zone) {
    date_default_timezone_set($zone);
    foreach (['today' => 1, 'yesterday' => 1, 'week' => 7, 'month' => 30] as $period => $days) {
        do {
            $today = gmdate('Y-m-d');
            $range = resolveStatisticsRange($period);
        } while ($today !== gmdate('Y-m-d'));
        $end = strtotime("$today UTC") + ($period === 'yesterday' ? 0 : 86400);
        sameMetric($range, ['start' => gmdate('Y-m-d H:i:s', $end - $days * 86400),
            'end' => gmdate('Y-m-d H:i:s', $end)], "$period $zone");
    }
}

$regexp = fn($pattern, $text) => preg_match("~$pattern~", (string)$text);
if (class_exists(PDO\Sqlite::class)) {
    $db = new PDO\Sqlite('sqlite::memory:');
    $db->createFunction('regexp', $regexp);
} else {
    $db = new PDO('sqlite::memory:');
    $db->sqliteCreateFunction('regexp', $regexp);
}
$db->exec("CREATE TABLE payment_orders(id INTEGER PRIMARY KEY, order_id TEXT, status TEXT, amount NUMERIC, created_at TEXT, paid_at TEXT);
    CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, user_id INTEGER, credit_score INTEGER, status TEXT);
    CREATE TABLE invite_codes(order_id TEXT, amount NUMERIC, status TEXT, used_by TEXT, recipient_user_id INTEGER, created_at TEXT, used_at TEXT);
    CREATE TABLE threads(user_id INTEGER, status TEXT, is_premium INTEGER);
    CREATE TABLE replies(user_id INTEGER, status TEXT)");
$insert = $db->prepare("INSERT INTO payment_orders VALUES (?, ?, ?, ?, '2023-12-31', ?)");
$midnight = strtotime('2024-02-29 UTC');
$orders = [];
foreach ([-1, 0, 1, 86399, 86400, 86401] as $offset) {
    foreach (['pending', 'paid', 'refund_pending', 'refunded', 'cancelled'] as $status) {
        $id = count($orders) + 1;
        $cents = ($id * 137) % 10000 + 1;
        $stamp = $midnight + $offset;
        $insert->execute([$id, "o$id", $status, $cents / 100, gmdate('Y-m-d H:i:s', $stamp)]);
        $orders[$id] = compact('stamp', 'status', 'cents');
    }
}
foreach ([-86400, -1, 0, 1, 86400, 86401, 172800] as $from) {
    foreach ([0, 1, 2, 86400, 172800] as $span) {
        $start = $midnight + $from;
        $actual = paymentStatistics($db, ['start' => gmdate('Y-m-d H:i:s', $start),
            'end' => gmdate('Y-m-d H:i:s', $start + $span)]);
        $paid = $gross = $returned = $refund = 0;
        foreach ($orders as ['stamp' => $stamp, 'status' => $status, 'cents' => $cents]) {
            if ($stamp < $start || $stamp >= $start + $span || in_array($status, ['pending', 'cancelled'], true)) continue;
            ++$paid;
            $gross += $cents;
            if ($status === 'refunded') {
                ++$returned;
                $refund += $cents;
            }
        }
        foreach (['paid_orders' => $paid, 'refunded_orders' => $returned, 'gross_revenue' => $gross,
                  'refund_amount' => $refund, 'net_revenue' => $gross - $refund, 'total_revenue' => $gross - $refund,
                  'avg_order_value' => $paid ? (int)round($gross / $paid) : 0] as $key => $expected) {
            $value = $actual[$key] ?? throw new RuntimeException("Missing $key");
            sameMetric(str_ends_with($key, '_orders') ? $value : (int)round($value * 100), $expected, "$key $from+$span");
        }
    }
}

$legacy = str_repeat('a', 32);
$db->exec("INSERT INTO users VALUES (1, 'alice', 1001, 10, 'active'), (2, '$legacy', 1002, 20, 'active')");
$code = $db->prepare("INSERT INTO invite_codes VALUES (?, ?, ?, ?, ?, '2024-02-28', '2024-02-29')");
$used = $unknown = $free = $issued = 0;
$identified = [];
foreach (['alice', 'removed', $legacy, null] as $name) {
    foreach ([null, 'o2'] as $order) {
        foreach (['active', 'used'] as $status) {
            $code->execute([$order, $order ? 2.75 : 0, $status, $name, $name === 'alice' && $status === 'used' ? 1001 : null]);
            $issued += (int)($order === null);
            if ($status === 'used') {
                ++$used;
                if ($name === 'alice') $identified[$name] = true;
                else ++$unknown;
                $free += (int)($order === null);
            }
            $stats = getBusinessStats('total');
            sameMetric($stats['unavailable'], [], 'missing metrics');
            foreach (['paying_users' => null, 'used_codes' => $used, 'identified_users' => count($identified),
                      'unidentified_codes' => $unknown, 'free_codes_issued' => $issued, 'free_codes_used' => $free] as $key => $expected) {
                if (!array_key_exists($key, $stats['user_value'])) throw new RuntimeException("missing $key");
                sameMetric($stats['user_value'][$key], $expected, "$key $name $order $status");
            }
        }
    }
}

foreach ([1, 3, 7, 18, 2001] as $limit) {
    $offset = 0;
    $seen = [];
    do {
        $page = exportDataPage($db, ['type' => 'revenue', 'period' => 'total', 'fields' => ['order_id'], 'limit' => $limit, 'offset' => $offset]);
        sameMetric($page['total'], 18, 'revenue count');
        $seen = array_merge($seen, array_column($page['rows'], 'order_id'));
        $offset = $page['next'];
        sameMetric($offset, count($seen) < 18 ? count($seen) : null, "next $limit");
        if (!$page['rows']) throw new RuntimeException("empty page $limit");
    } while ($offset !== null);
    $expected = [];
    foreach (array_reverse($orders, true) as $id => $row) {
        if (!in_array($row['status'], ['pending', 'cancelled'], true)) $expected[] = "o$id";
    }
    sameMetric($seen, $expected, "tied timestamps $limit");
}
echo "PASS reporting: 12 UTC ranges, 35 ledgers, 16 redemption prefixes, 5 export sizes\n";
