<?php
declare(strict_types=1);

defined('MVP_INIT') || exit;

const BOARD_GROUPS = [
    'coffee' => [
        'prepare' => ['冲煮准备', ['coffee-t01', 'coffee-t09', 'coffee-t10']],
        'brew' => ['手冲练习', ['coffee-t02', 'coffee-t03', 'coffee-t04']],
        'milk' => ['奶咖与拉花', ['coffee-t05', 'coffee-t06']],
        'taste' => ['品鉴与排查', ['coffee-t07', 'coffee-t08']],
    ],
    'zhongkao' => [
        'chinese' => ['语文', ['zhongkao-t01', 'zhongkao-t08']],
        'math' => ['数学', ['zhongkao-t02', 'zhongkao-t09', 'zhongkao-t10']],
        'english' => ['英语', ['zhongkao-t03']],
        'physics' => ['物理', ['zhongkao-t04']],
        'chemistry' => ['化学', ['zhongkao-t05']],
        'history' => ['历史', ['zhongkao-t06']],
        'civics' => ['道德与法治', ['zhongkao-t07']],
    ],
];

const BOARD_QUESTIONS = [
    'coffee' => [
        'coffee-t01' => '哪包豆更合口味？',
        'coffee-t02' => '冲得又快又淡，怎么调磨？',
        'coffee-t03' => '水温不同，味道差在哪？',
        'coffee-t04' => '第一次手冲，分几次注水？',
        'coffee-t05' => '奶和泡为什么会分层？',
        'coffee-t06' => '白圆总偏向一边怎么办？',
        'coffee-t07' => '不看包装，能尝出区别吗？',
        'coffee-t08' => '喝起来苦，还是咽下后发干？',
        'coffee-t09' => '没有滤杯能冲吗？',
        'coffee-t10' => '粉量变了，水量怎么算？',
    ],
];

function boardPractice(PDO $db, string $site, array $category): array
{
    $slug = $category['slug'];
    if (!isset(BOARD_QUESTIONS[$site][$slug])) return [];

    $prefix = "pack:$site:$slug:";
    $labels = ['template' => '动手练习', 'case' => '看错例', 'selftest' => '做自测'];
    $query = $db->prepare("SELECT id, title, external_id FROM threads
        WHERE category_id = ? AND status = 'normal' AND external_id IN (?, ?, ?)");
    $query->execute([$category['id'], $prefix . 'template', $prefix . 'case', $prefix . 'selftest']);
    $rows = array_column($query->fetchAll(), null, 'external_id');
    $links = [];
    foreach ($labels as $kind => $label) {
        if (isset($rows[$prefix . $kind])) $links[$label] = $rows[$prefix . $kind];
    }
    return $links;
}

function boardParent(string $site, string $slug): ?array
{
    foreach (BOARD_GROUPS[$site] ?? [] as $key => [$name, $slugs]) {
        if (in_array($slug, $slugs, true)) {
            return ['name' => $name, 'url' => '/#board-' . $key];
        }
    }
    return null;
}

function boardGroups(string $site, array $categories): array
{
    $groups = [];
    $owners = [];
    foreach (BOARD_GROUPS[$site] ?? [] as $key => [$name, $slugs]) {
        $groups[$key] = ['name' => $name, 'children' => []];
        foreach ($slugs as $slug) $owners[$slug] = $key;
    }
    $other = [];
    foreach ($categories as $category) {
        $key = $owners[$category['slug']] ?? null;
        if ($key === null) {
            $other[] = $category;
        } else {
            $groups[$key]['children'][] = $category;
        }
    }
    $groups = array_filter($groups, static fn(array $group): bool => $group['children'] !== []);
    if ($other) $groups['other'] = ['name' => $groups ? '其他版块' : '', 'children' => $other];
    return $groups;
}
