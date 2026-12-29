<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require_once __DIR__ . '/recovery-storage.php';

function recovery_source(string $slug): array
{
    $fixed = platform_sites()[$slug] ?? null;
    $published = POOL_SITES . "/$slug.json";
    $pending = POOL_WORK . "/pending-$slug.json";
    $live = file_exists($published);
    $building = file_exists($pending);
    if (is_link($published) || is_link($pending) || (int) (bool) $fixed + (int) $live + (int) $building !== 1) {
        throw new RuntimeException('固定、发布和待建记录必须且只能匹配一项。');
    }
    if ($fixed) {
        return [$fixed, ['fixed' => [$fixed->host, $fixed->database, $fixed->user]]];
    }
    $record = pool_record($live ? $published : $pending);
    pool_inventory(true);
    if (!pool_valid_identity($record) || !pool_available_slug($slug) || isset(pool_site_errors()[$slug])) {
        throw new RuntimeException('站点身份不符。');
    }
    $database = 'site' . $record['id'];
    if ($building) {
        pool_check_pending_owner($pending, $record['id']);
    }
    return [pool_admin_entry($database), [$live ? 'published' : 'pending' => $record]];
}

function recovery_line(array $row): string
{
    return json_encode(array_map(static fn ($v) => $v === null ? null : base64_encode((string) $v), $row),
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
}

function recovery_decode(string $line): array
{
    $fields = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
    $row = array_map(static fn ($v) => $v === null ? null : base64_decode($v, true), $fields);
    if (!array_is_list($row) || in_array(false, $row, true) || recovery_line($row) !== $line) {
        throw new RuntimeException('备份行损坏。');
    }
    return $row;
}

function recovery_tables(PDO $db, ?string $output = null): array
{
    $tables = [];
    $keys = $db->query("SELECT table_name, GROUP_CONCAT(column_name ORDER BY seq_in_index)
        FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = 'PRIMARY'
        GROUP BY table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $list = $db->query("SELECT table_name, engine FROM information_schema.tables
        WHERE table_schema = DATABASE() ORDER BY table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($list as $table => $engine) {
        $key = $keys[$table] ?? '';
        if ($engine !== 'InnoDB' || !preg_match('/\A[a-z0-9_]+\z/', $table)
            || !preg_match('/\A[a-z0-9_]+(,[a-z0-9_]+)*\z/', $key)) {
            throw new RuntimeException('只支持有主键的 InnoDB 站点表。');
        }
        $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        preg_match('/ AUTO_INCREMENT=(\d+)/', $ddl, $next);
        $shape = preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl);
        $file = $output === null ? null : fopen("$output/$table.rows", 'xb');
        if ($file === false) {
            throw new RuntimeException('无法创建备份表文件。');
        }
        $order = '`' . str_replace(',', '`,`', $key) . '`';
        $hash = hash_init('sha256');
        $count = 0;
        $db->setAttribute(Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        $rows = $db->query("SELECT * FROM `$table` ORDER BY $order");
        try {
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                $line = recovery_line($row);
                if ($output !== null) {
                    $bytes = recovery_encrypt($line, "$output/$table.rows:$count", recovery_key());
                    $encoded = base64_encode($bytes) . "\n";
                    if (fwrite($file, $encoded) !== strlen($encoded)) {
                        throw new RuntimeException('备份写入失败。');
                    }
                }
                hash_update($hash, $line);
                $count++;
            }
        } finally {
            $rows->closeCursor();
            $db->setAttribute(Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
            if ($file && !fclose($file)) {
                throw new RuntimeException('备份落盘失败。');
            }
        }
        $tables[$table] = ['count' => $count, 'sha256' => hash_final($hash),
            'schema' => hash('sha256', $shape), 'next' => $next[1] ?? null];
    }
    return $tables;
}

function recovery_snapshot(string $slug, ?string $output): array
{
    $lock = fopen(POOL_WORK . '/create.lock', 'c');
    if (!$lock || !flock($lock, LOCK_SH)) {
        throw new RuntimeException('无法锁定建站目录。');
    }
    [$site, $directory] = recovery_source($slug);
    $db = platform_db($site);
    return migration_lock($db, static function () use ($db, $slug, $directory, $output): array {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        try {
            $scripts = migration_scripts();
            $point = gmdate('c');
            $state = migration_inspect($db, $scripts);
            $versions = array_diff_key($scripts, array_flip($state['pending']));
            if (!$versions || $state['record_only']) {
                throw new RuntimeException('没有已完成的迁移或存在待补记结构，请先核对台账。');
            }
            $tables = recovery_tables($db, $output);
            return [
                'site' => $slug, 'utc' => $point, 'directory' => $directory,
                'scripts' => array_map(static fn ($sql) => hash('sha256', $sql), $versions), 'tables' => $tables,
            ];
        } finally {
            $db->rollBack();
        }
    });
}

function recovery_plan(array $snapshot, string $slug): array
{
    $scripts = array_slice(migration_scripts(), 0, count($snapshot['scripts']), true);
    if ($snapshot['site'] !== $slug || !$scripts
        || array_map(static fn ($sql) => hash('sha256', $sql), $scripts) !== $snapshot['scripts']) {
        throw new RuntimeException('备份站点或迁移文件不符。');
    }
    $order = array_merge(['schema_migrations'], array_keys(migration_tables(implode("\n", $scripts))));
    if (array_diff($order, array_keys($snapshot['tables'])) || array_diff(array_keys($snapshot['tables']), $order)) {
        throw new RuntimeException('备份表与版本清单不一致。');
    }
    return [$scripts, $order];
}

function recovery_check_files(array $snapshot, string $path): void
{
    foreach ($snapshot['tables'] as $table => $info) {
        $hash = hash_init('sha256');
        foreach (recovery_rows($path, $table) as $line) {
            hash_update($hash, $line);
        }
        if (hash_final($hash) !== $info['sha256']) {
            throw new RuntimeException("备份表 {$table} 校验失败。");
        }
    }
}

function recovery_import(PDO $db, array $snapshot, string $path, array $scripts, array $order): void
{
    $db->exec(MIGRATION_LEDGER_SQL);
    foreach ($scripts as $version => $sql) {
        $db->exec($sql);
        if ($version === '001_baseline') {
            $db->exec('ALTER EVENT local_cancel_unpaid_orders DISABLE');
        }
    }
    if (isset($scripts['007_forum_consistency'])) {
        $db->exec('DELETE FROM forum_sequences');
    }
    $empty = recovery_tables($db);
    foreach ($order as $table) {
        $info = $snapshot['tables'][$table];
        if ($empty[$table]['schema'] !== $info['schema'] || $empty[$table]['count'] !== 0) {
            throw new RuntimeException("恢复库 {$table} 结构或初始状态不符。");
        }
        if (isset($info['next'])) {
            if (!ctype_digit($info['next'])) {
                throw new RuntimeException('自增序号无效。');
            }
            $db->exec("ALTER TABLE `$table` AUTO_INCREMENT = " . $info['next']);
        }
    }
    $db->beginTransaction();
    try {
        foreach ($order as $table) {
            $insert = null;
            foreach (recovery_rows($path, $table) as $line) {
                $row = recovery_decode($line);
                $values = implode(',', array_fill(0, count($row), '?'));
                $insert ??= $db->prepare("INSERT INTO `$table` VALUES ($values)");
                $insert->execute($row);
            }
        }
        recovery_compare($db, $snapshot);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function recovery_compare(PDO $db, array $snapshot): void
{
    $state = migration_inspect($db, migration_scripts());
    if ($state['version'] !== array_key_last($snapshot['scripts']) || recovery_tables($db) !== $snapshot['tables']) {
        throw new RuntimeException('恢复库表结构、行数、内容、序号或版本与备份不一致。');
    }
}

function recovery_run(string $action, string $slug, string $label): void
{
    $base = RECOVERY_ROOT;
    if (!is_file("$base/.initialized")) {
        throw new RuntimeException('独立备份卷未就绪。');
    }
    recovery_key();
    $lock = fopen("$base/recovery.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('另一备份或恢复正在运行。');
    }
    $path = "$base/$slug/$label";
    $old = POOL_WORK . "/recovery/$slug/$label";
    $legacy = $action !== '--backup' && !file_exists($path) && is_dir($old);
    if ($legacy) {
        $path = $old;
    }
    $report = ['site' => $slug, 'label' => $label, 'encrypted' => !$legacy];
    if ($action === '--backup') {
        if (file_exists($path) || file_exists($old) || !mkdir($path, 0700, true)) {
            throw new RuntimeException('备份标签已存在或目录不可写。');
        }
        $snapshot = recovery_snapshot($slug, $path);
        recovery_plan($snapshot, $slug);
        recovery_check_files($snapshot, $path);
        recovery_store("$path/manifest.json", $snapshot);
        if (recovery_record("$path/manifest.json") !== $snapshot) {
            throw new RuntimeException('备份清单回读失败。');
        }
        recovery_store("$path/complete.json", ['sha256' => hash_file('sha256', "$path/manifest.json")]);
    } else {
        $seal = recovery_record("$path/complete.json");
        if (!is_string($seal['sha256'] ?? null) || hash_file('sha256', "$path/manifest.json") !== $seal['sha256']) {
            throw new RuntimeException('备份不完整或清单已改变。');
        }
        $snapshot = recovery_record("$path/manifest.json");
        [$scripts, $order] = recovery_plan($snapshot, $slug);
        recovery_check_files($snapshot, $path);
        $receipt = "$path/restored.json";
        $suffix = $legacy && ($action === '--restore' || is_file($receipt . '.enc')) ? '.enc' : '';
        $receipt .= $suffix;
        if ($action === '--restore') {
            $database = 'site_restore_' . bin2hex(random_bytes(12));
            $admin = platform_db(pool_admin_entry('pool_control'));
            $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
            fleet_print($report + ['status' => 'restoring', 'database' => $database]);
            $db = platform_db(pool_admin_entry($database));
            recovery_import($db, $snapshot, $path, $scripts, $order);
            $archive = "$path/$database";
            if (!mkdir($archive, 0700)) {
                throw new RuntimeException('无法创建恢复记录目录。');
            }
            recovery_store("$archive/directory.json$suffix", $snapshot['directory']);
            if (recovery_record("$archive/directory.json$suffix") !== $snapshot['directory']) {
                throw new RuntimeException('恢复目录核对失败。');
            }
            recovery_store($receipt, ['database' => $database, 'sha256' => $seal['sha256']]);
        } else {
            $restored = recovery_record($receipt);
            $database = $restored['database'] ?? '';
            if (!preg_match('/\Asite_restore_[a-f0-9]{24}\z/', $database)
                || $restored['sha256'] !== $seal['sha256']
                || recovery_record("$path/$database/directory.json$suffix") !== $snapshot['directory']) {
                throw new RuntimeException('隔离库或恢复目录不匹配。');
            }
            recovery_compare(platform_db(pool_admin_entry($database)), $snapshot);
            $now = recovery_snapshot($slug, null);
            $changed = [];
            foreach (array_unique(array_merge(array_keys($snapshot['tables']), array_keys($now['tables']))) as $table) {
                if (($snapshot['tables'][$table] ?? null) !== ($now['tables'][$table] ?? null)) {
                    $changed[] = $table;
                }
            }
            if ($snapshot['directory'] !== $now['directory']) {
                $changed[] = 'directory';
            }
            if ($changed) {
                fleet_print($report + ['status' => 'source_changed', 'changed' => $changed]);
                throw new RuntimeException('原站已变化，请逐笔核对迟到通知、订单、发码和退款。');
            }
        }
        $report['database'] = $database;
    }
    fleet_print($report + [
        'status' => 'complete', 'utc' => $snapshot['utc'], 'version' => array_key_last($snapshot['scripts']),
        'directory' => array_key_first($snapshot['directory']),
        'counts' => array_map(static fn ($info) => $info['count'], $snapshot['tables']),
    ]);
}
