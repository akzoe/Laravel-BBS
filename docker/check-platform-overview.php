<?php

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
define('MVP_INIT', true);
ini_set('error_log', '/dev/null');

require __DIR__ . '/platform/includes/platform-settings.php';
require __DIR__ . '/platform/includes/page-helpers.php';
require __DIR__ . '/platform/includes/admin-api/orders.php';
require __DIR__ . '/platform/includes/platform-overview.php';

function overview_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pool_admin_entry(string $database): stdClass
{
    return (object) ['database' => $database];
}

function platform_db(stdClass $site): PDO
{
    ++OverviewFakeState::$opens;
    if (in_array($site->database, OverviewFakeState::$failOpen, true)) {
        throw new PDOException('simulated open failure');
    }
    return new OverviewFakePdo($site->database);
}

// Exercise the actual joins, including same names and IDs in separate schemas.
$ledger = new PDO('sqlite::memory:');
$sitesForUsage = ['a' => 'site' . str_repeat('a', 24), 'b' => 'site' . str_repeat('b', 24)];
foreach (['main', ...array_values($sitesForUsage)] as $schema) {
    if ($schema !== 'main') $ledger->exec("ATTACH ':memory:' AS `$schema`");
    $ledger->exec("CREATE TABLE `$schema`.payment_orders(status, amount);
        CREATE TABLE `$schema`.threads(status); CREATE TABLE `$schema`.replies(status);
        CREATE TABLE `$schema`.site_settings(setting_key, setting_value);
        CREATE TABLE `$schema`.users(id INTEGER PRIMARY KEY, user_id, username);
        CREATE TABLE `$schema`.invite_codes(order_id, amount, status, used_by, recipient_user_id);
        INSERT INTO `$schema`.users VALUES (1, 1001, 'alice');
        INSERT INTO `$schema`.invite_codes VALUES (NULL,0,'used','alice',1001),
            (NULL,0,'used','alice',NULL), ('old',1,'used','0123456789abcdef0123456789abcdef',NULL)");
    if ($schema !== $sitesForUsage['b']) {
        $ledger->exec("UPDATE `$schema`.users SET username='renamed' WHERE id=1;
            INSERT INTO `$schema`.users VALUES (2,1002,'alice');
            INSERT INTO `$schema`.invite_codes VALUES (NULL,0,'used','alice',1002)");
    }
}
$single = platform_activity_summary($ledger);
$multi = platform_overview_batch_chunk($sitesForUsage, $ledger);
overview_check($single['recipients'] === 2 && $single['unidentified'] === 2
    && $multi['a']['summary']['recipients'] === 2 && $multi['a']['summary']['unidentified'] === 2
    && $multi['b']['summary']['recipients'] === 1 && $multi['b']['summary']['unidentified'] === 2,
    'rename, name reuse, ambiguous history or site attribution');

final class OverviewFakeState
{
    public static array $databases = [];
    public static array $failOpen = [];
    public static array $failQueries = [];
    public static array $failSummaries = [];
    public static int $opens = 0;
    public static int $statements = 0;
    public static array $summaryBatches = [];
    public static array $detailBatches = [];

    public static function reset(): void
    {
        self::$databases = [];
        self::$failOpen = [];
        self::$failQueries = [];
        self::$failSummaries = [];
        self::$opens = 0;
        self::$statements = 0;
        self::$summaryBatches = [];
        self::$detailBatches = [];
    }

    public static function resetCounters(): void
    {
        self::$opens = 0;
        self::$statements = 0;
        self::$summaryBatches = [];
        self::$detailBatches = [];
    }

    public static function bad(string $database): bool
    {
        return in_array($database, self::$failOpen, true)
            || in_array($database, self::$failQueries, true);
    }

    public static function badSummary(string $database): bool
    {
        return in_array($database, self::$failSummaries, true);
    }
}

final class OverviewFakePdo extends PDO
{
    public function __construct(public string $database) {}

    public function exec(string $statement): int|false
    {
        if (!preg_match('/\AUSE `(site[a-f0-9]{24})`\z/', $statement, $match)) {
            throw new LogicException('unexpected exec: ' . $statement);
        }
        if (OverviewFakeState::bad($match[1])) {
            throw new PDOException('simulated USE failure');
        }
        $this->database = $match[1];
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new OverviewFakeStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $statement = new OverviewFakeStatement($this, $query);
        $statement->execute();
        return $statement;
    }

    public function resolve(string $sql): array
    {
        if (preg_match_all("/'([^']+)' AS site_database/", $sql, $matches)) {
            $databases = $matches[1];
            if (count($databases) > PLATFORM_OVERVIEW_BATCH_SIZE) {
                throw new LogicException('batch exceeds bound');
            }
            foreach ($databases as $database) {
                if (!preg_match('/\Asite[a-f0-9]{24}\z/', $database)
                    || !isset(OverviewFakeState::$databases[$database])) {
                    throw new PDOException('simulated batch failure');
                }
                if (OverviewFakeState::bad($database)) {
                    throw new PDOException('simulated batch failure');
                }
            }
            if (str_contains($sql, 'AS total_amount')) {
                foreach ($databases as $database) {
                    if (OverviewFakeState::badSummary($database)) {
                        throw new PDOException('simulated batch summary failure');
                    }
                }
                OverviewFakeState::$summaryBatches[] = $databases;
                $rows = [];
                foreach ($databases as $database) {
                    $data = OverviewFakeState::$databases[$database];
                    $rows[] = ['site_database' => $database]
                        + $data['order']
                        + [
                            'pending_threads' => $data['activity']['pending_threads'],
                            'pending_replies' => $data['activity']['pending_replies'],
                            'used_codes' => $data['activity']['used_codes'],
                            'setting_site_name' => $data['site_name_setting'],
                        ];
                }
                return ['batch', $rows];
            }
            if (str_contains($sql, 'AS recipients')) {
                OverviewFakeState::$detailBatches[] = $databases;
                $rows = [];
                foreach ($databases as $database) {
                    $activity = OverviewFakeState::$databases[$database]['activity'];
                    $rows[] = ['site_database' => $database]
                        + array_intersect_key($activity, array_flip(['used_codes', 'recipients', 'unidentified', 'used_gifts']));
                }
                return ['batch', $rows];
            }
            throw new LogicException('unknown batch query: ' . $sql);
        }

        if (OverviewFakeState::bad($this->database)) {
            throw new PDOException('simulated site query failure');
        }
        $data = OverviewFakeState::$databases[$this->database] ?? null;
        if ($data === null) {
            throw new PDOException('simulated missing database');
        }
        if (str_contains($sql, 'FROM site_settings')
            && str_contains($sql, "setting_key IN ('site_name', 'invite_code_price', 'sales_enabled')")) {
            $rows = [];
            foreach ($data['settings'] as $key => $row) {
                $rows[] = ['setting_key' => $key] + $row;
            }
            return ['settings', $rows];
        }
        if (str_contains($sql, 'AS total_amount') && str_contains($sql, 'FROM payment_orders')) {
            if (OverviewFakeState::badSummary($this->database)) {
                throw new PDOException('simulated site summary failure');
            }
            return ['order', [$data['order']]];
        }
        if (str_contains($sql, 'AS pending_threads') && str_contains($sql, 'FROM invite_codes c')) {
            return ['activity', [$data['activity']]];
        }
        throw new LogicException('unknown query: ' . $sql);
    }
}

final class OverviewFakeStatement extends PDOStatement
{
    private string $kind = '';
    private array $rows = [];

    public function __construct(private OverviewFakePdo $db, private string $sql) {}

    public function execute(?array $params = null): bool
    {
        ++OverviewFakeState::$statements;
        [$this->kind, $this->rows] = $this->db->resolve($this->sql);
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->kind === 'settings' && ($mode & PDO::FETCH_UNIQUE) !== 0) {
            $rows = [];
            foreach ($this->rows as $row) {
                $key = $row['setting_key'];
                unset($row['setting_key']);
                $rows[$key] = $row;
            }
            return $rows;
        }
        return $this->rows;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return $this->rows[0] ?? false;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

/**
 * Exact copy of the original all-sites overview loop, used as the oracle.
 *
 * @return array{names: array, summaries: array, errors: array}
 */
function overview_reference(array $sites, array $initialErrors): array
{
    $site_names = array_combine(array_keys($sites), array_keys($sites));
    $summaries = [];
    $site_errors = $initialErrors;
    $summary_pool = null;
    foreach ($sites as $slug => $site) {
        try {
            $db = platform_summary_db($site, $summary_pool);
            $site_settings = read_site_settings($db, $slug);
            $site_names[$slug] = $site_settings['site_name'];
            $summaries[$slug] = platform_order_summary($db) + platform_activity_summary($db);
        } catch (RuntimeException $e) {
            $summary_pool = null;
            $site_errors[$slug] = '后台汇总不可用。';
        }
    }
    return ['names' => $site_names, 'summaries' => $summaries, 'errors' => $site_errors];
}

function overview_fixture_pool(string $slug, int $i): array
{
    $database = 'site' . sprintf('%024x', 0xabc000 + $i);
    $total = $i % 4 === 0 ? 0 : $i * 3 + 2;
    $order = [
        'total' => $total,
        'total_amount' => number_format($i * 7.25, 2, '.', ''),
        'payments' => max(0, $i * 2 - 1),
        'received' => number_format($i * 5.50, 2, '.', ''),
        'refunds' => $i % 3,
        'refunded' => number_format($i * 1.25, 2, '.', ''),
        'net' => number_format($i * 4.25, 2, '.', ''),
    ];
    $used = $i % 5 === 0 ? 0 : ($i % 9) + 1;
    $recipients = $used === 0 ? 0 : max(1, $used - ($i % 2));
    $gifts = $used === 0 ? 0 : min($used, $i % 3);
    $activity = [
        'pending_threads' => $i % 6,
        'pending_replies' => $i % 4,
        'used_codes' => $used,
        'recipients' => $recipients,
        'unidentified' => $used - $recipients,
        'used_gifts' => $gifts,
    ];
    $settings = [];
    if ($i !== 4) {
        if ($i % 2 === 0) {
            $settings['invite_code_price'] = ['setting_value' => number_format(2 + $i / 10, 2, '.', ''), 'setting_type' => 'number'];
        }
        $settings['sales_enabled'] = ['setting_value' => $i % 2 === 0 ? '1' : '0', 'setting_type' => 'boolean'];
        $settings['site_name'] = ['setting_value' => $i === 5 ? '' : "站点 $i", 'setting_type' => 'string'];
    }
    OverviewFakeState::$databases[$database] = [
        'order' => $order,
        'activity' => $activity,
        'settings' => $settings,
        'site_name_setting' => $settings['site_name']['setting_value'] ?? null,
    ];
    return [$database, pool_admin_entry($database)];
}

function overview_fixture_fixed(string $slug, string $name): array
{
    $database = 'fixed_' . $slug;
    $settings = [];
    if ($name !== '') {
        $settings['sales_enabled'] = ['setting_value' => '0', 'setting_type' => 'boolean'];
        $settings['site_name'] = ['setting_value' => $name, 'setting_type' => 'string'];
    }
    OverviewFakeState::$databases[$database] = [
        'order' => [
            'total' => 5,
            'total_amount' => '12.50',
            'payments' => 4,
            'received' => '10.00',
            'refunds' => 1,
            'refunded' => '2.50',
            'net' => '7.50',
        ],
        'activity' => [
            'pending_threads' => 1,
            'pending_replies' => 2,
            'used_codes' => 0,
            'recipients' => 0,
            'unidentified' => 0,
            'used_gifts' => 0,
        ],
        'settings' => $settings,
        'site_name_setting' => $settings['site_name']['setting_value'] ?? null,
    ];
    return [(object) ['database' => $database, 'host' => 'fixed-db'], $database];
}

function overview_assert_matches(array $sites, array $initialErrors, string $label): array
{
    OverviewFakeState::resetCounters();
    $expected = overview_reference($sites, $initialErrors);

    OverviewFakeState::resetCounters();
    $names = array_combine(array_keys($sites), array_keys($sites));
    $errors = $initialErrors;
    $summaries = platform_overview_all_sites($sites, $names, $errors);
    $counters = [
        'opens' => OverviewFakeState::$opens,
        'statements' => OverviewFakeState::$statements,
        'summary_batches' => OverviewFakeState::$summaryBatches,
        'detail_batches' => OverviewFakeState::$detailBatches,
    ];

    overview_check(serialize($names) === serialize($expected['names']), "$label: site names differ (including order/types)");
    overview_check(serialize($summaries) === serialize($expected['summaries']), "$label: summaries differ (including order/types)");
    overview_check(serialize($errors) === serialize($expected['errors']), "$label: site errors differ");
    return [$summaries, $errors, $counters];
}

OverviewFakeState::reset();
[$fixedA, $fixedADatabase] = overview_fixture_fixed('alpha', '固定甲');
[$fixedB, $fixedBDatabase] = overview_fixture_fixed('beta', '');
$sites = ['fixed_alpha' => $fixedA, 'fixed_beta' => $fixedB];
$poolDatabases = [];
for ($i = 0; $i < 35; $i++) {
    $slug = sprintf('p%02d', $i);
    [$database, $site] = overview_fixture_pool($slug, $i);
    $sites[$slug] = $site;
    $poolDatabases[$slug] = $database;
}
$initialErrors = [
    'broken_file' => '站点记录损坏或不可读。',
    'p03' => '站点文件名无效或路径已保留。',
];

overview_check(platform_overview_pool_database($fixedA) === null, 'fixed site must not be pooled');
overview_check(platform_overview_pool_database($sites['p05']) === $poolDatabases['p05'], 'pool site lookup failed');
$wrong = clone $sites['p05'];
$wrong->database = 'site' . str_repeat('a', 23);
overview_check(platform_overview_pool_database($wrong) === null, 'invalid pool database must use per-site path');

foreach (['short' => 'site' . str_repeat('a', 23), 'chars' => 'site' . str_repeat('g', 24),
    'quote' => "site' OR 1=1", 'backtick' => 'site`foo'] as $case => $bad) {
    $rejected = false;
    try {
        platform_overview_union_sql([$poolDatabases['p00'], $bad], static fn (string $db): string => "SELECT '$db'");
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    overview_check($rejected, "invalid identifier accepted: $case");
}
echo "PASS overview identifier validation and pool eligibility\n";

[$summaries, $errors, $counters] = overview_assert_matches($sites, $initialErrors, 'healthy fleet');
overview_check(count($counters['summary_batches']) === 2, '34 eligible sites should be two summary batches');
overview_check(count($counters['summary_batches'][0]) === 32 && count($counters['summary_batches'][1]) === 2,
    'batch chunking did not keep the 32-site bound');
overview_check(count($counters['detail_batches']) === 2, 'active chunks should query invite detail once');
overview_check($counters['statements'] <= 14, 'batch path made too many statements: ' . $counters['statements']);
overview_check(array_keys($summaries['p00']) === [
    'total', 'total_amount', 'payments', 'received', 'refunds', 'refunded', 'net',
    'pending_threads', 'pending_replies', 'used_codes', 'recipients', 'unidentified', 'used_gifts',
], 'summary key order changed');
overview_check(is_int($summaries['p00']['total']) && is_string($summaries['p00']['total_amount'])
    && is_int($summaries['p00']['used_codes']), 'summary types changed');
overview_check($errors['p03'] === '站点文件名无效或路径已保留。', 'pre-existing pool error was not preserved');
echo "PASS bounded batches, exact summary serialization and pre-existing errors ({$counters['statements']} statements)\n";

// One broken site in the middle of a batch must not hide its healthy neighbours.
OverviewFakeState::$failQueries = [$poolDatabases['p20']];
[$brokenSummaries, $brokenErrors, $brokenCounters] = overview_assert_matches($sites, [], 'broken mid-chunk site');
overview_check(isset($brokenErrors['p20']) && $brokenErrors['p20'] === '后台汇总不可用。'
    && count($brokenSummaries) === count($sites) - 1, 'broken site was not isolated');
overview_check(count($brokenCounters['summary_batches']) === 1 && count($brokenCounters['detail_batches']) === 1,
    'healthy chunk should still use batching after a failed chunk');

// When settings load but the later summary fails, keep the loaded name and omit only the summary.
OverviewFakeState::$failQueries = [];
OverviewFakeState::$failSummaries = [$poolDatabases['p20']];
OverviewFakeState::resetCounters();
$expected = overview_reference($sites, $initialErrors);
OverviewFakeState::resetCounters();
$partialNames = array_combine(array_keys($sites), array_keys($sites));
$partialErrors = $initialErrors;
$partialSummaries = platform_overview_all_sites($sites, $partialNames, $partialErrors);
overview_check(serialize($partialNames) === serialize($expected['names']),
    'partial summary failure: loaded site name was not preserved');
overview_check(isset($partialErrors['p20']) && $partialErrors['p20'] === '后台汇总不可用。'
    && !isset($partialSummaries['p20']),
    'partial summary failure: failed summary was not isolated');
overview_check(serialize($partialSummaries) === serialize(array_diff_key($expected['summaries'], ['p20' => true])),
    'partial summary failure: healthy summaries changed');
overview_check(serialize($partialErrors) === serialize($expected['errors']),
    'partial summary failure: errors differ');

// A missing first database fails connection open; the rest of that chunk must recover through the old path.
OverviewFakeState::$failSummaries = [];
OverviewFakeState::$failOpen = [$poolDatabases['p00']];
[$openSummaries, $openErrors, $openCounters] = overview_assert_matches($sites, [], 'offline first database');
overview_check(isset($openErrors['p00']) && count($openSummaries) === count($sites) - 1,
    'offline first database was not isolated');
overview_check(count($openCounters['summary_batches']) === 1 && count($openCounters['detail_batches']) === 1,
    'later healthy chunk should stay batched after an open failure');

// A fixed/offline site must stay outside the pool batch.
OverviewFakeState::$failOpen = [$fixedBDatabase];
[$fixedSummaries, $fixedErrors, $fixedCounters] = overview_assert_matches($sites, [], 'offline fixed site');
overview_check(isset($fixedErrors['fixed_beta']) && $fixedErrors['fixed_beta'] === '后台汇总不可用。'
    && count($fixedSummaries) === count($sites) - 1 && count($fixedCounters['summary_batches']) === 2,
    'offline fixed site affected pool batching');

// Single-site pool fleets keep the original path without batching overhead.
$singleSites = ['fixed_alpha' => $fixedA, 'p01' => $sites['p01']];
[, , $singleCounters] = overview_assert_matches($singleSites, [], 'single pool site');
overview_check($singleCounters['summary_batches'] === [] && $singleCounters['detail_batches'] === [],
    'single pool site should not use the batch path');
echo "PASS broken mid-chunk, offline first DB, offline fixed site and single-site fallback\n";

echo "PASS platform overview batching preserves exact output and isolates failures\n";
