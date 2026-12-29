<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function fleet_options(array $args): array
{
    $usage = '用法  migrate.php 站 | --status [站...] | --refresh-logins 动态站... | --apply [--limit=N] [站...] | --backup|--restore|--verify 站 标签';
    $action = array_shift($args);
    if (in_array($action, ['--backup', '--restore', '--verify'], true)) {
        if (count($args) !== 2 || !platform_site_slug($args[0]) || !preg_match('/\A[a-zA-Z0-9_-]{1,48}\z/', $args[1])) {
            throw new InvalidArgumentException($usage);
        }
        return [$action, [$args[0]], 0, $args[1]];
    }
    if ($action === '--refresh-logins' && !$args) {
        throw new InvalidArgumentException($usage);
    }
    if (!in_array($action, ['--status', '--apply', '--refresh-logins'], true)) {
        if ($args || !is_string($action) || !platform_site_slug($action)) {
            throw new InvalidArgumentException($usage);
        }
        return ['--apply', [$action], 1, null];
    }
    $limit = PHP_INT_MAX;
    if ($action === '--apply' && preg_match('/\A--limit=([1-9][0-9]{0,5})\z/', $args[0] ?? '', $match)) {
        $limit = (int) $match[1];
        array_shift($args);
    }
    foreach ($args as $name) {
        if (!platform_site_slug($name)) {
            throw new InvalidArgumentException($usage);
        }
    }
    return [$action, array_values(array_unique($args)), $limit, null];
}

function fleet_error(Throwable $error): string
{
    if ($error instanceof PDOException) {
        return "数据库操作失败（SQLSTATE {$error->getCode()}）。";
    }
    return get_class($error) === RuntimeException::class ? $error->getMessage() : '记录格式或操作异常。';
}

function fleet_print(array $report): void
{
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
}

function fleet_run(string $action, array $names, int $limit): int
{
    $apply = $action === '--apply';
    if ($apply || $action === '--refresh-logins') {
        $lock = fopen(POOL_WORK . '/migrate.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('已有迁移批次正在执行。');
        }
    }
    $dynamic = pool_sites();
    $sites = platform_sites($dynamic);
    $errors = pool_site_errors();
    $scripts = migration_scripts();
    $failed = $paused = false;
    foreach ($errors as $name => $message) {
        if (!$names || in_array($name, $names, true)) {
            fleet_print(['site' => $name, 'status' => 'failed', 'error' => $message]);
            $failed = true;
        }
    }
    foreach (glob(POOL_WORK . '/pending-*.json') ?: [] as $path) {
        $name = substr(basename($path), 8, -5);
        if (!$names || in_array($name, $names, true)) {
            if (isset($sites[$name])) {
                $errors[$name] = '同时存在待建和发布记录。';
                fleet_print(['site' => $name, 'status' => 'failed', 'error' => $errors[$name]]);
                $failed = true;
            } elseif (!isset($errors[$name])) {
                fleet_print(['site' => $name, 'status' => 'unpublished']);
                $errors[$name] = '未发布';
                $failed = $failed || (bool) $names;
            }
        }
    }
    foreach ($names ?: array_keys($sites) as $name) {
        if (isset($errors[$name])) {
            continue;
        }
        $marker = POOL_WORK . '/migrate-' . $name . '.json';
        $report = ['site' => $name, 'target' => array_key_last($scripts)];
        try {
            $site = $sites[$name] ?? throw new RuntimeException('指定站点不存在。');
            $db = platform_db($site);
            $state = migration_inspect($db, $scripts);
            $report += $state;
            $interrupted = is_file($marker);
            $report['status'] = $state['pending'] ? 'pending' : 'complete';
            if ($interrupted) {
                $report['status'] = 'interrupted';
                $report['last_attempt'] = pool_record($marker)['started_at'] ?? null;
            }
            if ($apply && !$paused && $limit > 0 && ($state['pending'] || $interrupted)) {
                pool_store($marker, ['started_at' => gmdate('c'), 'version' => $state['version']]);
                $report['applied'] = apply_schema_migrations($db);
                $report = migration_inspect($db, $scripts) + $report;
                if ($report['pending'] || !unlink($marker)) {
                    throw new RuntimeException('迁移结果或进度记录异常。');
                }
                $report['status'] = 'complete';
                $limit--;
            } elseif ($interrupted) {
                $failed = true;
            }
            if ($action === '--refresh-logins') {
                if (!isset($dynamic[$name]) || $report['status'] !== 'complete') {
                    throw new RuntimeException('只可更新完成迁移的已发布动态站。');
                }
                pool_grant_login($db, pool_record(POOL_SITES . '/' . $name . '.json'));
                $report['notice'] = '已调用站点授权过程，请核对注册与售后写入。';
            } elseif (isset($dynamic[$name]) && $report['status'] === 'complete') {
                $report['notice'] = '旧动态站请更新并核对 web 账号授权。';
            }
        } catch (Throwable $error) {
            $report['status'] = 'failed';
            $report['error'] = fleet_error($error);
            $failed = $paused = true;
        }
        fleet_print($report);
    }
    return $failed ? 1 : 0;
}
