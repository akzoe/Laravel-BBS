<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('MVP_INIT', true);
require __DIR__ . '/platform/includes/platform-core.php';
require __DIR__ . '/migrations/apply.php';
require __DIR__ . '/migrations/fleet.php';
require __DIR__ . '/migrations/recovery.php';

final class RecoveryLockValue extends PDOStatement
{
    public function __construct(private int $value)
    {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }
}

final class RecoveryLockProbe extends PDO
{
    public array $executed = [];

    public function __construct(private int $timeout, private bool $timeoutOnce = false)
    {
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new RecoveryLockValue($this->timeout);
    }

    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;
        if ($this->timeoutOnce && str_starts_with($statement, 'ALTER TABLE')) {
            $error = new PDOException('Lock wait timeout exceeded');
            $error->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
            throw $error;
        }
        return 0;
    }
}

function recovery_expect(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException($name);
    }
}

function recovery_reject(callable $test, string $name): void
{
    try {
        $test();
    } catch (InvalidArgumentException | RuntimeException | JsonException) {
        return;
    }
    throw new RuntimeException($name);
}

recovery_expect(fleet_options(['--apply', '--limit=2', 'a', 'b', 'a']) === ['--apply', ['a', 'b'], 2, null], '按站限批');
recovery_expect(fleet_options(['a']) === ['--apply', ['a'], 1, null], '单站兼容');
recovery_expect(fleet_options(['--status', 'b', 'a', 'b']) === ['--status', ['b', 'a'], PHP_INT_MAX, null], '只读清单按指定顺序去重');
foreach (['--backup', '--restore', '--verify'] as $action) {
    recovery_expect(fleet_options([$action, 'zhongkao', 'pilot-01']) === [$action, ['zhongkao'], 0, 'pilot-01'], '恢复命令保留站名和标签');
    recovery_reject(fn () => fleet_options([$action, 'zhongkao', 'pilot-01', 'sheying']), '一次只处理一个站');
}
foreach ([[], ['--apply', '--limit=0'], ['--status', '--apply'], ['--restore', 'a', '../x'], ['a', 'b']] as $args) {
    recovery_reject(fn () => fleet_options($args), '拒绝无效参数');
}

$columns = [
    'replies' => ['updated_at' => ['datetime', 'NO', 'current_timestamp', null, '']],
    'live_payment_receipts' => [
        'purchase_id' => ['varchar(32)', 'NO', null, 'ascii_bin', ''],
        'order_id' => ['varchar(64)', 'NO', null, 'utf8mb4', ''],
        'receipt_digest' => ['binary(32)', 'NO', null, null, ''],
        'provider' => ['varchar(16)', 'YES', null, 'ascii_bin', ''],
        'trade_id' => ['varchar(64)', 'YES', null, 'ascii_bin', ''],
        'paid_at' => ['datetime', 'YES', null, null, ''],
        'created_at' => ['datetime', 'NO', 'current_timestamp', null, ''],
    ],
];
$keys = ['live_payment_receipts' => [
    'PRIMARY' => '0:purchase_id', 'order_id' => '0:order_id', 'live_payment_browser' => '1:receipt_digest',
]];
$ready = migration_structure($columns, $keys, true, 2);
recovery_expect($ready === ['002_reply_updated_at'], '003 只建了表，尚需加索引');
recovery_reject(fn () => migration_structure($columns, $keys, true, 3), '003 已记账却缺索引');
$keys['live_payment_receipts']['live_payment_trade'] = '0:provider,trade_id';
recovery_expect(in_array('003_live_payment_receipts', migration_structure($columns, $keys, true, 2), true), '003 只补台账');
recovery_reject(fn () => migration_structure($columns, $keys, false, 2), '003 缺外键');
$columns['threads']['external_id'] = ['varchar(128)', 'YES', null, 'utf8mb4', ''];
recovery_reject(fn () => migration_structure($columns, $keys, true, 3), '004 缺唯一索引');
$keys['threads']['threads_external_id_unique'] = '0:external_id';
recovery_expect(in_array('004_thread_external_id', migration_structure($columns, $keys, true, 3), true), '004 只补台账');
$keys['threads']['threads_external_id_unique'] = '1:external_id';
recovery_reject(fn () => migration_structure($columns, $keys, true, 3), '004 索引不唯一');
$keys['threads']['threads_external_id_unique'] = '0:external_id';
recovery_reject(fn () => migration_structure($columns, $keys, true, 9), '009 已记账却缺索引');
$keys['support_tickets']['support_claimed_order'] = '0:claimed_order';
recovery_reject(fn () => migration_structure($columns, $keys, true, 9), '009 索引不应唯一');
$keys['support_tickets']['support_claimed_order'] = '1:order_id';
recovery_reject(fn () => migration_structure($columns, $keys, true, 9), '009 索引列不符');
$keys['support_tickets']['support_claimed_order'] = '1:claimed_order';
recovery_expect(
    in_array('009_support_claimed_order', migration_structure($columns, $keys, true, 8), true),
    '009 完整索引应可补记'
);
recovery_reject(fn () => migration_structure($columns, $keys, true, 10), '010 已记账却缺邀请码读取索引');
foreach (INVITE_CODE_READ_INDEX_SHAPES as $index => $shape) {
    $keys['invite_codes'][$index] = '0:' . substr($shape, 2);
    recovery_reject(fn () => migration_structure($columns, $keys, true, 10), "010 {$index} 不应唯一");
    $keys['invite_codes'][$index] = '1:status';
    recovery_reject(fn () => migration_structure($columns, $keys, true, 10), "010 {$index} 索引列不符");
    unset($keys['invite_codes'][$index]);
}
$keys['invite_codes']['invite_codes_status_created_id'] = '1:status,created_at,id';
$keys['invite_codes']['invite_codes_used_by_status'] = '1:used_by,status';
recovery_reject(fn () => migration_structure($columns, $keys, true, 10), '010 只缺一则不能视为完整');
$keys['invite_codes']['invite_codes_used_at_status'] = '1:used_at,status';
recovery_expect(
    in_array('010_invite_code_read_indexes', migration_structure($columns, $keys, true, 9), true),
    '010 完整索引应可补记'
);
recovery_reject(fn () => migration_structure($columns, $keys, true, 11), '011 缺支付发起状态');
$columns['live_payment_receipts']['dispatch_state'] = ['varchar(8)', 'YES', null, 'ascii_bin', ''];
recovery_reject(fn () => migration_structure($columns, $keys, true, 12), '012 缺领用账号');
$columns['invite_codes']['recipient_user_id'] = ['int(10) unsigned', 'YES', null, null, ''];
recovery_reject(fn () => migration_structure($columns, $keys, true, 11), '012 缺领用索引');
$keys['invite_codes']['invite_recipient_status'] = '1:recipient_user_id,status';
recovery_expect(array_slice(migration_structure($columns, $keys, true, 10), -2) === ['011_payment_dispatch', '012_invite_recipient'], '011/012 补记');
$indexSql = migration_scripts()['009_support_claimed_order'];
$lockProbe = new RecoveryLockProbe(30);
migration_execute($lockProbe, '009_support_claimed_order', $indexSql);
recovery_expect($lockProbe->executed === [
    'SET SESSION lock_wait_timeout = 2',
    $indexSql,
    'SET SESSION lock_wait_timeout = 30',
], '009 在线索引创建未收紧并恢复锁等待');
$shortProbe = new RecoveryLockProbe(1);
migration_execute($shortProbe, '009_support_claimed_order', "ALTER TABLE support_tickets ADD INDEX x (x), ALGORITHM=INPLACE, LOCK=NONE");
recovery_expect($shortProbe->executed[0] === 'SET SESSION lock_wait_timeout = 1'
    && $shortProbe->executed[2] === 'SET SESSION lock_wait_timeout = 1', '009 覆盖了更短的锁等待设置');
$timeoutProbe = new RecoveryLockProbe(30, true);
try {
    migration_execute(
        $timeoutProbe,
        '009_support_claimed_order',
        'ALTER TABLE support_tickets ADD INDEX x (x), ALGORITHM=INPLACE, LOCK=NONE'
    );
    throw new LogicException('009 锁超时未被拒绝');
} catch (RuntimeException $error) {
    recovery_expect(str_contains($error->getMessage(), '等待锁超时'), '009 未识别元数据锁超时');
}
recovery_expect($timeoutProbe->executed[2] === 'SET SESSION lock_wait_timeout = 30',
    '009 超时后未恢复原锁等待');
$inviteReadSql = migration_scripts()['010_invite_code_read_indexes'];
$inviteReadProbe = new RecoveryLockProbe(30);
migration_execute($inviteReadProbe, '010_invite_code_read_indexes', $inviteReadSql);
recovery_expect($inviteReadProbe->executed === [
    'SET SESSION lock_wait_timeout = 2',
    $inviteReadSql,
    'SET SESSION lock_wait_timeout = 30',
], '010 在线索引创建未收紧并恢复锁等待');
$plainProbe = new RecoveryLockProbe(30);
migration_execute($plainProbe, '008_reply_count_verify', 'SELECT 1');
recovery_expect($plainProbe->executed === ['SELECT 1'], '非在线索引迁移不应修改锁等待');

$row = [null, '', "a\0\xff\r\n", '中文', '0', '2.00'];
recovery_expect(recovery_decode(recovery_line($row)) === $row, '二进制和空值往返');
recovery_reject(fn () => recovery_decode('["!!!"]' . "\n"), '备份行损坏');
$key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
$context = '/recovery/a/pilot/users.rows:5';
$sealed = recovery_encrypt(recovery_line($row), $context, $key);
recovery_expect(recovery_decrypt($sealed, $context, $key) === recovery_line($row), '加密备份往返');
foreach (['/recovery/b/pilot/users.rows:5', '/recovery/a/other/users.rows:5', '/recovery/a/pilot/threads.rows:5'] as $other) {
    recovery_reject(fn () => recovery_decrypt($sealed, $other, $key), '备份不能换站、标签或表');
}
recovery_reject(fn () => recovery_decrypt($sealed, $context . '0', $key), '行号不匹配');
recovery_reject(fn () => recovery_decrypt($sealed, $context, random_bytes(32)), '密钥不匹配');
recovery_reject(fn () => recovery_decrypt(substr($sealed, 1), $context, $key), '密文截断');
$scripts = migration_scripts();
$tables = ['schema_migrations', 'users', 'payment_orders', 'local_checkout_receipts', 'invite_codes',
    'site_settings', 'categories', 'threads', 'replies', 'local_platform_order_reviews', 'user_stats',
    'operation_logs', 'moderation_logs', 'count_cache', 'live_payment_receipts'];
$snapshot = ['site' => 'a', 'tables' => array_flip($tables),
    'scripts' => array_map(static fn ($sql) => hash('sha256', $sql), array_slice($scripts, 0, 4, true))];
recovery_expect(recovery_plan($snapshot, 'a')[1] === $tables, '旧库恢复顺序');
recovery_reject(fn () => recovery_plan($snapshot, 'b'), '拒绝错站恢复');
$incomplete = $snapshot;
unset($incomplete['tables']['users']);
recovery_reject(fn () => recovery_plan($incomplete, 'a'), '拒绝缺表恢复');
$extra = $snapshot;
$extra['tables']['unknown'] = [];
recovery_reject(fn () => recovery_plan($extra, 'a'), '拒绝未知表恢复');
$snapshot['scripts']['004_thread_external_id'] = 'changed';
recovery_reject(fn () => recovery_plan($snapshot, 'a'), '拒绝迁移文件漂移');
echo "站点迁移与恢复离线检查通过。\n";
