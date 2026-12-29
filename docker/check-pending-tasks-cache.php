<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

function checkPendingCache(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

class PendingCacheStatement extends PDOStatement
{
    public function __construct(private string $sql) {}

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        if (str_contains($this->sql, 'AS pending_threads')) {
            return ['pending_threads' => 4, 'pending_replies' => 7];
        }
        if (str_contains($this->sql, 'FROM threads')) {
            return ['cnt' => 4];
        }
        return ['cnt' => 7];
    }
}

class PendingCacheDatabase extends PDO
{
    public int $queries = 0;
    public bool $down = false;
    public bool $missingReplies = false;
    public ?string $counterFile = null;
    public int $sleepMicros = 0;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement
    {
        ++$this->queries;
        if ($this->down) {
            throw new PDOException('database unavailable');
        }
        if ($this->missingReplies && str_contains($query, 'FROM replies')) {
            throw new PDOException('replies unavailable');
        }
        if ($this->counterFile !== null && str_contains($query, 'AS pending_threads')) {
            file_put_contents($this->counterFile, 'x', FILE_APPEND | LOCK_EX);
            if ($this->sleepMicros > 0) {
                usleep($this->sleepMicros);
            }
        }
        return new PendingCacheStatement($query);
    }
}

function getDatabase(): ?PDO
{
    return $GLOBALS['pendingCacheDb'];
}

function writeLog(...$args): void {}

function logAdminAction(...$args): bool
{
    return true;
}

function env(string $key, mixed $default = null): mixed
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

if (($argv[1] ?? '') === '--stampede-worker') {
    $root = base64_decode($argv[2], true);
    $ready = $argv[3];
    $go = $argv[4];
    $counter = $argv[5];
    define('MVP_INIT', true);
    define('ADMIN_INIT', true);
    define('DB_NAME', 'pending_tasks_stampede');
    define('SUBDIR', '/pilot');
    define('CACHE_ENABLED', true);
    define('CACHE_DIR', rtrim((string)$root, '/') . '/');
    define('CACHE_TTL_PENDING_TASKS', 30);
    require __DIR__ . '/../zhongkao/includes/cache.php';
    require __DIR__ . '/../zhongkao/includes/stats_reporting.php';
    require __DIR__ . '/../zhongkao/admin/includes/stats.php';

    $pendingCacheDb = new PendingCacheDatabase();
    $pendingCacheDb->counterFile = $counter;
    $pendingCacheDb->sleepMicros = 250000;
    $GLOBALS['pendingCacheDb'] = $pendingCacheDb;
    file_put_contents($ready, 'ready');
    $deadline = microtime(true) + 5;
    while (!is_file($go) && microtime(true) < $deadline) {
        usleep(1000);
    }
    echo json_encode(getPendingTasks(), JSON_THROW_ON_ERROR);
    exit(0);
}

$cacheRoot = sys_get_temp_dir() . '/pending-tasks-cache-' . getmypid() . '-' . bin2hex(random_bytes(4));
define('MVP_INIT', true);
define('ADMIN_INIT', true);
define('DB_NAME', 'pending_tasks_check');
define('SUBDIR', '/pilot');
define('CACHE_ENABLED', true);
define('CACHE_DIR', $cacheRoot . '/');
define('CACHE_TTL_PENDING_TASKS', 30);

require __DIR__ . '/../zhongkao/includes/cache.php';
require __DIR__ . '/../zhongkao/includes/cache_helpers.php';
require __DIR__ . '/../zhongkao/includes/stats_reporting.php';
require __DIR__ . '/../zhongkao/admin/includes/stats.php';
require __DIR__ . '/../zhongkao/admin/includes/moderation.php';

$pendingCacheDb = new PendingCacheDatabase();
$GLOBALS['pendingCacheDb'] = $pendingCacheDb;

$expected = ['pending_threads' => 4, 'pending_replies' => 7];
$first = getPendingTasks();
checkPendingCache($first === $expected && $pendingCacheDb->queries === 1, '首次读取未执行一次合并查询');
checkPendingCache(getFileCache('pending_tasks') === $expected, '完整待审核数量未写入缓存');

$hitQueries = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries === $hitQueries, '缓存命中仍查询数据库');

$cachePath = siteFileCachePath('pending_tasks');
checkPendingCache(is_string($cachePath) && is_file($cachePath), '缺少待审核缓存文件');

$queriesBeforeDisabled = $pendingCacheDb->queries;
putenv('CACHE_ENABLED=0');
try {
    checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries === $queriesBeforeDisabled + 1,
        '环境变量禁用缓存后仍读取缓存');
    checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries === $queriesBeforeDisabled + 2,
        '环境变量禁用缓存后未重复实时查询');
} finally {
    putenv('CACHE_ENABLED=1');
}

$record = json_decode(file_get_contents($cachePath), true, 512, JSON_THROW_ON_ERROR);
$record['expire'] = time() - 1;
file_put_contents($cachePath, json_encode($record, JSON_THROW_ON_ERROR));
$queriesBeforeExpiry = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries > $queriesBeforeExpiry, '过期缓存未重新查询');
$repaired = json_decode(file_get_contents($cachePath), true, 512, JSON_THROW_ON_ERROR);
checkPendingCache(($repaired['expire'] ?? 0) > time(), '过期缓存未重建');

file_put_contents($cachePath, '{broken');
$queriesBeforeCorrupt = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries > $queriesBeforeCorrupt, '损坏缓存未回退到实时查询');
checkPendingCache(is_array(getFileCache('pending_tasks')), '损坏缓存未自愈');

foreach ([
    ['pending_threads' => '4', 'pending_replies' => 7],
    ['pending_threads' => -1, 'pending_replies' => 7],
    ['pending_threads' => 4],
] as $badShape) {
    checkPendingCache(setFileCache('pending_tasks', $badShape), '写入错误形状缓存失败');
    $queriesBeforeShape = $pendingCacheDb->queries;
    checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries > $queriesBeforeShape, '错误形状缓存被接受');
}

checkPendingCache(setFileCache('pending_tasks', $expected), '预置缓存失败');
checkPendingCache(clearPendingTasksCache('other_database', '/pilot'), '清除其他站缓存失败');
$queriesBeforeOtherSite = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries === $queriesBeforeOtherSite, '其他站点清除误删本站缓存');
checkPendingCache(clearSiteFileCache(), '全站缓存清除失败');
checkPendingCache(getFileCache('pending_tasks') === false, '全站缓存清除未删除待审核数量');
$queriesAfterClear = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries > $queriesAfterClear, '清除后未重建待审核缓存');

$pendingCacheDb->missingReplies = true;
clearPendingTasksCache();
$queriesBeforePartial = $pendingCacheDb->queries;
$partial = getPendingTasks();
checkPendingCache($partial === ['pending_threads' => 4, 'pending_replies' => null], '缺表降级结果错误');
checkPendingCache($pendingCacheDb->queries - $queriesBeforePartial === 3, '缺表降级查询次数错误');
checkPendingCache(getFileCache('pending_tasks') === false, '缺表结果被缓存');
$pendingCacheDb->missingReplies = false;

$pendingCacheDb->down = true;
$queriesBeforeDown = $pendingCacheDb->queries;
$down = getPendingTasks();
checkPendingCache($down === ['pending_threads' => null, 'pending_replies' => null], '数据库不可用降级结果错误');
checkPendingCache($pendingCacheDb->queries - $queriesBeforeDown === 3, '数据库不可用查询次数错误');
checkPendingCache(getFileCache('pending_tasks') === false, '数据库不可用结果被缓存');
$pendingCacheDb->down = false;

checkPendingCache(getPendingTasks() === $expected, '恢复后未重新读取待审核数量');
$pendingCacheDb->down = true;
$queriesBeforeCachedDown = $pendingCacheDb->queries;
checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries === $queriesBeforeCachedDown, '数据库中断时未复用已缓存计数');
$pendingCacheDb->down = false;

clearPendingTasksCache();
chmod(CACHE_DIR, 0500);
try {
    $queriesBeforeReadonly = $pendingCacheDb->queries;
    checkPendingCache(getPendingTasks() === $expected && $pendingCacheDb->queries > $queriesBeforeReadonly, '只读缓存目录未回退实时查询');
    checkPendingCache(is_file($cachePath) === false, '只读缓存目录写出了缓存文件');
} finally {
    chmod(CACHE_DIR, 0700);
}

final class ModerationProbe extends PDO
{
    public array $rows = [];
    public array $calls = [];

    public function __construct() {}
    public function beginTransaction(): bool { return true; }
    public function inTransaction(): bool { return false; }
    public function commit(): bool { return true; }
    public function rollBack(): bool { return true; }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new PendingModerationStatement($this, $query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement
    {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }
}

final class PendingModerationStatement extends PDOStatement
{
    public function __construct(private ModerationProbe $db, private string $sql) {}
    public function execute(?array $params = null): bool
    {
        $this->db->calls[] = [$this->sql, $params];
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return str_contains($this->sql, 'SELECT') ? $this->db->rows : [];
    }
    public function rowCount(): int
    {
        return count($this->db->rows);
    }
}

$moderation = new ModerationProbe();
$moderation->rows = [['id' => 2, 'thread_id' => 12, 'status' => 'reviewing']];
checkPendingCache(setFileCache('pending_tasks', $expected), '预置审核缓存失败');
adminChangeContentStatus($moderation, 'reply', 'batch_approve_replies', 7, ['ids' => [2]]);
checkPendingCache(getFileCache('pending_tasks') === false, '回复审核未清除待审核缓存');

$moderation->rows = [['id' => 3]];
checkPendingCache(setFileCache('pending_tasks', $expected), '预置回收站缓存失败');
checkPendingCache(adminEmptyTrash($moderation, 'thread') === 1, '回收站清理计数错误');
checkPendingCache(getFileCache('pending_tasks') === false, '清理回收站未清除待审核缓存');

require __DIR__ . '/platform/includes/platform-core.php';
$otherPath = forumCacheFile('platform_pending_check', '/pilot', 'pending_tasks');
file_put_contents($otherPath, 'stale');
$platformDb = new class extends PDO {
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement
    {
        return new class extends PDOStatement {
            public function __construct() {}
            public function execute(?array $params = null): bool { return true; }
            public function fetchColumn(int $column = 0): mixed { return 'platform_pending_check'; }
        };
    }
};
platform_clear_pending_tasks_cache($platformDb, 'pilot');
checkPendingCache(!is_file($otherPath), '平台审核路径未清除站点待审核缓存');
file_put_contents($otherPath, 'stale');
platform_clear_pending_tasks_cache($platformDb, '../pilot');
checkPendingCache(is_file($otherPath), '平台审核路径接受了无效站点标识');
$failingPlatformDb = new class extends PDO {
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        throw new PDOException('database unavailable');
    }
};
platform_clear_pending_tasks_cache($failingPlatformDb, 'pilot');
@unlink($otherPath);

checkPendingCache(function_exists('proc_open'), '缺少并发测试所需的 proc_open');
clearPendingTasksCache();
@mkdir($cacheRoot, 0700, true);
$counter = $cacheRoot . '/stampede.count';
$go = $cacheRoot . '/stampede.go';
$workers = [];
$readyFiles = [];
for ($i = 0; $i < 6; ++$i) {
    $ready = $cacheRoot . '/ready-' . $i;
    $readyFiles[] = $ready;
    $command = [
        PHP_BINARY,
        __FILE__,
        '--stampede-worker',
        base64_encode($cacheRoot),
        $ready,
        $go,
        $counter,
    ];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    checkPendingCache(is_resource($process), '无法启动并发测试进程');
    fclose($pipes[0]);
    $workers[] = [$process, $pipes];
}
$deadline = microtime(true) + 5;
while (count(array_filter($readyFiles, 'is_file')) !== count($readyFiles) && microtime(true) < $deadline) {
    usleep(1000);
}
checkPendingCache(count(array_filter($readyFiles, 'is_file')) === count($readyFiles), '并发测试进程未全部就绪');
file_put_contents($go, 'go');
foreach ($workers as [$process, $pipes]) {
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    checkPendingCache($status === 0, '并发测试进程失败：' . $stderr);
    checkPendingCache(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR) === $expected, '并发测试结果错误：' . $stdout);
}
checkPendingCache(is_file($counter) && filesize($counter) === 1, '并发缓存过期时出现了重复实时查询');

foreach (glob($cacheRoot . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($cacheRoot);

echo "PASS: pending tasks cache hit, expiry, corruption, read-only fallback, invalidation and stampede lock\n";
