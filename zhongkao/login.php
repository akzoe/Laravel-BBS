<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/login-controller.php';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>用户登录 - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    <meta name="description" content="登录<?php echo safeOutput(getSiteConfig('site_name')); ?>">
    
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
        ['name' => '用户登录']
    ];
    require_once 'includes/forum-header.php';
    ?>
    
    <main class="container form-signin member-auth">
        <div id="main_message" class="bm member-panel">
            <header id="main_hnav" class="bm_h member-heading">
                <h1 id="login-title">用户登录</h1>
                <p><?= $forumName ?></p>
            </header>

            <!-- Body -->
            <div class="bm_c member-fields">
                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert">
                        <?php echo safeOutput($error); ?>
                        <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                <?php endif; ?>
                
                <?php if ($success): ?>
                    <div class="alert alert-success" role="alert">
                        <?php echo safeOutput($success); ?>
                    </div>
                <?php endif; ?>

                <!-- Login Form -->
                <form method="POST" aria-labelledby="login-title">
                    <?php echo getCSRFTokenField(); ?>
                    <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8'); ?>">
                    
                    <!-- Username -->
                    <div class="form-group">
                        <label for="username">用户名</label>
                        <input type="text" 
                               id="username" 
                               name="username" 
                               class="form-control form-control-lg"
                               required
                               placeholder="请输入用户名" 
                               value="<?php echo isset($_POST['username']) ? safeOutput($_POST['username']) : ''; ?>"
                               autocomplete="username"
                               autofocus>
                    </div>

                    <!-- Password -->
                    <div class="form-group">
                        <label for="password">密码</label>
                        <input type="password" 
                               id="password" 
                               name="password" 
                               class="form-control form-control-lg"
                               required
                               placeholder="请输入密码"
                               autocomplete="current-password">
                    </div>

                    <!-- Submit Button -->
                    <button type="submit" name="login" class="btn btn-success">
                        <i class="fas fa-sign-in-alt mr-2"></i>立即登录
                    </button>
                </form>
            </div>

            <!-- Footer -->
            <aside class="member-help">
                <a href="<?php echo getSubdirPath('/register.html') . (!empty($redirect_url) && $redirect_url !== '/' ? '?callback=' . urlencode($redirect_url) : ''); ?>" class="text-muted">
                    <i class="fas fa-user-plus mr-1"></i>有本站邀请码？注册账号
                </a>
                <a href="<?= getSubdirPath('/support.html?topic=account#create') ?>">忘记用户名或密码？提交账号求助</a>
            </aside>
        </div>
    </main>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
