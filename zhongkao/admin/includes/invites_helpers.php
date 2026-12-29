<?php
/**
 * 邀请码管理辅助函数库
 * 原子级函数，每个函数只做一件事
 * 
 * @version 3.0 (Atomic Refactoring)
 * @date 2025-10-13
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// ============================================================================
// 数据获取函数 (Data Functions)
// ============================================================================

require_once __DIR__ . '/invites_data.php';
require_once __DIR__ . '/invites_render.php';
