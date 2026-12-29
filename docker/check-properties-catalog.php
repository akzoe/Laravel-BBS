<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;

function catalogCheck(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

if (($argv[1] ?? '') === 'scan') {
    require __DIR__ . '/platform/includes/platform-core.php';
    require __DIR__ . '/site-pool/admin.php';
    $fixed = (object) ['host' => 'SITE-pool.', 'database' => 'SITE' . str_repeat('F', 24)];
    $dir = dirname(__DIR__) . '/tmp/catalog-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);
    try {
        foreach (range(0, 15) as $mask) {
            $rows = $expected = $rejected = [];
            foreach (range(0, 3) as $i) {
                $id = sprintf('%024x', $i);
                $row = ['id' => $id, 'password' => str_repeat('a', 64), 'aes' => str_repeat('b', 64)];
                if ($mask & (1 << $i)) {
                    $rejected[] = "s$i";
                    if ($i === 2) {
                        $rows['duplicate'] = $row;
                        $rejected[] = 'duplicate';
                    } elseif ($i === 3) {
                        $row['id'] = str_repeat('f', 24);
                    } else {
                        unset($row[$i ? 'aes' : 'password']);
                    }
                } else {
                    $expected["s$i"] = 'site' . $id;
                }
                $rows["s$i"] = $row;
            }
            sort($rejected);
            foreach ([$rows, array_reverse($rows)] as $records) {
                foreach ($records as $name => $row) {
                    file_put_contents("$dir/$name.json", json_encode($row, JSON_THROW_ON_ERROR));
                }
                [$sites, $errors] = pool_scan_sites($dir, ['fixed' => $fixed]);
                catalogCheck(array_map(fn($site) => $site->database, $sites) === $expected
                    && array_keys($errors) === $rejected, "catalog mask=$mask");
                foreach (array_keys($rows) as $name) unlink("$dir/$name.json");
            }
        }
    } finally {
        foreach (glob("$dir/*.json") as $file) unlink($file);
        rmdir($dir);
    }
    exit;
} else {
    function platform_db(stdClass $site): PDO { return new PoolFixture($site->database); }
    function pool_admin_entry(string $database): stdClass { return (object) ['database' => $database]; }
    function pool_site_errors(): array { return $GLOBALS['catalogErrors']; }
}

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' scan', $status);
catalogCheck($status === 0, 'catalog scan');
require __DIR__ . '/platform/includes/admin-api/query.php';
require __DIR__ . '/platform/includes/admin-api/orders.php';

final class PoolFixture extends PDO
{
    public static array $stores = [];
    public static int $connections = 0;
    public static string $failed = '';

    public function __construct(private string $database)
    {
        ++self::$connections;
        if ($database === self::$failed) throw new PDOException('open');
    }

    public function exec(string $statement): int|false
    {
        if (!preg_match('/^USE `(site[a-f0-9]{24})`$/D', $statement, $m)) throw new LogicException($statement);
        if ($m[1] === self::$failed) throw new PDOException('switch');
        $this->database = $m[1];
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return self::$stores[$this->database]->prepare($query, $options);
    }
}

function platform_api_response(int $status, array $result): void
{
    catalogCheck($status === 200, "status=$status");
    $GLOBALS['response'] = $result;
}

$sites = $rows = [];
foreach ([0, 3, 101, 1, 7] as $i => $size) {
    $name = "s$i";
    $base = 'site' . sprintf('%024x', $i);
    $sites[$name] = pool_admin_entry($base);
    $db = PoolFixture::$stores[$base] = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('CREATE TABLE payment_orders(id INTEGER, order_id, payment_type, device_type, amount, status, paid_at, created_at)');
    $insert = $db->prepare("INSERT INTO payment_orders(id,order_id,amount,status) VALUES (?,?,?, 'paid')");
    $rows[$name] = [];
    for ($id = 1; $id <= $size; ++$id) {
        $insert->execute([$id, "$name-$id", $id]);
        array_unshift($rows[$name], [$name, "$name-$id"]);
    }
}
$cases = 0;
foreach ([-1, 0, 1, 2, 3, 4] as $failure) {
    PoolFixture::$failed = $sites["s$failure"]->database ?? '';
    $catalogErrors = $failure < 0 ? [] : ['bad-record' => 'invalid'];
    $valid = $rows;
    unset($valid["s$failure"]);
    $expected = array_merge(...array_values($valid));
    foreach ([1, 7, 100] as $limit) {
        $pages = (int) ceil(count($expected) / $limit);
        for ($page = 1; $page <= $pages + 1; ++$page) {
            ++$cases;
            $_GET = ['page' => (string) $page, 'per_page' => (string) $limit];
            PoolFixture::$connections = 0;
            $response = null;
            platform_admin_all_orders('listAllOrders', array_reverse($sites));
            $case = "failure=$failure limit=$limit page=$page";
            $actual = array_map(fn($r) => [$r['site'], $r['order_id']], $response['orders']);
            catalogCheck($actual === array_slice($expected, ($page - 1) * $limit, $limit)
                && $response['total'] === count($expected) && $response['pages'] === $pages, "page $case");
            catalogCheck(array_map(fn($s) => $s['total'], $response['summaries']) === array_map('count', $valid)
                && $response['partial'] === ($failure >= 0)
                && array_keys($response['site_errors']) === ($failure < 0 ? [] : ['bad-record', "s$failure"]), "isolation $case");
            catalogCheck(PoolFixture::$connections === ($failure >= 0 && $failure < 4 ? 2 : 1), "reuse $case");
        }
    }
}
echo "PASS 32 catalog permutations, $cases cross-site pages and connection lifetimes\n";
