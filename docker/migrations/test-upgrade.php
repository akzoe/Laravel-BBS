<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== '--isolated') {
    exit(2);
}

define('MVP_INIT', true);
require __DIR__ . '/apply.php';

function expect_migration(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('mysql:host=mysql;dbname=wf_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
expect_migration($db->query('SHOW TABLES')->fetchColumn() === false, 'Requires empty disposable wf_test');
$scripts = migration_scripts();
$db->exec(MIGRATION_LEDGER_SQL);
foreach (array_slice($scripts, 0, 4, true) as $version => $sql) {
    $db->exec($sql);
    if ((int) $version !== 4) {
        $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
    }
}
$db->exec("INSERT INTO users (user_id,username,password) VALUES (7300,'reader','!')");
$db->exec("INSERT INTO categories (slug,name) VALUES ('trial','Trial')");
$db->exec("INSERT INTO threads (category_id,user_id,title,content,reply_count) VALUES (1,1,'sample','content',5)");
$db->exec("INSERT INTO replies (thread_id,user_id,content,status) VALUES (1,1,'first','normal'),(1,1,'second','deleted')");
$db->exec("INSERT INTO invite_codes (code,status) VALUES ('old','unused'),('used','used'),('held','refund_hold')");
$before = migration_inspect($db, $scripts);
expect_migration($before['record_only'] === ['004_thread_external_id'] && $before['unused'] === 1, 'Interrupted DDL was not detected');
expect_migration(apply_schema_migrations($db) === $before['pending'], 'Failed to resume');
expect_migration(apply_schema_migrations($db) === [], 'Unexpected second migration');
$claimedIndex = $db->query("SHOW INDEX FROM support_tickets WHERE Key_name = 'support_claimed_order'")->fetchAll(PDO::FETCH_ASSOC);
expect_migration(array_column($claimedIndex, 'Column_name') === ['claimed_order']
    && (int)$claimedIndex[0]['Non_unique'] === 1, '009 claim-order index');
$inviteIndexes = $db->query("SELECT INDEX_NAME AS Key_name, COLUMN_NAME AS Column_name
    FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'invite_codes'
      AND index_name IN ('invite_codes_status_created_id', 'invite_codes_used_by_status', 'invite_codes_used_at_status')
    ORDER BY index_name, seq_in_index")->fetchAll(PDO::FETCH_ASSOC);
$inviteShapes = [];
foreach ($inviteIndexes as $indexRow) {
    $inviteShapes[$indexRow['Key_name']][] = $indexRow['Column_name'];
}
expect_migration($inviteShapes === [
    'invite_codes_status_created_id' => ['status', 'created_at', 'id'],
    'invite_codes_used_at_status' => ['used_at', 'status'],
    'invite_codes_used_by_status' => ['used_by', 'status'],
], '010 invite read indexes');
$inviteReadMigration = '010_invite_code_read_indexes';
$later = array_slice(array_keys($scripts), 10);
expect_migration($db->query('SELECT recipient_user_id FROM invite_codes WHERE code = \'used\'')->fetchColumn() === null,
    'Legacy invite incorrectly attributed');
$db->exec("DELETE FROM schema_migrations WHERE version >= '009'");
$state = migration_inspect($db, $scripts);
expect_migration($state['record_only'] === ['009_support_claimed_order', $inviteReadMigration, ...$later],
    'Completed indexes were not detected');
expect_migration(apply_schema_migrations($db) === ['009_support_claimed_order', $inviteReadMigration, ...$later],
    'Index ledger recovery');
expect_migration($db->query('SELECT status FROM invite_codes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ['active','used','refund_hold'], 'Code states changed');
expect_migration((int)$db->query('SELECT reply_count FROM threads')->fetchColumn() === 1, 'Public reply count');
expect_migration((int)$db->query("SELECT value FROM forum_sequences WHERE name='user_id'")->fetchColumn() === 7300, 'Old member sequence');
$replyGate = '008_reply_count_verify';
$claimedIndex = '009_support_claimed_order';
$db->exec('UPDATE threads SET reply_count = 9 WHERE id = 1');
$db->exec("DELETE FROM schema_migrations WHERE version >= '008'");
$rejected = false;
try {
    apply_schema_migrations($db);
} catch (RuntimeException $error) {
    $rejected = str_contains($error->getMessage(), $replyGate);
}
expect_migration($rejected, 'Reply count verification accepted drift');
$recorded = $db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
$recorded->execute([$replyGate]);
expect_migration((int)$recorded->fetchColumn() === 0, 'Failed verification was recorded as applied');
$recorded->execute([$claimedIndex]);
expect_migration((int)$recorded->fetchColumn() === 0, 'Failed verification recorded a later migration');
$recorded->execute([$inviteReadMigration]);
expect_migration((int)$recorded->fetchColumn() === 0, 'Failed verification recorded the invite migration');
expect_migration((int)$db->query('SELECT reply_count FROM threads')->fetchColumn() === 9, 'Failed verification modified the drifted count');
$db->exec("UPDATE threads SET reply_count = (SELECT COUNT(*) FROM replies WHERE thread_id = 1 AND status = 'normal') WHERE id = 1");
expect_migration(apply_schema_migrations($db) === [$replyGate, $claimedIndex, $inviteReadMigration, ...$later],
    'Failed to resume reply count verification');
expect_migration((int)$db->query('SELECT reply_count FROM threads')->fetchColumn() === 1, 'Repaired reply count changed');
$db->exec('ALTER TABLE invite_codes DROP INDEX invite_codes_used_at_status');
$db->exec("DELETE FROM schema_migrations WHERE version >= '010'");
$state = migration_inspect($db, $scripts);
expect_migration($state['record_only'] === $later, '010 partial invite indexes should not be record-only');
expect_migration(apply_schema_migrations($db) === [$inviteReadMigration, ...$later], '010 partial resume');
$usedAtIndex = array_column($db->query(
    "SHOW INDEX FROM invite_codes WHERE Key_name = 'invite_codes_used_at_status'"
)->fetchAll(PDO::FETCH_ASSOC), 'Column_name');
expect_migration($usedAtIndex === ['used_at', 'status'], '010 partial resume created wrong index');
echo 'PASS MySQL ', $db->getAttribute(PDO::ATTR_SERVER_VERSION), ' ', $replyGate, '/', $claimedIndex, '/', $inviteReadMigration,
    " interrupted DDL, resume, replay, code states, reply count gate, invite read indexes, member sequence\n";
