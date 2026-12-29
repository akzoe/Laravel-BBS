<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/stats_reporting.php';

$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE payment_orders (status TEXT, amount NUMERIC, paid_at TEXT)");
$db->exec("INSERT INTO payment_orders VALUES
    ('paid',            2.30, '2026-12-17 00:00:00'),
    ('refund_pending', 19.99, '2026-12-17 10:00:00'),
    ('refunded',        2.01, '2026-12-17 23:59:59'),
    ('pending',         5.00, NULL),
    ('cancelled',       6.00, NULL),
    ('paid',            7.00, '2026-12-16 23:59:59'),
    ('paid',            8.00, '2026-12-18 00:00:00')");

function checkRevenue(PDO $db, array $range, array $expected): void
{
    $actual = paymentStatistics($db, $range);
    foreach ($expected as $field => $value) {
        if ($actual[$field] === null || round($actual[$field], 2) !== (float)$value) {
            throw new RuntimeException("C6 $field 应为 {$value}，实际为 " . var_export($actual[$field], true));
        }
    }
}

$day = ['start' => '2026-12-17 00:00:00', 'end' => '2026-12-18 00:00:00'];
checkRevenue($db, $day, [
    'paid_orders' => 3, 'gross_revenue' => 24.30, 'refunded_orders' => 1,
    'refund_amount' => 2.01, 'net_revenue' => 22.29,
]);
checkRevenue($db, [], ['paid_orders' => 5, 'gross_revenue' => 39.30, 'net_revenue' => 37.29]);

$db->exec("UPDATE payment_orders SET status = 'refunded' WHERE status = 'refund_pending'");
checkRevenue($db, $day, [
    'paid_orders' => 3, 'gross_revenue' => 24.30, 'refunded_orders' => 2,
    'refund_amount' => 22.00, 'net_revenue' => 2.30,
]);
echo "PASS C6 payment totals, UTC boundaries and refund settlement\n";
