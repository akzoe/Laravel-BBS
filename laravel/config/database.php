<?php

declare(strict_types=1);

$connections = [
    'sqlite' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ],
];
$default = 'sqlite';

$path = getenv('FORUM_BOOST_DB_CONFIG');
if (!is_string($path) || $path === '') {
    $home = getenv('HOME');
    $path = (is_string($home) && $home !== '' ? $home : '') . '/.config/laravel-bbs/boost/database.php';
}

if (is_file($path)) {
    $forum = require $path;
    if (!is_array($forum) || !isset($forum['driver'], $forum['database'])
        || !is_string($forum['driver']) || !is_string($forum['database'])) {
        throw new RuntimeException('FORUM_BOOST_DB_CONFIG must return a database connection array.');
    }
    $connections['forum'] = $forum;
    $default = 'forum';
}

return [
    'default' => $default,
    'connections' => $connections,
];
