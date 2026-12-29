<?php if (!defined('MVP_INIT')) { http_response_code(403); exit('Access denied'); } ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>错误 - <?= htmlspecialchars((string)(function_exists('getSiteConfig') ? getSiteConfig('site_name', '论坛') : '论坛')) ?></title>
    
    <!-- Font Awesome -->
    <?php $fontAwesomeStylesheet = defined('SUBDIR') ? SUBDIR . '/assets/font-awesome/6.0.0/css/all.min.css' : '/assets/font-awesome/6.0.0/css/all.min.css'; ?>
    <link href="<?= htmlspecialchars($fontAwesomeStylesheet, ENT_QUOTES, 'UTF-8') ?>" type="text/css" rel="stylesheet" />
    
    <!-- Green Theme CSS -->
    <?php $greenStylesheet = defined('SUBDIR') ? SUBDIR . '/assets/css/green.css' : (function_exists('getSubdirPath') ? getSubdirPath('/assets/css/green.css') : '/assets/css/green.css'); ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($greenStylesheet, ENT_QUOTES, 'UTF-8') ?>">
    <?php if (defined('SUBDIR') && in_array(substr($_SERVER['SCRIPT_NAME'] ?? '', strlen(SUBDIR)), ['/category.php', '/post.php', '/thread.php', '/user.php', '/user/index.php', '/redirect.php'], true)): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(SUBDIR, ENT_QUOTES, 'UTF-8') ?>/assets/css/forum.css">
    <?php endif; ?>
</head>
<body class="error-standalone-body">
    <div class="error-container">
        <div class="error-card">
            <div class="error-icon">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            
            <h1 class="error-title">
                <?php 
                $code = http_response_code();
                switch($code) {
                    case 404:
                        echo '页面不存在';
                        break;
                    case 403:
                        echo '访问被拒绝';
                        break;
                    case 500:
                        echo '服务器错误';
                        break;
                    default:
                        echo '发生错误';
                }
                ?>
            </h1>
            
            <p class="error-message">
                <?php 
                if (isset($message)) {
                    echo htmlspecialchars($message);
                } elseif (!function_exists('getDatabase') || !getDatabase()) {
                    echo '网站正在维护中，数据库服务暂时不可用。请稍后再试。';
                } else {
                    echo '抱歉，您访问的页面出现了问题。';
                }
                ?>
            </p>
            
            <div class="error-actions">
                <a href="javascript:history.back()" class="error-btn error-btn-secondary">
                    <i class="fas fa-arrow-left"></i> 返回上页
                </a>
                <a href="<?php echo (function_exists('getSubdirPath') ? getSubdirPath('/') : '/'); ?>" class="error-btn error-btn-primary">
                    <i class="fas fa-home"></i> 返回首页
                </a>
            </div>
        </div>
    </div>
</body>
</html>
