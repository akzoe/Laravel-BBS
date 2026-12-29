<?php

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
define('MVP_INIT', true);

function allOrdersCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pool_admin_entry(string $database): stdClass
{
    return (object) [
        'host' => 'pool',
        'database' => $database,
        'user' => 'pool_admin',
        'password_file' => '/private/pool-secret',
    ];
}

function pool_site_errors(): array
{
    return AllOrdersState::$initialErrors;
}

function platform_db(stdClass $site): PDO
{
    ++AllOrdersState::$opens;
    if (in_array($site->database, AllOrdersState::$failOpen, true)) {
        throw new PDOException('simulated open failure');
    }
    return new AllOrdersFakePdo($site->database);
}

final class AllOrdersResponse extends Exception
{
    public function __construct(public array $body)
    {
        parent::__construct();
    }
}

function platform_api_response(int $status, array $body): never
{
    allOrdersCheck($status === 200, "unexpected status $status");
    throw new AllOrdersResponse($body);
}

final class AllOrdersState
{
    public static array $orders = [];
    public static array $failOpen = [];
    public static array $failSummary = [];
    public static array $failRows = [];
    public static array $failBatch = [];
    public static array $initialErrors = [];
    public static int $opens = 0;
    public static int $execs = 0;
    public static int $statements = 0;
    public static array $summaryBatches = [];
    public static array $rowBatches = [];

    public static function reset(): void
    {
        self::$failOpen = [];
        self::$failSummary = [];
        self::$failRows = [];
        self::$failBatch = [];
        self::$initialErrors = [];
        self::$opens = 0;
        self::$execs = 0;
        self::$statements = 0;
        self::$summaryBatches = [];
        self::$rowBatches = [];
    }

    public static function orders(string $database): array
    {
        if (!isset(self::$orders[$database])) {
            throw new PDOException("unknown database $database");
        }
        return self::$orders[$database];
    }

    public static function summary(string $database): array
    {
        $total = $totalCents = $paymentCount = $receivedCents = $refundCount = $refundedCents = $netCents = 0;
        foreach (self::orders($database) as $entry) {
            $order = $entry['row'];
            $cents = (int) round(((float) $order['amount']) * 100);
            ++$total;
            $totalCents += $cents;
            if (in_array($order['status'], ['paid', 'refund_pending', 'refunded'], true)) {
                ++$paymentCount;
                $receivedCents += $cents;
            }
            if ($order['status'] === 'refunded') {
                ++$refundCount;
                $refundedCents += $cents;
            }
            if (in_array($order['status'], ['paid', 'refund_pending'], true)) {
                $netCents += $cents;
            }
        }
        $money = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');
        return [
            'total' => $total,
            'total_amount' => $money($totalCents),
            'payments' => $paymentCount,
            'received' => $money($receivedCents),
            'refunds' => $refundCount,
            'refunded' => $money($refundedCents),
            'net' => $money($netCents),
        ];
    }
}

final class AllOrdersFakePdo extends PDO
{
    public function __construct(public string $database) {}

    public function exec(string $statement): int|false
    {
        if (!preg_match('/\AUSE `([^`]+)`\z/', $statement, $match)) {
            throw new LogicException('unexpected exec: ' . $statement);
        }
        ++AllOrdersState::$execs;
        $database = $match[1];
        if (in_array($database, AllOrdersState::$failOpen, true)
            || !isset(AllOrdersState::$orders[$database])) {
            throw new PDOException('simulated switch failure');
        }
        $this->database = $database;
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new AllOrdersFakeStatement($this, $query);
    }
}

final class AllOrdersFakeStatement extends PDOStatement
{
    private string $kind = '';
    private array $rows = [];

    public function __construct(private AllOrdersFakePdo $db, private string $sql) {}

    public function execute(?array $params = null): bool
    {
        ++AllOrdersState::$statements;
        $batch = str_contains($this->sql, 'AS site_database');
        if ($batch) {
            preg_match_all('/FROM `([^`]+)`\.payment_orders/', $this->sql, $matches);
            $databases = array_values(array_unique($matches[1]));
            allOrdersCheck($databases !== [], 'batch query did not name any databases');
            allOrdersCheck(count($databases) <= PLATFORM_ALL_ORDERS_BATCH_SIZE, 'batch size exceeded 32');
            foreach ($databases as $database) {
                if (!preg_match('/\Asite[a-f0-9]{24}\z/', $database)
                    || !isset(AllOrdersState::$orders[$database])
                    || in_array($database, AllOrdersState::$failOpen, true)
                    || in_array($database, AllOrdersState::$failBatch, true)) {
                    throw new PDOException('simulated batch failure');
                }
            }
            if (str_contains($this->sql, 'AS total_amount')) {
                foreach ($databases as $database) {
                    if (in_array($database, AllOrdersState::$failSummary, true)) {
                        throw new PDOException('simulated batch summary failure');
                    }
                }
                AllOrdersState::$summaryBatches[] = $databases;
                $this->kind = 'batch-summary';
                foreach ($databases as $database) {
                    $this->rows[] = ['site_database' => $database] + AllOrdersState::summary($database);
                }
                return true;
            }

            allOrdersCheck(str_contains($this->sql, 'all_orders_sort_id'), 'unknown batch query');
            preg_match_all(
                '/FROM `([^`]+)`\.payment_orders\s+ORDER BY id DESC\s+LIMIT ([0-9]+) OFFSET ([0-9]+)/',
                $this->sql,
                $branches,
                PREG_SET_ORDER
            );
            allOrdersCheck(count($branches) === count($databases), 'batch row branches were malformed');
            AllOrdersState::$rowBatches[] = $databases;
            $this->kind = 'batch-rows';
            foreach ($branches as $branch) {
                [$whole, $database, $limit, $offset] = $branch;
                if (in_array($database, AllOrdersState::$failRows, true)) {
                    throw new PDOException('simulated batch row failure');
                }
                $orders = array_slice(array_reverse(AllOrdersState::orders($database)), (int) $offset, (int) $limit);
                foreach ($orders as $order) {
                    $this->rows[] = [
                        'site_database' => $database,
                        'all_orders_sort_id' => $order['id'],
                    ] + $order['row'];
                }
            }
            return true;
        }

        $database = $this->db->database;
        if (!isset(AllOrdersState::$orders[$database])) {
            throw new PDOException('simulated missing database');
        }
        if (str_contains($this->sql, 'AS total_amount')) {
            if (in_array($database, AllOrdersState::$failSummary, true)) {
                throw new PDOException('simulated summary failure');
            }
            $this->kind = 'summary';
            $this->rows = [AllOrdersState::summary($database)];
            return true;
        }
        if (!preg_match('/ORDER BY id DESC LIMIT ([0-9]+) OFFSET ([0-9]+)/s', $this->sql, $match)) {
            throw new LogicException('unexpected individual query: ' . $this->sql);
        }
        if (in_array($database, AllOrdersState::$failRows, true)) {
            throw new PDOException('simulated row failure');
        }
        $this->kind = 'rows';
        $this->rows = array_column(
            array_slice(array_reverse(AllOrdersState::orders($database)), (int) $match[2], (int) $match[1]),
            'row'
        );
        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return array_shift($this->rows) ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = $this->rows;
        $this->rows = [];
        return $rows;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

function all_orders_dataset(string $database, int $count): void
{
    $statuses = ['paid', 'refund_pending', 'refunded', 'pending', 'cancelled'];
    $orders = [];
    for ($id = 1; $id <= $count; ++$id) {
        $status = $statuses[($id - 1) % count($statuses)];
        $orders[] = [
            'id' => $id,
            'row' => [
                'order_id' => "$database-$id",
                'payment_type' => $id % 2 === 0 ? 'fixture' : 'gateway',
                'device_type' => $id % 3 === 0 ? 'mobile' : 'browser',
                'amount' => number_format((($id * 137) % 900 + 100) / 100, 2, '.', ''),
                'status' => $status,
                'paid_at' => in_array($status, ['paid', 'refunded', 'refund_pending'], true) ? '2026-12-25 10:00:00' : null,
                'created_at' => '2026-12-25 09:00:00',
            ],
        ];
    }
    AllOrdersState::$orders[$database] = $orders;
}

function all_orders_sites(): array
{
    $sites = [
        'a-fixed' => (object) ['host' => 'fixed', 'database' => 'fixed_a', 'user' => 'u', 'password_file' => '/x'],
        'm-fixed' => (object) ['host' => 'fixed', 'database' => 'fixed_m', 'user' => 'u', 'password_file' => '/x'],
        'z-fixed' => (object) ['host' => 'fixed', 'database' => 'fixed_z', 'user' => 'u', 'password_file' => '/x'],
        'zz-pool' => pool_admin_entry('site' . sprintf('%024x', 999)),
    ];
    for ($i = 0; $i < 70; ++$i) {
        $sites[sprintf('p%03d', $i)] = pool_admin_entry('site' . sprintf('%024x', $i));
    }
    ksort($sites);
    return $sites;
}

/**
 * Exact copy of the original per-site all-orders loop, used as the oracle.
 */
function all_orders_reference(array $sites): array
{
    $page = platform_api_query_int('page', 1, 1, 1000000);
    $per_page = platform_api_query_int('per_page', 100, 1, 100);
    $offset = ($page - 1) * $per_page;
    $total = 0;
    $orders = $summaries = [];
    $errors = pool_site_errors();
    ksort($sites);
    $pool = null;
    foreach ($sites as $slug => $entry) {
        try {
            $db = platform_summary_db($entry, $pool);
            $summary = platform_order_summary($db);
            $size = (int) $summary['total'];
            if ($offset < $size && count($orders) < $per_page) {
                $rows = platform_order_rows($db, $per_page - count($orders), $offset);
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
    return [
        'orders' => $orders,
        'page' => $page,
        'per_page' => $per_page,
        'total' => $total,
        'pages' => max(1, (int) ceil($total / $per_page)),
        'summaries' => $summaries,
        'site_errors' => $errors,
        'partial' => $errors !== [],
        'order_by' => 'site ASC, id DESC',
    ];
}

function all_orders_candidate(array $sites): array
{
    try {
        platform_admin_all_orders('listAllOrders', $sites);
    } catch (AllOrdersResponse $response) {
        return $response->body;
    }
    throw new LogicException('missing listAllOrders response');
}

function all_orders_compare(array $sites, int $page, int $perPage, string $label): array
{
    $_GET = ['page' => (string) $page, 'per_page' => (string) $perPage];
    AllOrdersState::$opens = AllOrdersState::$execs = AllOrdersState::$statements = 0;
    AllOrdersState::$summaryBatches = AllOrdersState::$rowBatches = [];
    $reference = all_orders_reference($sites);
    $referenceStats = [
        AllOrdersState::$opens,
        AllOrdersState::$execs,
        AllOrdersState::$statements,
    ];

    AllOrdersState::$opens = AllOrdersState::$execs = AllOrdersState::$statements = 0;
    AllOrdersState::$summaryBatches = AllOrdersState::$rowBatches = [];
    $candidate = all_orders_candidate($sites);
    $candidateStats = [
        AllOrdersState::$opens,
        AllOrdersState::$execs,
        AllOrdersState::$statements,
    ];

    allOrdersCheck(
        serialize($reference) === serialize($candidate),
        "$label mismatch\nreference=" . json_encode($reference, JSON_UNESCAPED_UNICODE)
            . "\ncandidate=" . json_encode($candidate, JSON_UNESCAPED_UNICODE)
    );
    return [$referenceStats, $candidateStats];
}

require __DIR__ . '/platform/includes/admin-api/query.php';
require __DIR__ . '/platform/includes/admin-api/orders.php';

$sites = all_orders_sites();
all_orders_dataset('fixed_a', 0);
all_orders_dataset('fixed_m', 4);
all_orders_dataset('fixed_z', 3);
all_orders_dataset('site' . sprintf('%024x', 999), 2);
$counts = [0, 1, 2, 3, 5, 7, 12, 4];
for ($i = 0; $i < 70; ++$i) {
    all_orders_dataset('site' . sprintf('%024x', $i), $counts[$i % count($counts)]);
}

$cases = 0;
$bestReduction = 0.0;
foreach ([[1, 1], [1, 7], [1, 100], [2, 1], [2, 7], [2, 100], [5, 7], [20, 100], [500, 100]] as [$page, $perPage]) {
    [$referenceStats, $candidateStats] = all_orders_compare($sites, $page, $perPage, "healthy page=$page limit=$perPage");
    ++$cases;
    if ($page === 1 && $perPage === 100) {
        allOrdersCheck($candidateStats[2] <= 20, 'batch path did not reduce statements');
        allOrdersCheck($referenceStats[2] >= 70, 'oracle unexpectedly used few statements');
        $bestReduction = $referenceStats[2] / max(1, $candidateStats[2]);
        allOrdersCheck($bestReduction >= 5, 'batch reduction too small');
        allOrdersCheck(count(AllOrdersState::$summaryBatches) === 3, '70 pool sites should form three batches');
        foreach (AllOrdersState::$summaryBatches as $batch) {
            allOrdersCheck(count($batch) <= 32, 'summary batch exceeded cap');
            foreach ($batch as $database) {
                $index = hexdec(substr($database, -4));
                allOrdersCheck($index < 70, 'fixed or non-pool database entered a batch');
            }
        }
    }
}

AllOrdersState::$initialErrors = ['a-fixed' => '原有坏记录', 'gone' => '原有缺失站'];
[$referenceStats, $candidateStats] = all_orders_compare($sites, 1, 100, 'pre-existing errors');
++$cases;
allOrdersCheck(array_keys(all_orders_candidate($sites)['site_errors']) === ['a-fixed', 'gone'], 'pre-existing error order changed');

$failures = [
    'first pool open' => ['failOpen', ['site' . sprintf('%024x', 0)]],
    'middle pool open' => ['failOpen', ['site' . sprintf('%024x', 13)]],
    'last pool open' => ['failOpen', ['site' . sprintf('%024x', 69)]],
    'fixed open' => ['failOpen', ['fixed_m']],
    'middle pool summary' => ['failSummary', ['site' . sprintf('%024x', 14)]],
    'middle pool rows' => ['failRows', ['site' . sprintf('%024x', 12)]],
    'forced batch fallback' => ['failBatch', ['site' . sprintf('%024x', 20)]],
];
foreach ($failures as $label => [$property, $databases]) {
    AllOrdersState::reset();
    AllOrdersState::$initialErrors = ['a-fixed' => '原有坏记录'];
    for ($i = 0; $i < 70; ++$i) {
        all_orders_dataset('site' . sprintf('%024x', $i), $counts[$i % count($counts)]);
    }
    all_orders_dataset('fixed_a', 0);
    all_orders_dataset('fixed_m', 4);
    all_orders_dataset('fixed_z', 3);
    all_orders_dataset('site' . sprintf('%024x', 999), 2);
    AllOrdersState::${$property} = $databases;
    foreach ([[1, 100], [2, 7]] as [$page, $perPage]) {
        all_orders_compare($sites, $page, $perPage, "$label page=$page limit=$perPage");
        ++$cases;
    }
}

printf(
    "PASS platform listAllOrders batching: %d differential cases, max batch 32, %.2fx fewer statements\n",
    $cases,
    $bestReduction
);
