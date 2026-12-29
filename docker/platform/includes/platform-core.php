<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function read_platform_secret(string $path): string
{
    if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
        throw new RuntimeException('Secret path must be an absolute file path');
    }
    $contents = @file_get_contents($path, false, null, 0, 4097);
    if ($contents === false || strlen($contents) > 4096 || rtrim($contents, "\r\n") === '') {
        throw new RuntimeException('Secret file is unavailable or invalid');
    }
    return rtrim($contents, "\r\n");
}

function platform_site_slug(string $slug): bool
{
    return preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $slug) === 1;
}

function platform_sites(array $published_sites = []): array
{
    $entries = json_decode(getenv('FORUM_PLATFORM_SITES') ?: '', false, 16, JSON_THROW_ON_ERROR);
    if (!$entries instanceof stdClass || !(array) $entries) {
        throw new RuntimeException('Expected a non-empty site allowlist');
    }
    foreach ($published_sites as $slug => $site) {
        if (!is_string($slug) || !platform_site_slug($slug) || property_exists($entries, $slug)) {
            throw new RuntimeException('Invalid or conflicting published site slug');
        }
        $entries->{$slug} = $site;
    }
    $sites = $databases = [];
    foreach ($entries as $slug => $entry) {
        if (!platform_site_slug($slug)
            || !$entry instanceof stdClass
            || !is_string($entry->host ?? null) || !preg_match('/\A[a-z0-9][a-z0-9.-]{0,252}\z/i', $entry->host)
            || !is_string($entry->database ?? null) || !preg_match('/\A[a-z0-9_]{1,64}\z/i', $entry->database)
            || !is_string($entry->user ?? null) || $entry->user === ''
            || !is_string($entry->password_file ?? null) || !str_starts_with($entry->password_file, '/')) {
            throw new RuntimeException('Invalid site allowlist entry');
        }
        $database_key = strtolower(rtrim($entry->host, '.') . '/' . $entry->database);
        if (isset($databases[$database_key])) {
            throw new RuntimeException('Two sites use the same database');
        }
        $databases[$database_key] = true;
        $sites[$slug] = $entry;
    }
    return $sites;
}

function platform_next_user_id(PDO $db): int
{
    if ($db->exec("UPDATE forum_sequences
        SET value = LAST_INSERT_ID(GREATEST(value, (SELECT COALESCE(MAX(user_id), 0) FROM users)) + 1)
        WHERE name = 'user_id'") !== 1) {
        throw new RuntimeException('用户编号未初始化');
    }
    return (int) $db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
}

function platform_db(stdClass $site): PDO
{
    return new PDO(
        "mysql:host={$site->host};dbname={$site->database};charset=utf8mb4",
        $site->user,
        read_platform_secret($site->password_file),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 3,
        ]
    );
}

function platform_clear_pending_tasks_cache(PDO $db, string $site): void
{
    if (!platform_site_slug($site) || !function_exists('clearPendingTasksCache')) {
        return;
    }
    try {
        $database = $db->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable) {
        return;
    }
    if (is_string($database) && $database !== '') {
        clearPendingTasksCache($database, '/' . $site);
    }
}
