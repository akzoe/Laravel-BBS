<?php
declare(strict_types=1);

use Forum\Api;
use Forum\Knowledge;
use Forum\SiteApi;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

PHP_SAPI === 'cli' || exit;
define('MVP_INIT', true);
define('ADMIN_INIT', true);
$root = dirname(__DIR__);
if (!is_file("$root/laravel/vendor/autoload.php") || !extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "知识库检查需要 pdo_sqlite 和 Laravel 依赖，运行 composer --working-dir=laravel install --no-dev --no-plugins --no-scripts。\n");
    exit(1);
}
require "$root/laravel/vendor/autoload.php";
require "$root/zhongkao/admin/includes/site-settings.php";
require "$root/zhongkao/includes/local_checkout.php";
require __DIR__ . '/platform/includes/platform-settings.php';
require __DIR__ . '/migrations/apply.php';
require __DIR__ . '/release/checks.php';

function checkKnowledge(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL knowledge: $label\n");
        exit(1);
    }
}

function checkSettingKeys(array $actual, array $expected, string $label): void
{
    sort($actual);
    sort($expected);
    checkKnowledge($actual === $expected, "$label 预期 " . implode(',', $expected) . '，收到 ' . implode(',', $actual));
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, setting_type TEXT)');
$db->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY)');
$record = $db->prepare('INSERT INTO schema_migrations VALUES (?)');
foreach (migration_files() as $file) {
    $record->execute([basename($file, '.sql')]);
}

$app = new Application("$root/laravel");
$router = $app['router'];
$knowledge = new Knowledge($db, 'sheying');
Api::management($router, 'sites/sheying', fn() => $knowledge, '');
Api::management($router, 'admin', fn() => $knowledge, '');
(new SiteApi($knowledge, null))->routes($router);
if (($argv[1] ?? '') === '--routes') {
    foreach ($router->getRoutes() as $route) {
        $path = $route->uri();
        $url = str_starts_with($path, 'sites/sheying/')
            ? '/api/v1/sites/{site}/' . substr($path, strlen('sites/sheying/'))
            : '/{site}/api/v1/' . $path;
        foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
            echo "$verb $url\n";
        }
    }
    exit;
}
$get = function (string $path) use ($app, $router): object {
    $request = Request::create("/$path", 'GET');
    $app->instance('request', $request);
    $response = $router->dispatch($request);
    checkKnowledge($response->getStatusCode() === 200, "GET $path 未返回 200");
    return json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR);
};
$read = function (string $prefix = 'sites/sheying') use ($get): object {
    $body = $get("$prefix/settings");
    checkKnowledge($body->settings instanceof stdClass, 'settings 必须是 JSON 对象，空站也应返回 {}');
    return $body;
};

function getDatabase(): ?PDO { return $GLOBALS['detailDb']; }
require "$root/zhongkao/includes/content_forum.php";
$detailDb = new PDO('sqlite::memory:');
$detailDb->exec('CREATE TABLE users (id INTEGER, user_id INTEGER, username TEXT, avatar_url TEXT);
    CREATE TABLE categories (id INTEGER, name TEXT, slug TEXT);
    CREATE TABLE threads (id INTEGER, user_id INTEGER, category_id INTEGER)');
foreach ([404 => $detailDb, 503 => null] as $expected => $detailDb) {
    try {
        $get('threads/1');
        checkKnowledge(false, '帖子不可读时不应返回成功');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        checkKnowledge($e->getStatusCode() === $expected, "帖子详情应返回 $expected");
    }
}

$empty = $read();
checkKnowledge((array) $empty->settings === [], '空站不能自动补值');
checkSettingKeys(array_keys((array) $empty->available), array_keys(ADMIN_SETTING_TYPES), 'available');
$values = ['site_name' => '摄影测试站', 'invite_code_price' => '9.90', 'sales_enabled' => '0'];
$insert = $db->prepare('INSERT INTO site_settings VALUES (?, ?, ?)');
foreach ($values as $key => $value) {
    $insert->execute([$key, $value, ADMIN_SETTING_TYPES[$key]]);
}
$required = array_keys(release_check_database($db));
checkSettingKeys($empty->required, $required, 'required');
$filled = $read();
checkSettingKeys($filled->required, $required, 'required');
checkSettingKeys(array_keys((array) $filled->settings), array_keys($values), 'settings');
checkKnowledge($filled->settings->invite_code_price->value === '9.90', '价格必须保留字符串精度');
$setSales = $db->prepare("UPDATE site_settings SET setting_value = ? WHERE setting_key = 'sales_enabled'");
foreach (['0', '1', '0'] as $stored) {
    $setSales->execute([$stored]);
    $enabled = $stored === '1';
    foreach (['sites/sheying', 'admin'] as $prefix) {
        $value = $read($prefix)->settings->sales_enabled->value;
        checkKnowledge($value === $enabled, "$prefix/settings 的 sales_enabled 与数据库值 $stored 不符");
    }
    checkKnowledge(read_site_settings($db, 'sheying')['sales_enabled'] === $enabled, '原平台售码状态不一致');
    checkKnowledge(local_checkout_price($db) === ($enabled ? '9.90' : null), '模拟收银台报价与售码状态不符');
}
foreach ($required as $key) {
    $db->beginTransaction();
    $db->prepare('DELETE FROM site_settings WHERE setting_key = ?')->execute([$key]);
    try {
        release_check_database($db);
        checkKnowledge(false, "缺少 $key 时候选验收必须失败");
    } catch (RuntimeException $e) {
        checkKnowledge($e->getMessage() === '站点设置不完整', $e->getMessage());
    } finally {
        $db->rollBack();
    }
}
$insert->execute(['site_keywords', '摄影', 'string']);
$insert->execute(['other_setting', 'ignored', 'string']);
$optional = $read();
checkSettingKeys(array_keys((array) $optional->settings), [...$required, 'site_keywords'], '可选项及白名单');
checkKnowledge($optional->settings->site_keywords->value === '摄影', '关键词应原样返回');
$current = $get('admin/settings/site_keywords');
checkKnowledge($current == $optional->settings->site_keywords, '同站两个后台的版本与设置详情必须一致');
$other = (new Knowledge($db, 'zhongkao'))->detail('settings', 'site_keywords');
checkKnowledge($current->version !== $other['version'], '不同站点的同一份设置不能共用版本');

$db->exec('CREATE TABLE operation_logs (user_id INTEGER, username TEXT, action TEXT, target_type TEXT,
    target_id INTEGER, details TEXT, ip_address TEXT)');
$admin = new Knowledge($db, 'sheying', ['id' => 7, 'username' => '测试管理员']);
$create = fn() => $admin->write('settings', 'create', '', ['key' => 'site_title', 'value' => '测试标题']);
$db->exec("CREATE TRIGGER fail_log BEFORE INSERT ON operation_logs BEGIN SELECT RAISE(ABORT, 'log failed'); END");
try {
    $create();
    checkKnowledge(false, '操作日志失败不能返回成功');
} catch (PDOException $e) {
    checkKnowledge(str_contains($e->getMessage(), 'log failed'), '必须触发模拟的日志错误');
}
checkKnowledge(!$db->inTransaction() && !isset($read()->settings->site_title), '日志失败必须回滚设置写入');
$db->exec('DROP TRIGGER fail_log');
$created = $create();
checkKnowledge($created['value'] === '测试标题' && $get('admin/settings/site_title')->version === $created['version'],
    '重试后两个后台应能读回已提交的设置');
$logs = $db->query('SELECT user_id, details FROM operation_logs')->fetchAll(PDO::FETCH_ASSOC);
checkKnowledge(count($logs) === 1 && (int)$logs[0]['user_id'] === 7, '一次成功写入只记一条操作者日志');
$details = json_decode($logs[0]['details'], true, 512, JSON_THROW_ON_ERROR);
checkKnowledge($details['key'] === 'site_title' && $details['fields'] === ['key', 'value']
    && !str_contains(json_encode($details, JSON_UNESCAPED_UNICODE), '测试标题'), '日志应记录字段名，不记录设置值');

$db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE threads (id INTEGER PRIMARY KEY, category_id INTEGER, title TEXT, status TEXT,
    is_locked INTEGER, is_sticky INTEGER, is_essence INTEGER, reply_count INTEGER, created_at TEXT, updated_at TEXT,
    hidden_content TEXT)');
$db->exec("INSERT INTO categories VALUES (1, '启用', 1), (2, '停用', 0)");
$add = $db->prepare("INSERT INTO threads (id, category_id, title, status, hidden_content) VALUES (?, ?, '测试', ?, '补充')");
foreach (['normal', 'reviewing', 'rejected', 'deleted', 'normal'] as $index => $status) {
    $add->execute([$index + 1, $index === 4 ? 2 : 1, $status]);
}

final class KnowledgeStatement extends PDOStatement
{
    public static int $executions = 0;

    public function execute(?array $params = null): bool
    {
        ++self::$executions;
        return parent::execute($params);
    }
}
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [KnowledgeStatement::class]);
$threadPage = function (string $path, int $expected) use ($get): object {
    KnowledgeStatement::$executions = 0;
    $list = $get($path);
    checkKnowledge(KnowledgeStatement::$executions === $expected,
        "$path 应执行 $expected 条 SQL，实际 " . KnowledgeStatement::$executions);
    return $list;
};
foreach (['sites/sheying', 'admin'] as $prefix) {
    $list = $threadPage("$prefix/threads?per_page=2&page=2", 2);
    checkKnowledge($list->total === 4 && $list->pages === 2 && array_column($list->threads, 'id') === [2, 1],
        "$prefix 普通列表应排除回收站，按时间和编号倒序分页");
    checkKnowledge(array_column($get("$prefix/threads?status=deleted")->threads, 'id') === [4],
        "$prefix 回收站只能列出已删除内容");
}
$public = $threadPage('threads?status=deleted', 2);
checkKnowledge($public->total === 1 && array_column($public->threads, 'id') === [1]
    && !property_exists($public->threads[0], 'hidden_content'), '公开列表只返回已启用栏目的公开摘要');
foreach (['threads' => [1, 1], 'admin/threads' => [4, 2], 'sites/sheying/threads' => [4, 2]] as $path => [$total, $size]) {
    $pages = intdiv($total, $size);
    foreach ([$pages + 1, $pages + 2] as $page) {
        $list = $threadPage("$path?per_page=$size&page=$page", 1);
        checkKnowledge($list->threads === [] && $list->page === $page && $list->per_page === $size
            && $list->total === $total && $list->pages === $pages, "$path 越界页应保留请求页码和总数");
    }
    $empty = $threadPage("$path?category_id=99", 1);
    checkKnowledge($empty->threads === [] && $empty->page === 1 && $empty->total === 0 && $empty->pages === 1,
        "$path 筛选无结果时应保留一页");
}
checkKnowledge($knowledge->threads(['category_id' => 99])['threads'] instanceof Illuminate\Support\Collection,
    '空列表应保留集合类型');

define('CACHE_DIR', sys_get_temp_dir() . '/knowledge-pending-' . getmypid() . '/');
define('DB_NAME', 'knowledge_pending_check');
define('SUBDIR', '/sheying');
define('CACHE_ENABLED', true);
require "$root/zhongkao/includes/cache.php";
final class KnowledgePendingPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(preg_replace('/\s+for\s+update$/i', '', $query), $options);
    }
}

$pendingDb = new KnowledgePendingPdo();
@$pendingDb->sqliteCreateFunction('DATABASE', static fn (): string => 'knowledge_pending_check', 0);
$pendingDb->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, is_active INTEGER)');
$pendingDb->exec('CREATE TABLE threads (id INTEGER PRIMARY KEY, category_id INTEGER, title TEXT, content TEXT,
    hidden_content TEXT, tags TEXT, status TEXT, reply_count INTEGER, view_count INTEGER, is_locked INTEGER,
    is_sticky INTEGER, is_essence INTEGER, is_premium INTEGER, created_at TEXT, updated_at TEXT)');
$pendingDb->exec('CREATE TABLE operation_logs (user_id INTEGER, username TEXT, action TEXT, target_type TEXT,
    target_id INTEGER, details TEXT, ip_address TEXT)');
$pendingDb->exec("INSERT INTO categories VALUES (1, 1)");
$pendingDb->exec("INSERT INTO threads VALUES (2, 1, '原标题', '正文内容足够长', NULL, NULL, 'reviewing',
    0, 0, 0, 0, 0, 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
mkdir(CACHE_DIR, 0700, true);
$pendingCache = forumCacheFile('knowledge_pending_check', '/sheying', 'pending_tasks');
file_put_contents($pendingCache, json_encode([
    'key' => 'pending_tasks',
    'data' => ['pending_threads' => 1, 'pending_replies' => 0],
    'expire' => time() + 30,
], JSON_THROW_ON_ERROR));
$pendingAdmin = new Knowledge($pendingDb, 'sheying', ['id' => 7, 'username' => '测试管理员']);
$reviewing = $pendingAdmin->detail('threads', '2');
$pendingAdmin->write('threads', 'update', '2', ['version' => $reviewing['version'], 'title' => '新标题']);
checkKnowledge(!is_file($pendingCache), '帖子状态写入后未清除待审核数量缓存');
foreach (glob(CACHE_DIR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir(CACHE_DIR);
echo "PASS knowledge settings, sales, candidate requirements, versions, audit rollback, visibility and pagination queries\n";
