<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
require __DIR__ . '/platform/includes/platform.php';
require __DIR__ . '/site-pool/admin.php';
require __DIR__ . '/seed-launch-posts.php';

function check_launch(bool $passed, string $reason): void
{
    if (!$passed) {
        throw new RuntimeException($reason);
    }
}

$root = dirname(__DIR__);
$work = $root . '/tmp/check-launch-' . bin2hex(random_bytes(8));
check_launch(mkdir($work, 0700, true), '无法建立检查目录。');
try {
    $record = ['id' => str_repeat('a', 24), 'password' => str_repeat('b', 64), 'aes' => str_repeat('c', 64)];
    $fixtures = [
        'good' => $record,
        'broken' => null,
        'scalar' => 'text',
        'incomplete' => ['id' => str_repeat('e', 24)],
        'first' => ['id' => str_repeat('d', 24)] + $record,
        'second' => ['id' => str_repeat('d', 24)] + $record,
        'alias' => ['id' => str_repeat('f', 24)] + $record,
    ];
    foreach ($fixtures as $slug => $value) {
        file_put_contents("$work/$slug.json", $value === null ? '{' : json_encode($value, JSON_THROW_ON_ERROR));
    }
    [$sites, $errors] = pool_scan_sites($work, ['fixed' => pool_admin_entry('site' . str_repeat('f', 24))]);
    check_launch(array_keys($sites) === ['good'], '异常站影响了健康站。');
    check_launch(array_keys($errors) === ['alias', 'broken', 'first', 'incomplete', 'scalar', 'second'], '未按站报告错误。');
    $groups = launch_post_groups($root . '/Docs/100-site-posts.jsonl', '');
    foreach ($groups as $posts) {
        validate_launch_group($posts);
    }
    $new = reset($groups)[0];
    $old = ['title' => '旧标题', 'body' => '旧版正文'] + $new;
    $row = [
        'external_id' => $new['external_id'], 'username' => 'site_editor', 'status' => 'normal',
        'slug' => $new['category']['slug'], 'is_active' => 1, 'title' => $old['title'], 'content' => $old['body'],
    ];
    check_launch(launch_revision_status(false, $old, $new) === 'missing', '修订不应创建缺帖。');
    check_launch(launch_revision_status($row, $old, $new) === 'ready', '旧模板无法修订。');
    foreach (['title' => '人工标题', 'content' => '人工正文', 'status' => 'reviewing', 'username' => 'member',
              'is_active' => 0, 'slug' => 'moved', 'external_id' => 'different'] as $key => $value) {
        check_launch(launch_revision_status([$key => $value] + $row, $old, $new) === 'protected', "修订未保护 {$key}。");
    }
    $current = ['title' => $new['title'], 'content' => $new['body']] + $row;
    check_launch(launch_revision_status($current, $old, $new) === 'unchanged', '重复修订未跳过。');
    $line = json_encode($old, JSON_THROW_ON_ERROR) . "\n";
    file_put_contents("$work/duplicate.jsonl", $line . $line);
    try {
        launch_post_groups("$work/duplicate.jsonl", '');
        throw new LogicException('重复编号未拦截。');
    } catch (RuntimeException $error) {
        check_launch(str_contains($error->getMessage(), 'external_id'), '重复编号报错不明确。');
    }
    echo 'PASS: ' . count($groups) . " 站首发格式、重复编号、清单隔离、同编号修订保护\n";
} finally {
    foreach (glob($work . '/*') as $file) {
        unlink($file);
    }
    rmdir($work);
}
