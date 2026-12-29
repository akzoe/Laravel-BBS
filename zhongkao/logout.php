<?php
/**
 * MVP用户登出处理
 * 传统过程式编程 - 最小可行性产品
 */

define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

// 处理callback参数
$callback_url = $_GET['callback'] ?? '';

// 确定最终的重定向URL
$redirect_url = '';
if (!empty($callback_url)) {
    $redirect_url = validateCallbackUrl($callback_url, '');
}
if (empty($redirect_url)) {
    $redirect_url = getSubdirPath('/');
}

// 记录登出日志
if (isLoggedIn()) {
    writeLog("用户登出", 'info', [
        'user_id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'redirect_to' => $redirect_url
    ]);
}

// 销毁Session
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

// 重定向到指定地址
redirect($redirect_url);
?>
