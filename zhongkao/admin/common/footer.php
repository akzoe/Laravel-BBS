<?php
/**
 * 管理后台页面底部
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}
?>
    </div> <!-- .admin-container -->
    
    <!-- Bootstrap 5.1.3 JS -->
    <script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>
    
    <!-- 管理后台脚本 -->
    <script src="<?php echo ADMIN_URL; ?>assets/js/admin.js?v=2.3"></script>
    
    <script>
    // CSRF Token（用于 AJAX 请求）
    const ADMIN_CSRF_TOKEN = '<?php echo getAdminCSRFToken(); ?>';
    const ADMIN_URL = '<?php echo ADMIN_URL; ?>';
    </script>
</body>
</html>


