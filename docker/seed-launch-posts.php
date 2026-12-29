<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function launch_posts_path(): string
{
    $path = getenv('FORUM_LAUNCH_POSTS');
    return is_string($path) && $path !== '' ? $path : '/opt/100-site-posts.jsonl';
}

function valid_launch_record(array $record): bool
{
    $category = $record['category'] ?? null;
    if (!is_array($category)) {
        return false;
    }
    $slug = $category['slug'] ?? null;
    $name = $category['name'] ?? null;
    $sort = $category['sort'] ?? null;
    $externalId = $record['external_id'] ?? null;
    $title = $record['title'] ?? null;
    $body = $record['body'] ?? null;
    return is_string($record['site'] ?? null)
        && platform_site_slug($record['site'])
        && is_string($record['site_name'] ?? null)
        && is_string($record['group'] ?? null)
        && is_string($slug)
        && preg_match('/\A[a-z0-9][a-z0-9-]{0,95}\z/', $slug) === 1
        && is_string($name)
        && $name !== ''
        && is_int($sort)
        && $sort >= 0
        && $sort < 100
        && is_string($externalId)
        && preg_match('/\A\S{1,128}\z/u', $externalId) === 1
        && is_string($title)
        && $title !== ''
        && mb_strlen($title, 'UTF-8') <= 200
        && is_string($body)
        && mb_strlen($body, 'UTF-8') >= 10
        && mb_strlen($body, 'UTF-8') <= 6000
        && ($record['status'] ?? null) === 'normal'
        && ($record['author'] ?? null) === 'site_editor'
        && is_bool($record['sticky'] ?? null)
        && is_bool($record['essence'] ?? null);
}

function launch_post_groups(string $path, string $onlySite): array
{
    if ($path !== '-' && (!is_file($path) || !is_readable($path))) {
        throw new RuntimeException('首发帖子文件不可读。');
    }
    $handle = fopen($path === '-' ? 'php://stdin' : $path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('无法打开首发帖子文件。');
    }
    $groups = $seen = [];
    try {
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $id = $record['external_id'] ?? null;
            $slug = $record['site'] ?? null;
            if (!is_string($slug) || !platform_site_slug($slug) || !is_string($id) || !preg_match('/\A\S{1,128}\z/u', $id)) {
                throw new RuntimeException('首发帖站点或编号无效。');
            }
            if (isset($seen[$id])) {
                throw new RuntimeException('首发帖子 external_id 重复。');
            }
            $seen[$id] = true;
            if ($onlySite === '' || $slug === $onlySite) {
                $groups[$slug][] = $record;
            }
        }
        if (!feof($handle)) {
            throw new RuntimeException('首发帖子读取中断。');
        }
    } finally {
        fclose($handle);
    }
    if ($groups === []) {
        throw new RuntimeException("{$onlySite} 没有首发帖子数据。");
    }
    return $groups;
}

function validate_launch_group(array $posts): void
{
    if (count($posts) !== 100) {
        throw new RuntimeException('应有 100 篇首发帖，实际 ' . count($posts) . ' 篇。');
    }
    $categories = [];
    foreach ($posts as $post) {
        if (!valid_launch_record($post) || $post['site_name'] !== $posts[0]['site_name']) {
            throw new RuntimeException('首发帖子格式无效或站名不一致。');
        }
        $category = $post['category'];
        $slug = $category['slug'];
        $definition = [platform_name($category['name']), $category['sort']];
        if (isset($categories[$slug]) && $categories[$slug] !== $definition) {
            throw new RuntimeException("栏目 {$slug} 的名称或顺序不一致。");
        }
        $categories[$slug] = $definition;
    }
    platform_name($posts[0]['site_name']);
    if (count($categories) !== 10) {
        throw new RuntimeException('应有 10 个首发栏目。');
    }
}

function launch_author_id(PDO $db): int
{
    $find = $db->prepare("SELECT id FROM users WHERE username = 'site_editor' LIMIT 1");
    $find->execute();
    $id = $find->fetchColumn();
    if (is_numeric($id)) {
        return (int) $id;
    }
    $next = platform_next_user_id($db);
    $insert = $db->prepare("INSERT INTO users (user_id, username, password, credit_score) VALUES (?, 'site_editor', ?, 100)");
    $insert->execute([$next, bin2hex(random_bytes(32))]);
    return (int) $db->lastInsertId();
}

function ensure_launch_schema(PDO $db): void
{
    $check = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'threads' AND column_name = 'external_id'"
    );
    $check->execute();
    if ((int) $check->fetchColumn() !== 1) {
        throw new RuntimeException('threads.external_id 不存在，请先执行数据库迁移。');
    }
}

function verify_launch_posts(PDO $db, array $posts, bool $newSite): void
{
    $ids = array_column($posts, 'external_id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    // Existing sites may contain manual edits. Only the joined IDs are checked.
    $columns = $newSite
        ? 't.external_id, t.title, t.content, t.status, t.is_sticky, t.is_essence, c.slug, c.is_active, u.username'
        : 't.external_id';
    $check = $db->prepare(
        "SELECT $columns
         FROM threads t JOIN categories c ON c.id = t.category_id JOIN users u ON u.id = t.user_id
         WHERE t.external_id IN ($placeholders)"
    );
    $check->execute($ids);
    $rows = array_column($check->fetchAll(), null, 'external_id');
    foreach ($posts as $post) {
        $id = $post['external_id'];
        $row = $rows[$id] ?? null;
        if (!$row || ($newSite && (
            $row['username'] !== 'site_editor' || $row['status'] !== 'normal'
            || $row['slug'] !== $post['category']['slug'] || !(bool) $row['is_active']
            || $row['title'] !== $post['title'] || $row['content'] !== $post['body']
            || (bool) $row['is_sticky'] !== $post['sticky'] || (bool) $row['is_essence'] !== $post['essence']
        ))) {
            throw new RuntimeException("帖子 {$id} 读回检查失败。");
        }
    }
}

function launch_posts_complete(PDO $db, array $posts): bool
{
    $ids = array_column($posts, 'external_id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $check = $db->prepare(
        "SELECT t.external_id
         FROM threads t JOIN categories c ON c.id = t.category_id JOIN users u ON u.id = t.user_id
         WHERE t.external_id IN ($placeholders)"
    );
    $check->execute($ids);
    // MySQL 的排序规则可能把不同编号视为相等，按原字符串核对每个编号。
    return array_diff($ids, $check->fetchAll(PDO::FETCH_COLUMN)) === [];
}

function import_launch_posts(PDO $db, array $posts, bool $newSite): array
{
    ensure_launch_schema($db);
    $db->beginTransaction();
    try {
        if (!$newSite && launch_posts_complete($db, $posts)) {
            $db->commit();
            return ['inserted' => 0, 'skipped' => count($posts)];
        }
        $authorId = null;
        $categoryIds = [];
        $insertCategory = $db->prepare('INSERT INTO categories (slug, name, sort_order) VALUES (?, ?, ?)');
        $findCategory = $db->prepare('SELECT id, is_active FROM categories WHERE slug = ? FOR UPDATE');
        $findThread = $db->prepare('SELECT id FROM threads WHERE external_id = ? LIMIT 1');
        $insertThread = $db->prepare(
            "INSERT INTO threads (title, content, user_id, category_id, status, is_anonymous, is_sticky, is_essence, external_id, created_at)
             VALUES (?, ?, ?, ?, 'normal', 0, ?, ?, ?, ?)"
        );
        $bumpCategory = $db->prepare('UPDATE categories SET thread_count = thread_count + 1 WHERE id = ?');
        $bumpUser = $db->prepare(
            'INSERT INTO user_stats (user_id, thread_count, reply_count, total_views, total_likes)
             VALUES (?, 1, 0, 0, 0)
             ON DUPLICATE KEY UPDATE thread_count = thread_count + 1, updated_at = CURRENT_TIMESTAMP'
        );
        $inserted = 0;
        $skipped = 0;
        $total = count($posts);
        foreach ($posts as $index => $post) {
            $findThread->execute([$post['external_id']]);
            if ($findThread->fetchColumn()) {
                $skipped++;
                continue;
            }
            $category = $post['category'];
            $slug = $category['slug'];
            if (!isset($categoryIds[$slug])) {
                $findCategory->execute([$slug]);
                $existing = $findCategory->fetch();
                if (!$existing) {
                    $insertCategory->execute([$slug, $category['name'], $category['sort']]);
                    $categoryIds[$slug] = (int) $db->lastInsertId();
                } elseif (!$existing['is_active']) {
                    throw new RuntimeException("栏目 {$slug} 已停用，未补发缺帖。");
                } else {
                    $categoryIds[$slug] = (int) $existing['id'];
                }
            }
            $authorId ??= launch_author_id($db);
            $createdAt = date('Y-m-d H:i:s', time() - ($total - 1 - $index));
            $insertThread->execute([
                $post['title'],
                $post['body'],
                $authorId,
                $categoryIds[$slug],
                $post['sticky'] ? 1 : 0,
                $post['essence'] ? 1 : 0,
                $post['external_id'],
                $createdAt,
            ]);
            if ($insertThread->rowCount() !== 1) {
                throw new RuntimeException("帖子 {$post['external_id']} 写入失败。");
            }
            $bumpCategory->execute([$categoryIds[$slug]]);
            $bumpUser->execute([$authorId]);
            $inserted++;
        }
        verify_launch_posts($db, $posts, $newSite);
        if ($inserted > 0) {
            $db->exec("DELETE FROM count_cache WHERE cache_key LIKE 'threads:%'");
        }
        $db->commit();
        return ['inserted' => $inserted, 'skipped' => $skipped];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function launch_revision_status(array|false $current, array $old, array $new): string
{
    if (!$current) {
        return 'missing';
    }
    if ($current['external_id'] !== $new['external_id'] || $current['username'] !== 'site_editor'
        || $current['status'] !== 'normal' || $current['slug'] !== $new['category']['slug']
        || !$current['is_active']) {
        return 'protected';
    }
    if ($current['title'] === $new['title'] && $current['content'] === $new['body']) {
        return 'unchanged';
    }
    if ($current['title'] !== $old['title'] || $current['content'] !== $old['body']) {
        return 'protected';
    }
    return 'ready';
}

function revise_launch_posts(PDO $db, array $posts, array $originals, bool $apply): void
{
    ensure_launch_schema($db);
    $targets = array_column($posts, null, 'external_id');
    foreach ($originals as $old) {
        if (!isset($targets[$old['external_id']]) || !is_string($old['title'] ?? null) || !is_string($old['body'] ?? null)) {
            throw new RuntimeException('修订清单必须包含本站同编号的原始标题和正文。');
        }
    }
    $find = $db->prepare(
        'SELECT t.id, t.external_id, t.title, t.content, t.status, u.username, c.slug, c.is_active
         FROM threads t JOIN users u ON u.id = t.user_id JOIN categories c ON c.id = t.category_id
         WHERE t.external_id = ?' . ($apply ? ' FOR UPDATE' : '')
    );
    $update = $apply ? $db->prepare('UPDATE threads SET title = ?, content = ? WHERE id = ?') : null;
    $report = [];
    if ($apply) {
        $db->beginTransaction();
    }
    try {
        foreach ($originals as $old) {
            $id = $old['external_id'];
            $new = $targets[$id];
            $find->execute([$id]);
            $row = $find->fetch();
            $status = launch_revision_status($row, $old, $new);
            $item = ['site' => $new['site'], 'external_id' => $id, 'status' => $status];
            if ($status === 'ready') {
                if ($apply) {
                    $update->execute([$new['title'], $new['body'], $row['id']]);
                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException("修订 {$id} 失败。");
                    }
                    $item['status'] = 'updated';
                } else {
                    foreach (['title', 'body'] as $field) {
                        if ($old[$field] !== $new[$field]) {
                            $item[$field] = ['before' => $old[$field], 'after' => $new[$field]];
                        }
                    }
                }
            }
            $report[] = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($apply) {
            $db->commit();
        }
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    echo implode("\n", $report) . "\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$onlySite = $argv[1] ?? '';
if ($argc === 2 && $onlySite === '--help') {
    echo <<<'HELP'
docker/forum-local seed-posts [站点]
    补齐缺帖。新站通过检查后发布，默认停售。已发布站的设置保持不变。
docker/forum-local seed-posts 站点 --preview-revisions - < 旧稿.jsonl
docker/forum-local seed-posts 站点 --apply-revisions - < 旧稿.jsonl
    用旧版首发文件或选中行作清单，每行须含 site、external_id、title、body。
    新稿取自当前首发文件。预览列出标题和正文差异。执行时重新核对旧稿。
    人工改稿、非正常帖、移栏帖及停用栏目的帖子受保护。缺帖不补发。
    可把 - 换成容器内的旧稿文件路径。

HELP;
    exit(0);
}
define('MVP_INIT', true);
require '/var/www/html/includes/platform.php';

$mode = $argv[2] ?? '';
if (($onlySite !== '' && !platform_site_slug($onlySite))
    || ($argc > 2 && ($argc !== 4 || $onlySite === '' || !in_array($mode, ['--preview-revisions', '--apply-revisions'], true)))) {
    fwrite(STDERR, "用法：seed-posts [站点 [--preview-revisions|--apply-revisions 旧稿.jsonl|-]]\n");
    exit(2);
}

$site = $onlySite;
try {
    $poolInclude = getenv('FORUM_SITE_POOL_INCLUDE');
    $poolEnabled = is_string($poolInclude) && $poolInclude !== '';
    if ($poolEnabled) {
        if (!str_starts_with($poolInclude, '/') || !is_file($poolInclude) || !is_readable($poolInclude)) {
            throw new RuntimeException('建站模块路径无效。');
        }
        require_once $poolInclude;
    }
    $sites = platform_sites($poolEnabled ? pool_sites() : []);
    $errors = $poolEnabled ? pool_site_errors() : [];
    $groups = launch_post_groups(launch_posts_path(), $onlySite);
    $inserted = $skipped = 0;
    foreach ($groups as $site => $posts) {
        validate_launch_group($posts);
        if (!isset($sites[$site]) && isset($errors[$site])) {
            throw new RuntimeException($errors[$site]);
        }
        if ($mode !== '') {
            if (!isset($sites[$site])) {
                throw new RuntimeException('修订只适用于已发布的受管站点。');
            }
            $originals = launch_post_groups($argv[3], $site)[$site];
            revise_launch_posts(platform_db($sites[$site]), $posts, $originals, $mode === '--apply-revisions');
            exit(0);
        }
        if (isset($sites[$site])) {
            $result = import_launch_posts(platform_db($sites[$site]), $posts, false);
        } elseif ($poolEnabled) {
            $result = pool_create_site($site, $posts[0]['site_name'], static fn (PDO $db): array => import_launch_posts($db, $posts, true));
        } else {
            throw new RuntimeException('不是已发布的受管站点。');
        }
        $inserted += $result['inserted'];
        $skipped += $result['skipped'];
        echo "{$site}: inserted={$result['inserted']} skipped={$result['skipped']}\n";
    }
    echo "total: inserted={$inserted} skipped={$skipped}\n";
} catch (Throwable $error) {
    $message = match (true) {
        $error instanceof PDOException => "数据库操作失败（SQLSTATE {$error->getCode()}）。",
        $error instanceof RuntimeException, $error instanceof InvalidArgumentException,
        $error instanceof DomainException, $error instanceof JsonException => $error->getMessage(),
        default => '导入失败。',
    };
    fwrite(STDERR, ($site === '' ? '' : "{$site}: ") . $message . "\n");
    exit(1);
}
