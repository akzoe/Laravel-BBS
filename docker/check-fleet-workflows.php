<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
require __DIR__ . '/platform/includes/platform.php';
require __DIR__ . '/platform/includes/admin-api/query.php';
require __DIR__ . '/platform/includes/admin-api/orders.php';
require __DIR__ . '/platform/includes/admin-api/threads.php';
require __DIR__ . '/platform/includes/admin-api/audit.php';
require __DIR__ . '/platform/includes/page-helpers.php';
const PLATFORM_ACTOR_USERNAME = '__platform_admin_actor__';
require __DIR__ . '/site-pool/admin.php';
require __DIR__ . '/migrations/fleet.php';
require __DIR__ . '/migrations/recovery.php';
require __DIR__ . '/seed-launch-posts.php';
require dirname(__DIR__) . '/zhongkao/includes/local_checkout.php';

function expect_fleet(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new LogicException($reason);
    }
}

function isolated_fleet(int $size): void
{
    $process = proc_open(['sh', 'docker/test-admin-isolated', '--fleet', (string)$size],
        [STDIN, STDOUT, STDERR], $pipes, dirname(__DIR__));
    expect_fleet(is_resource($process) && proc_close($process) === 0, '站点池演练失败。');
}

function fleet_groups(int $size, array $input): array
{
    $groups = [];
    $sample = array_slice($input, 0, $size, true);
    if (!isset($sample['coffee'])) {
        $sample = array_slice($sample, 0, -2, true) + ['coffee' => $input['coffee']] + array_slice($sample, -1, 1, true);
    }
    foreach ($sample as $name => $posts) {
        $slug = in_array($name, ['zhongkao', 'sheying'], true) ? 'test-' . $name : $name;
        expect_fleet(pool_available_slug($slug) && !isset($groups[$slug]), "$slug 无法建站。");
        if ($slug !== $name) {
            foreach ($posts as $i => $post) {
                $posts[$i]['site'] = $slug;
            }
        }
        validate_launch_group($posts);
        $groups[$slug] = $posts;
    }
    expect_fleet(count($groups) === $size, '站点数量不足。');
    return $groups;
}

function reports(callable $run): array
{
    ob_start();
    try {
        $result = $run();
    } finally {
        $output = ob_get_clean();
    }
    $rows = [];
    foreach (explode("\n", trim($output)) as $line) {
        $rows[] = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    }
    return [$result, $rows];
}

function batch_status(array $names, int $limit, int $expected): array
{
    [$code, $rows] = reports(fn () => fleet_run($limit ? '--apply' : '--status', $names, $limit));
    $bySite = array_column($rows, null, 'site');
    expect_fleet($code === $expected && count($rows) === count($names) && !array_diff($names, array_keys($bySite)),
        '迁移结果异常 ' . json_encode(array_column($rows, 'status', 'site')));
    return $bySite;
}

function publish_fleet(array $groups): void
{
    $names = array_keys($groups);
    $first = $names[0];
    foreach ($groups as $name => $posts) {
        if ($name === $names[9]) {
            try {
                pool_create_site($name, $posts[0]['site_name'], static function (PDO $db) use ($posts): never {
                    import_launch_posts($db, $posts, true);
                    throw new UnderflowException('模拟导入提交后、发布前中断');
                });
            } catch (UnderflowException) {
                $published = pool_sites();
                expect_fleet(count($published) === 9 && !isset($published[$name]), '第 10 站提前发布。');
                [$pending, $record] = recovery_source($name);
                $db = platform_db($pending);
                expect_fleet(isset($record['pending']) && local_checkout_create_order($db, hash('sha256', $name), '2.00') === null,
                    '第 10 站中断时可下单。');
                foreach (array_slice($names, 0, 9) as $ready) {
                    verify_launch_posts(platform_db($published[$ready]), $groups[$ready], true);
                }
                $db = platform_db($published[$first]);
                save_site_settings($db, '保留人工站名', '2.30', '1');
                $conflict = POOL_WORK . '/pending-conflict.json';
                foreach ([pool_record(POOL_SITES . "/$first.json"), $record['pending']] as $other) {
                    pool_store($conflict, $other);
                    try {
                        foreach ([fn () => recovery_source('conflict'),
                                  fn () => pool_create_site('conflict', '冲突站', static fn () => [])] as $attempt) {
                            try {
                                $attempt();
                                throw new LogicException('错误接受了重复数据库编号。');
                            } catch (RuntimeException $error) {
                                expect_fleet(str_contains($error->getMessage(), '共用数据库'), '拒绝原因错误。');
                            }
                        }
                    } finally {
                        unlink($conflict);
                    }
                    expect_fleet(local_checkout_price($db) === '2.30', '续建改变了已发布站的销售设置。');
                }
                echo "PASS 续建与恢复拒绝占用已发布或待建站数据库\n";
                $db->exec("UPDATE threads SET content = '保留人工改稿' WHERE id = 1");
                $db->exec('UPDATE categories SET is_active = 0 WHERE id = 1');
            }
        }
        $result = pool_create_site($name, $posts[0]['site_name'], static fn (PDO $db) => import_launch_posts($db, $posts, true));
        $inserted = $name === $names[9] ? 0 : 100;
        expect_fleet($result === ['inserted' => $inserted, 'skipped' => 100 - $inserted], "$name 发布数量异常。");
    }
    $sites = pool_sites();
    expect_fleet(count($sites) === count($names) && !pool_site_errors(), '发布清单不完整。');
    foreach ($groups as $name => $posts) {
        $db = platform_db($sites[$name]);
        $result = import_launch_posts($db, $posts, false);
        expect_fleet($result === ['inserted' => 0, 'skipped' => 100]
            && (int)$db->query('SELECT COUNT(*) FROM threads')->fetchColumn() === 100, "$name 重跑重复发帖。");
        $settings = read_site_settings($db, $name);
        if ($name === $first) {
            expect_fleet($settings['site_name'] === '保留人工站名' && local_checkout_price($db) === '2.30'
                && $db->query('SELECT content FROM threads WHERE id = 1')->fetchColumn() === '保留人工改稿'
                && (int)$db->query('SELECT is_active FROM categories WHERE id = 1')->fetchColumn() === 0, '重跑覆盖运营修改。');
        } else {
            expect_fleet(!$settings['sales_enabled'] && $settings['site_name'] === $posts[0]['site_name'], "$name 初始设置错误。");
        }
    }
    echo "PASS 第 10 站发布中断、续跑、停售及人工修改保护\n";
}

final class FleetResponse extends Exception
{
    public function __construct(public array $data) {}
}

function platform_api_response(int $status, array $body): never
{
    expect_fleet($status === 200, "订单接口返回 $status");
    throw new FleetResponse($body);
}

function order_page(array $sites, int $page, ?string $site = null): array
{
    $_GET = ['page' => (string)$page, 'per_page' => '100'];
    try {
        if ($site !== null) {
            platform_admin_order_ops('listOrders', platform_db($sites[$site]), $site);
        } else {
            platform_admin_all_orders('listAllOrders', $sites);
        }
    } catch (FleetResponse $response) {
        return $response->data;
    }
    throw new LogicException('缺少订单响应。');
}

function review_fleet(array $sites, string $a, string $b): void
{
    $left = platform_db($sites[$a]);
    $right = platform_db($sites[$b]);
    foreach ([$left, $right] as $db) {
        $db->exec("UPDATE threads SET status = 'reviewing' WHERE id = 1");
        expect_fleet(array_map('intval', array_column(platform_review_queue($db, 'thread', 0), 'id')) === [1], '待审列表不符。');
    }
    $_POST = ['decision' => 'approve', 'version' => platform_review_version($a, 'thread', platform_thread_detail($left, 1))];
    try {
        platform_submit_review($right, $b, 'thread', 1);
        throw new LogicException('异站审核版本被接受。');
    } catch (DomainException) {
        expect_fleet(platform_thread_detail($right, 1)['status'] === 'reviewing', '异站提交改变状态。');
    }
    platform_submit_review($left, $a, 'thread', 1);
    expect_fleet(platform_thread_detail($right, 1)['status'] === 'reviewing', '通过操作串站。');
    $_POST = ['decision' => 'reject', 'reason' => '请补充例子',
        'version' => platform_review_version($b, 'thread', platform_thread_detail($right, 1))];
    platform_submit_review($right, $b, 'thread', 1);
    expect_fleet(platform_thread_detail($left, 1)['status'] === 'normal'
        && platform_thread_detail($right, 1)['status'] === 'rejected'
        && $right->query('SELECT reason FROM moderation_logs WHERE content_id = 1')->fetchColumn() === '请补充例子', '同编号审核结果错误。');
    echo "PASS 坏站存在时，健康站同编号稿件独立审核\n";
}

function upgrade_fleet(array $names): void
{
    $sites = pool_sites();
    [$broken, $healthy, $next] = $names;
    $target = array_key_last(migration_scripts());
    foreach ([$healthy, $next] as $name) {
        $db = platform_db($sites[$name]);
        $db->prepare('DELETE FROM schema_migrations WHERE version = ?')->execute([$target]);
    }
    pool_store(POOL_WORK . "/migrate-$healthy.json", ['started_at' => gmdate('c')]);
    $file = POOL_SITES . "/$broken.json";
    $original = pool_record($file);
    try {
        pool_store($file, []);
        $before = batch_status($names, 0, 1);
        expect_fleet($before[$broken]['status'] === 'failed' && $before[$healthy]['status'] === 'interrupted'
            && $before[$next]['status'] === 'pending', '未区分坏站、中断和待升级站。');
        $after = batch_status($names, 1, 1);
        expect_fleet($after[$healthy]['applied'] === [$target] && $after[$next]['status'] === 'pending', '坏站影响健康站或超出限批。');
        $available = pool_sites();
        review_fleet($available, $healthy, $next);
        $partial = order_page($available, 1);
        expect_fleet($partial['partial'] && array_keys($partial['site_errors']) === [$broken]
            && $partial['total'] === 100 * (count($names) - 1), '缺站汇总错误。');
    } finally {
        pool_store($file, $original);
    }
    $resumed = batch_status($names, 1, 0);
    expect_fleet($resumed[$next]['applied'] === [$target] && !isset($resumed[$healthy]['applied']), '续跑未跳过已升级站。');
    foreach (batch_status($names, 0, 0) as $name => $row) {
        expect_fleet($row['status'] === 'complete' && $row['version'] === $target && !$row['pending'], "$name 版本不一致。");
    }
    echo "PASS 坏站隔离、部分汇总、限批升级和续跑 $target\n";
}

function recover_fleet(string $name, PDO $db, string $order): void
{
    $db->prepare('UPDATE payment_orders SET created_at = UTC_TIMESTAMP() - INTERVAL 6 MINUTE WHERE order_id = ?')->execute([$order]);
    $time = $db->query('SELECT created_at + INTERVAL 4 MINUTE FROM payment_orders ORDER BY id DESC LIMIT 1')->fetchColumn();
    $run = static fn ($action) => recovery_run($action, $name, 'pilot');
    foreach (['--backup', '--restore', '--verify'] as $action) {
        [, $rows] = reports(fn () => $run($action));
        $last = end($rows);
        if ($action === '--backup') {
            $base = RECOVERY_ROOT . "/$name/pilot";
            expect_fleet($last['encrypted'] && !is_dir(POOL_WORK . "/recovery/$name/pilot"), '备份未分卷。');
            $manifest = file_get_contents("$base/manifest.json");
            expect_fleet(!str_contains($manifest, '"directory"') && !str_contains($manifest, '"tables"'), '清单含明文。');
            $file = "$base/users.rows";
            $original = file_get_contents($file);
            $corrupt = $original;
            $corrupt[0] = $original[0] === 'a' ? 'b' : 'a';
            file_put_contents($file, $corrupt);
            try {
                $run('--restore');
                throw new LogicException('损坏的备份被接受。');
            } catch (RuntimeException $e) {
                expect_fleet(str_contains($e->getMessage(), '备份认证失败'), '未在恢复前发现密文损坏。');
            } finally {
                file_put_contents($file, $original);
            }
            echo "PASS 独立卷加密备份、损坏拒绝恢复\n";
        }
        expect_fleet($last['status'] === 'complete' && $last['counts']['payment_orders'] === 101
            && $last['counts']['threads'] === 100 && $last['counts']['users'] === 1 && $last['counts']['invite_codes'] === 1,
            "$action 站点数据不完整。");
    }
    $copy = platform_db(pool_admin_entry($last['database']));
    for ($i = 0; $i < 2; $i++) {
        expect_fleet(local_checkout_record_result($db, $order, 'paid', $time) === 'paid', '迟到通知处理失败。');
    }
    [$failed, $rows] = reports(static function () use ($run): bool {
        try {
            $run('--verify');
        } catch (RuntimeException) {
            return true;
        }
        return false;
    });
    $changed = $rows[0];
    expect_fleet($failed && $changed['status'] === 'source_changed'
        && $changed['changed'] === ['invite_codes', 'payment_orders'], '未报告准确的迟到通知差异。');
    foreach ([[$db, 1], [$copy, 0]] as [$connection, $count]) {
        $codes = $connection->prepare('SELECT COUNT(*) FROM invite_codes WHERE order_id = ?');
        $codes->execute([$order]);
        expect_fleet((int)$codes->fetchColumn() === $count, '重复发码或恢复库被修改。');
    }
    echo "PASS 单站备份、恢复、迟到通知、重复通知及原站差异\n";
}

function fleet_workflows(array $groups): void
{
    expect_fleet(scandir(POOL_WORK) === ['.', '..'] && scandir(POOL_SITES) === ['.', '..'], '仅允许一次性空站点池。');
    publish_fleet($groups);
    $names = array_keys($groups);
    $sites = pool_sites();
    $expected = [];
    $values = implode(',', array_fill(0, 100, "(?, 'fixture', 'browser', 2.30, ?, UTC_TIMESTAMP())"));
    $orders = [];
    foreach (range(1, 100) as $i) {
        $orders[] = "test-$i";
        $orders[] = $i === 1 ? 'refunded' : 'paid';
    }
    foreach ($sites as $name => $site) {
        $db = platform_db($site);
        $db->beginTransaction();
        $insert = $db->prepare("INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, paid_at)
            VALUES $values");
        $insert->execute($orders);
        expect_fleet($insert->rowCount() === 100, "$name 测试订单数量错误。");
        $db->commit();
        if ($name === $names[0]) {
            $db->exec("INSERT INTO invite_codes (code, order_id, amount, status) VALUES ('TEST', 'test-2', 2.30, 'active')");
            $order = local_checkout_create_order($db, hash('sha256', $name), '2.30');
            expect_fleet(is_string($order), '启售后无法下单。');
            expect_fleet(local_checkout_record_result($db, $order, 'unknown', null) === 'unknown', '待核对订单未保留。');
            $expected[] = [$name, $order];
        }
        foreach (range(100, 1) as $i) {
            $expected[] = [$name, "test-$i"];
        }
    }
    upgrade_fleet($names);
    $pool = null;
    $connection = null;
    foreach ($sites as $name => $site) {
        $db = platform_summary_db($site, $pool);
        $connection ??= $db;
        expect_fleet($connection === $db && $db->query('SELECT DATABASE()')->fetchColumn() === $site->database,
            "$name 汇总连接未复用或读取了其他站点。");
    }
    unset($db, $pool, $connection);
    $partial = order_page([
        'before' => $sites[$names[0]],
        'missing' => pool_admin_entry('site' . str_repeat('0', 24)),
        'next' => $sites[$names[1]],
    ], 1);
    expect_fleet(array_keys($partial['site_errors']) === ['missing'] && $partial['total'] === 201
        && array_keys($partial['summaries']) === ['before', 'next'], '切库失败后沿用上站数据或遗漏下站。');
    echo "PASS 汇总复用连接、逐站选库、缺库隔离\n";
    $first = order_page($sites, 1, $names[0]);
    $last = order_page($sites, 2, $names[0]);
    $ids = array_column(array_merge($first['orders'], $last['orders']), 'order_id');
    expect_fleet($first['total'] === 101 && $last['pages'] === 2 && count($last['orders']) === 1
        && $ids === [$order, ...array_map(static fn ($i) => "test-$i", range(100, 1))], '单站 101 笔订单跨页错误。');
    $actual = [];
    $pages = count($sites) + 1;
    for ($page = 1; $page <= $pages; $page++) {
        $result = order_page($sites, $page);
        expect_fleet(!$result['partial'] && $result['pages'] === $pages && $result['total'] === count($expected), "第 $page 页汇总错误，共 " . $result['total'] . ' 笔，缺站 ' . implode(',', array_keys($result['site_errors'])));
        foreach ($result['orders'] as $row) {
            $actual[] = [$row['site'], $row['order_id']];
        }
    }
    expect_fleet($actual === $expected && array_keys($result['summaries']) === array_keys($sites), '订单跨页遗漏、重复或串站。');
    foreach ($result['summaries'] as $name => $summary) {
        expect_fleet($summary['received'] === '230.00' && $summary['refunded'] === '2.30' && $summary['net'] === '227.70', "$name 金额错误。");
    }
    echo 'PASS ' . count($actual) . " 笔跨站订单分页及收款、退款、净额\n";
    recover_fleet($names[0], platform_db($sites[$names[0]]), $order);
}

if ($argc === 1 || ($argc === 2 && $argv[1] === '--offline')) {
    $input = launch_post_groups(dirname(__DIR__) . '/Docs/100-site-posts.jsonl', '');
    foreach ([10, 100] as $size) {
        $groups = fleet_groups($size, $input);
        echo "离线就绪 $size 站，第 10 站 " . array_keys($groups)[9] . "。未连接数据库。\n";
        unset($groups);
    }
    echo "隔离演练用 php docker/check-fleet-workflows.php --isolated 10，成功后另跑 --isolated 100。\n";
} elseif ($argc === 3 && in_array($argv[2], ['10', '100'], true) && $argv[1] === '--isolated') {
    isolated_fleet((int)$argv[2]);
} elseif ($argc === 3 && in_array($argv[2], ['10', '100'], true) && $argv[1] === '--worker'
    && __FILE__ === '/suite/docker/check-fleet-workflows.php'
    && preg_match('/^forum-fleet-[a-f0-9]{16}$/D', (string)getenv('FORUM_FLEET_PROJECT'))) {
    $input = launch_post_groups(dirname(__DIR__) . '/Docs/100-site-posts.jsonl', '');
    $groups = fleet_groups((int)$argv[2], $input);
    unset($input);
    fleet_workflows($groups);
} else {
    fwrite(STDERR, "用法 php docker/check-fleet-workflows.php [--offline | --isolated 10 | --isolated 100]\n");
    exit(2);
}
