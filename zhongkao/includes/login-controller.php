<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

// 启动Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 如果已登录，重定向到首页
if (isLoggedIn()) {
    redirect(getSubdirPath('/'));
}

$error = '';
$success = '';

// 从HTTP Referer解析登录回调URL
function resolveLoginCallbackFromReferer() {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    
    if ($referer === '') {
        return '';
    }

    $parsed = parse_url($referer);
    
    if (!$parsed) {
        return '';
    }

    $current_host = $_SERVER['HTTP_HOST'] ?? '';
    if (isset($parsed['host']) && $parsed['host'] !== $current_host) {
        return '';
    }

    $path = $parsed['path'] ?? '';
    
    if ($path === '' || preg_match('~/(?:login|register)\.(?:php|html)(?:/|$)~i', $path)) {
        return '';
    }

    $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
    $candidate = $path . $query;

    $validated = validateCallbackUrl($candidate);
    if ($candidate !== '/' && $validated === '/') {
        return '';
    }

    return $validated;
}

$loginCallbackSessionKey = 'login_callback_url';

// 处理GET请求的回调URL
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $incoming = $_GET['callback'] ?? ($_GET['redirect'] ?? '');
    
    if ($incoming !== '') {
        $_SESSION[$loginCallbackSessionKey] = validateCallbackUrl($incoming);
    } else {
        $refererCandidate = resolveLoginCallbackFromReferer();
        if ($refererCandidate !== '') {
            $_SESSION[$loginCallbackSessionKey] = $refererCandidate;
        }
    }
}

// 处理POST请求的回调URL
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['redirect'])) {
    $postRedirect = trim((string)$_POST['redirect']);
    if ($postRedirect !== '') {
        $_SESSION[$loginCallbackSessionKey] = validateCallbackUrl($postRedirect);
    }
}

$redirect_url = $_SESSION[$loginCallbackSessionKey] ?? getSubdirPath('/');
if (preg_match('~/(?:login|register)\.(?:php|html)(?:/|$)~i', parse_url($redirect_url, PHP_URL_PATH) ?: '')) {
    $redirect_url = getSubdirPath('/');
    unset($_SESSION[$loginCallbackSessionKey]);
}

// 处理登录表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = '安全验证失败，请重新提交';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        
        $result = loginUser($username, $password);
        
        if ($result['success']) {
            $target = $redirect_url ?: getSubdirPath('/');
            unset($_SESSION[$loginCallbackSessionKey]);
            redirect($target);
        } else {
            $error = $result['error'];
        }
    }
}
