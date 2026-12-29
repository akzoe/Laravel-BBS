<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
require './includes/platform.php';
require __DIR__ . '/admin.php';
require dirname(__DIR__) . '/migrations/fleet.php';
require dirname(__DIR__) . '/migrations/recovery.php';

umask(0077);
try {
    [$action, $names, $limit, $label] = fleet_options(array_slice($argv, 1));
    if ($label !== null) {
        recovery_run($action, $names[0], $label);
        exit(0);
    }
    exit(fleet_run($action, $names, $limit));
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, fleet_error($error) . "\n");
    exit(1);
}
