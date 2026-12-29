<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

$page = max(1, (int)($_GET['page'] ?? 1));
$category_id = (int)($_GET['category'] ?? 0);
if ($category_id > 0) {
    header('Location: ' . forumUrl($category_id, $page));
    exit;
}

$tab = $_GET['tab'] ?? 'replies';
if (!in_array($tab, ['latest', 'replies', 'hot'], true)) {
    $tab = 'latest';
}

$all_categories = getAllActiveCategories(withSlug: true, withMetadata: false);
$pdo = getDatabase();
$homeLoadFailed = !$pdo;
$latest_threads = [];
$total_pages = 0;

if ($pdo) {
    try {
        $where = "t.status = 'normal'";
        $order = 't.created_at DESC, t.id DESC';
        $join = '';
        $last_reply = 'NULL';
        if ($tab === 'hot') {
            $where .= ' AND t.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)';
            $order = 't.view_count DESC, ' . $order;
        } elseif ($tab === 'replies') {
            $join = "LEFT JOIN replies last_reply ON last_reply.id = (
                SELECT r.id FROM replies r WHERE r.thread_id = t.id AND r.status = 'normal'
                ORDER BY r.created_at DESC, r.id DESC LIMIT 1
            )";
            $last_reply = 'last_reply.created_at';
            $order = 'last_reply.created_at DESC, last_reply.id DESC, ' . $order;
        }

        // Only page one has a known offset before counting. A later request may clamp to one.
        $firstPage = $page === 1;
        $countSql = "SELECT COUNT(*) FROM threads t WHERE $where";
        $pagesFor = static fn (int $total): int => min((int)ceil($total / POSTS_PER_PAGE), 10);
        if ($firstPage) {
            $countColumn = ", ($countSql) AS total_threads";
        } else {
            $countColumn = '';
            $total_threads = (int)$pdo->query($countSql)->fetchColumn();
            $total_pages = $pagesFor($total_threads);
            $page = max(1, min($page, $total_pages));
        }

        $stmt = $pdo->prepare("SELECT t.id, t.title, LEFT(t.content, 200) AS content, t.reply_count,
                t.view_count, t.is_sticky, t.is_essence, t.created_at, $last_reply AS last_reply_at,
                u.username, u.avatar_url, c.name AS category_name$countColumn
            FROM threads t
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN categories c ON t.category_id = c.id
            $join
            WHERE $where
            ORDER BY t.is_sticky DESC, $order
            LIMIT ? OFFSET ?");
        $stmt->execute([POSTS_PER_PAGE, ($page - 1) * POSTS_PER_PAGE]);
        $latest_threads = $stmt->fetchAll();
        if ($firstPage) {
            $total_threads = (int)($latest_threads[0]['total_threads'] ?? 0);
            $total_pages = $pagesFor($total_threads);
        }
    } catch (PDOException $e) {
        $homeLoadFailed = true;
        error_log('获取首页帖子失败: ' . $e->getMessage());
    }
}
if ($homeLoadFailed || $all_categories === null) {
    http_response_code(503);
}

$exercise = null;
$indexId = null;
$site = trim(SUBDIR, '/');
$topic = ['zhongkao' => 't01', 'coffee' => 't04', 'sheying' => 't01'][$site] ?? null;
if ($topic && $page === 1 && $latest_threads) {
    $prefix = "pack:$site:$site-";
    $exerciseKey = $prefix . $topic . ':template';
    $indexKey = $prefix . 't01:intro';
    try {
        $featured = $pdo->prepare("SELECT external_id, id, title FROM threads
            WHERE status = 'normal' AND (external_id = ? OR (external_id = ?
                AND content LIKE '## 动手试试%## 自己检查%'))");
        $featured->execute([$indexKey, $exerciseKey]);
        $byKey = array_column($featured->fetchAll(), null, 'external_id');
        $exercise = $byKey[$exerciseKey] ?? null;
        if ($exercise) {
            $parts = explode('｜', $exercise['title'], 2);
            $exercise['label'] = count($parts) === 2 ? $parts[0] : getSiteConfig('site_name');
            $exercise['headline'] = end($parts);
        }
        $indexId = $byKey[$indexKey]['id'] ?? null;
    } catch (PDOException $e) {
        error_log('获取首页练习失败: ' . $e->getMessage());
    }
}
