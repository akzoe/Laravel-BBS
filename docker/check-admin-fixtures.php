<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('FORUM_LOCAL_CHECKOUT') !== '1'
    || !preg_match('/^forum-(?:api|fleet)-[a-f0-9]{16}$/D', (string) getenv('FORUM_API_TEST_PROJECT'))) {
    exit(1);
}

define('MVP_INIT', true);
require '/var/www/html/zhongkao/includes/security_crypto.php';
$stage = $argv[1] ?? '';
require ($stage === 'legacy' ? '/opt/legacy-migrations' : '/opt/migrations') . '/apply.php';

function fixture_database(bool $photography = false): PDO
{
    $host = $photography ? 'photography-db' : 'db';
    $name = $photography ? 'forum_photography' : 'forum_test';
    $user = $photography ? 'photography_app' : 'forum_app';
    $path = $photography ? '/photography-keys/db-pass' : '/keys/db-pass';
    return new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, trim(file_get_contents($path)), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function check_fixture(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$db = fixture_database();
$key = trim(file_get_contents('/keys/aes-key'));
$memberPassword = 'reader-' . getenv('FORUM_API_TEST_PROJECT');
if ($stage === 'legacy') {
    $empty = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()';
    foreach ([$db, fixture_database(true)] as $site) {
        check_fixture((int) $site->query($empty)->fetchColumn() === 0, '仅允许初始化两个空库');
    }
    check_fixture(count(apply_schema_migrations($db)) === 4, '旧站需要 001 至 004');
    $db->beginTransaction();
    $iv = random_bytes(16);
    $legacy = base64_encode($iv . openssl_encrypt($memberPassword, 'aes-256-cbc', $key, 0, $iv));
    $db->prepare("INSERT INTO users (id, user_id, username, password, status, credit_score) VALUES
        (101, 1101, 'api_reader', ?, 'active', 100), (102, 1102, '__platform_admin_actor__', '!', 'banned', 0)")
        ->execute([$legacy]);
    $db->exec("INSERT INTO categories (id, slug, name, thread_count) VALUES (101, 'api-fixture', '验收栏目', 3)");
    $db->exec("INSERT INTO threads (id, category_id, user_id, title, content, hidden_content, status, reply_count) VALUES
        (101, 101, 101, 'API-TEST-THREAD', 'API-TEST thread content', 'API-TEST hidden content', 'normal', 2),
        (102, 101, 101, 'API-TEST-WRITE-REVIEW', 'Review thread', NULL, 'reviewing', 0),
        (103, 101, 101, 'API-TEST-WRITE-REVIEW2', 'Reject thread', NULL, 'reviewing', 0),
        (104, 101, 101, 'API-TEST-WRITE-NORMAL', 'Normal thread', NULL, 'normal', 0),
        (105, 101, 101, 'API-TEST-WRITE-BATCH1', 'Batch approve', NULL, 'reviewing', 0),
        (106, 101, 101, 'API-TEST-WRITE-BATCHDEL', 'Batch delete', NULL, 'normal', 0),
        (107, 101, 101, 'API-TEST-WRITE-TRASH1', 'Trash with reply', NULL, 'deleted', 1),
        (108, 101, 101, 'API-TEST-WRITE-TRASH2', 'Empty trash', NULL, 'deleted', 0)");
    $db->exec("INSERT INTO replies (id, thread_id, user_id, content, status) VALUES
        (101, 101, 101, 'API-TEST reply content', 'normal'),
        (102, 101, 101, 'API-TEST-WRITE-REPLY-REVIEW', 'reviewing'),
        (103, 101, 101, 'API-TEST-WRITE-REPLY-REVIEW2', 'reviewing'),
        (104, 101, 101, 'API-TEST-WRITE-REPLY-BATCH', 'reviewing'),
        (105, 101, 101, 'API-TEST-WRITE-REPLY-NORMAL', 'normal'),
        (106, 101, 101, 'API-TEST-WRITE-REPLY-TRASH1', 'deleted'),
        (107, 101, 101, 'API-TEST-WRITE-REPLY-TRASH2', 'deleted'),
        (108, 107, 101, 'Reply to trashed thread', 'normal')");
    $db->exec("INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, paid_at, created_at) VALUES
        ('API-TEST-ORDER', 'fixture', 'pc', 2.01, 'paid', NOW(), NOW()),
        ('API-TEST-ORDER-SUCCESS', 'fixture', 'pc', 2.01, 'paid', NOW(), NOW()),
        ('API-TEST-ORDER-RECOVER', 'fixture', 'pc', 2.01, 'paid', NOW(), NOW()),
        ('API-TEST-ORDER-EXPIRED', 'fixture', 'pc', 2.01, 'pending', NULL, NOW() - INTERVAL 2 HOUR),
        ('API-TEST-ORDER-FRESH', 'fixture', 'pc', 2.01, 'pending', NULL, NOW()),
        ('API-TEST-ORDER-LINKED', 'fixture', 'pc', 2.01, 'pending', NULL, NOW() - INTERVAL 2 HOUR)");
    $db->exec("INSERT INTO invite_codes (code, order_id, amount, status, used_by, used_at) VALUES
        ('API-TEST-CODE-1', 'API-TEST-ORDER', 2.01, 'unused', NULL, NULL),
        ('API-TEST-CODE-SUCCESS', 'API-TEST-ORDER-SUCCESS', 2.01, 'active', NULL, NULL),
        ('API-TEST-CODE-RECOVER', 'API-TEST-ORDER-RECOVER', 2.01, 'active', NULL, NULL),
        ('API-TEST-CODE-LINKED', 'API-TEST-ORDER-LINKED', 2.01, 'active', NULL, NULL),
        ('API-TEST-CODE-FREE', NULL, 0, 'unused', NULL, NULL),
        ('APIREADCODE1', NULL, 0, 'used', 'api_reader', NOW())");
    $db->exec("INSERT INTO operation_logs (user_id, username, action, target_type, target_id)
        VALUES (101, 'api_reader', 'api_test_action', 'thread', 101)");
    $db->exec("INSERT INTO moderation_logs (content_type, content_id, user_id, action, old_status, new_status)
        VALUES ('thread', 101, 102, 'approved', 'reviewing', 'normal')");
    $db->commit();
} elseif ($stage === 'upgrade') {
    $photo = fixture_database(true);
    $fresh = apply_schema_migrations($photo);
    $upgraded = apply_schema_migrations($db);
    check_fixture(($upgraded[0] ?? null) === '005_invite_status_active' && $upgraded === array_slice($fresh, 4), '新旧站迁移版本不匹配');
    check_fixture(apply_schema_migrations($db) === [] && apply_schema_migrations($photo) === [], '迁移重复执行');
    check_fixture($db->query("SELECT recipient_user_id FROM invite_codes WHERE code='APIREADCODE1'")->fetchColumn() === null,
        '迁移不能按旧用户名推断账号');
    // This fixture's original registration identity is known independently of the username.
    $db->exec("UPDATE invite_codes SET recipient_user_id=1101 WHERE code='APIREADCODE1'");
    $password = $db->query("SELECT password FROM users WHERE id=101 AND username='api_reader' AND status='active'")->fetchColumn();
    check_fixture(is_string($password) && forumPasswordVerify($memberPassword, $password, $key) && !forumPasswordVerify($memberPassword . "x", $password, $key), '升级后旧会员口令校验失败');
    $db->exec("INSERT INTO count_cache (cache_key, table_name, count_value) VALUES ('api-a', 'threads', 3), ('api-b', 'replies', 2)");
} elseif (preg_match('/^cache-(zhongkao|sheying)-(store|hit|expire|disabled)$/D', $stage, $matches)) {
    [, $slug, $action] = $matches;
    $db = fixture_database($slug === 'sheying');
    define('ADMIN_INIT', true);
    define('CACHE_ENABLED', $action !== 'disabled');
    define('SUBDIR', '/' . $slug);
    define('DB_NAME', $db->query('SELECT DATABASE()')->fetchColumn());
    define('CACHE_DIR', sys_get_temp_dir() . '/dashboard-' . getenv('FORUM_API_TEST_PROJECT') . '/');
    require '/var/www/html/zhongkao/includes/cache.php';
    require '/var/www/html/zhongkao/includes/cache_helpers.php';
    require '/var/www/html/zhongkao/includes/stats_reporting.php';
    require '/var/www/html/zhongkao/admin/includes/stats.php';
    function getDatabase(): PDO { return $GLOBALS['db']; }
    function writeLog(string $message): never { throw new RuntimeException($message); }
    $expected = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $key = 'dashboard_stats';
    $cached = getFileCache($key);
    if ($action === 'store' || $action === 'disabled') {
        check_fixture($cached === false, '未启用的缓存或其他站的缓存被读取');
    } else {
        check_fixture(($cached['marker'] ?? null) === $slug, '缓存串站或未写入');
    }
    if ($action === 'expire') {
        $path = siteFileCachePath($key);
        $record = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $record['expire'] = time() - 1;
        file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR));
    }
    $stats = getDashboardStats();
    check_fixture($stats['users']['total'] === $expected && !isset($stats['unavailable']), '后台用户数错误');
    check_fixture(($stats['marker'] ?? null) === ($action === 'hit' ? $slug : null), '缓存命中、过期或停用异常');
    if ($action === 'store') {
        check_fixture(getFileCache($key) === $stats, '仪表盘未保存');
        check_fixture(setFileCache($key, $stats + ['marker' => $slug]), '未写入测试标志');
    }
    if ($action === 'expire') {
        $trend = trendCacheKey('week');
        check_fixture(setFileCache($trend, [$slug]), '未写入趋势数据');
        check_fixture(clearSiteFileCache(), '清除本站缓存失败');
        check_fixture(getFileCache($key) === false && getFileCache($trend) === false, '本站缓存未清除');
    }
    if ($action === 'disabled') {
        check_fixture(!setFileCache($key, $stats), '停用时写入缓存');
    }
} elseif ($stage === 'complete') {
    check_fixture((int) $db->query('SELECT COUNT(*) FROM local_platform_order_reviews')->fetchColumn() === 0, '预检改写了订单');
    check_fixture((int) $db->query('SELECT COUNT(*) FROM operation_logs')->fetchColumn() === 1, '预检新增了操作日志');
    check_fixture((int) $db->query("SELECT COUNT(*) FROM count_cache WHERE cache_key IN ('api-a', 'api-b')")->fetchColumn() === 2, '缺少缓存样本');
    $db->exec("INSERT INTO users (id, user_id, username, password) VALUES (103, 1103, 'api_ghost', '!')");
} elseif ($stage === 'replies') {
    $hash = $db->query('SELECT password FROM users WHERE id = 101')->fetchColumn();
    check_fixture(password_verify($memberPassword, $hash) && !password_needs_rehash($hash, PASSWORD_ARGON2ID), '旧账号登录后未升级');
    check_fixture(!forumPasswordVerify($memberPassword . 'x', $hash), '新哈希错误接受其他密码');
    echo "PASS legacy login upgraded to Argon2id\n";
    foreach (['zhongkao' => 'forum_test', 'sheying' => 'forum_photography'] as $slug => $database) {
        $dir = '/var/www/html/zhongkao/logs/' . hash('sha256', $database . "\0/" . $slug) . '/';
        check_fixture(is_dir($dir), '缺少独立日志目录 ' . $slug);
        foreach (['archive' => str_repeat('log entry', 20000), 'empty' => '', 'existing' => 'original'] as $name => $content) {
            check_fixture(file_put_contents($dir . $slug . '-' . $name . '.log', $content) === strlen($content), '日志样本写入失败');
        }
        check_fixture(file_put_contents($dir . $slug . '-existing.log.gz', gzencode('archive')) > 0, '压缩样本写入失败');
    }
    $db->exec("INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, paid_at)
        VALUES ('FLOW-CHECK', 'fixture', 'pc', 2.00, 'paid', NOW())");
    $db->exec("INSERT INTO invite_codes (code, order_id, amount, status, used_by, used_at) VALUES
        ('FLOWCHECKUSR', 'FLOW-CHECK', 2.00, 'active', 'api_reader', NULL),
        ('FLOWCHECKDAY', NULL, 0, 'active', NULL, UTC_TIMESTAMP())");
    $db->exec("INSERT INTO threads (id, category_id, user_id, title, content, status, reply_count)
        VALUES (5001, 101, 101, 'FLOW-THREAD', 'Flow thread', 'normal', 1)");
    $db->exec("INSERT INTO replies (id, thread_id, user_id, content, status) VALUES
        (5002, 5001, 101, 'FLOW-REVIEW', 'reviewing'),
        (5003, 5001, 101, 'FLOW-NORMAL', 'normal'),
        (5004, 5001, 101, 'FLOW-REVIEW2', 'reviewing'),
        (5005, 5001, 101, 'FLOW-BATCH', 'reviewing')");
} else {
    exit(2);
}
