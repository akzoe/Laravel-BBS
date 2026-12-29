<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * Start an auth session only when the request can already carry one.
 *
 * Anonymous page views do not need a PHP session. Starting one anyway creates
 * an empty session file (and a cookie) for every visitor, which makes PHP's
 * probabilistic session GC scan an ever-growing directory.
 */
function authSessionStartIfNeeded(): bool {
    static $guestSessionDeclined = false;

    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    if (session_status() !== PHP_SESSION_NONE) {
        return false;
    }

    $cookieSessionId = $_COOKIE[session_name()] ?? null;
    $cookieOnly = filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)
        && filter_var(ini_get('session.use_only_cookies'), FILTER_VALIDATE_BOOLEAN)
        && !filter_var(ini_get('session.use_trans_sid'), FILTER_VALIDATE_BOOLEAN);
    $hasSession = (is_string($cookieSessionId) && $cookieSessionId !== '') || session_id() !== '';
    if ($hasSession) {
        return session_start();
    }
    if ($guestSessionDeclined) {
        return false;
    }

    // Preserve unusual PHP session transports and cache limiters exactly.
    if (!$cookieOnly || strtolower((string) session_cache_limiter()) !== 'nocache') {
        return session_start();
    }

    // Match the headers PHP's default nocache limiter sends, without creating
    // a session or emitting Set-Cookie.
    if (!headers_sent()) {
        header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }
    $guestSessionDeclined = true;
    return false;
}

function isLoggedIn() {
    if (!authSessionStartIfNeeded()) {
        return false;
    }
    return isset($_SESSION["user_id"]) && !empty($_SESSION["user_id"]);
}

function getCurrentUser() {
    if (!authSessionStartIfNeeded()) {
        return null;
    }
    
    if (!isset($_SESSION["user_id"])) {
        return null;
    }
    
    $pdo = getDatabase();
    if (!$pdo) {
        return null;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT id, user_id, username, password, role, created_at, status, last_login_at, credit_score, avatar_url FROM users WHERE id = ?");
        $stmt->execute([$_SESSION["user_id"]]);
        return $stmt->fetch();
    } catch (PDOException $e) {
        error_log("获取用户信息失败: " . $e->getMessage());
        return null;
    }
}

/**
 * 检查当前用户是否为管理员
 * @return bool 是否为管理员
 */
function isAdmin() {
    $user = getCurrentUser();
    return $user && $user['role'] === 'admin';
}

/**
 * 用户登录函数
 * @param string $username 用户名
 * @param string $password 密码
 * @return array 登录结果
 */
function loginUser($username, $password) {
    $pdo = getDatabase();
    if (!$pdo) {
        return ['success' => false, 'error' => '暂时无法登录，请稍后再试。'];
    }
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user) {
            return ['success' => false, 'error' => '用户名或密码错误'];
        }

        if ($user['status'] === 'banned') {
            return ['success' => false, 'error' => '账号已被禁用。如有疑问，请在“帮助与售后”提交账号求助。'];
        }
        if ($user['status'] === 'pending') {
            return ['success' => false, 'error' => '账号正在审核，请稍后再试'];
        }

        if (!is_string($password) || !forumPasswordVerify($password, $user['password'])) {
            writeLog('用户登录失败', 'warning', ['username' => $username, 'reason' => 'password_mismatch']);
            return ['success' => false, 'error' => '用户名或密码错误'];
        }

        if (password_needs_rehash($user['password'], PASSWORD_ARGON2ID)) {
            $change = $pdo->prepare("UPDATE users SET password = ? WHERE id = ? AND BINARY password = ? AND status = 'active'");
            $change->execute([forumPasswordHash($password), $user['id'], $user['password']]);
            if ($change->rowCount() !== 1) {
                return ['success' => false, 'error' => '账号信息已变化，请重新登录'];
            }
        }

        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];

        try {
            $updateLogin = $pdo->prepare("UPDATE users SET last_login_at = NOW(), login_attempts = 0, locked_until = NULL WHERE id = ?");
            $updateLogin->execute([$user['id']]);
        } catch (PDOException $updateException) {
            error_log('更新登录信息失败: ' . $updateException->getMessage());
        }

        writeLog('用户登录成功', 'info', ['user_id' => $user['id'], 'username' => $user['username']]);
        return ['success' => true];
    } catch (PDOException $e) {
        error_log('登录失败: ' . $e->getMessage());
        return ['success' => false, 'error' => '登录失败，请稍后重试'];
    }
}

/**
 * 页面重定向函数
 */
function redirect($url) {
    header("Location: " . $url);
    exit();
}

/**
 * 验证CSRF令牌（向后兼容函数）
 * @param string $token 要验证的令牌
 * @param int $timeout 超时时间（秒）
 * @return bool 验证结果
 */
function verifyCSRFToken($token, $timeout = 3600) {
    if (session_status() == PHP_SESSION_NONE) {
        session_start();
    }
    
    // 检查会话中是否存在令牌
    if (!isset($_SESSION['csrf_token']) || !isset($_SESSION['csrf_token_time'])) {
        return false;
    }
    
    // 检查令牌是否过期
    if (time() - $_SESSION['csrf_token_time'] > $timeout) {
        unset($_SESSION['csrf_token']);
        unset($_SESSION['csrf_token_time']);
        return false;
    }
    
    // 使用hash_equals防止时序攻击
    $isValid = hash_equals($_SESSION['csrf_token'], $token);
    
    // 注意：不立即清除令牌，允许在同一会话中重复使用
    // 令牌会在超时后自动清除，或在生成新令牌时被替换
    
    return $isValid;
}
