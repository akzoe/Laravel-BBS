<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const ADMIN_INIT = true;
const THREAD_TITLE_MAX_LENGTH = 200;
const POSTS_PER_PAGE = 20;
const SUBDIR = '/trial';
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/includes/forum-urls.php';
require __DIR__ . '/../zhongkao/includes/content_forum.php';
require __DIR__ . '/../zhongkao/admin/includes/moderation.php';

final class ForumDatabase extends PDO
{
    public int $statements = 0;

    private function sqliteSql(string $query): string
    {
        ++$this->statements;
        // SQLite aggregate expressions have no integer affinity for PDO's string-bound review ID.
        $query = str_replace("AND action = 'rejected') = ?", "AND action = 'rejected') = CAST(? AS INTEGER)", $query);
        return str_replace([' FOR UPDATE', 'ON DUPLICATE KEY UPDATE', 'DATE_SUB(NOW(), INTERVAL 14 DAY)', 'NOW()', 'LEFT(t.content, 200)'],
            ['', 'ON CONFLICT(user_id) DO UPDATE SET', "datetime('now', '-14 days')", 'CURRENT_TIMESTAMP', 'substr(t.content, 1, 200)'], $query);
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

function getDatabase(): PDO { return $GLOBALS['db']; }
function getCurrentUser(): array { return $GLOBALS['actor']; }
function isLoggedIn(): bool { return true; }
function verifyCSRFToken(string $token): bool { return $token === 'fixture'; }
function validateCSRFToken(): bool { return verifyCSRFToken($_POST['csrf_token']); }
function getCSRFTokenField(): string { return '<input name="csrf_token" value="fixture">'; }
function writeLog(...$args): void {}
function logAdminAction(...$args): void {}
function redirect(string $url): never { throw new RuntimeException($url, 302); }
function checkState(bool $ok, string $case): void
{
    if (!$ok || getDatabase()->inTransaction()) throw new RuntimeException($case);
}

$db = new ForumDatabase('sqlite::memory:');
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username, user_id, status, role, avatar_url);
    INSERT INTO users VALUES (1,'author',1,'active','user',NULL),(2,'reader',2,'active','user',NULL);
    CREATE TABLE categories(id INTEGER PRIMARY KEY, name, slug, is_active, thread_count DEFAULT 0, sort_order,
        description, seo_title, seo_description);
    INSERT INTO categories(id,is_active) VALUES(1,1),(2,0),(4,1);
    CREATE TABLE threads(id INTEGER PRIMARY KEY, title, content, hidden_content, user_id INTEGER, category_id INTEGER,
        status, is_anonymous, tags, view_count DEFAULT 0, reply_count DEFAULT 0, updated_at, created_at, is_sticky, is_essence,
        is_locked DEFAULT 0);
    CREATE TABLE user_stats(user_id INTEGER PRIMARY KEY, thread_count, reply_count, total_views, total_likes, updated_at);
    CREATE TABLE replies(id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, status DEFAULT 'normal', content, client_ip, created_at, updated_at);
    CREATE TABLE moderation_logs(id INTEGER PRIMARY KEY, content_type, content_id INTEGER, user_id, action, reason, old_status, new_status);
    CREATE TABLE operation_logs(user_id, username, action, target_type, target_id, details, ip_address, user_agent)");

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/trial/post.html';
$_GET = [];
$actor = ['id' => 1, 'role' => 'user'];
foreach ([null, '', '0', '2', '3', '1', '4'] as $category) {
    foreach ([9, 10, 11] as $length) {
        $_POST = ['submit_thread' => '1', 'title' => 'title', 'content' => str_repeat('字', $length), 'csrf_token' => 'fixture'];
        if ($category !== null) $_POST['category_id'] = $category;
        $accepted = in_array($category, ['1','4'], true) && $length >= 10;
        $before = $db->query('SELECT COUNT(*) FROM threads')->fetchColumn();
        $sent = false;
        try {
            require __DIR__ . '/../zhongkao/includes/post-controller.php';
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 302) throw $e;
            $sent = true;
        }
        $after = $db->query('SELECT COUNT(*) FROM threads')->fetchColumn();
        checkState($sent === $accepted && $after === $before + (int)$accepted, "post category=$category length=$length");
    }
}
checkState($db->query("SELECT COUNT(*) FROM threads WHERE status='reviewing' AND hidden_content IS NULL")->fetchColumn() === 4
    && $db->query('SELECT thread_count FROM categories ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [2,0,2], 'post metadata');

$actor = ['id' => 3, 'role' => 'admin', 'username' => 'admin'];
$states = ['normal', 'reviewing', 'deleted', 'rejected'];
foreach (['thread', 'reply'] as $type) {
    $table = $type === 'thread' ? 'threads' : 'replies';
    if ($type === 'reply') {
        $db->exec("UPDATE threads SET status='normal';
            INSERT INTO replies(id,thread_id,user_id) VALUES (1,1,2),(2,2,2),(3,1,2),(4,2,2)");
    }
    foreach ($states as $a) foreach ($states as $b) {
        $model = [1 => $a, 2 => $b, 3 => 'rejected', 4 => 'reviewing'];
        foreach ($model as $id => $state) $db->prepare("UPDATE $table SET status=? WHERE id=?")->execute([$state,$id]);
        foreach ([1,2] as $id) recountThreadReplies($db, $id);
        $db->exec('DELETE FROM moderation_logs');
        $approved = [];
        foreach ([[2,1,2,99], [1,2], [4,3,1,4]] as $ids) {
            $before = count($approved);
            foreach ($ids as $id) {
                if (($model[$id] ?? null) === 'reviewing') {
                    $model[$id] = 'normal';
                    $approved[] = $id;
                }
            }
            [,,$data] = adminChangeContentStatus($db, $type, 'batch_approve_' . $table, 3, ['ids' => $ids]);
            $case = "$table $a $b " . implode(',', $ids);
            checkState($data['count'] === count($approved) - $before && $data['requested'] === count(array_unique($ids)), "counts $case");
            checkState($db->query("SELECT id,status FROM $table ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR) === $model, "status $case");
            sort($approved);
            checkState($db->query('SELECT content_id FROM moderation_logs ORDER BY content_id')->fetchAll(PDO::FETCH_COLUMN) === $approved, "audit $case");
            if ($type === 'reply') foreach ([1,2] as $tid) {
                $count = (int)($model[$tid] === 'normal') + (int)($model[$tid+2] === 'normal');
                checkState($db->query("SELECT reply_count FROM threads WHERE id=$tid")->fetchColumn() === $count
                    && hasUserReplied(2, $tid) === ($count > 0) && !hasUserReplied(1, $tid), "unlock $case thread=$tid");
            }
        }
    }
}

$modDb = new ForumDatabase('sqlite::memory:');
$modDb->exec("CREATE TABLE threads(id INTEGER PRIMARY KEY, status, reply_count DEFAULT 0, updated_at);
    CREATE TABLE replies(id INTEGER PRIMARY KEY, thread_id INTEGER, status);
    CREATE TABLE moderation_logs(id INTEGER PRIMARY KEY, content_type, content_id INTEGER, user_id,
        action, reason, old_status, new_status, created_at DEFAULT CURRENT_TIMESTAMP);
    INSERT INTO threads(id,status,reply_count,updated_at) VALUES
        (1,'normal',1,'2026-01-01'),(2,'normal',1,'2026-01-01'),(3,'normal',1,'2026-01-01');
    INSERT INTO replies VALUES
        (1,1,'normal'),(2,1,'reviewing'),(3,1,'rejected'),(4,1,'reviewing'),
        (5,2,'reviewing'),(6,2,'deleted'),(7,2,'normal'),
        (8,3,'reviewing'),(9,3,'deleted'),(10,3,'normal')");
$assertReplyCounts = static function (array $expected = []) use ($modDb): void {
    $actual = [];
    foreach ($modDb->query('SELECT id, reply_count FROM threads ORDER BY id') as $thread) {
        $count = (int)$modDb->query(
            "SELECT COUNT(*) FROM replies WHERE thread_id = {$thread['id']} AND status = 'normal'"
        )->fetchColumn();
        checkState((int)$thread['reply_count'] === $count, "stored reply count thread={$thread['id']}");
        $actual[] = (int)$thread['reply_count'];
    }
    if ($expected) checkState($actual === $expected, 'expected reply counts');
};
adminChangeContentStatus($modDb, 'reply', 'approve_reply', 7, ['id' => 2]);
$assertReplyCounts([2, 1, 1]);
adminChangeContentStatus($modDb, 'reply', 'reject_reply', 7, ['id' => 4, 'reason' => '请补充出处']);
$assertReplyCounts([2, 1, 1]);
adminChangeContentStatus($modDb, 'reply', 'delete_reply', 7, ['id' => 1]);
adminChangeContentStatus($modDb, 'reply', 'delete_reply', 7, ['id' => 3]);
$assertReplyCounts([1, 1, 1]);
[, , $data] = adminChangeContentStatus(
    $modDb, 'reply', 'batch_approve_replies', 7, ['ids' => [2, 4, 5, 8, 6, 99, 5, 8]]
);
checkState($data === ['count' => 2, 'requested' => 6], 'mixed batch approval count');
$assertReplyCounts([1, 2, 2]);
[, , $data] = adminChangeContentStatus(
    $modDb, 'reply', 'batch_delete_replies', 7, ['ids' => [7, 5, 8, 10, 6, 9, 7, 99]]
);
checkState($data === ['count' => 4, 'requested' => 7], 'mixed batch delete count');
$assertReplyCounts([1, 0, 0]);
adminChangeContentStatus($modDb, 'thread', 'delete_thread', 7, ['id' => 2]);
checkState($modDb->query('SELECT COUNT(*) FROM replies WHERE thread_id = 2')->fetchColumn() === 3,
    'thread delete must leave replies untouched');
adminChangeContentStatus($modDb, 'thread', 'restore_thread', 7, ['id' => 2]);
$assertReplyCounts([1, 0, 0]);
checkState(adminEmptyTrash($modDb, 'reply') === 8, 'reject empty trash count');
$assertReplyCounts([1, 0, 0]);
$modDb->exec("INSERT INTO replies VALUES (11,1,'reviewing');
    CREATE TRIGGER fail_reply_delta BEFORE UPDATE OF reply_count ON threads WHEN NEW.id = 1
    BEGIN SELECT RAISE(ABORT, 'injected site delta failure'); END");
$deltaFailed = false;
try {
    adminChangeContentStatus($modDb, 'reply', 'approve_reply', 7, ['id' => 11]);
} catch (PDOException $error) {
    $deltaFailed = str_contains($error->getMessage(), 'injected site delta failure');
}
$modDb->exec('DROP TRIGGER fail_reply_delta');
checkState($deltaFailed && !$modDb->inTransaction()
    && $modDb->query('SELECT status FROM replies WHERE id = 11')->fetchColumn() === 'reviewing'
    && (int)$modDb->query('SELECT COUNT(*) FROM moderation_logs WHERE content_id = 11')->fetchColumn() === 0,
    'site delta failure rollback');
$assertReplyCounts([1, 0, 0]);
adminChangeContentStatus($modDb, 'reply', 'approve_reply', 7, ['id' => 11]);
$assertReplyCounts([2, 0, 0]);
$modDb->exec("INSERT INTO threads(id,status,reply_count,updated_at) VALUES (20,'deleted',1,'2026-01-01');
    INSERT INTO replies VALUES (20,20,'normal')");
checkState(adminEmptyTrash($modDb, 'thread') === 1
    && (int)$modDb->query('SELECT COUNT(*) FROM threads WHERE id = 20')->fetchColumn() === 0
    && (int)$modDb->query('SELECT COUNT(*) FROM replies WHERE thread_id = 20')->fetchColumn() === 0,
    'empty thread trash deletes replies then thread');
$assertReplyCounts([2, 0, 0]);

function mutateReply(int $tid, int $rid, string $action): bool
{
    $_GET = ['id' => $tid];
    $_POST = ['reply_id' => $rid, 'admin_action' => $action, 'content' => 'changed', 'csrf_token' => 'fixture'];
    require __DIR__ . '/../zhongkao/includes/thread-controller.php';
    return $reply_success !== '';
}

foreach ([1,2] as $tid) foreach ([1,2,3,4] as $rid) foreach (['edit_reply','delete_reply'] as $action) {
    $db->exec("UPDATE replies SET status='normal',content='original'; UPDATE threads SET reply_count=2");
    $owned = $tid === ($rid % 2 ? 1 : 2);
    $case = "$action thread=$tid reply=$rid";
    checkState(mutateReply($tid, $rid, $action) === $owned, $case);
    $deleted = $owned && $action === 'delete_reply';
    $changed = $owned && !$deleted;
    foreach ($db->query('SELECT * FROM replies') as $row) {
        $target = $rid === $row['id'];
        checkState($row['status'] === ($target && $deleted ? 'deleted' : 'normal')
            && $row['content'] === ($target && $changed ? 'changed' : 'original'), "scope $case");
    }
    checkState($db->query("SELECT reply_count FROM threads WHERE id=$tid")->fetchColumn() === 2 - (int)$deleted, "recount $case");
}
$db->exec("UPDATE threads SET status='normal', reply_count=1 WHERE id=2;
    UPDATE replies SET status='normal' WHERE id=2;
    UPDATE replies SET status='deleted' WHERE id=4;
    INSERT INTO replies(thread_id,user_id,status) VALUES (2,1,'reviewing'),(2,1,'rejected')");
$replyStates = $db->query('SELECT id,status FROM replies WHERE thread_id=2 ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$threadDeleted = false;
try {
    $_GET = ['id' => 2];
    $_POST = ['admin_action' => 'delete_thread', 'csrf_token' => 'fixture'];
    require __DIR__ . '/../zhongkao/includes/thread-controller.php';
} catch (RuntimeException $redirected) {
    $threadDeleted = $redirected->getCode() === 302;
}
checkState($threadDeleted, 'detail page redirects after soft delete');
foreach (['deleted', 'normal'] as $expectedStatus) {
    if ($expectedStatus === 'normal') adminChangeContentStatus($db, 'thread', 'restore_thread', 3, ['id' => 2]);
    checkState($db->query('SELECT status, reply_count FROM threads WHERE id=2')->fetch(PDO::FETCH_NUM) === [$expectedStatus, 1]
        && $db->query('SELECT id,status FROM replies WHERE thread_id=2 ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === $replyStates,
        "detail delete and restore preserve all reply states and count: $expectedStatus");
}

$actor = ['id' => 1, 'username' => 'author', 'role' => 'user', 'avatar_url' => null];
$_GET = ['id' => 2];
$beforeReplies = $db->query('SELECT * FROM replies ORDER BY id')->fetchAll();
foreach ([['fixture', '<b> </b>'], ['expired', '0'], ['expired', "草稿 & \n</textarea><script>alert(1)</script>"], ['fixture', []]] as [$token, $draftText]) {
    $_POST = ['reply' => '1', 'csrf_token' => $token, 'content' => $draftText];
    require __DIR__ . '/../zhongkao/includes/thread-controller.php';
    ob_start();
    require __DIR__ . '/../zhongkao/includes/viewthread-fastpost.php';
    $form = ob_get_clean();
    checkState($reply_error !== '' && str_contains($form, 'required>' . safeOutput(is_string($draftText) ? $draftText : '') . '</textarea>')
        && substr_count($form, '</textarea>') === 1 && str_contains($form, 'name="csrf_token" value="fixture"'),
        'failed replies keep only an escaped string draft and allow retry');
}
$db->exec('UPDATE threads SET is_locked=1 WHERE id=2');
$_POST = ['reply' => '1', 'csrf_token' => 'fixture', 'content' => '草稿</textarea>'];
require __DIR__ . '/../zhongkao/includes/thread-controller.php';
ob_start();
require __DIR__ . '/../zhongkao/includes/viewthread-fastpost.php';
$lockedForm = ob_get_clean();
checkState($reply_error !== '' && !str_contains($lockedForm, '<form') && str_contains($lockedForm, 'readonly')
    && str_contains($lockedForm, safeOutput($_POST['content'])), 'locked thread keeps a copyable escaped draft');
$db->exec('UPDATE threads SET is_locked=0 WHERE id=2');
foreach (['', " \t", '<b></b>', '<i> </i>', "\u{3000}"] as $emptyReply) {
    checkState(!addReply(2, 1, $emptyReply)['success'], 'reject empty reply at shared write boundary');
}
$actor = ['id' => 3, 'role' => 'admin', 'username' => 'admin'];
$_POST = ['admin_action' => 'edit_reply', 'reply_id' => 2, 'csrf_token' => 'fixture', 'content' => '<b></b>'];
require __DIR__ . '/../zhongkao/includes/thread-controller.php';
checkState($reply_error !== '' && !$reply_success && !hasUserReplied(1, 2)
    && $db->query('SELECT * FROM replies ORDER BY id')->fetchAll() === $beforeReplies
    && $db->query('SELECT reply_count FROM threads WHERE id=2')->fetchColumn() === 1,
    'empty reply creation and edit do not write, increment or unlock');
$actor = ['id' => 1, 'username' => 'author', 'role' => 'user', 'avatar_url' => null];
$_POST = ['reply' => '1', 'csrf_token' => 'fixture', 'content' => '0'];
$sent = false;
try {
    require __DIR__ . '/../zhongkao/includes/thread-controller.php';
} catch (RuntimeException $e) {
    if ($e->getCode() !== 302) throw $e;
    $sent = true;
}
checkState($sent && hasUserReplied(1, 2) && $db->query('SELECT reply_count FROM threads WHERE id=2')->fetchColumn() === 2
    && $db->query("SELECT content FROM replies WHERE user_id=1 AND thread_id=2 AND status='normal'")->fetchAll(PDO::FETCH_COLUMN) === ['0'],
    'retrying with a fresh token stores a zero reply exactly once');
$db->exec("UPDATE threads SET hidden_content='0' WHERE id=2");
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['id' => 2, 'reply' => 'success'];
$_POST = [];
require __DIR__ . '/../zhongkao/includes/thread-controller.php';
checkState(str_contains($reply_success, '隐藏内容'), 'zero hidden content gets an unlock notice');
$_SERVER['REQUEST_METHOD'] = 'POST';
$actor = ['id' => 3, 'role' => 'admin', 'username' => 'admin'];

$db->exec("UPDATE threads SET status='normal', is_locked=0 WHERE id=1;
    UPDATE replies SET status='normal' WHERE thread_id=1");
recountThreadReplies($db, 1);
$countBefore = (int)$db->query("SELECT COUNT(*) FROM replies WHERE thread_id=1 AND status='normal'")->fetchColumn();
$reply = addReply(1, 2, 'SQLite atomic counter reply');
$storedAfter = (int)$db->query('SELECT reply_count FROM threads WHERE id=1')->fetchColumn();
$countAfter = (int)$db->query("SELECT COUNT(*) FROM replies WHERE thread_id=1 AND status='normal'")->fetchColumn();
checkState($reply['success'] && $storedAfter === $countBefore + 1 && $countAfter === $countBefore + 1,
    'reply insertion should increment the stored counter once');
foreach ($states as $state) foreach ([null, ['id' => 1, 'role' => 'user'], ['id' => 2, 'role' => 'user'], $actor] as $viewer) {
    $db->prepare('UPDATE threads SET status=?,view_count=0 WHERE id=1')->execute([$state]);
    $visible = $state === 'normal' || $viewer === $actor || (($viewer['id'] ?? null) === 1 && $state !== 'deleted');
    foreach ([false, true] as $count) {
        $detail = getThreadDetail(1, $viewer, $count);
        checkState(($visible ? is_array($detail) : $detail === false)
            && $db->query('SELECT view_count FROM threads WHERE id=1')->fetchColumn() === (int)($count && $state === 'normal'),
            "visibility $state " . ($viewer['id'] ?? 'guest'));
    }
}

$db->exec('DELETE FROM replies');
$insert = $db->prepare('INSERT INTO replies(id,thread_id,user_id,status,created_at) VALUES(?,?,2,?,?)');
$visible = [];
foreach (range(65, 1) as $id) {
    $tid = $id % 5 ? 1 : 2;
    $status = $id % 7 ? 'normal' : 'deleted';
    $time = $id % 3;
    $insert->execute([$id, $tid, $status, $time]);
    if ($tid === 1 && $status === 'normal') $visible[$id] = [$time, $id];
}
asort($visible);
foreach ([1, 7, 20, 50] as $size) {
    foreach (array_chunk(array_keys($visible), $size) as $page => $ids) foreach ($ids as $target) {
        $data = getThreadReplies(1, 1, $size, $target);
        checkState($data['total'] === count($visible) && $data['current_page'] === $page + 1
            && array_column($data['replies'], 'id') === $ids, "reply position target=$target size=$size");
    }
}
$actor = ['id' => 1, 'role' => 'user'];
$_GET = [];
$_SERVER['REQUEST_URI'] = '/trial/post.html';
$public = "<https://example.test/O'Connor> <https://example.test/x?one=1&two=2>";
$hidden = '<anonymous@example.test> <mailto:second@example.test>';
foreach (['create', 'resubmit'] as $mode) {
    $_POST = ['submit_thread' => '1', 'csrf_token' => 'fixture', 'category_id' => '1', 'title' => '自动链接',
        'content' => $public, 'hidden_content' => $hidden];
    if ($mode === 'resubmit') {
        $db->exec("UPDATE threads SET status='rejected' WHERE id=$linkId;
            INSERT INTO moderation_logs(content_type,content_id,action) VALUES('thread',$linkId,'rejected')");
        $_POST += ['resubmit_id' => (string)$linkId, 'review_id' => $db->lastInsertId()];
    }
    $sent = false;
    try {
        require __DIR__ . '/../zhongkao/includes/post-controller.php';
    } catch (RuntimeException $e) {
        if ($e->getCode() !== 302) throw $e;
        $sent = true;
    }
    if ($mode === 'create') $linkId = (int)$db->query('SELECT MAX(id) FROM threads')->fetchColumn();
    $saved = getThreadDetail($linkId, $actor, false);
    checkState($sent && $saved['status'] === 'reviewing' && $saved['content'] === $public && $saved['hidden_content'] === $hidden,
        "$mode preserves public and hidden Markdown links");
    $html = renderMarkdown($saved['content']) . renderMarkdown($saved['hidden_content']);
    checkState(str_contains($html, 'href="https://example.test/O&#039;Connor"')
        && str_contains($html, 'href="https://example.test/x?one=1&amp;two=2"')
        && str_contains($html, 'href="mailto:anonymous@example.test"') && str_contains($html, 'href="mailto:second@example.test"'),
        "$mode renders saved URL and email links");
    [$public, $hidden] = [$hidden, $public];
}
checkState(!validateAndFilterInput('<javascript:alert(1)>', 'html')['valid']
    && !validateAndFilterInput('<https://example.test/x> <img src=x onerror=alert(1)>', 'html')['valid']
    && validateAndFilterInput('正文<bad://example.test> <https://example.test/ invalid>', 'html')['data'] === '正文 '
    && validateAndFilterInput('<div>安全</div><https://example.test/>', 'html')['data'] === '安全<https://example.test/>'
    && threadBodyError('<a@b.test>') !== null, 'autolinks retain HTML filtering and visible body minimum');

function checkHome(array $request, int $total, int $pages, int $current, array $ids): void
{
    $_GET = $request;
    $db = getDatabase();
    $db->statements = 0;
    http_response_code(200);
    require __DIR__ . '/../zhongkao/includes/home-controller.php';
    $case = 'home ' . json_encode($request) . " total=$total";
    checkState(!$homeLoadFailed && http_response_code() === 200 && [$total_threads, $total_pages, $page] === [$total, $pages, $current]
        && array_column($latest_threads, 'id') === $ids, $case);
    // /trial has no featured lookup: category directory + list, plus a count only for later requests.
    checkState($db->statements === (($request['page'] ?? 1) > 1 ? 3 : 2), "$case statements=$db->statements");
}

$db->exec("UPDATE threads SET status='reviewing', created_at=CURRENT_TIMESTAMP;
    INSERT INTO replies(id,thread_id,status,created_at) VALUES(100,101,'normal',CURRENT_TIMESTAMP)");
// Normal threads on inactive board 2 still count. Only the newest 19 qualify as hot.
$insert = $db->prepare("INSERT INTO threads(id,category_id,user_id,status,created_at,view_count)
    VALUES(?,2,1,'normal',?,?)");
$today = gmdate('Y-m-d');
$ids = [];
foreach ([0 => 0, 19 => 1, 20 => 1, 21 => 2, 201 => 10] as $total => $pages) {
    while (count($ids) < $total) {
        $id = count($ids) + 101;
        $insert->execute([$id, $id >= 283 ? $today : '2000-01-01', 402 - $id]);
        $ids[] = $id;
    }
    $ordered = array_reverse($ids);
    checkHome(['tab' => 'latest'], $total, $pages, 1, array_slice($ordered, 0, 20));
    checkHome(['tab' => 'latest', 'page' => 99], $total, $pages, max(1, $pages), array_slice($ordered, max(0, $pages - 1) * 20, 20));
}
checkHome([], 201, 10, 1, [101, ...range(301, 283)]);
checkHome(['tab' => 'hot'], 19, 1, 1, range(283, 301));
checkHome(['tab' => 'hot', 'page' => 2], 19, 1, 1, range(283, 301));
$db->exec('ALTER TABLE users RENAME TO unavailable_users');
$_GET = [];
require __DIR__ . '/../zhongkao/includes/home-controller.php';
checkState($homeLoadFailed && http_response_code() === 503, 'failed home list is not an empty page');

$db->exec('DELETE FROM moderation_logs; DELETE FROM replies; DELETE FROM threads');
$insertThread = $db->prepare("INSERT INTO threads(id,category_id,user_id,status,reply_count) VALUES(?,1,1,'normal',0)");
$insertReply = $db->prepare("INSERT INTO replies(id,thread_id,user_id,status) VALUES(?,?,1,'reviewing')");
$db->beginTransaction();
for ($id = 1; $id <= 1001; ++$id) {
    $insertThread->execute([$id]);
    $insertReply->execute([$id, $id]);
}
$db->commit();
[,,$data] = adminChangeContentStatus($db, 'reply', 'batch_approve_replies', 3, ['ids' => range(1, 1001)]);
checkState($data === ['count' => 1001, 'requested' => 1001]
    && (int)$db->query('SELECT COUNT(*) FROM moderation_logs')->fetchColumn() === 1001
    && (int)$db->query("SELECT COUNT(*) FROM replies WHERE status <> 'normal'")->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM threads WHERE reply_count <> 1')->fetchColumn() === 0,
    'chunked batch approval audit and thread recount');
[,,$data] = adminChangeContentStatus($db, 'reply', 'batch_delete_replies', 3, ['ids' => range(501, 1001)]);
checkState($data === ['count' => 501, 'requested' => 501]
    && (int)$db->query("SELECT COUNT(*) FROM replies WHERE status = 'deleted'")->fetchColumn() === 501
    && (int)$db->query('SELECT COUNT(*) FROM threads WHERE reply_count <> 0 AND id >= 501')->fetchColumn() === 0,
    'chunked batch delete recount');
checkState(adminEmptyTrash($db, 'reply') === 501
    && (int)$db->query('SELECT COUNT(*) FROM replies')->fetchColumn() === 500
    && (int)$db->query('SELECT COUNT(*) FROM threads WHERE reply_count <> 1')->fetchColumn() === 501
    && (int)$db->query('SELECT COUNT(*) FROM threads WHERE reply_count <> 0 AND id >= 501')->fetchColumn() === 0,
    'chunked empty reply trash recount');
echo "PASS soft delete and restore, nonempty replies, failed drafts and Markdown create/resubmit readback\n";
echo "PASS forum properties: 21 posts, 96 mixed/repeated approvals, 16 reply mutations, view counts and reply positions\n";
echo "PASS home counts, tab order, clamping, statement budget, failed reads and chunked moderation\n";
