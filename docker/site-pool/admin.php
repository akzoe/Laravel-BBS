<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;
require_once dirname(__DIR__) . '/migrations/apply.php';

const POOL_WORK = '/pool-state/work';
const POOL_SITES = '/pool-state/sites';

function pool_record(string $path): array
{
    $json = @file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException('无法读取建站记录。');
    }
    $record = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($record)) {
        throw new RuntimeException('建站记录格式无效。');
    }
    return $record;
}

function pool_store(string $path, array $record): void
{
    $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $tmp = tempnam(POOL_WORK, '.writing-');
    if ($tmp === false || dirname($tmp) !== POOL_WORK) {
        throw new RuntimeException('建站目录不可写。');
    }
    try {
        if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
            throw new RuntimeException('无法保存建站记录。');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
}

function pool_defaults(): array
{
    $path = POOL_WORK . '/defaults.json';
    return is_file($path) ? pool_record($path) : [
        'site_name' => '本地论坛',
        'invite_code_price' => '2.00',
        'categories' => [['slug' => 'general', 'name' => '综合交流']],
    ];
}

function pool_save_defaults(string $name, string $price, array $categories): void
{
    $slugs = $names = [];
    foreach ($categories as $category) {
        if (!is_array($category) || !is_string($category['slug'] ?? null) || !is_string($category['name'] ?? null)) {
            throw new InvalidArgumentException('默认栏目必须包含标识和名称。');
        }
        $slugs[] = $category['slug'];
        $names[] = $category['name'];
    }
    pool_store(POOL_WORK . '/defaults.json', [
        'site_name' => platform_name($name),
        'invite_code_price' => platform_price($price),
        'categories' => platform_default_categories($slugs, $names),
    ]);
}

function pool_admin_entry(string $database): stdClass
{
    return (object) ['host' => 'site-pool', 'database' => $database, 'user' => 'pool_admin', 'password_file' => '/pool-auth/admin'];
}

function pool_available_slug(string $slug): bool
{
    return platform_site_slug($slug)
        && !in_array($slug, ['zhongkao', 'sheying', 'cgi-bin', 'icons', 'server-info', 'server-status'], true);
}

function pool_valid_identity(array $record): bool
{
    foreach (['id' => 24, 'password' => 64, 'aes' => 64] as $key => $size) {
        $value = $record[$key] ?? null;
        if (!is_string($value) || strlen($value) !== $size || !preg_match('/\A[a-f0-9]+\z/', $value)) {
            return false;
        }
    }
    return true;
}

function pool_scan_sites(string $directory, array $fixed): array
{
    $sites = $errors = $owners = [];
    foreach ($fixed as $slug => $site) {
        if (strtolower(rtrim($site->host, '.')) === 'site-pool') {
            $owners[strtolower($site->database)] = $slug;
        }
    }
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isDot()) {
            continue;
        }
        $slug = $entry->getBasename('.json');
        if ($entry->getFilename() !== $slug . '.json' || !pool_available_slug($slug) || isset($fixed[$slug])) {
            $errors[mb_scrub($slug, 'UTF-8')] = '站点文件名无效或路径已保留。';
            continue;
        }
        if ($entry->isLink() || !$entry->isFile()) {
            $errors[$slug] = '站点记录不是普通文件。';
            continue;
        }
        try {
            $record = pool_record($entry->getPathname());
        } catch (JsonException | RuntimeException $error) {
            $errors[$slug] = '站点记录损坏或不可读。';
            continue;
        }
        if (!pool_valid_identity($record)) {
            $errors[$slug] = '站点身份记录不完整或格式错误。';
            continue;
        }
        $database = 'site' . $record['id'];
        if (isset($owners[$database])) {
            $owner = $owners[$database];
            if (!isset($fixed[$owner])) {
                unset($sites[$owner]);
                $errors[$owner] = '多个站点指向同一数据库。';
            }
            $errors[$slug] = '多个站点指向同一数据库。';
            continue;
        }
        $owners[$database] = $slug;
        $sites[$slug] = pool_admin_entry($database);
    }
    ksort($sites);
    ksort($errors);
    return [$sites, $errors];
}

function pool_inventory(bool $refresh = false): array
{
    static $inventory = null;
    if ($refresh || $inventory === null) {
        $inventory = pool_scan_sites(POOL_SITES, getenv('FORUM_PLATFORM_SITES') ? platform_sites() : []);
    }
    return $inventory;
}

function pool_sites(): array
{
    return pool_inventory(true)[0];
}

function pool_site_errors(): array
{
    return pool_inventory()[1];
}

function pool_check_pending_owner(string $pending, string $id): void
{
    foreach (getenv('FORUM_PLATFORM_SITES') ? platform_sites() : [] as $site) {
        if (strtolower(rtrim($site->host, '.')) === 'site-pool' && strtolower($site->database) === 'site' . $id) {
            throw new RuntimeException('待建站数据库已由固定站使用。');
        }
    }
    foreach ([POOL_SITES . '/*.json', POOL_WORK . '/pending-*.json'] as $pattern) {
        $paths = glob($pattern);
        if ($paths === false) {
            throw new RuntimeException('无法检查站点目录。');
        }
        foreach ($paths as $path) {
            if ($path === $pending || is_link($path) || !is_file($path)) {
                continue;
            }
            try {
                $other = pool_record($path);
            } catch (JsonException | RuntimeException) {
                continue;
            }
            if (($other['id'] ?? null) === $id) {
                throw new RuntimeException('待建站与其他站点共用数据库。');
            }
        }
    }
}

function pool_grant_login(PDO $db, array $record): void
{
    if (!pool_valid_identity($record) || 'site' . $record['id'] !== $db->query('SELECT DATABASE()')->fetchColumn()) {
        throw new RuntimeException('站点记录和数据库不匹配。');
    }
    $grant = $db->prepare('CALL pool_control.enable_site_login(?, ?)');
    $grant->execute([$record['id'], $record['password']]);
    $grant->closeCursor();
}

function pool_create_site(string $slug, ?string $launchName = null, ?callable $import = null): ?array
{
    if (!pool_available_slug($slug) || (getenv('FORUM_PLATFORM_SITES') && isset(platform_sites()[$slug]))) {
        throw new InvalidArgumentException('此路径无效或已保留。');
    }
    if (($launchName === null) !== ($import === null)) {
        throw new InvalidArgumentException('首发站必须同时提供站名和导入步骤。');
    }
    $lock = fopen(POOL_WORK . '/create.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('无法锁定建站目录。');
    }
    try {
        $published = POOL_SITES . '/' . $slug . '.json';
        if (file_exists($published) || is_link($published)) {
            throw new DomainException('此站已发布，不能覆盖。');
        }
        $db = platform_db(pool_admin_entry('pool_control'));
        $pending = POOL_WORK . '/pending-' . $slug . '.json';
        if (is_link($pending) || (file_exists($pending) && !is_file($pending))) {
            throw new RuntimeException('待建站记录不是普通文件。');
        }
        if (!is_file($pending)) {
            $id = bin2hex(random_bytes(12));
            $exists = $db->prepare('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?');
            $exists->execute(['site' . $id]);
            if ($exists->fetchColumn()) {
                throw new RuntimeException('已分配的数据库标识不可用，请重试。');
            }
            $defaults = pool_defaults();
            if ($launchName !== null) {
                $defaults['site_name'] = platform_name($launchName);
                $defaults['categories'] = [];
            }
            pool_store($pending, [
                'id' => $id, 'password' => bin2hex(random_bytes(32)), 'aes' => bin2hex(random_bytes(32)),
                'defaults' => $defaults, 'launch' => $import !== null,
            ]);
        }
        $record = pool_record($pending);
        if (!pool_valid_identity($record) || !is_array($record['defaults']['categories'] ?? null)) {
            throw new RuntimeException('待建站记录损坏。');
        }
        if (($record['launch'] ?? false) !== ($import !== null)) {
            throw new DomainException('请沿用原建站方式续跑，不能切换平台建站与首发导入。');
        }
        pool_check_pending_owner($pending, $record['id']);
        $database = 'site' . $record['id'];
        $db->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4");
        $db = platform_db(pool_admin_entry($database));
        apply_schema_migrations($db);
        $defaults = $record['defaults'];
        $readSettings = "SELECT setting_key, setting_value FROM site_settings
                         WHERE setting_key IN ('site_name', 'invite_code_price', 'sales_enabled')";
        $db->beginTransaction();
        try {
            $current = $db->query($readSettings . ' FOR UPDATE')->fetchAll(PDO::FETCH_KEY_PAIR);
            $name = platform_name($current['site_name'] ?? $defaults['site_name']);
            $price = platform_price($current['invite_code_price'] ?? $defaults['invite_code_price']);
            save_site_settings($db, $name, $price, '0');
            $category = $db->prepare('INSERT INTO categories (slug, name, sort_order) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
            foreach ($defaults['categories'] as $position => $row) {
                $category->execute([$row['slug'], $row['name'], $position]);
            }
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        $result = $import === null ? null : $import($db);
        $settings = $db->query($readSettings)->fetchAll(PDO::FETCH_KEY_PAIR);
        if (($settings['sales_enabled'] ?? null) !== '0'
            || ($settings['site_name'] ?? null) !== $name || ($settings['invite_code_price'] ?? null) !== $price) {
            throw new RuntimeException('建站设置检查失败，未发布。');
        }
        pool_grant_login($db, $record);
        if (!rename($pending, $published)) {
            throw new RuntimeException('站点未发布，可用同一路径重试。');
        }
        return $result;
    } finally {
        fclose($lock);
    }
}
