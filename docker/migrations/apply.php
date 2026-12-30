<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function migration_files(): array
{
    $files = glob(__DIR__ . '/*.[sS][qQ][lL]') ?: [];
    sort($files, SORT_STRING);
    if ($files === []) {
        throw new RuntimeException('未找到迁移文件。');
    }
    foreach ($files as $index => $file) {
        $version = basename($file, '.sql');
        if (!is_file($file) || !preg_match('/\A([0-9]{3})_[a-z0-9_]{1,28}\z/', $version, $parts)
            || (int) $parts[1] !== $index + 1) {
            throw new RuntimeException('迁移文件编号或名称无效：' . basename($file));
        }
    }
    return $files;
}

function migration_lock(PDO $db, callable $work): mixed
{
    $locked = $db->query("SELECT GET_LOCK(CONCAT('forum-migrate:', SHA1(DATABASE())), 10)")->fetchColumn();
    if ((int) $locked !== 1) {
        throw new RuntimeException('无法锁定目标数据库，请稍后重试。');
    }
    try {
        return $work();
    } finally {
        $db->query("SELECT RELEASE_LOCK(CONCAT('forum-migrate:', SHA1(DATABASE())))");
    }
}

function migration_scripts(): array
{
    $scripts = [];
    foreach (migration_files() as $file) {
        $version = basename($file, '.sql');
        $sql = @file_get_contents($file);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("迁移 {$version} 为空或无法读取。");
        }
        $scripts[$version] = $sql;
    }
    return $scripts;
}

const INVITE_CODE_READ_INDEX_SHAPES = [
    'invite_codes_status_created_id' => '1:status,created_at,id',
    'invite_codes_used_by_status' => '1:used_by,status',
    'invite_codes_used_at_status' => '1:used_at,status',
];

function migration_structure(array $columns, array $indexes, bool $receiptFk, int $applied): array
{
    $ready = [];
    $reply = $columns['replies']['updated_at'] ?? null;
    if ($reply && $reply !== ['datetime', 'NO', 'current_timestamp', null, '']) {
        throw new RuntimeException('002 回复时间列不符。');
    }
    $ready['002_reply_updated_at'] = (bool) $reply;
    $receipt = $columns['live_payment_receipts'] ?? [];
    $keys = $indexes['live_payment_receipts'] ?? [];
    if ($receipt) {
        foreach ([
            'purchase_id' => ['varchar(32)', 'NO', null, 'ascii_bin', ''],
            'order_id' => ['varchar(64)', 'NO', null, 'utf8mb4', ''],
            'receipt_digest' => ['binary(32)', 'NO', null, null, ''],
            'provider' => ['varchar(16)', 'YES', null, 'ascii_bin', ''],
            'trade_id' => ['varchar(64)', 'YES', null, 'ascii_bin', ''],
            'paid_at' => ['datetime', 'YES', null, null, ''],
            'created_at' => ['datetime', 'NO', 'current_timestamp', null, ''],
        ] as $name => $definition) {
            if (($receipt[$name] ?? null) !== $definition) {
                throw new RuntimeException("003 支付凭证列 {$name} 不符。");
            }
        }
        if (!$receiptFk || ($keys['PRIMARY'] ?? null) !== '0:purchase_id'
            || ($keys['order_id'] ?? null) !== '0:order_id'
            || ($keys['live_payment_browser'] ?? null) !== '1:receipt_digest') {
            throw new RuntimeException('003 支付凭证约束不符。');
        }
    }
    $trade = $keys['live_payment_trade'] ?? null;
    if ($trade !== null && $trade !== '0:provider,trade_id') {
        throw new RuntimeException('003 交易唯一索引不符。');
    }
    $ready['003_live_payment_receipts'] = $receipt && $trade !== null;
    $external = $columns['threads']['external_id'] ?? null;
    $unique = $indexes['threads']['threads_external_id_unique'] ?? null;
    if (($external || $unique) && ($external !== ['varchar(128)', 'YES', null, 'utf8mb4', '']
        || $unique !== '0:external_id')) {
        throw new RuntimeException('004 帖子外部编号列或唯一索引不符。');
    }
    $ready['004_thread_external_id'] = (bool) $external;
    $supportClaim = $indexes['support_tickets']['support_claimed_order'] ?? null;
    if ($supportClaim !== null && $supportClaim !== '1:claimed_order') {
        throw new RuntimeException('009 客服工单认领订单索引不符。');
    }
    $ready['009_support_claimed_order'] = $supportClaim !== null;
    $inviteReadReady = true;
    foreach (INVITE_CODE_READ_INDEX_SHAPES as $index => $shape) {
        $actual = $indexes['invite_codes'][$index] ?? null;
        if ($actual !== null && $actual !== $shape) {
            throw new RuntimeException("010 邀请码读取索引 {$index} 不符。");
        }
        $inviteReadReady = $inviteReadReady && $actual !== null;
    }
    $ready['010_invite_code_read_indexes'] = $inviteReadReady;
    $dispatch = $receipt['dispatch_state'] ?? null;
    if ($dispatch && $dispatch !== ['varchar(8)', 'YES', null, 'ascii_bin', '']) {
        throw new RuntimeException('011 支付发起状态列不符。');
    }
    $ready['011_payment_dispatch'] = (bool) $dispatch;
    $recipient = $columns['invite_codes']['recipient_user_id'] ?? null;
    $recipientIndex = $indexes['invite_codes']['invite_recipient_status'] ?? null;
    if (($recipient || $recipientIndex) && (!$recipient || !in_array($recipient[0], ['int unsigned', 'int(10) unsigned'], true)
        || array_slice($recipient, 1) !== ['YES', null, null, ''] || $recipientIndex !== '1:recipient_user_id,status')) {
        throw new RuntimeException('012 邀请码领用账号列或索引不符。');
    }
    $ready['012_invite_recipient'] = (bool) $recipient;
    foreach ($ready as $version => $present) {
        if ($applied >= (int) $version && !$present) {
            throw new RuntimeException("台账已记 {$version}，结构缺失。");
        }
    }
    return array_keys(array_filter($ready));
}

function migration_tables(string $sql): array
{
    preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?`?([a-z0-9_]+)`?\s*\((.*?)^\) ENGINE=/ims', $sql, $matches, PREG_SET_ORDER);
    $tables = [];
    foreach ($matches as [, $table, $body]) {
        preg_match_all('/^\h+`?([a-z][a-z0-9_]*)`?\h+[A-Z]/m', $body, $fields);
        $tables[$table] = $fields[1];
    }
    return $tables;
}

function migration_inspect(PDO $db, array $scripts): array
{
    $columns = $indexes = [];
    $result = $db->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, LOWER(COLUMN_DEFAULT),
        IF(CHARACTER_SET_NAME = 'utf8mb4', CHARACTER_SET_NAME, COLLATION_NAME), EXTRA
        FROM information_schema.columns WHERE table_schema = DATABASE()");
    foreach ($result->fetchAll(PDO::FETCH_NUM) as [$table, $name, $type, $null, $default, $charset, $extra]) {
        $columns[$table][$name] = [
            $type, $null, $default === 'current_timestamp()' ? 'current_timestamp' : $default,
            $charset, $extra === 'DEFAULT_GENERATED' ? '' : $extra,
        ];
    }
    $versions = array_keys($scripts);
    $applied = isset($columns['schema_migrations'])
        ? $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN) : [];
    $n = count($applied);
    if ($applied !== array_slice($versions, 0, $n)) {
        throw new RuntimeException('迁移台账与文件顺序不符，请检查数据库和代码版本。');
    }
    foreach ($scripts as $version => $sql) {
        foreach (migration_tables($sql) as $table => $fields) {
            if (!isset($columns[$table])) {
                if (in_array($version, $applied, true)) {
                    throw new RuntimeException("台账已记 {$version}，缺少 {$table} 表。");
                }
            } elseif (array_diff($fields, array_keys($columns[$table]))) {
                throw new RuntimeException("{$version} 的 {$table} 表缺少必要列。");
            }
        }
    }
    $result = $db->query("SELECT TABLE_NAME, INDEX_NAME, CONCAT(NON_UNIQUE, ':',
        GROUP_CONCAT(IF(SUB_PART IS NULL, COLUMN_NAME, '*') ORDER BY SEQ_IN_INDEX))
        FROM information_schema.statistics WHERE table_schema = DATABASE()
        AND table_name IN ('live_payment_receipts', 'threads', 'support_tickets', 'invite_codes') GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE");
    foreach ($result->fetchAll(PDO::FETCH_NUM) as [$table, $key, $value]) {
        $indexes[$table][$key] = $value;
    }
    $fk = $db->query("SELECT 1 FROM information_schema.key_column_usage WHERE table_schema = DATABASE()
        AND table_name = 'live_payment_receipts' AND column_name = 'order_id'
        AND referenced_table_schema = DATABASE() AND referenced_table_name = 'payment_orders'
        AND referenced_column_name = 'order_id'")->fetchColumn();
    $ready = migration_structure($columns, $indexes, (bool) $fk, $n);
    $pending = array_slice($versions, $n);
    $unused = isset($columns['invite_codes'])
        ? (int) $db->query("SELECT COUNT(*) FROM invite_codes WHERE status = 'unused'")->fetchColumn() : 0;
    if ($n >= 5 && $unused > 0) {
        throw new RuntimeException('005 已记录，仍有 unused 码，请核查旧写入端。');
    }
    return [
        'version' => end($applied) ?: null, 'pending' => $pending,
        'record_only' => array_values(array_intersect($ready, $pending)), 'unused' => $unused,
    ];
}

const MIGRATION_LEDGER_SQL = 'CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

function migration_execute(PDO $db, string $version, string $sql): void
{
    if (!str_contains($sql, 'ALGORITHM=INPLACE')) {
        $db->exec($sql);
        return;
    }

    // LOCK=NONE still needs metadata locks. A waiting ALTER can queue new readers behind it.
    $previous = (int) $db->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
    $db->exec('SET SESSION lock_wait_timeout = ' . min(2, $previous));
    try {
        $db->exec($sql);
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1205) {
            throw new RuntimeException("{$version} 索引等待锁超时，请核对长事务和迁移状态后重试。", 0, $error);
        }
        throw $error;
    } finally {
        $db->exec('SET SESSION lock_wait_timeout = ' . $previous);
    }
}

function apply_schema_migrations(PDO $db): array
{
    return migration_lock($db, static function () use ($db): array {
        $scripts = migration_scripts();
        $state = migration_inspect($db, $scripts);
        if (!$state['pending']) {
            return [];
        }
        $db->exec(MIGRATION_LEDGER_SQL);
        $record = $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
        foreach ($state['pending'] as $version) {
            try {
                if (!in_array($version, $state['record_only'], true)) {
                    migration_execute($db, $version, $scripts[$version]);
                }
                if (in_array((int) $version, [2, 3, 4, 9, 10, 11, 12], true)
                    && !in_array($version, migration_inspect($db, $scripts)['record_only'], true)) {
                    throw new RuntimeException("迁移 {$version} 后结构不符。");
                }
                if ((int) $version === 5 && migration_inspect($db, $scripts)['unused'] !== 0) {
                    throw new RuntimeException('005 旧码仍有残留。');
                }
                $record->execute([$version]);
            } catch (PDOException $error) {
                throw new RuntimeException("迁移 {$version} 失败（SQLSTATE {$error->getCode()}）。", 0, $error);
            }
        }
        migration_inspect($db, $scripts);
        return $state['pending'];
    });
}
