<?php
/**
 * 管理后台页面头部
 * 包含导航栏和用户菜单
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$current_page = $_GET['page'] ?? 'dashboard';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo ADMIN_TITLE; ?></title>
    
    <!-- Bootstrap 5.1.3 CSS -->
    <link href="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/css/bootstrap-5.1.3/bootstrap.min.css', ENT_QUOTES, 'UTF-8') ?>" rel="stylesheet">
    
    <!-- FontAwesome -->
    <link href="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/font-awesome/6.0.0/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>" rel="stylesheet">
    
    <!-- 管理后台样式 -->
    <link rel="stylesheet" href="<?php echo ADMIN_URL; ?>assets/css/styles.css?v=2.2">
</head>
<body class="admin-body">
    
    <!-- 顶部导航栏 -->
    <nav class="admin-navbar" aria-label="站点和账号">
        <div class="navbar-brand">
            <i class="fas fa-tachometer-alt"></i>
            <span><?php echo ADMIN_TITLE; ?></span>
        </div>
        
        <div class="navbar-menu">
            <div class="navbar-item">
                <a href="<?php echo rtrim(SITE_URL, '/'); ?>/" target="_blank" class="nav-link">
                    <i class="fas fa-home"></i>
                    <span>前台首页</span>
                </a>
            </div>
            
            <div class="navbar-item">
                <div class="user-menu">
                    <button class="user-menu-btn" onclick="toggleUserMenu()">
                        <i class="fas fa-user-circle"></i>
                        <span><?php echo safeOutput($current_user['username']); ?></span>
                        <i class="fas fa-chevron-down"></i>
                    </button>
                    
                    <div class="user-dropdown" id="userDropdown">
                        <a href="?page=dashboard">
                            <i class="fas fa-tachometer-alt"></i> 仪表盘
                        </a>
                        <a href="<?php echo rtrim(SITE_URL, '/'); ?>/user.php" target="_blank">
                            <i class="fas fa-user"></i> 个人中心
                        </a>
                        <div class="dropdown-divider"></div>
                        <a href="<?php echo rtrim(SITE_URL, '/'); ?>/logout.php" class="text-danger">
                            <i class="fas fa-sign-out-alt"></i> 退出登录
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </nav>
    
    <!-- 主容器 -->
    <div class="admin-container">


