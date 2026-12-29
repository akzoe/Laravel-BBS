<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 设置安全HTTP头部
 * 包括Content Security Policy (CSP)和其他安全头部
 */
function setSecurityHeaders() {
    // 防止页面被嵌入到iframe中（防止点击劫持）
    header('X-Frame-Options: DENY');
    
    // 防止MIME类型嗅探
    header('X-Content-Type-Options: nosniff');
    
    // 启用XSS保护
    header('X-XSS-Protection: 1; mode=block');
    
    // 强制HTTPS（如果在生产环境中使用HTTPS）
    // header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    
    // Content Security Policy (CSP)
    $csp_policy = [
        "default-src 'self'",
        "script-src 'self' 'unsafe-inline' 'unsafe-eval' cdn.jsdelivr.net cdnjs.cloudflare.com",
        "style-src 'self' 'unsafe-inline' cdn.jsdelivr.net cdnjs.cloudflare.com fonts.googleapis.com s1.pstatp.com",
        "font-src 'self' fonts.gstatic.com cdn.jsdelivr.net s1.pstatp.com",
        "img-src 'self' data: https:",
        "connect-src 'self'",
        "frame-src 'none'",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self' https://openapi.alipay.com https://mapi.alipay.com https://api.mch.weixin.qq.com"
    ];
    
    header('Content-Security-Policy: ' . implode('; ', $csp_policy));
    
    // 引用者策略
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

function getDatabase() {
    static $pdo = null;
    
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("数据库连接失败: " . $e->getMessage());
            return null;
        }
    }
    
    return $pdo;
}
