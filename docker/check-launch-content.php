<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
const SUBDIR = '/launch-probe';
require_once __DIR__ . '/../zhongkao/includes/output_helpers.php';
require_once __DIR__ . '/../zhongkao/includes/forum-urls.php';

function getDatabase(): PDO
{
    static $db = null;
    return $db ??= new PDO('sqlite::memory:');
}

function check_launch_links(array $source, array $targets): void
{
    $html = renderMarkdown($source['body']);
    preg_match_all('~<a href="([^"]*)">([^<]*)</a>~u', $html, $matches, PREG_SET_ORDER);
    $id = $source['external_id'];
    if (count($matches) !== count($targets) || substr_count($html, '<a ') !== count($targets)) {
        throw new RuntimeException("{$id} 的链接数量不对");
    }
    preg_match_all('~<a href="([^"]*)">~u', forumThreadLinks($html), $mapped);
    foreach ($matches as $index => [, $href, $label]) {
        $target = $targets[$index];
        $threadId = $target['id'];
        if (($mapped[1][$index] ?? '') !== SUBDIR . "/thread-$threadId-1-1.html") {
            throw new RuntimeException("{$id} 未转换到本站公开帖 {$target['external_id']}");
        }
        $prefix = 'thread.php?external_id=';
        if (!str_starts_with($href, $prefix)
            || rawurldecode(substr($href, strlen($prefix))) !== $target['external_id']
            || html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $target['title']) {
            throw new RuntimeException("{$id} 的链接或标题与 {$target['external_id']} 不符");
        }
    }
}

function check_launch_start(array $intro, array $names): void
{
    $id = $intro['external_id'];
    $lead = explode("\n1. ", $intro['body'], 2)[0];
    if (!preg_match_all('/第\s*(\d+)\s*篇「([^」]+)」/u', $lead, $choices, PREG_SET_ORDER)) {
        throw new RuntimeException("{$id} 缺少入门练习指引");
    }
    foreach ($choices as [, $number, $name]) {
        if (($names[(int) $number - 1] ?? null) !== $name) {
            throw new RuntimeException("{$id} 入门指引第 {$number} 篇与「{$name}」不符");
        }
    }
}

function check_launch_content(string $file): void
{
    $catalog = json_decode(file_get_contents(__DIR__ . '/../Docs/100-site-launch-data.json'), true, 32, JSON_THROW_ON_ERROR);
    $sites = array_column($catalog['sites'], null, 'site');
    if (count($sites) !== 100) {
        throw new RuntimeException('站点清单应包含 100 站');
    }
    $pilotSections = ['zhongkao' => '参考解法', 'coffee' => '怎么比较', 'sheying' => '拍摄对照'];
    $posts = $names = $seen = $examples = $answers = $repetitions = [];
    foreach (new SplFileObject($file, 'r') as $number => $line) {
        if ($line === '') {
            continue;
        }
        $where = '第 ' . ($number + 1) . ' 行';
        try {
            $post = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException("{$where} JSON 无效，" . $error->getMessage());
        }
        $site = $post['site'] ?? '';
        $category = $post['category'] ?? [];
        $sort = $category['sort'] ?? null;
        $name = $category['name'] ?? '';
        $id = $post['external_id'] ?? '';
        if (!isset($sites[$site]) || ($post['site_name'] ?? '') !== $sites[$site]['name'] . '论坛'
            || ($post['group'] ?? '') !== $sites[$site]['group'] || !is_int($sort) || $sort < 0 || $sort > 9
            || !is_string($name) || trim($name) === '' || ($names[$site][$sort] ?? $name) !== $name) {
            throw new RuntimeException("{$where} 站名或栏目不匹配");
        }
        $slug = sprintf('%s-t%02d', $site, $sort + 1);
        $kind = substr(strrchr($id, ':') ?: '', 1);
        $allowed = [$sort === 0 ? 'intro' : 'checklist', 'template', 'sop', 'matrix', 'scorecard', 'plan', 'faq', 'script', 'case', 'selftest'];
        if (($category['slug'] ?? '') !== $slug || !in_array($kind, $allowed, true)
            || $id !== "pack:{$site}:{$slug}:{$kind}" || isset($seen[$id])) {
            throw new RuntimeException("{$where} 栏目标识或编号错误、重复，{$id}");
        }
        $body = $post['body'] ?? '';
        $title = $post['title'] ?? '';
        if (($post['status'] ?? '') !== 'normal' || ($post['author'] ?? '') !== 'site_editor'
            || !is_string($title) || trim($title) === '' || mb_strlen($title, 'UTF-8') > 200
            || !is_string($body) || mb_strlen(trim($body), 'UTF-8') < 10 || mb_strlen($body, 'UTF-8') > 6000) {
            throw new RuntimeException("{$where} {$id} 不是有效的公开首发帖");
        }
        $seen[$id] = true;
        $names[$site][$sort] = $name;
        if (in_array($kind, ['intro', 'faq', 'template'], true)) {
            $posts[$site][$sort][$kind] = $post;
        }
        $pilot = isset($pilotSections[$site]);
        $sample = str_replace([$post['site_name'], $name, $sites[$site]['name']], ['{站}', '{栏}', '{主题}'], $body);
        if (!$pilot && $kind !== 'intro') {
            $normalized = preg_replace('/thread\.php\?external_id=pack:[a-z0-9-]+:[a-z0-9-]+:template/', '{目标}', $sample);
            $repetitions[$normalized] = ($repetitions[$normalized] ?? 0) + 1;
        }
        if ($kind !== 'faq' && !($pilot && $kind === 'template')) {
            continue;
        }
        if ($kind === 'faq') {
            $first = explode("\n## ", $sample, 2)[0];
            $answer = trim(explode("\n", $first, 2)[1] ?? '');
            $answer = preg_replace('/\s+/u', '', strip_tags(renderMarkdown($answer)));
            if ($pilot && (!preg_match('/\A## [^\n]+？\n/u', $first) || mb_strlen($answer, 'UTF-8') < 20)) {
                throw new RuntimeException("{$id} 缺少独立的首问或回答");
            }
            if (isset($answers[$answer]) && ($pilot || $answers[$answer]['pilot'])) {
                throw new RuntimeException("{$id} 与 {$answers[$answer]['id']} 的首问回答重复");
            }
            $answers[$answer] = ['id' => $id, 'pilot' => $pilot];
        } else {
            if (isset($examples[$sample]) || !str_starts_with($title, $name . '｜')
                || !preg_match('/\A## 动手试试\n\n\S.{30,}\n\n## ' . $pilotSections[$site] . '\n\n\S.{30,}\n\n## 自己检查\n\n\S.{20,}/su', $body)) {
                throw new RuntimeException("{$id} 样帖重复或缺少练习、示例、自查");
            }
            $examples[$sample] = true;
        }
    }
    if (count($seen) !== 10000 || count($examples) !== 30) {
        throw new RuntimeException('首发帖子或样帖缺失，实际 ' . count($seen) . ' 篇，样帖 ' . count($examples) . ' 篇');
    }
    $db = getDatabase();
    $db->exec('CREATE TABLE threads (id INTEGER PRIMARY KEY, external_id TEXT UNIQUE, status TEXT)');
    $insert = $db->prepare("INSERT INTO threads VALUES (?, ?, 'normal')");
    foreach ($sites as $site => $_) {
        $db->exec('DELETE FROM threads');
        if (count(array_unique($names[$site])) !== 10) {
            throw new RuntimeException("{$site} 应有 10 个不同的栏目");
        }
        $intro = $posts[$site][0]['intro'];
        if (isset($pilotSections[$site])) {
            check_launch_start($intro, $names[$site]);
        }
        foreach (['游客', '免费', '公开正文', '登录', '搜索', '投稿', '审核', '回复', '邀请码仅限本站注册'] as $term) {
            if (!str_contains($intro['body'], $term)) {
                throw new RuntimeException("{$site} 索引缺少说明，{$term}");
            }
        }
        $targets = [];
        for ($sort = 0; $sort < 10; $sort++) {
            $group = $posts[$site][$sort];
            $target = ['id' => 100 - $sort] + $group['template'];
            $targets[] = $target;
            $insert->execute([$target['id'], $target['external_id']]);
            $faq = $group['faq'];
            $name = $names[$site][$sort];
            if (str_contains($faq['body'], $name . '问题栏目') || !str_contains($faq['body'], "「{$name}」栏目")) {
                throw new RuntimeException("{$faq['external_id']} 未指向本栏目");
            }
            check_launch_links($faq, [$target]);
        }
        check_launch_links($intro, $targets);
    }
    printf("非试点站去除名称与链接差异后，%d 篇非索引帖共 %d 种正文。重复最多的一种出现 %d 次。\n",
        array_sum($repetitions), count($repetitions), max($repetitions));
    echo "首发内容通过，100 站，每站 10 栏 100 篇。已核对 3 站入门指引、30 篇样帖结构、30 条试点 FAQ 首答、1000 个索引链接和 1000 个 FAQ 链接。\n";
}

try {
    check_launch_content(realpath($argv[1] ?? __DIR__ . '/../Docs/100-site-posts.jsonl') ?: throw new RuntimeException('找不到首发文件'));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
