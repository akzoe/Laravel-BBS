<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 通用头部导航组件 - Bootstrap 4.6.1 优化版
 * 基于Bootstrap官方navbar-fixed + blog nav-scroller示例优化UI/UX
 * @version 5.0.0 - UI/UX Enhanced
 */

// 确保已加载必要函数
if (!function_exists('getCurrentUser')) {
    require_once __DIR__ . '/functions.php';
}

// 获取当前用户
$current_user = getCurrentUser();
$is_logged_in = !empty($current_user);
$viewer_is_admin = ($current_user['role'] ?? null) === 'admin';

// 面包屑配置
$breadcrumbs = $breadcrumbs ?? [];
$show_breadcrumb = !empty($breadcrumbs);

?>

<!-- Bootstrap 4 Fixed Navbar -->
<nav class="navbar navbar-expand-lg navbar-light bg-white fixed-top shadow-sm">
    <div class="container">
        <a class="navbar-brand forum-brand d-flex align-items-center py-0" href="<?= safeOutput(getSubdirPath('/')) ?>">
            <svg aria-hidden="true" width="34" height="34" viewBox="0 0 36 36" class="mr-2 flex-shrink-0">
                <rect width="36" height="36" rx="10" fill="#086653"/>
                <path fill="#fff" d="M8 10a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-9l-6 5v-5h-1a2 2 0 0 1-2-2Z"/>
                <path stroke="#086653" stroke-width="2" stroke-linecap="round" d="M13 14h10m-10 5h6"/>
            </svg>
            <span class="h5 mb-0 text-truncate"><?= safeOutput(getSiteConfig('site_name')) ?></span>
        </a>

        <!-- Mobile Toggle Button -->
        <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarMain" aria-controls="navbarMain" aria-expanded="false" aria-label="切换导航">
            <span class="navbar-toggler-icon"></span>
        </button>

        <!-- Navbar Content -->
        <div class="collapse navbar-collapse" id="navbarMain">
            <ul class="navbar-nav mr-auto">
                <!-- 左侧导航（预留） -->
            </ul>

            <!-- Right Side -->
            <form action="<?php echo getSubdirPath('/search-result.php'); ?>" method="GET" class="my-2 my-lg-0 mr-lg-3">
                <div class="input-group input-group-sm">
                    <input class="form-control" type="search" name="q" placeholder="搜索帖子..." aria-label="搜索帖子标题" maxlength="100" required
                           value="<?= is_string($_GET['q'] ?? null) ? safeOutput($_GET['q']) : '' ?>">
                    <div class="input-group-append">
                        <button class="btn" type="submit" aria-label="搜索">
                            <i class="fas fa-search"></i>
                        </button>
                    </div>
                </div>
            </form>

            <ul class="navbar-nav">
                <?php if ($is_logged_in): ?>
                    <!-- User Dropdown -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                            <img class="rounded-circle mr-1" 
                                     src="<?php echo !empty($current_user['avatar_url']) ? safeOutput($current_user['avatar_url']) : getSubdirPath('/assets/img/default_avatar.svg'); ?>" 
                                 alt="<?php echo safeOutput($current_user['username']); ?>"
                                 width="32" height="32">
                            <span class="d-none d-lg-inline"><?php echo safeOutput($current_user['username']); ?></span>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right" aria-labelledby="userDropdown">
                            <div class="dropdown-header">
                                <strong><?php echo safeOutput($current_user['username']); ?></strong>
                                <div class="small text-muted mt-1">
                                        <?php if ($viewer_is_admin): ?>
                                        <span class="badge badge-success badge-pill">管理员</span>
                                        <?php else: ?>
                                            普通会员
                                        <?php endif; ?>
                                </div>
                            </div>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item" href="<?php echo getSubdirPath('/user.php'); ?>">
                                <i class="fas fa-user-cog mr-2"></i>个人中心
                            </a>
                            <a class="dropdown-item" href="<?= getSubdirPath('/user.php?page=threads') ?>">
                                <i class="fas fa-file-alt mr-2" aria-hidden="true"></i>我的帖子
                            </a>
                            <a class="dropdown-item" href="<?= getSubdirPath('/user.php?page=notices') ?>">
                                <i class="fas fa-bell mr-2" aria-hidden="true"></i>站内提醒
                            </a>
                            <a class="dropdown-item" href="<?php echo getSubdirPath('/post.php'); ?>">
                                <i class="fas fa-edit mr-2"></i>发布帖子
                            </a>
                            <?php if ($viewer_is_admin): ?>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item" href="<?php echo getSubdirPath('/admin.php'); ?>">
                                    <i class="fas fa-cog mr-2"></i>管理后台
                                </a>
                            <?php endif; ?>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item text-danger" href="<?php echo getSubdirPath('/logout.php'); ?>">
                                <i class="fas fa-sign-out-alt mr-2"></i>退出登录
                            </a>
                        </div>
                    </li>
                <?php else: ?>
                    <!-- Login & Register Buttons -->
                    <li class="nav-item">
                        <a href="<?php echo getSubdirPath('/register.php?callback=' . urlencode($_SERVER['REQUEST_URI'])); ?>" class="btn btn-outline-success btn-sm mr-2">
                            注册
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="<?php echo getSubdirPath('/login.php?callback=' . urlencode($_SERVER['REQUEST_URI'])); ?>" class="btn btn-success btn-sm">
                                登录
                            </a>
                    </li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>

<!-- Breadcrumb Navigation (Compact) -->
<?php if ($show_breadcrumb): ?>
<div class="bg-light py-2 border-bottom">
    <div class="container">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb bg-transparent mb-0 py-0 px-0">
                <?php foreach ($breadcrumbs as $index => $crumb): ?>
                    <?php if (isset($crumb['url'])): ?>
                        <li class="breadcrumb-item">
                            <a href="<?php echo getSubdirPath($crumb['url']); ?>"><?php echo safeOutput($crumb['name']); ?></a>
                        </li>
                    <?php else: ?>
                        <li class="breadcrumb-item active" aria-current="page"><?php echo safeOutput($crumb['name']); ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ol>
        </nav>
    </div>
</div>
<?php endif; ?>
