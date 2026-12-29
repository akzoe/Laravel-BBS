<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

// 获取错误信息
$error_message = $_GET['message'] ?? '页面未找到';
$error_code = $_GET['code'] ?? 404;
$back_url = $_GET['back'] ?? getSubdirPath('/');
$current_user = getCurrentUser();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>错误 <?php echo safeOutput($error_code); ?> - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    
    <!-- Bootstrap 4.6.1 CSS -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/bootstrap-4.6.1/bootstrap.min.css')) ?>">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/font-awesome/6.0.0/css/all.min.css')) ?>">
    
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/green.css'); ?>">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        ['name' => '错误提示']
    ];
    require_once 'includes/forum-header.php';
    ?>
    
    <main class="container member-service">
            <h1>错误 <?php echo safeOutput($error_code); ?> · <?php echo safeOutput($error_message); ?></h1>
            <p>请核对页面地址，或返回首页查找相关内容。</p>
            <div class="member-actions">
                <a href="<?php echo safeOutput($back_url); ?>" class="btn btn-success">
                    <i class="fas fa-arrow-left mr-2"></i>返回上页
                </a>
                <a href="<?php echo getSubdirPath('/'); ?>" class="btn btn-outline-secondary">
                    <i class="fas fa-home mr-2"></i>返回首页
                </a>
            </div>
    </main>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
