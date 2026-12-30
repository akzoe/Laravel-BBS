<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/zhongkao';
const SITE = __DIR__ . '/../zhongkao';
require SITE . '/includes/board-groups.php';
require SITE . '/includes/forum-urls.php';
require SITE . '/includes/output_helpers.php';
require SITE . '/includes/content_forum.php';

function checkBoard(bool $ok, string $where): void
{
    if (!$ok) throw new RuntimeException($where);
}

function getDatabase(): PDO { return $GLOBALS['db']; }
function isLoggedIn(): bool { return true; }
function getCurrentUser(): array { return ['id' => 1, 'username' => '读者', 'role' => 'user']; }
function getSiteConfig(string $key): string { return '中考论坛'; }

$inspect = $argv[1] ?? null;
$catalog = $practice = [];
$input = fopen(__DIR__ . '/../Docs/100-site-posts.jsonl', 'r');
while (($line = fgets($input)) !== false) {
    $post = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $site = $post['site'];
    $slug = $post['category']['slug'];
    if (isset(BOARD_QUESTIONS[$site][$slug])) $practice[$site][$post['external_id']] = $post;
    $catalog[$site][$slug] ??= ['slug' => $slug, 'name' => $post['category']['name'], 'titles' => []];
    $catalog[$site][$slug]['titles'][] = $post['title'];
}
fclose($input);
if ($inspect !== null) {
    checkBoard(isset($catalog[$inspect]), "首发数据中没有站点 $inspect");
    echo json_encode(boardGroups($inspect, $catalog[$inspect]), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit;
}

foreach (['zhongkao', 'coffee'] as $site) {
    checkBoard(isset($catalog[$site], BOARD_GROUPS[$site]), "Missing launch site $site");
}
foreach (BOARD_GROUPS as $site => $groups) {
    checkBoard((bool)$groups, "Empty group map $site");
    $seen = $labels = [];
    foreach ($groups as $key => [$title, $slugs]) {
        checkBoard($key !== 'other' && preg_match('/^[a-z][a-z0-9-]*$/D', $key) && trim($title) !== '' && $slugs,
            "Invalid group $site/$key");
        checkBoard(!isset($labels[trim($title)]), "Duplicate group label $site/$key");
        $labels[trim($title)] = true;
        foreach ($slugs as $slug) {
            // Only launch IDs have a closed catalog; administrators can add other slugs.
            if (isset($catalog[$site]) && preg_match('/^' . preg_quote($site, '/') . '-t[0-9]{2}$/D', $slug)) {
                checkBoard(isset($catalog[$site][$slug]), "Unknown board $site/$slug");
            }
            checkBoard(!isset($seen[$slug]), "Duplicate board $site/$slug");
            $seen[$slug] = true;
        }
    }
    foreach ($catalog[$site] ?? [] as $slug => $_) checkBoard(isset($seen[$slug]), "Unassigned launch board $site/$slug");
}

checkBoard(boardParent('zhongkao', 'zhongkao-t08')['name'] === '语文'
    && boardParent('zhongkao', 'zhongkao-t10')['name'] === '数学', 'Reading and word problems');
$sets = 0;
foreach (array_intersect_key($catalog, BOARD_GROUPS) as $site => $categories) {
    $boards = array_values($categories);
    checkBoard(count($boards) === 10, "Launch board count $site");
    $fresh = 'fresh';
    $configured = array_merge(...array_column(BOARD_GROUPS[$site], 1));
    while (in_array($fresh, $configured, true)) $fresh .= '-new';
    for ($mask = 0; $mask < 1 << count($boards); ++$mask) {
        $active = array_filter($boards, fn($index) => ($mask & (1 << $index)) !== 0, ARRAY_FILTER_USE_KEY);
        $active[] = ['name' => '新增', 'slug' => $fresh];
        $ordered = array_reverse($active);
        $groups = boardGroups($site, $ordered);
        checkBoard($groups['other']['name'] === ($mask ? '其他版块' : ''), "Fallback $site mask=$mask");
        $actual = [];
        foreach ($groups as $key => $group) {
            checkBoard((bool)$group['children'], "Empty $key mask=$mask");
            $members = $key === 'other' ? [$fresh] : BOARD_GROUPS[$site][$key][1];
            $expectedRows = array_filter($ordered, fn($row) => in_array($row['slug'], $members, true));
            checkBoard($group['children'] === array_values($expectedRows), "Admin order $site/$key mask=$mask");
            foreach ($group['children'] as $category) {
                $actual[] = $category['slug'];
                $parent = boardParent($site, $category['slug']);
                checkBoard($key === 'other' ? $parent === null : $parent['url'] === "/#board-$key", "Trail $key mask=$mask");
            }
        }
        $expected = array_column($active, 'slug');
        sort($actual);
        sort($expected);
        checkBoard($actual === $expected, "Lost or duplicated board mask=$mask");
    }
    $sets += $mask;
}

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE categories(id INTEGER PRIMARY KEY, name, slug, sort_order, is_active, description, seo_title, seo_description);
    CREATE TABLE threads(id INTEGER PRIMARY KEY, category_id, status);
    INSERT INTO categories VALUES (76,'改名 & 作文','zhongkao-t01',2,1,'介绍','标题','摘要'),
        (81,'计算训练','zhongkao-t09',1,1,NULL,NULL,NULL),(2,'已停用','zhongkao-t02',3,0,NULL,NULL,NULL);
    INSERT INTO threads VALUES (1,76,'normal'),(2,76,'reviewing')");
$detail = getAllActiveCategories(withSlug: true);
$api = getAllActiveCategories();
$metadata = ['description' => '介绍', 'seo_title' => '标题', 'seo_description' => '摘要'];
checkBoard(array_intersect_key($detail[1], $metadata) === $metadata && $detail[1]['slug'] === 'zhongkao-t01',
    'Category detail metadata');
checkBoard($api === array_map(static function ($row) {
    unset($row['slug']);
    return $row;
}, $detail), 'Public API metadata without slugs');
$all_categories = getAllActiveCategories(withSlug: true, withMetadata: false);
checkBoard($all_categories === [
    ['id' => 81, 'slug' => 'zhongkao-t09', 'name' => '计算训练', 'thread_count' => 0],
    ['id' => 76, 'slug' => 'zhongkao-t01', 'name' => '改名 & 作文', 'thread_count' => 1],
], 'Home directory fields, order and public counts');
checkBoard(boardGroups('unmapped', $all_categories) === ['other' => ['name' => '', 'children' => $all_categories]], 'Site isolation');
$renderDirectory = static function (array $all_categories): string {
    ob_start();
    require SITE . '/includes/forum-directory.php';
    return ob_get_clean();
};
$directory = $renderDirectory($all_categories);
checkBoard($directory === $renderDirectory($detail), 'Home directory HTML changed without metadata');
$doc = new DOMDocument();
$doc->loadHTML('<meta charset="utf-8">' . $directory, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
$xpath = new DOMXPath($doc);
checkBoard($xpath->query('//h2')->length === 2 && $xpath->query('//a[starts-with(@href,"#board-")]')->length === 2
    && $xpath->query('//h2[@id="board-chinese"]/..//a[@href="/zhongkao/forum-76-1.html" and .//strong="改名 & 作文" and .//small="1 个主题"]')->length === 1,
    'Directory links, renamed board and public counts');
foreach ($all_categories as $board) {
    $forumComposeUrl = SUBDIR . '/post.html?category_id=' . $board['id'];
    $breadcrumbs = [boardParent('zhongkao', $board['slug']), ['name' => $board['name']]];
    ob_start();
    require SITE . '/includes/forum-header.php';
    $header = ob_get_clean();
    checkBoard(str_contains($header, 'href="' . $forumComposeUrl . '"')
        && str_contains($header, 'href="' . SUBDIR . $breadcrumbs[0]['url'] . '"'), 'Contextual post and parent links');
}
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach (['76', '81', '2', '0', '9999', ['76']] as $candidate) {
    $_GET = ['category_id' => $candidate];
    require SITE . '/includes/post-controller.php';
    $valid = in_array($candidate, ['76', '81'], true);
    checkBoard(($postFields['category_id'] ?? null) === ($valid ? (int)$candidate : null), 'Post category ' . json_encode($candidate));
}
$db->exec('ALTER TABLE threads ADD COLUMN external_id TEXT; ALTER TABLE threads ADD COLUMN title TEXT');
$insert = $db->prepare("INSERT INTO threads(category_id,status,external_id,title) VALUES (?,?,?,?)");
checkBoard(count(boardGroups('coffee', $catalog['coffee'])) === 4, 'Coffee navigation');
checkBoard(!array_diff_key($catalog['coffee'], BOARD_QUESTIONS['coffee']), 'Missing coffee practice');
foreach (BOARD_QUESTIONS as $site => $questions) {
    $posts = $practice[$site] ?? [];
    foreach (array_reverse($posts) as $id => $post) {
        $insert->execute([100 + $post['category']['sort'], $post['status'], $id, $post['title']]);
    }
    $prompts = [];
    foreach ($questions as $slug => $question) {
        checkBoard(isset($catalog[$site][$slug]) && is_string($question) && !empty(trim($question)), "Invalid practice $site/$slug");
        checkBoard(!isset($prompts[trim($question)]), "Duplicate practice question $site/$slug");
        $prompts[trim($question)] = true;
        $prefix = "pack:$site:$slug:";
        $exercise = $posts[$prefix . 'template'];
        $category = ['id' => 100 + $exercise['category']['sort'], 'slug' => $slug];
        $links = boardPractice($db, $site, $category);
        checkBoard(array_column($links, 'external_id') === [$prefix . 'template', $prefix . 'case', $prefix . 'selftest'], "Practice order $slug");
        foreach (['unmapped', 'zhongkao', 'coffee'] as $other) {
            if ($other !== $site) checkBoard(!boardPractice($db, $other, $category), "Site isolation $other/$slug");
        }
        if ($site === 'coffee') {
            checkBoard(preg_match('~## 下一步.*?\[([^]]+)\]\(thread\.php\?external_id=([^)]+)\)~s', $exercise['body'], $next)
                && ($posts[$next[2]]['title'] ?? null) === $next[1] && $next[2] !== $exercise['external_id'], "Next exercise $slug");
        }
        $db->exec("UPDATE threads SET status='reviewing' WHERE id=" . $links['动手练习']['id']);
        $db->exec("UPDATE threads SET category_id=999 WHERE id=" . $links['看错例']['id']);
        $db->exec("DELETE FROM threads WHERE id=" . $links['做自测']['id']);
        checkBoard(!boardPractice($db, $site, $category), "Unpublished, moved or missing practice $slug");
    }
}
echo "PASS $sets active board sets, directory, API, posting defaults and practice links\n";
