<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require_once __DIR__ . '/platform-core.php';
require_once __DIR__ . '/platform-settings.php';
require_once __DIR__ . '/platform-categories.php';
if (is_file('/opt/forum-cache/cache.php')) {
    require_once '/opt/forum-cache/cache.php';
}
