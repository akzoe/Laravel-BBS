<?php
/**
 * 管理后台配置文件
 * 基于 TDD 规范构建
 * 
 * @version 2.0
 * @date 2025-10-12
 */

// 防止直接访问
if (!defined('ADMIN_INIT')) {
    define('ADMIN_INIT', true);
}

// 定义主配置常量
define('MVP_INIT', true);

// 引入主配置文件
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

// 引入缓存系统（如果存在）
if (file_exists(__DIR__ . '/../includes/cache.php')) {
    require_once __DIR__ . '/../includes/cache.php';
}

// 管理后台专用常量
define('ADMIN_PATH', __DIR__);
define('ADMIN_URL', rtrim(SITE_URL, '/') . '/admin/');
define('ADMIN_TITLE', '管理员后台');

// 缓存配置
define('CACHE_ENABLED', true);
define('CACHE_TTL_STATS', 300);        // 统计缓存5分钟
define('CACHE_TTL_TREND', 3600);       // 趋势缓存1小时
define('CACHE_TTL_PENDING_TASKS', 30);  // 待审核数量缓存30秒

// 分页设置
define('ADMIN_ITEMS_PER_PAGE', 20);

// 允许访问的页面列表（白名单）
$ADMIN_ALLOWED_PAGES = [
    'dashboard',      // 仪表盘
    'knowledge',      // 知识库管理
    'users',          // 用户管理
    'threads',        // 帖子管理
    'replies',        // 回复管理
    'categories',     // 栏目管理
    'invites',        // 邀请码管理
    'payments',       // 支付管理
    'content_stats',  // 经营统计
    'logs',           // 日志管理
    'site_settings'   // 站点设置
];

require_once __DIR__ . '/includes/action-map.php';
require_once __DIR__ . '/includes/identity.php';
require_once __DIR__ . '/includes/logging.php';
require_once __DIR__ . '/includes/stats.php';
