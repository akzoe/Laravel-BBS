<?php
declare(strict_types=1);

use Forum\Knowledge;
use Forum\SiteApi;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

PHP_SAPI === 'cli' || exit;
const MVP_INIT = true;
$root = dirname(__DIR__);
require "$root/laravel/vendor/autoload.php";
require "$root/zhongkao/includes/content_forum.php";
require "$root/zhongkao/includes/output_helpers.php";
require "$root/zhongkao/includes/local_checkout.php";
require __DIR__ . '/platform/includes/platform-settings.php';

function getDatabase(): ?PDO { return $GLOBALS['connection']; }

function expectKnowledge(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException("Knowledge property failed: $case");
    }
}

final class KnowledgeDatabase extends PDO
{
    private function sqliteSql(string $query): string
    {
        $query = str_ireplace(' for update', '', $query);
        return preg_replace(
            '/ON DUPLICATE KEY UPDATE\s+thread_count\s*=\s*VALUES\(thread_count\)/i',
            'ON CONFLICT(user_id) DO UPDATE SET thread_count = excluded.thread_count',
            $query
        );
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->sqliteSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return parent::query($this->sqliteSql($query), $fetchMode, ...$args);
    }
}

$connection = $db = new KnowledgeDatabase('sqlite::memory:');
$db->exec("CREATE TABLE site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, setting_type TEXT);
    CREATE TABLE operation_logs (user_id INTEGER, username TEXT, action TEXT, target_type TEXT,
        target_id INTEGER, details TEXT, ip_address TEXT);
    CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, is_active INTEGER, thread_count INTEGER DEFAULT 0);
    CREATE TABLE users (id INTEGER PRIMARY KEY, user_id INTEGER, username TEXT, avatar_url TEXT);
    CREATE TABLE threads (id INTEGER PRIMARY KEY, user_id INTEGER, category_id INTEGER, status TEXT,
        hidden_content TEXT, view_count INTEGER DEFAULT 0, reply_count INTEGER DEFAULT 0, updated_at TEXT, is_anonymous INTEGER);
    CREATE TABLE replies (thread_id INTEGER, user_id INTEGER, status TEXT);
    CREATE TABLE user_stats (user_id INTEGER PRIMARY KEY, thread_count INTEGER DEFAULT 0);
    INSERT INTO categories VALUES (1, '公开', 'on', 1, 0), (2, '停用', 'off', 0, 0);
    INSERT INTO users VALUES (1, 1001, '作者', NULL)");
$site = new Knowledge($db, 'coffee', ['id' => 1, 'username' => '作者']);
$other = new Knowledge($db, 'sheying');
$values = ['site_name' => '咖啡', 'invite_code_price' => '0.01', 'sales_enabled' => true,
    'site_keywords' => '研磨', 'site_title' => '手冲', 'site_description' => ''];
$cases = 0;
foreach ([true, false] as $enabled) {
    $values['sales_enabled'] = $enabled;
    for ($mask = 0; $mask < 1 << count($values); ++$mask) {
        ++$cases;
        $db->exec("DELETE FROM site_settings; INSERT INTO site_settings VALUES ('internal', 'ignored', 'string')");
        $expected = [];
        foreach (array_keys($values) as $i => $key) {
            if ($mask & (1 << $i)) {
                $expected[$key] = $values[$key];
                $site->write('settings', 'create', '', ['key' => $key, 'value' => $values[$key]]);
            }
        }
        $case = "sales=" . (int) $enabled . " mask=$mask";
        $result = json_decode(json_encode($site->settings(), JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        expectKnowledge($result->settings instanceof stdClass && count((array) $result->settings) === count($expected), $case);
        foreach ($expected as $key => $value) {
            $item = $result->settings->$key;
            expectKnowledge($item->value === $value && (array) $item === $site->detail('settings', $key)
                && $item->version !== $other->detail('settings', $key)['version'], "$case key=$key");
        }
        $selling = $expected['sales_enabled'] ?? false;
        expectKnowledge(read_site_settings($db, 'coffee')['sales_enabled'] === $selling
            && local_checkout_price($db) === ($selling ? ($expected['invite_code_price'] ?? null) : null), "$case checkout");
    }
}

$logs = $db->query('SELECT COUNT(*) FROM operation_logs')->fetchColumn();
foreach ([[], ['category_id' => null], ['category_id' => 0], ['category_id' => -1], ['category_id' => false],
          ['category_id' => ''], ['category_id' => 4294967296]] as $input) {
    try {
        $site->write('threads', 'create', '', $input + ['title' => '试稿', 'content' => '这是一篇正文长度合格的测试稿']);
        throw new RuntimeException('Invalid category accepted: ' . json_encode($input));
    } catch (InvalidArgumentException) {
        expectKnowledge(!$db->inTransaction() && !$db->query('SELECT COUNT(*) FROM threads')->fetchColumn()
            && $db->query('SELECT COUNT(*) FROM operation_logs')->fetchColumn() === $logs, 'Rejected post changed state');
    }
}

$insert = $db->prepare("INSERT INTO threads (id, user_id, category_id, status, hidden_content, is_anonymous)
    VALUES (?, 1, 1, ?, '答案', ?)");
foreach (['normal', 'reviewing', 'rejected', 'deleted'] as $i => $status) {
    $insert->execute([$i + 1, $status, $i % 2]);
}
$db->exec("UPDATE threads SET reply_count = 2 WHERE id = 1;
    INSERT INTO replies VALUES (1, 2, 'normal'), (1, 2, 'normal'), (1, 2, 'deleted')");
$version = $site->detail('threads', '1')['version'];
$deletedThread = $site->write('threads', 'delete', '1', ['version' => $version]);
expectKnowledge($deletedThread['status'] === 'deleted'
    && $db->query('SELECT status FROM replies ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN) === ['normal', 'normal', 'deleted']
    && (int)$db->query('SELECT reply_count FROM threads WHERE id = 1')->fetchColumn() === 2,
    'knowledge thread delete must preserve replies and count');
$restoredThread = $site->write('threads', 'restore', '1', ['version' => $deletedThread['version']]);
expectKnowledge($restoredThread['status'] === 'normal' && $restoredThread['reply_count'] === 2
    && $db->query('SELECT status FROM replies ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN) === ['normal', 'normal', 'deleted'],
    'knowledge thread restore must preserve replies and count');
$categoryVersion = $site->detail('categories', '1')['version'];
$categoryRejected = false;
try {
    $site->write('categories', 'delete', '1', ['version' => $categoryVersion]);
} catch (DomainException) {
    $categoryRejected = true;
}
expectKnowledge($categoryRejected
    && (int)$db->query('SELECT reply_count FROM threads WHERE id = 1')->fetchColumn() === 2,
    'knowledge category delete must reject posts with replies');
$db->exec('DELETE FROM replies');
$reply = $db->prepare('INSERT INTO replies VALUES (?, 2, ?)');
$reads = 0;
foreach ([null, [1, 'user'], [2, 'user'], [2, 'moderator'], [2, 'admin']] as $actor) {
    $user = $actor ? ['id' => $actor[0], 'role' => $actor[1]] : null;
    $app = new Application("$root/laravel");
    $router = $app['router'];
    (new SiteApi($site, $user))->routes($router);
    foreach (['normal', 'reviewing', 'rejected', 'deleted', 'missing', 'offline'] as $i => $status) {
        $id = $i + 1;
        $connection = $status === 'offline' ? null : $db;
        $owner = ($user['id'] ?? null) === 1;
        $moderates = in_array($user['role'] ?? '', ['admin', 'moderator'], true);
        $visible = $status === 'normal' || (($owner || $moderates) && in_array($status, ['reviewing', 'rejected'], true));
        $expected = $visible ? 200 : ($connection ? 404 : 503);
        foreach (['normal', 'reviewing', 'deleted', 'elsewhere'] as $state) {
            ++$reads;
            $db->exec('DELETE FROM replies');
            $reply->execute([$state === 'elsewhere' ? 99 : $id, $state === 'elsewhere' ? 'normal' : $state]);
            $case = json_encode([$user, $status, $state]);
            $request = Request::create("/threads/$id", 'GET');
            $app->instance('request', $request);
            try {
                $response = $router->dispatch($request);
                expectKnowledge($expected === 200 && $response->getStatusCode() === 200, $case);
                $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $unlocked = $owner || ($user && $state === 'normal');
                expectKnowledge($body['username'] === ($i % 2 ? '匿名' : '作者') && $body['has_hidden_content']
                    && ($unlocked ? ($body['hidden_content'] ?? null) === '答案' : !array_key_exists('hidden_content', $body)), $case);
            } catch (HttpException $error) {
                expectKnowledge($error->getStatusCode() === $expected, "$case expected $expected got {$error->getStatusCode()}");
            }
        }
    }
}
echo "PASS knowledge $cases setting combinations, invalid categories, $reads thread visibility and outage cases\n";
