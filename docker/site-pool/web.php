<?php

declare(strict_types=1);

(function (): void {
    $cli = PHP_SAPI === 'cli';
    $slug = $cli ? getenv('FORUM_LOCAL_SITE') : explode('/', $_SERVER['REQUEST_URI'] ?? '', 3)[1] ?? '';
    if (!is_string($slug) || !preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $slug) || in_array($slug, ['zhongkao', 'sheying'], true)
        || !is_file('/pool-sites/' . $slug . '.json')) {
        http_response_code(404);
        exit(1);
    }
    try {
        $site = json_decode(file_get_contents('/pool-sites/' . $slug . '.json'), true, 16, JSON_THROW_ON_ERROR);
        if (!preg_match('/\A[a-f0-9]{24}\z/', $site['id']) || !preg_match('/\A[a-f0-9]{64}\z/', $site['password'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $site['aes'])) {
            throw new RuntimeException('Invalid site identity');
        }
        $database = 'site' . $site['id'];
        $user = 'web' . $site['id'];
        $db = new PDO("mysql:host=site-pool;dbname=$database;charset=utf8mb4", $user, $site['password'], [PDO::ATTR_TIMEOUT => 3]);
        $settings = $db->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('site_name', 'invite_code_price')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!isset($settings['site_name'], $settings['invite_code_price'])) {
            throw new RuntimeException('Incomplete site settings');
        }
        $origin = getenv('FORUM_PUBLIC_ORIGIN');
        if (!$origin) {
            throw new RuntimeException('Missing public origin');
        }
        $vars = [
            'SITE_URL' => $origin . '/' . $slug,
            'SITE_NAME' => $settings['site_name'], 'SITE_TITLE' => $settings['site_name'], 'INVITE_CODE_PRICE' => $settings['invite_code_price'],
            'DB_HOST' => 'site-pool', 'DB_NAME' => $database, 'DB_USER' => $user, 'DB_PASS' => $site['password'], 'AES_KEY' => $site['aes'],
        ];
        foreach ($vars as $key => $value) {
            if (!putenv("$key=$value") || (!$cli && !apache_setenv($key, $value)) || getenv($key) !== $value) {
                throw new RuntimeException('Site environment is unavailable');
            }
        }
        if (!$cli) {
            $path = sys_get_temp_dir() . '/forum-session-' . $site['id'];
            if ((!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) || !is_writable($path)
                || session_save_path($path) === false || session_name('ForumSite' . $site['id']) === false
                || ini_set('session.cookie_path', '/' . $slug . '/') === false || ini_set('session.use_strict_mode', '1') === false) {
                throw new RuntimeException('Site sessions are unavailable');
            }
        }
    } catch (Throwable $error) {
        http_response_code(503);
        if ($cli) {
            fwrite(STDERR, "无法加载本站配置。\n");
        }
        exit(1);
    }
})();
