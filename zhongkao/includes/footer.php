<?php
/**
 * 通用底部组件 - Bootstrap 4.6.1 100%原生版
 * 完全基于Bootstrap官方sticky-footer示例重构
 * @version 4.0.0 - 100% Bootstrap Native
 */

// 防止直接访问
if (!defined('MVP_INIT')) {
    exit('Access denied');
}
?>

<!-- Bootstrap 4 Footer -->
<footer class="mt-auto py-4 bg-light border-top">
    <div class="container">
        <div class="text-center">
            <!-- Quick Links -->
            <nav class="mb-3">
                <a href="<?php echo getSubdirPath('/'); ?>" class="text-muted mx-2">
                    <i class="fas fa-home mr-1"></i>
                    <span class="d-none d-md-inline">首页</span>
                </a>
                
                <?php if (isLoggedIn()): ?>
                    <a href="<?php echo getSubdirPath('/user.php'); ?>" class="text-muted mx-2">
                        <i class="fas fa-user-cog mr-1"></i>
                        <span class="d-none d-md-inline">个人中心</span>
                    </a>
                    <a href="<?php echo getSubdirPath('/post.php'); ?>" class="text-muted mx-2">
                        <i class="fas fa-edit mr-1"></i>
                        <span class="d-none d-md-inline">发帖</span>
                    </a>
                <?php else: ?>
                    <a href="<?php echo getSubdirPath('/login.php?callback=' . urlencode($_SERVER['REQUEST_URI'])); ?>" class="text-muted mx-2">
                        <i class="fas fa-sign-in-alt mr-1"></i>
                        <span class="d-none d-md-inline">登录</span>
                    </a>
                    <a href="<?php echo getSubdirPath('/register.php?callback=' . urlencode($_SERVER['REQUEST_URI'])); ?>" class="text-muted mx-2">
                        <i class="fas fa-user-plus mr-1"></i>
                        <span class="d-none d-md-inline">注册</span>
                    </a>
                <?php endif; ?>
                
                <a href="#" onclick="scrollToTop(); return false;" class="text-muted mx-2">
                    <i class="fas fa-arrow-up mr-1"></i>
                    <span class="d-none d-md-inline">返回顶部</span>
                </a>
            </nav>
            
            <nav class="mb-3" aria-label="服务与帮助">
                <?php foreach (['/support.php' => '帮助与售后', '/legal/payment_refund_rules.html' => '购买与退款', '/legal/user_agreement.html' => '用户协议'] as $path => $label): ?>
                    <a class="mx-2" href="<?= safeOutput(getSubdirPath($path)) ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>

            <?php require __DIR__ . '/trust-nav.php'; ?>
            <div class="small text-muted">
                <p class="mb-2">
                    &copy; <?php echo date('Y'); ?> <?php echo safeOutput(getSiteConfig('site_name')); ?>
                </p>
                
                <p class="mb-2">
                    <a href="https://beian.miit.gov.cn" target="_blank" rel="noopener" class="text-muted">粤ICP备2024177834号-1</a>
                </p>
                
                <p class="mb-0 d-flex align-items-center justify-content-center">
                    <img src="<?php echo getSubdirPath('/assets/img/gongan.png'); ?>" 
                         alt="公安备案" 
                         width="16" height="17" class="mr-1">
                    <a href="https://beian.mps.gov.cn/#/query/webSearch?code=44030002005289" 
                       target="_blank" 
                       rel="noopener noreferrer" 
                       class="text-muted">
                        粤公网安备44030002005289号
                    </a>
                </p>
            </div>
        </div>
    </div>
</footer>

<!-- Bootstrap 4 JS (jQuery + Popper + Bootstrap) -->
<script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/jquery-3.5.1/jquery.slim.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/popper.js-1.16.1/popper.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/bootstrap-4.6.1/bootstrap.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>

<!-- Common JavaScript Functions -->
<script>
// Scroll to Top
function scrollToTop() {
    window.scrollTo({
        top: 0,
        behavior: 'smooth'
    });
}
</script>
