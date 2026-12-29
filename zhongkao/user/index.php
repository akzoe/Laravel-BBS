<?php
/**
 * 用户中心 - 主入口文件
 * 负责路由分发和公共逻辑
 */

define('MVP_INIT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

require_once __DIR__ . '/../includes/user-center-controller.php';

// 包含页面头部
require_once __DIR__ . '/common/header.php';

// 包含侧边栏
require_once __DIR__ . '/common/sidebar.php';

?>
<main class="mn main-content">
    <header class="member-heading user-header">
        <h1 class="user-title"><?= safeOutput($page_titles[$page]) ?></h1>
        <?php if ($creatorPage): ?>
            <a class="btn" href="<?= safeOutput(SUBDIR) ?>/post.html">发新帖</a>
        <?php else: ?>
            <a href="<?= safeOutput(memberUrl('threads')) ?>">进入创作中心</a>
        <?php endif; ?>
    </header>
<?php
// 显示消息提示
if ($message) {
    echo '<div class="alert alert-success" role="status">';
    echo '<span>' . safeOutput($message) . '</span>';
    echo '</div>';
}

if ($error) {
    echo '<div class="alert alert-error" role="alert">';
    echo '<span>' . safeOutput($error) . '</span>';
    echo '</div>';
}

// 包含页面内容
$page_file = __DIR__ . '/' . $page . '.php';
if ($loadFailed) {
    $retryUrl = safeOutput(memberUrl($page, max(1, (int)($_GET['p'] ?? 1))));
    echo '<div class="alert alert-error" role="alert">暂时无法加载' . safeOutput($page_titles[$page]) . '。<a href="' . $retryUrl . '">重试</a></div>';
} elseif (file_exists($page_file)) {
    require_once $page_file;
    if (isset($data['pages'])) require __DIR__ . '/common/pagination.php';
} else {
    echo '<p class="history-empty">页面不存在</p>';
}

// 主内容区结束
echo '</main>';

// 包含页面底部
require_once __DIR__ . '/common/footer.php';

