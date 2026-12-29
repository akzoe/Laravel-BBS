<?php
if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/user-history-data.php';

function noticeReferenceFrom(): string {
    return "FROM (
        SELECT 'thread' AS kind, m.id AS event_id, m.created_at, m.action, m.reason,
               t.id AS thread_id, t.title, 0 AS reply_id
        FROM threads t JOIN moderation_logs m ON m.content_type = 'thread' AND m.content_id = t.id
        WHERE t.user_id = ? AND t.status IN ('normal', 'rejected')
          AND m.action IN ('approved', 'rejected') AND m.new_status = t.status
          AND m.id = (SELECT MAX(id) FROM moderation_logs WHERE content_type = 'thread' AND content_id = t.id)
        UNION ALL
        SELECT 'reply', m.id, m.created_at, m.action, m.reason, t.id, t.title, r.id
        FROM replies r JOIN threads t ON t.id = r.thread_id
        JOIN moderation_logs m ON m.content_type = 'reply' AND m.content_id = r.id
        WHERE r.user_id = ? AND t.status = 'normal' AND r.status IN ('normal', 'rejected', 'hidden')
          AND m.action IN ('approved', 'rejected') AND m.new_status = r.status
          AND m.id = (SELECT MAX(id) FROM moderation_logs WHERE content_type = 'reply' AND content_id = r.id)
        UNION ALL
        SELECT 'activity', r.id, r.created_at, 'new_reply', NULL, t.id, t.title, r.id
        FROM replies r JOIN threads t ON t.id = r.thread_id
        WHERE t.status = 'normal' AND r.status = 'normal' AND r.user_id <> ?
          AND (t.user_id = ? OR EXISTS (
              SELECT 1 FROM replies mine WHERE mine.thread_id = t.id AND mine.user_id = ? AND mine.status = 'normal'
              AND (mine.created_at, mine.id) < (r.created_at, r.id)
          ))
    ) events";
}

function noticeFixture(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('CREATE TABLE threads (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, status TEXT, created_at TEXT)');
    $pdo->exec('CREATE TABLE replies (id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, status TEXT, created_at TEXT)');
    $pdo->exec('CREATE TABLE moderation_logs (id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, action TEXT, reason TEXT, new_status TEXT, created_at TEXT)');
    $pdo->exec("INSERT INTO threads VALUES
        (10,1,'Own normal','normal','2026-01-01 00:00:00'),
        (11,1,'Own rejected','rejected','2026-01-01 00:00:00'),
        (12,1,'Own mismatched','normal','2026-01-01 00:00:00'),
        (13,1,'Own reviewing','reviewing','2026-01-01 00:00:00'),
        (20,2,'Joined','normal','2026-02-01 00:00:00'),
        (21,2,'Only deleted reply','normal','2026-03-01 00:00:00'),
        (22,2,'Joined later','normal','2026-04-01 00:00:00'),
        (23,2,'Deleted thread','deleted','2026-05-01 00:00:00'),
        (24,2,'Joined no later','normal','2026-06-01 00:00:00'),
        (25,2,'Other owner','normal','2026-07-01 00:00:00'),
        (26,3,'Joined same-second ties','normal','2026-09-01 00:00:00'),
        (30,1,'Own paginated','normal','2026-08-01 00:00:00')");
    $pdo->exec("INSERT INTO replies VALUES
        (100,10,2,'normal','2026-01-01 01:00:00'),
        (101,10,2,'normal','2026-01-01 02:00:00'),
        (102,10,3,'deleted','2026-01-01 03:00:00'),
        (103,10,1,'normal','2026-01-01 03:00:00'),
        (118,20,2,'normal','2026-02-01 10:00:00'),
        (119,20,3,'normal','2026-02-01 09:00:00'),
        (120,20,1,'normal','2026-02-01 10:00:00'),
        (121,20,2,'normal','2026-02-01 10:00:00'),
        (122,20,2,'normal','2026-02-01 09:59:59'),
        (123,20,1,'normal','2026-02-01 11:00:00'),
        (124,20,3,'reviewing','2026-02-01 12:00:00'),
        (130,20,1,'normal','2026-02-02 10:00:00'),
        (131,20,1,'rejected','2026-02-03 10:00:00'),
        (132,20,1,'hidden','2026-02-04 10:00:00'),
        (134,20,2,'rejected','2026-02-05 10:00:00'),
        (140,21,1,'deleted','2026-03-01 10:00:00'),
        (141,21,2,'normal','2026-03-02 10:00:00'),
        (150,22,1,'normal','2026-04-01 10:00:00'),
        (151,22,2,'normal','2026-04-02 10:00:00'),
        (152,22,2,'hidden','2026-04-03 10:00:00'),
        (160,23,1,'normal','2026-05-01 10:00:00'),
        (161,23,2,'normal','2026-05-02 10:00:00'),
        (170,24,1,'normal','2026-06-01 10:00:00'),
        (171,25,1,'normal','2026-07-02 10:00:00'),
        (172,25,2,'normal','2026-07-03 10:00:00'),
        (173,26,1,'normal','2026-09-01 09:59:59'),
        (174,26,2,'hidden','2026-09-01 09:00:00'),
        (175,26,3,'normal','2026-09-01 10:00:00'),
        (176,26,3,'normal','2026-09-01 10:00:01'),
        (177,26,2,'normal','2026-09-01 10:00:01'),
        (178,26,3,'normal','2026-09-01 10:00:01'),
        (179,26,2,'normal','2026-09-01 10:00:02'),
        (180,26,3,'reviewing','2026-09-01 10:00:00'),
        (181,26,3,'normal','2026-09-01 10:00:02'),
        (182,26,2,'normal','2026-09-01 10:00:01')");
    $logs = [
        [200,'thread',10,'approved',null,'normal','2026-01-02 00:01:00'],
        [210,'thread',10,'approved',null,'normal','2026-01-02 00:02:00'],
        [201,'thread',11,'rejected','reason 11','rejected','2026-01-02 00:03:00'],
        [202,'thread',12,'approved',null,'normal','2026-01-02 00:04:00'],
        [212,'thread',12,'rejected','reason 12','rejected','2026-01-02 00:05:00'],
        [203,'thread',13,'approved',null,'normal','2026-01-02 00:06:00'],
        [220,'reply',120,'approved',null,'normal','2026-02-01 10:00:00'],
        [221,'reply',121,'approved',null,'normal','2026-02-01 10:00:00'],
        [231,'reply',120,'approved',null,'normal','2026-02-02 00:01:00'],
        [232,'reply',122,'rejected','reason 122','rejected','2026-02-02 00:02:00'],
        [233,'reply',131,'rejected','reason 131','rejected','2026-02-02 00:03:00'],
        [234,'reply',132,'rejected','reason 132','hidden','2026-02-02 00:04:00'],
        [235,'reply',134,'rejected','reason 134','rejected','2026-02-02 00:05:00'],
        [236,'reply',160,'rejected','reason 160','rejected','2026-02-02 00:06:00'],
        [237,'reply',170,'approved',null,'normal','2026-02-02 00:07:00'],
        [240,'thread',25,'approved',null,'normal','2026-07-04 00:00:00'],
    ];
    $insert = $pdo->prepare('INSERT INTO moderation_logs VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($logs as $log) $insert->execute($log);
    $reply = $pdo->prepare('INSERT INTO replies VALUES (?, 30, 3, ?, ?)');
    for ($i = 0; $i < 25; ++$i) {
        $reply->execute([300 + $i, 'normal', $i === 0 ? '2026-08-01 00:00:00' : sprintf('2026-08-01 00:%02d:00', $i)]);
    }
    return $pdo;
}

function noticePage(PDO $pdo, int $uid, int $page, bool $optimized): array {
    $_GET = ['page' => 'notices', 'p' => $page];
    if (!$optimized) {
        return userHistoryPage($pdo, 'events.*', noticeReferenceFrom(), [$uid, $uid, $uid, $uid, $uid],
            'events.created_at DESC, events.event_id DESC, events.kind', 20);
    }
    global $current_user, $data;
    $current_user = ['id' => $uid];
    require __DIR__ . '/../zhongkao/includes/user-notices-data.php';
    return $data;
}

$pdo = noticeFixture();
$seenKinds = [1 => ['activity' => 0, 'reply' => 0, 'thread' => 0], 2 => ['activity' => 0, 'reply' => 0, 'thread' => 0]];
foreach ([1, 2, 3, 4, 999] as $uid) {
    $first = noticePage($pdo, $uid, 1, false);
    foreach ([1, 2, 3, 0, -1, 99] as $page) {
        $reference = noticePage($pdo, $uid, $page, false);
        $optimized = noticePage($pdo, $uid, $page, true);
        if ($reference !== $optimized) {
            throw new RuntimeException("user $uid page $page differs from reference");
        }
        if ($optimized['current'] !== max(1, min($page, $optimized['pages']))) {
            throw new RuntimeException("user $uid page $page clamp mismatch");
        }
    }
    if (isset($seenKinds[$uid])) {
        foreach (noticePage($pdo, $uid, 1, false)['items'] as $item) $seenKinds[$uid][$item['kind']]++;
        foreach (noticePage($pdo, $uid, 2, false)['items'] as $item) $seenKinds[$uid][$item['kind']]++;
    }
    $totals = [1 => 43, 2 => 13, 3 => 10, 4 => 0, 999 => 0];
    if ($first['total'] !== $totals[$uid]) {
        throw new RuntimeException("unexpected total for user $uid");
    }
    if ($first['pages'] !== (int)ceil($first['total'] / 20)) {
        throw new RuntimeException("unexpected pagination for user $uid");
    }
    $tieEvents = [];
    foreach ($first['items'] as $item) {
        if ($item['thread_id'] === 26 && $item['kind'] === 'activity') $tieEvents[] = $item['event_id'];
    }
    $expectedTieEvents = [
        1 => [181, 179, 182, 178, 177, 176, 175],
        2 => [181, 178],
        3 => [179, 182, 177, 173],
        4 => [],
        999 => [],
    ];
    if ($tieEvents !== $expectedTieEvents[$uid]) {
        throw new RuntimeException("unexpected same-second tie activity for user $uid");
    }
}
foreach ($seenKinds as $uid => $kinds) {
    foreach ($kinds as $kind => $count) {
        if ($count === 0) throw new RuntimeException("fixture did not cover $kind for user $uid");
    }
}
echo "PASS user notices activity and moderation query equivalence\n";
