<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
const MVP_INIT = true;
require __DIR__ . '/migrations/apply.php';
require __DIR__ . '/migrations/recovery.php';

function schemaProperty(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException("Schema invariant failed: $case");
}

function rejectSnapshot(array $snapshot, string $case): void
{
    try {
        recovery_plan($snapshot, 'pilot');
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException("Accepted inconsistent snapshot: $case");
}

$grants = file_get_contents(__DIR__ . '/site-pool/grants.sql');
preg_match("/^GRANT ([^;]+) ON `site%`\\.\\* TO 'pool_admin'@'%';/mi", $grants, $match);
$allowed = array_map('trim', explode(',', strtoupper($match[1] ?? '')));
$prefix = [];
$tables = ['schema_migrations' => []];
$scripts = migration_scripts();
foreach ($scripts as $version => $sql) {
    preg_match_all("/^\\h*'?(CREATE EVENT|CREATE TABLE|ALTER TABLE|INSERT INTO|UPDATE|DELETE FROM|SELECT)\\b/im", $sql, $commands);
    if (preg_match('/\bFOREIGN KEY\b/i', $sql)) $commands[1][] = 'REFERENCES';
    foreach ($commands[1] as $command) {
        $permission = strtoupper($command) === 'CREATE EVENT' ? 'EVENT' : strtoupper(explode(' ', $command)[0]);
        schemaProperty(in_array($permission, $allowed, true), "$version pool_admin requires $permission");
    }

    $prefix[$version] = $sql;
    preg_match_all('/\bCREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?\s*\(/i', $sql, $created);
    foreach ($created[1] as $table) $tables[$table] = [];
    $snapshot = [
        'site' => 'pilot',
        'scripts' => array_map(static fn ($body) => hash('sha256', $body), $prefix),
        'tables' => array_reverse($tables, true),
    ];
    schemaProperty(recovery_plan($snapshot, 'pilot') === [$prefix, array_keys($tables)], "$version restore order");
    rejectSnapshot(['site' => 'other'] + $snapshot, "$version wrong site");
    rejectSnapshot(['tables' => $tables + ['extra' => []]] + $snapshot, "$version extra table");
    foreach ($tables as $table => $_) {
        $missing = $snapshot;
        unset($missing['tables'][$table]);
        rejectSnapshot($missing, "$version missing $table");
    }
    foreach ($prefix as $step => $_) {
        $drift = $snapshot;
        $drift['scripts'][$step] = hash('sha256', $prefix[$step] . ' ');
        rejectSnapshot($drift, "$version altered $step");
        if ($step !== $version) {
            unset($drift['scripts'][$step]);
            rejectSnapshot($drift, "$version skipped $step");
        }
    }
}

$fields = migration_tables(implode("\n", $scripts));
$fixture = file_get_contents(__DIR__ . '/local-auth.sql');
preg_match_all('/INSERT\s+INTO\s+`?(\w+)`?\s*\(([^)]+)\)/i', $fixture, $writes, PREG_SET_ORDER);
schemaProperty(count($writes) > 0, 'no demo rows found');
foreach ($writes as [, $table, $names]) {
    foreach (explode(',', $names) as $name) {
        schemaProperty(in_array(trim($name, " `\n\t"), $fields[$table] ?? [], true), "fixture $table.$name");
    }
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE invite_codes (code TEXT PRIMARY KEY, status TEXT)');
$insert = $db->prepare('INSERT INTO invite_codes VALUES (?, ?)');
$states = ['unused', 'active', 'used', 'refund_hold', 'refunded', 'disabled'];
for ($mask = 0; $mask < (1 << count($states)); ++$mask) {
    $db->exec('DELETE FROM invite_codes');
    $expected = [];
    foreach ($states as $i => $status) {
        if (!($mask & (1 << $i))) continue;
        $insert->execute(["code-$i", $status]);
        $expected["code-$i"] = $status === 'unused' ? 'active' : $status;
    }
    foreach ([1, 2] as $attempt) {
        $db->exec($scripts['005_invite_status_active']);
        $actual = $db->query('SELECT code, status FROM invite_codes ORDER BY code')->fetchAll(PDO::FETCH_KEY_PAIR);
        schemaProperty($actual === $expected, "invite states $mask, migration pass $attempt");
    }
}

foreach (range(0, 255) as $byte) {
    $row = [null, '', '0', chr($byte), str_repeat(chr($byte), $byte), '中文'];
    schemaProperty(recovery_decode(recovery_line($row)) === $row, "backup byte $byte");
}

echo 'PASS ', count($scripts), ' recovery prefixes, migration grants, fixture fields, invite replay and binary rows', PHP_EOL;
