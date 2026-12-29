<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

function forumUrl(int $id, int $page = 1): string {
    return SUBDIR . "/forum-$id-$page.html";
}

function threadUrl(int $id, int $page = 1, int $prevPage = 1): string {
    return SUBDIR . "/thread-$id-$page-$prevPage.html";
}

function forumHomeUrl(string $tab = 'replies', int $page = 1): string {
    return SUBDIR . ($tab === 'replies' && $page === 1 ? '/' : "/forum-$tab-$page.html");
}

function memberUrl(string $section = 'profile', int $page = 1): string {
    return SUBDIR . "/space-$section-$page.html";
}

function forumCanonicalUrl(string $path): string {
    return rtrim(SITE_URL, '/') . substr($path, strlen(SUBDIR));
}

function forumThreadLinks(string $html): string {
    if (!preg_match_all('~<a href="thread\.php\?external_id=([a-zA-Z0-9%:_-]{1,384})"~', $html, $matches)) {
        return $html;
    }
    $keys = array_map('rawurldecode', $matches[1]);
    $database = getDatabase();
    if (!$database) return $html;

    $threads = [];
    $lookups = [];
    try {
        foreach (array_chunk(array_unique($keys), 100) as $ids) {
            $size = count($ids);
            if (!isset($lookups[$size])) {
                $params = implode(',', array_fill(0, $size, '?'));
                $lookups[$size] = $database->prepare("SELECT external_id, id FROM threads WHERE status = 'normal' AND external_id IN ($params)");
            }
            $lookup = $lookups[$size];
            if (!$lookup || !$lookup->execute($ids)) return $html;
            $threads += array_column($lookup->fetchAll(), 'id', 'external_id');
        }
    } catch (PDOException $error) {
        error_log('读取站内帖子链接失败: ' . $error->getMessage());
        return $html;
    }
    $links = [];
    foreach ($keys as $index => $key) {
        if (isset($threads[$key])) {
            $links[$matches[0][$index]] = '<a href="' . safeOutput(threadUrl($threads[$key])) . '"';
        }
    }
    return strtr($html, $links);
}

function redirectLegacyForumUrl(string $script, string $url, array $routeKeys): void {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        || explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0] !== SUBDIR . $script) {
        return;
    }
    $query = http_build_query(array_diff_key($_GET, array_flip($routeKeys)), '', '&', PHP_QUERY_RFC3986);
    redirect($url . ($query === '' ? '' : '?' . $query));
}
