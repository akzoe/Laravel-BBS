<?php
/**
 * 管理后台权限验证
 * 所有管理页面必须包含此文件
 * 
 * 安全检查：
 * 1. Session 验证
 * 2. 用户登录检查
 * 3. 管理员角色验证
 * 4. CSRF Token 验证（POST 请求）
 * 
 * @version 2.0
 * @date 2025-10-12
 */

// 防止直接访问
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// 启动 Session
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// 第一层：登录检查
// ============================================================
if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
    // 未登录，重定向到登录页
    $redirect_url = urlencode($_SERVER['REQUEST_URI']);
    header('Location: ' . rtrim(SITE_URL, '/') . '/login.php?redirect=' . $redirect_url);
    exit;
}

$admin_user_id = $_SESSION['user_id'];
$admin_read_snapshot = defined('ADMIN_READ_SESSION_RELEASE')
    && ADMIN_READ_SESSION_RELEASE
    && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
if ($admin_read_snapshot) {
    // Read-only admin pages only need their identity and the form token persisted
    // before database work. Buffer the response so logout or a concurrent session
    // replacement can still veto it before anything is sent.
    if (!isset($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['admin_csrf_token_time'] = time();
    }
    session_write_close();
}

$GLOBALS['adminSessionSnapshot'] = $admin_read_snapshot ? ['user_id' => (string) $admin_user_id] : null;

function adminSessionReleaseActive(): bool {
    return is_array($GLOBALS['adminSessionSnapshot'] ?? null);
}

function adminSessionSnapshotStillValid(): bool {
    $snapshot = $GLOBALS['adminSessionSnapshot'] ?? null;
    if (!is_array($snapshot)) {
        return true;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $currentUserId = session_status() === PHP_SESSION_ACTIVE
        ? (string) ($_SESSION['user_id'] ?? '')
        : '';
    $valid = $currentUserId !== '' && $currentUserId === $snapshot['user_id'];
    if (session_status() === PHP_SESSION_ACTIVE) {
        if ($valid) {
            session_write_close();
        } elseif ($currentUserId === '') {
            session_destroy();
        } else {
            // Logout followed by a login for another account owns this session now.
            session_write_close();
        }
    }
    return $valid;
}

function adminDestroySnapshottedSession(): void {
    global $admin_read_snapshot, $admin_user_id;
    if (!$admin_read_snapshot) {
        session_destroy();
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if ((string) ($_SESSION['user_id'] ?? '') === (string) $admin_user_id) {
        session_destroy();
    } else {
        session_write_close();
    }
}

// ============================================================
// 第二层：获取用户信息
// ============================================================
$pdo = getDatabase();
if (!$pdo) {
    die('数据库连接失败');
}

try {
    $restoreEmulation = false;
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $emulate = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
            if ($emulate === false || $emulate === 0) {
                $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
                $restoreEmulation = true;
            }
        }
    } catch (Throwable $e) {
        $restoreEmulation = false;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$admin_user_id]);
        $current_user = $stmt->fetch(PDO::FETCH_ASSOC);
    } finally {
        if ($restoreEmulation) {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
    }
    
    if (!$current_user) {
        // 用户不存在，清除 Session
        adminDestroySnapshottedSession();
        header('Location: ' . rtrim(SITE_URL, '/') . '/login.php?error=user_not_found');
        exit;
    }
    
} catch (PDOException $e) {
    writeLog('权限验证失败', 'error', ['error' => $e->getMessage()]);
    die('系统错误，请稍后重试');
}

// ============================================================
// 第三层：角色权限检查
// ============================================================
if ($current_user['role'] !== 'admin') {
    // 非管理员，拒绝访问
    writeLog('非法访问管理后台', 'warning', [
        'user_id' => $current_user['id'],
        'username' => $current_user['username'],
        'role' => $current_user['role'],
        'ip' => getClientIP()
    ]);
    
    http_response_code(403);
    die('
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <title>访问被拒绝</title>
            <style>
                body { font-family: Arial, sans-serif; text-align: center; padding: 50px; }
                h1 { color: #e74c3c; }
                p { color: #666; }
                a { color: #3498db; text-decoration: none; }
            </style>
        </head>
        <body>
            <h1>⛔ 访问被拒绝</h1>
            <p>您没有权限访问管理后台</p>
            <p><a href="' . rtrim(SITE_URL, '/') . '/">返回首页</a></p>
        </body>
        </html>
    ');
}

// ============================================================
// 第四层：账户状态检查
// ============================================================
if ($current_user['status'] !== 'active') {
    adminDestroySnapshottedSession();
    header('Location: ' . rtrim(SITE_URL, '/') . '/login.php?error=account_disabled');
    exit;
}

// ============================================================
// 第五层：CSRF Token 验证（POST 请求）
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 生成或获取 CSRF Token
    if (!isset($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['admin_csrf_token_time'] = time();
    }
    
    // 验证 Token
    $submitted_token = $_POST['csrf_token'] ?? '';
    
    if (empty($submitted_token)) {
        writeLog('CSRF Token 缺失', 'warning', [
            'user_id' => $current_user['id'],
            'action' => $_POST['action'] ?? 'unknown',
            'ip' => getClientIP()
        ]);
        
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'error' => 'CSRF Token 缺失'
        ]));
    }
    
    if (!hash_equals($_SESSION['admin_csrf_token'], $submitted_token)) {
        writeLog('CSRF Token 验证失败', 'warning', [
            'user_id' => $current_user['id'],
            'action' => $_POST['action'] ?? 'unknown',
            'ip' => getClientIP()
        ]);
        
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'error' => 'CSRF Token 无效'
        ]));
    }
    
    // 检查 Token 是否过期（1小时）
    $token_age = time() - ($_SESSION['admin_csrf_token_time'] ?? 0);
    if ($token_age > 3600) {
        unset($_SESSION['admin_csrf_token']);
        unset($_SESSION['admin_csrf_token_time']);
        
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'error' => 'CSRF Token 已过期，请刷新页面'
        ]));
    }
}

// ============================================================
// 权限验证通过
// ============================================================

// 复用本次请求已经验证并读取的管理员记录。
getAdminUser($current_user);

/**
 * 获取 CSRF Token
 * @return string
 */
function getAdminCSRFToken() {
    if (!isset($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['admin_csrf_token_time'] = time();
    }
    return $_SESSION['admin_csrf_token'];
}

/**
 * 输出 CSRF Token 隐藏字段
 * @return string
 */
function adminCSRFField() {
    $token = getAdminCSRFToken();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token) . '">';
}

/**
 * 检查操作权限
 * @param string $action 操作名称
 * @return bool
 */
function checkActionPermission($action) {
    global $admin_action_map;
    return is_string($action) && isset($admin_action_map[$action]);
}

// 记录管理员访问日志
writeLog('管理后台访问', 'info', [
    'user_id' => $current_user['id'],
    'username' => $current_user['username'],
    'page' => $_GET['page'] ?? 'dashboard',
    'ip' => getClientIP()
]);


