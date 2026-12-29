<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * 获取管理员用户信息
 * @param array|null $knownUser 已通过认证的用户记录
 * @return array|null
 */
function getAdminUser(?array $knownUser = null) {
    static $admin_user = null;

    if ($knownUser !== null) {
        $admin_user = $knownUser;
    }
    
    if ($admin_user === null) {
        $admin_user = getCurrentUser();
    }
    
    return $admin_user;
}
