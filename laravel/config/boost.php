<?php

declare(strict_types=1);

use ForumBoost\ProjectRoutes;
use Laravel\Boost\Mcp\Tools\BrowserLogs;
use Laravel\Boost\Mcp\Tools\DatabaseConnections;
use Laravel\Boost\Mcp\Tools\DatabaseQuery;
use Laravel\Boost\Mcp\Tools\DatabaseSchema;
use Laravel\Boost\Mcp\Tools\GetAbsoluteUrl;
use Laravel\Boost\Mcp\Tools\LastError;
use Laravel\Boost\Mcp\Tools\ReadLogEntries;
use Laravel\Boost\Mcp\Tools\RecordRule;
use Laravel\Boost\Mcp\Tools\Tinker;

require_once dirname(__DIR__) . '/boost-tools/ProjectRoutes.php';

$databaseConfig = getenv('FORUM_BOOST_DB_CONFIG');
if (!is_string($databaseConfig) || $databaseConfig === '') {
    $home = getenv('HOME');
    $databaseConfig = (is_string($home) && $home !== '' ? $home : '') . '/.config/laravel-bbs/boost/database.php';
}
$databaseTools = is_file($databaseConfig)
    ? []
    : [DatabaseConnections::class, DatabaseQuery::class, DatabaseSchema::class];

return [
    'enabled' => true,
    'browser_logs_watcher' => false,
    'tinker_tool_enabled' => false,
    'mcp' => [
        'tools' => [
            'exclude' => [
                BrowserLogs::class,
                ...$databaseTools,
                GetAbsoluteUrl::class,
                LastError::class,
                ReadLogEntries::class,
                RecordRule::class,
                Tinker::class,
            ],
            'include' => [
                ProjectRoutes::class,
            ],
        ],
    ],
];
