<?php
if (!defined("MVP_INIT")) {
    die("Access denied");
}

// 引入缓存系统
if (file_exists(__DIR__ . '/cache.php')) {
    require_once __DIR__ . '/cache.php';
}

require_once __DIR__ . '/core_bootstrap.php';
require_once __DIR__ . '/site_settings.php';
require_once __DIR__ . '/auth_session.php';
require_once __DIR__ . '/security_crypto.php';
require_once __DIR__ . '/output_helpers.php';
require_once __DIR__ . '/forum-urls.php';
require_once __DIR__ . '/board-groups.php';
require_once __DIR__ . '/http_helpers.php';
require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/content_forum.php';
require_once __DIR__ . '/stats_reporting.php';
require_once __DIR__ . '/logging.php';
require_once __DIR__ . '/user_registration.php';
require_once __DIR__ . '/cache_helpers.php';
