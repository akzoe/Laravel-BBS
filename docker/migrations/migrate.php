<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
require __DIR__ . '/apply.php';

if ($argc > 2 || ($argc === 2 && $argv[1] !== '--status')) {
    fwrite(STDERR, "用法  migrate.php [--status]\n");
    exit(2);
}

try {
    $config = [];
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException("缺少环境变量 {$key}。");
        }
        $config[$key] = $value;
    }
    $db = new PDO(
        "mysql:host={$config['DB_HOST']};dbname={$config['DB_NAME']};charset=utf8mb4",
        $config['DB_USER'],
        $config['DB_PASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    if ($argc === 2) {
        echo json_encode(migration_inspect($db, migration_scripts()), JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }
    $updated = apply_schema_migrations($db);
    echo $updated === [] ? "没有待执行的迁移。\n" : '已应用：' . implode(', ', $updated) . "\n";
} catch (PDOException $error) {
    fwrite(STDERR, "无法连接或更新数据库（SQLSTATE {$error->getCode()}）。\n");
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
