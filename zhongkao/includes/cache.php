<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

if (!defined('CACHE_DIR')) {
    $cacheDirectory = getenv('FORUM_CACHE_DIR') ?: sys_get_temp_dir() . '/forum-admin-' . hash('sha256', __DIR__);
    define('CACHE_DIR', rtrim($cacheDirectory, '/') . '/');
}

function siteFileCachePath(string $key): ?string {
    if (!defined('CACHE_ENABLED') || !CACHE_ENABLED || !defined('DB_NAME') || !DB_NAME || !defined('SUBDIR')) {
        return null;
    }
    if (function_exists('env') && !filter_var(env('CACHE_ENABLED', true), FILTER_VALIDATE_BOOLEAN)) {
        return null;
    }
    return forumCacheFile(DB_NAME, SUBDIR, $key);
}

function forumCacheFile(string $database, string $subdir, string $key): string {
    return CACHE_DIR . hash('sha256', $database . "\0" . $subdir . "\0" . $key) . '.cache';
}

function pendingTasksCacheKey(): string {
    return 'pending_tasks';
}

function clearSiteFileCacheKey(string $key, string $database = DB_NAME, string $subdir = SUBDIR): bool {
    $filename = forumCacheFile($database, $subdir, $key);
    if (is_file($filename) && !@unlink($filename) && is_file($filename)) {
        return false;
    }
    return true;
}

function withFileCacheLock(string $key, callable $callback, string $database = DB_NAME, string $subdir = SUBDIR) {
    if (!defined('CACHE_DIR') || CACHE_DIR === '') {
        return $callback();
    }
    $lockPath = forumCacheFile($database, $subdir, $key) . '.lock';
    $directory = dirname($lockPath);
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        return $callback();
    }
    $handle = @fopen($lockPath, 'c');
    if (!is_resource($handle)) {
        return $callback();
    }
    $locked = false;
    try {
        $locked = @flock($handle, LOCK_EX);
        return $callback();
    } finally {
        if ($locked) {
            @flock($handle, LOCK_UN);
        }
        @fclose($handle);
    }
}

function clearPendingTasksCache(string $database = DB_NAME, string $subdir = SUBDIR): bool {
    try {
        $key = pendingTasksCacheKey();
        return withFileCacheLock(
            $key,
            static fn (): bool => clearSiteFileCacheKey($key, $database, $subdir),
            $database,
            $subdir
        );
    } catch (Throwable) {
        return false;
    }
}

function clearSiteFileCache(string $database = DB_NAME, string $subdir = SUBDIR): bool {
    $keys = ['dashboard_stats', ...array_map('trendCacheKey', ADMIN_TREND_PERIODS)];
    foreach ($keys as $key) {
        if (!clearSiteFileCacheKey($key, $database, $subdir)) {
            return false;
        }
    }
    return clearPendingTasksCache($database, $subdir);
}

function getFileCache($key) {
    $filename = siteFileCachePath($key);
    if (!$filename || !is_file($filename)) {
        return false;
    }
    $data = @file_get_contents($filename);
    $cache = $data ? json_decode($data, true) : null;
    if (!is_array($cache) || ($cache['key'] ?? null) !== $key || ($cache['expire'] ?? 0) <= time()) {
        return false;
    }
    return $cache['data'] ?? false;
}

function setFileCache($key, $data, $ttl = 300) {
    $filename = siteFileCachePath($key);
    if (!$filename || $ttl <= 0) {
        return false;
    }
    if (!is_dir(CACHE_DIR) && !@mkdir(CACHE_DIR, 0700, true) && !is_dir(CACHE_DIR)) {
        return false;
    }
    $json = json_encode(['key' => $key, 'data' => $data, 'expire' => time() + $ttl], JSON_PRESERVE_ZERO_FRACTION);
    if ($json === false) {
        return false;
    }
    $tempfile = $filename . '.tmp.' . bin2hex(random_bytes(8));
    if (@file_put_contents($tempfile, $json, LOCK_EX) === strlen($json) && @rename($tempfile, $filename)) {
        return true;
    }
    @unlink($tempfile);
    return false;
}
