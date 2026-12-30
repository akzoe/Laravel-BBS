<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_category_slug(string $slug): string
{
    if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,95}\z/', $slug)) {
        throw new InvalidArgumentException('栏目标识只接受小写字母、数字和连字符，最多 96 位。');
    }
    return $slug;
}

function platform_default_categories($slugs, $names): array
{
    $limit = 100;
    // The defaults form appends four empty rows for new categories.
    if (!is_array($slugs) || !is_array($names) || count($slugs) > $limit + 4 || array_keys($slugs) !== array_keys($names)) {
        throw new InvalidArgumentException('请成对填写默认栏目的标识和名称。');
    }
    $categories = [];
    foreach ($slugs as $row => $slug) {
        $name = $names[$row];
        if (!is_string($slug) || !is_string($name)) {
            throw new InvalidArgumentException('请成对填写默认栏目的标识和名称。');
        }
        if ($slug === '' && trim($name) === '') {
            continue;
        }
        $slug = platform_category_slug($slug);
        if (isset($categories[$slug])) {
            throw new InvalidArgumentException('默认栏目标识不能重复。');
        }
        $categories[$slug] = ['slug' => $slug, 'name' => platform_name($name)];
    }
    if (count($categories) > $limit) {
        throw new InvalidArgumentException("默认栏目最多 {$limit} 个。");
    }
    return array_values($categories);
}

function add_platform_category(PDO $db, string $slug, string $name): void
{
    try {
        $db->prepare('INSERT INTO categories (slug, name) VALUES (?, ?)')->execute([$slug, $name]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('此站已有相同的栏目标识。');
        }
        throw $e;
    }
}

function rename_platform_category(PDO $db, int $id, string $name): void
{
    $update = $db->prepare('UPDATE categories SET name = ? WHERE id = ?');
    $update->execute([$name, $id]);
    if ($update->rowCount() === 0) {
        $exists = $db->prepare('SELECT 1 FROM categories WHERE id = ?');
        $exists->execute([$id]);
        if (!$exists->fetchColumn()) {
            throw new DomainException('此站没有该栏目。');
        }
    }
}

function update_platform_category(PDO $db, int $id, string $name, ?bool $is_active): array
{
    $current = $db->prepare('SELECT id, slug, name, is_active FROM categories WHERE id = ?');
    $current->execute([$id]);
    if ($current->fetch() === false) {
        throw new DomainException('此站没有该栏目。');
    }
    $sets = ['name = ?'];
    $params = [$name];
    if ($is_active !== null) {
        $sets[] = 'is_active = ?';
        $params[] = $is_active ? 1 : 0;
    }
    $params[] = $id;
    $db->prepare('UPDATE categories SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    $read = $db->prepare('SELECT id, slug, name, is_active FROM categories WHERE id = ?');
    $read->execute([$id]);
    $category = $read->fetch();
    if ($category === false) {
        throw new DomainException('此站没有该栏目。');
    }
    return $category;
}

function delete_platform_category(PDO $db, int $id): void
{
    $threads = $db->prepare('SELECT COUNT(*) FROM threads WHERE category_id = ?');
    $threads->execute([$id]);
    if ((int) $threads->fetchColumn() > 0) {
        throw new DomainException('该栏目下有帖子，无法删除。');
    }
    $delete = $db->prepare('DELETE FROM categories WHERE id = ?');
    $delete->execute([$id]);
    if ($delete->rowCount() === 0) {
        throw new DomainException('此站没有该栏目。');
    }
}
