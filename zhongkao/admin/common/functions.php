<?php
/**
 * 管理后台公共函数库
 * 提供管理后台专用的辅助函数
 * 
 * @version 2.0
 * @date 2025-10-12
 */

// 防止直接访问
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

require_once __DIR__ . '/render.php';
require_once __DIR__ . '/notices.php';
require_once __DIR__ . '/json.php';

function adminPageDatabase(): PDO
{
    return getDatabase() ?? throw new PDOException('数据库连接失败');
}
