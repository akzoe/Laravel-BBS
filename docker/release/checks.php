<?php

declare(strict_types=1);

function release_origin_valid(string $origin, string $methods): bool
{
    if ($methods === '' && $origin === 'http://127.0.0.1:18480') {
        return true;
    }
    return preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[1-9][0-9]{0,4})?\z~', $origin) === 1
        && filter_var($origin, FILTER_VALIDATE_URL) !== false;
}

function release_check_database(PDO $db): array
{
    $expected = array_map(static fn(string $file): string => basename($file, '.sql'), migration_files());
    if ($db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN) !== $expected) {
        throw new RuntimeException('迁移版本不一致');
    }
    $settings = $db->query("SELECT setting_key, setting_value FROM site_settings
        WHERE setting_key IN ('site_name', 'invite_code_price', 'sales_enabled')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $price = $settings['invite_code_price'] ?? '';
    if (trim($settings['site_name'] ?? '') === '' || !preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/', $price)
        || trim($price, '0.') === ''
        || !in_array($settings['sales_enabled'] ?? null, ['0', '1'], true)) {
        throw new RuntimeException('站点设置不完整');
    }
    return $settings;
}

function release_check_page(string $slug, string $path, string $expected): string
{
    $context = stream_context_create(['http' => ['follow_location' => 0, 'timeout' => 2]]);
    $body = @file_get_contents("http://127.0.0.1/$slug/$path", false, $context);
    if ($body === false || !str_contains($body, $expected)) {
        throw new RuntimeException("页面异常 /$slug/$path");
    }
    return $body;
}
