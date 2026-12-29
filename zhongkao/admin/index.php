<?php
/**
 * 管理后台主入口文件
 * 路由中枢 - 分发所有请求
 * 
 * 基于 TDD 规范构建
 * @version 2.0
 * @date 2025-10-12
 */

// 定义初始化常量
define('ADMIN_INIT', true);
define('ADMIN_READ_SESSION_RELEASE',
    in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
    && !isset($_GET['action']));

// 引入配置文件
require_once __DIR__ . '/config.php';

// 引入权限验证（会自动检查登录和管理员权限）
require_once __DIR__ . '/common/auth.php';
if (adminSessionReleaseActive()) {
    ob_start(null, 0);
}

// 引入公共函数
require_once __DIR__ . '/common/functions.php';

// ============================================================
// 路由处理
// ============================================================

// 获取请求的页面
$page = $_GET['page'] ?? 'dashboard';

// 白名单验证
if (!in_array($page, $ADMIN_ALLOWED_PAGES)) {
    $page = 'dashboard';
}

// 获取消息（来自操作结果）
$message = $_GET['message'] ?? '';
$error = $_GET['error'] ?? '';

// ============================================================
// 处理特殊的 GET 请求（如文件下载）
// ============================================================
if (isset($_GET['action'])) {
    $action = $_GET['action'];
    
    // 只允许特定的 GET 操作
    if (isset($admin_get_actions[$action]) && checkActionPermission($action)) {
        $action_file = __DIR__ . '/actions/' . $admin_get_actions[$action];
        if (file_exists($action_file)) {
            require_once $action_file;
            exit;
        }
    }
}

// ============================================================
// POST 请求处理（业务逻辑）
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    
    // 验证操作权限
    if (!checkActionPermission($action)) {
        jsonResponse(false, '无效的操作');
    }
    
    // 根据操作类型分发到对应的处理文件
    if (isset($admin_action_map[$action])) {
        $action_file = __DIR__ . '/actions/' . $admin_action_map[$action];
        if (file_exists($action_file)) {
            require_once $action_file;
            exit;
        }
    }
    
    jsonResponse(false, '操作处理文件不存在');
}

// ============================================================
// 页面渲染
// ============================================================

// 包含页面头部
require_once __DIR__ . '/common/header.php';

// 侧边栏和仪表盘共用本次请求的待审核数量。
$pending_tasks = getPendingTasks();
require_once __DIR__ . '/common/sidebar.php';

// 主内容区
echo '<div class="admin-main-content">';

// 显示消息
if ($message) {
    echo showSuccessMessage($message);
}
if ($error) {
    echo showErrorMessage($error);
}

// 包含页面内容
$page_file = __DIR__ . '/pages/' . $page . '.php';
if (file_exists($page_file)) {
    try {
        require_once $page_file;
    } catch (PDOException $exception) {
        writeLog('后台页面数据读取失败', 'error', ['page' => $page, 'error' => $exception->getMessage()]);
        echo showErrorMessage('暂时无法读取页面数据，请稍后再试。');
    }
} else {
    echo '<div class="error-page">';
    echo '<h2>页面未找到</h2>';
    echo '<p>请求的页面不存在</p>';
    echo '<a href="?page=dashboard" class="btn btn-primary">返回仪表盘</a>';
    echo '</div>';
}

echo '</div>'; // .admin-main-content

// 包含页面底部
require_once __DIR__ . '/common/footer.php';

if (adminSessionReleaseActive()) {
    $rendered = (string) ob_get_clean();
    if (!adminSessionSnapshotStillValid()) {
        http_response_code(302);
        header('Location: ' . rtrim(SITE_URL, '/') . '/login.php?error=session_changed');
        exit;
    }
    echo $rendered;
}

