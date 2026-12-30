<?php
/**
 * MVP系统配置文件
 * 传统过程式编程 - 最小可行性产品配置
 */

// 防止直接访问
if (!defined('MVP_INIT')) {
    define('MVP_INIT', true);
}

// 加载环境变量
require_once __DIR__ . '/includes/env_loader.php';

// 错误报告设置（生产环境配置）
error_reporting(0);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// 时区设置
date_default_timezone_set('Asia/Shanghai');

// 站点基础配置 - 从.env文件读取，无默认值
define('SITE_NAME', env('SITE_NAME'));
define('SITE_TITLE', env('SITE_TITLE')); // 站点标题
define('SITE_KEYWORDS', env('SITE_KEYWORDS')); // 站点关键词
define('SITE_URL', env('SITE_URL'));
define('SITE_DESCRIPTION', env('SITE_DESCRIPTION'));

// 定义子目录路径（用于静态资源）
// 从SITE_URL中提取路径部分，例如: http://localhost:8080/zhongkao/ -> /zhongkao
$parsed_url = parse_url(SITE_URL);
define('SUBDIR', isset($parsed_url['path']) ? rtrim($parsed_url['path'], '/') : '');

// 数据库配置 (MySQL 5.7) - 从.env文件读取，无默认值
define('DB_HOST', env('DB_HOST'));
define('DB_NAME', env('DB_NAME'));
define('DB_USER', env('DB_USER'));
define('DB_PASS', env('DB_PASS'));

define('SITE_LOG_DIR', __DIR__ . '/logs/' . hash('sha256', DB_NAME . "\0" . SUBDIR) . '/');
if (!is_dir(SITE_LOG_DIR)) {
    mkdir(SITE_LOG_DIR, 0700, true);
}
ini_set('error_log', SITE_LOG_DIR . 'php_errors.log');

// 邀请码配置
define('INVITE_CODE_PRICE', env('INVITE_CODE_PRICE')); // 邀请码价格（元）
define('INVITE_CODE_LENGTH', env('INVITE_CODE_LENGTH'));   // 邀请码长度

// 支付配置
define('PAYMENT_TIMEOUT', env('PAYMENT_TIMEOUT')); // 支付超时时间（秒）15分钟

// AES加密配置 - 从.env文件读取，无默认值
define('AES_KEY', env('AES_KEY')); // AES加密密钥
define('AES_CIPHER', 'AES-256-CBC'); // AES加密算法（使用更安全的CBC模式）

// ==================== 五大支付模块配置 ====================

// ==================================================
// 支付宝统一配置 (PC和H5共用同一套密钥)
// ==================================================
// 说明: 优先读取统一配置ALIPAY_APP_ID/PRIVATE_KEY/PUBLIC_KEY
//      若不存在则回退到H5配置(向后兼容)
define('ALIPAY_APP_ID', env('ALIPAY_APP_ID', env('ALIPAY_H5_APP_ID')));                // 统一的支付宝应用ID
define('ALIPAY_PRIVATE_KEY', env('ALIPAY_PRIVATE_KEY', env('ALIPAY_H5_PRIVATE_KEY'))); // 统一的应用私钥(RSA2)
define('ALIPAY_PUBLIC_KEY', env('ALIPAY_PUBLIC_KEY', env('ALIPAY_H5_PUBLIC_KEY')));    // 统一的支付宝公钥(RSA2)

// 支付宝H5支付模块 (alipay_h5) - 手机端浏览器内支付
// 技术实现: 调用 /github/dedemao/alipay-master/wap.php
define('ALIPAY_H5_APP_ID', ALIPAY_APP_ID);                        // $appid - 支付宝应用ID (指向统一配置)
define('ALIPAY_H5_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);              // $rsaPrivateKey - 应用私钥（RSA2）(指向统一配置)
define('ALIPAY_H5_PUBLIC_KEY', ALIPAY_PUBLIC_KEY);                // 支付宝公钥 (指向统一配置)
define('ALIPAY_H5_NOTIFY_URL', SITE_URL . '/payment_notify.php');
define('ALIPAY_H5_RETURN_URL', SITE_URL . '/payment_return.php'); // $returnUrl - 同步回调地址
define('ALIPAY_H5_SIGN_TYPE', 'RSA2');                            // $signType - 签名算法类型
define('ALIPAY_H5_SDK_PATH', 'github/dedemao/alipay-master/wap.php');

// 支付宝PC扫码支付模块 (alipay_pc) - 电脑端扫码支付
// 技术实现: 调用 github/dedemao/alipay-master/pc.php
define('ALIPAY_PC_APP_ID', ALIPAY_APP_ID);                        // $appid - 支付宝应用ID (指向统一配置)
define('ALIPAY_PC_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);              // $rsaPrivateKey - 应用私钥（RSA2）(指向统一配置)
define('ALIPAY_PC_PUBLIC_KEY', ALIPAY_PUBLIC_KEY);                // 支付宝公钥 (指向统一配置)
define('ALIPAY_PC_NOTIFY_URL', SITE_URL . '/payment_notify.php');
define('ALIPAY_PC_RETURN_URL', SITE_URL . '/payment_return.php'); // $returnUrl - 同步回调地址
define('ALIPAY_PC_SIGN_TYPE', 'RSA2');                            // $signType - 签名算法类型
define('ALIPAY_PC_SDK_PATH', 'github/dedemao/alipay-master/pc.php');

// ==================================================
// 微信支付统一配置 (H5、PC、公众号共用)
// ==================================================
// 说明: 优先读取统一配置WECHAT_APP_ID/MCH_ID/API_KEY/APP_KEY
//      若不存在则回退到H5配置(向后兼容)
define('WECHAT_APP_ID', env('WECHAT_APP_ID', env('WECHAT_H5_APP_ID')));       // 统一的微信应用ID
define('WECHAT_MCH_ID', env('WECHAT_MCH_ID', env('WECHAT_H5_MCH_ID')));       // 统一的微信商户号
define('WECHAT_API_KEY', env('WECHAT_API_KEY', env('WECHAT_H5_API_KEY')));    // 统一的微信商户密钥
define('WECHAT_APP_KEY', env('WECHAT_APP_KEY', env('WECHAT_H5_APP_KEY')));    // 统一的微信应用密钥

// 微信H5支付模块 (wechat_h5) - 手机端浏览器内支付
// 技术实现: 调用 /github/dedemao/weixinPay-master/h5.php
define('WECHAT_H5_APPID', WECHAT_APP_ID);                            // $appid - 微信应用ID (指向统一配置)
define('WECHAT_H5_MCHID', WECHAT_MCH_ID);                            // $mchid - 微信商户号 (指向统一配置)
define('WECHAT_H5_API_KEY', WECHAT_API_KEY);                         // $apiKey - 微信商户密钥 (指向统一配置)
define('WECHAT_H5_APP_KEY', WECHAT_APP_KEY);                                  // $appKey - 微信应用密钥
define('WECHAT_H5_NOTIFY_URL', SITE_URL . '/payment_notify.php');
define('WECHAT_H5_RETURN_URL', SITE_URL . '/github/dedemao/weixinPay-master/h5.php?from_wechat=1'); // $returnUrl - 同步回调地址
define('WECHAT_H5_WAP_URL', env('WECHAT_H5_WAP_URL'));              // $wapUrl - WAP网站URL地址
define('WECHAT_H5_WAP_NAME', env('WECHAT_H5_WAP_NAME'));                           // $wapName - WAP网站名
define('WECHAT_H5_SDK_PATH', 'github/dedemao/weixinPay-master/h5.php');

// 微信支付证书配置（所有微信支付模块共用）
define('WECHAT_CERT_PATH', __DIR__ . '/' . env('WECHAT_CERT_PATH'));     // 证书文件路径
define('WECHAT_CERT_KEY_PATH', __DIR__ . '/' . env('WECHAT_CERT_KEY_PATH')); // 证书密钥文件路径
define('WECHAT_CERT_P12_PATH', __DIR__ . '/' . env('WECHAT_CERT_P12_PATH')); // P12证书文件路径
define('WECHAT_CERT_PASSWORD', env('WECHAT_CERT_PASSWORD'));                               // 证书密码
define('WECHAT_CERT_SERIAL_NO', env('WECHAT_CERT_SERIAL_NO')); // 证书序列号

// 微信PC扫码支付模块 (wechat_pc) - 电脑端扫码支付
// 技术实现: 调用 /github/dedemao/weixinPay-master/native-v3.php
define('WECHAT_PC_APPID', WECHAT_APP_ID);                            // $appid - 微信应用ID (指向统一配置)
define('WECHAT_PC_MCHID', WECHAT_MCH_ID);                            // $mchid - 微信商户号 (指向统一配置)
define('WECHAT_PC_API_KEY', WECHAT_API_KEY);                                  // $apiKey - 微信商户密钥
define('WECHAT_PC_NOTIFY_URL', SITE_URL . '/payment_notify.php');
define('WECHAT_PC_RETURN_URL', SITE_URL . '/payment_return.php'); // $returnUrl - 同步回调地址
define('WECHAT_PC_SDK_PATH', 'github/dedemao/weixinPay-master/native-v3.php');

// 微信公众号支付模块 (wechat_official) - 微信公众号内支付
// 技术实现: 调用 github/dedemao/weixinPay-master/jsapi-v3.php
define('WECHAT_OFFICIAL_APPID', WECHAT_APP_ID);                      // $appid - 微信公众号应用ID (指向统一配置)
define('WECHAT_OFFICIAL_MCHID', WECHAT_MCH_ID);                      // $mchid - 微信商户号 (指向统一配置)
define('WECHAT_OFFICIAL_API_KEY', WECHAT_API_KEY);                   // $apiKey - 微信商户密钥 (指向统一配置)
define('WECHAT_OFFICIAL_APP_KEY', WECHAT_APP_KEY);                            // $appKey - 微信应用密钥
define('WECHAT_OFFICIAL_NOTIFY_URL', SITE_URL . '/payment_notify.php');
define('WECHAT_OFFICIAL_RETURN_URL', SITE_URL . '/payment_return.php'); // $returnUrl - 同步回调地址
define('WECHAT_OFFICIAL_SDK_PATH', 'github/dedemao/weixinPay-master/jsapi-v3.php');

// 支付宝查询模块配置（使用统一配置）
define('ALIPAY_QUERY_APPID', ALIPAY_APP_ID);                     // $appid - 查询用的应用ID (统一配置)
define('ALIPAY_QUERY_RSA_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);      // $rsaPrivateKey - 查询用的私钥 (统一配置)
define('ALIPAY_QUERY_SIGN_TYPE', 'RSA2');                         // $signType - 查询签名算法

// 微信查询模块配置（使用统一配置）
define('WECHAT_QUERY_APPID', WECHAT_APP_ID);                      // $appid - 查询用的应用ID (统一配置)
define('WECHAT_QUERY_MCHID', WECHAT_MCH_ID);                      // $mchid - 查询用的商户号 (统一配置)
define('WECHAT_QUERY_API_KEY', WECHAT_API_KEY);                // $apiKey - 查询用的API密钥

// ==================== 兼容性配置（保持向后兼容） ====================
// 支付宝通用配置（向后兼容别名）
// 注意: ALIPAY_APP_ID/PRIVATE_KEY/PUBLIC_KEY 已在上方定义为统一配置,此处仅定义回调URL别名
define('ALIPAY_NOTIFY_URL', ALIPAY_H5_NOTIFY_URL);                // 兼容旧字段名
define('ALIPAY_RETURN_URL', ALIPAY_H5_RETURN_URL);                // 兼容旧字段名

// 微信通用配置（兼容旧版本）- 映射到统一配置
// 注意: WECHAT_APP_ID/MCH_ID/API_KEY/APP_KEY 已在上方定义为统一配置,此处仅定义回调URL别名
define('WECHAT_MCH_KEY', WECHAT_API_KEY);                      // 兼容旧字段名 (指向统一配置)
define('WECHAT_NOTIFY_URL', WECHAT_H5_NOTIFY_URL);                // 兼容旧字段名
define('WECHAT_RETURN_URL', WECHAT_H5_RETURN_URL);                // 兼容旧字段名

// 刚性不可变SDK标准字段名（推荐使用）
// 支付宝标准字段 - 使用统一配置
define('APPID', ALIPAY_APP_ID);                                    // $appid - 标准应用ID字段 (统一配置)
define('RSA_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);                     // $rsaPrivateKey - 标准私钥字段 (统一配置)
define('NOTIFY_URL', ALIPAY_H5_NOTIFY_URL);                       // $notifyUrl - 标准回调字段
define('RETURN_URL', ALIPAY_H5_RETURN_URL);                       // $returnUrl - 标准返回字段
define('SIGN_TYPE', ALIPAY_H5_SIGN_TYPE);                         // $signType - 标准签名类型

// ==================== GitHub SDK兼容性常量 ====================
// 为github目录下的SDK文件提供兼容性支持 - 都指向统一配置
define('ALIPAY_H5_APPID', ALIPAY_APP_ID);                          // 兼容github/dedemao/alipay-master/wap.php (统一配置)
define('ALIPAY_H5_RSA_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);           // 兼容github/dedemao/alipay-master/wap.php (统一配置)
define('ALIPAY_H5_RSA_PUBLIC_KEY', ALIPAY_PUBLIC_KEY);             // 兼容github/dedemao/alipay-master/wap.php (统一配置)
define('ALIPAY_PC_APPID', ALIPAY_APP_ID);                          // 兼容github/dedemao/alipay-master/pc.php (统一配置)
define('ALIPAY_PC_RSA_PRIVATE_KEY', ALIPAY_PRIVATE_KEY);           // 兼容github/dedemao/alipay-master/pc.php (统一配置)
define('ALIPAY_PC_RSA_PUBLIC_KEY', ALIPAY_PUBLIC_KEY);             // 兼容github/dedemao/alipay-master/pc.php (统一配置)

// 微信标准字段 - 使用统一配置
define('MCHID', WECHAT_MCH_ID);                                   // $mchid - 标准商户号字段 (统一配置)
define('API_KEY', WECHAT_API_KEY);                                // $apiKey - 标准API密钥字段 (统一配置)
define('APP_KEY', WECHAT_APP_KEY);                             // $appKey - 标准应用密钥字段

// 通用支付字段（刚性不可变SDK标准）
// define('OUT_TRADE_NO_PREFIX', env('OUT_TRADE_NO_PREFIX'));  // 已注释 - 冗余配置,实际使用ORDER_ID_PREFIX
define('PAY_AMOUNT_DEFAULT', env('PAY_AMOUNT_DEFAULT'));                               // $payAmount - 默认支付金额
define('ORDER_NAME_DEFAULT', env('ORDER_NAME_DEFAULT'));                        // $orderName - 默认订单名称

// 安全配置 - 从.env文件读取，无默认值
define('SESSION_LIFETIME', env('SESSION_LIFETIME'));    // Session生命周期（秒）24小时
define('PASSWORD_MIN_LENGTH', env('PASSWORD_MIN_LENGTH'));     // 密码最小长度
define('USERNAME_MIN_LENGTH', env('USERNAME_MIN_LENGTH'));     // 用户名最小长度
define('USERNAME_MAX_LENGTH', env('USERNAME_MAX_LENGTH'));    // 用户名最大长度

// 论坛配置 - 预留功能 (当前未实现,已注释)
// define('FORUM_URL', env('FORUM_URL'));
// define('FORUM_API_KEY', env('FORUM_API_KEY'));
// define('FORUM_INVITE_GROUP_ID', env('FORUM_INVITE_GROUP_ID'));
define('POSTS_PER_PAGE', 20);         // 每页帖子数
define('REPLIES_PER_PAGE', 20);       // 每页回复数
define('THREAD_TITLE_MAX_LENGTH', env('THREAD_TITLE_MAX_LENGTH', 200)); // 帖子标题最大长度
// define('REPLY_MIN_LENGTH', env('REPLY_MIN_LENGTH', 5));     // 已注释 - 未使用

/**
 * 显示错误页面并退出
 * @param string $message 错误信息
 * @param int $code HTTP状态码
 */
function showError($message, $code = 500) {
    http_response_code($code);
    include __DIR__ . '/includes/error.php';
    exit;
}

/**
 * 获取支付方式配置
 * @return array 支付方式配置数组
 */
function getPaymentMethods() {
    return [
        'alipay_h5' => [
            'name' => '支付宝H5',
            'icon' => 'fab fa-alipay',
            'color' => '#1677ff',
            'device' => 'mobile',
            'description' => '手机端支付宝支付',
            'sdk_path' => defined('ALIPAY_H5_SDK_PATH') ? ALIPAY_H5_SDK_PATH : '',
            'app_id' => defined('ALIPAY_H5_APP_ID') ? ALIPAY_H5_APP_ID : '',
            'private_key' => defined('ALIPAY_H5_PRIVATE_KEY') ? ALIPAY_H5_PRIVATE_KEY : '',
            'public_key' => defined('ALIPAY_H5_PUBLIC_KEY') ? ALIPAY_H5_PUBLIC_KEY : '',
            'notify_url' => defined('ALIPAY_H5_NOTIFY_URL') ? ALIPAY_H5_NOTIFY_URL : '',
            'return_url' => defined('ALIPAY_H5_RETURN_URL') ? ALIPAY_H5_RETURN_URL : ''
        ],
        'alipay_pc' => [
            'name' => '支付宝扫码',
            'icon' => 'fab fa-alipay',
            'color' => '#1677ff',
            'device' => 'pc',
            'description' => '电脑端扫码支付',
            'sdk_path' => defined('ALIPAY_PC_SDK_PATH') ? ALIPAY_PC_SDK_PATH : '',
            'app_id' => defined('ALIPAY_PC_APP_ID') ? ALIPAY_PC_APP_ID : '',
            'private_key' => defined('ALIPAY_PC_PRIVATE_KEY') ? ALIPAY_PC_PRIVATE_KEY : '',
            'public_key' => defined('ALIPAY_PC_PUBLIC_KEY') ? ALIPAY_PC_PUBLIC_KEY : '',
            'notify_url' => defined('ALIPAY_PC_NOTIFY_URL') ? ALIPAY_PC_NOTIFY_URL : '',
            'return_url' => defined('ALIPAY_PC_RETURN_URL') ? ALIPAY_PC_RETURN_URL : ''
        ],
        'wechat_h5' => [
            'name' => '微信H5',
            'icon' => 'fab fa-weixin',
            'color' => '#07c160',
            'device' => 'mobile',
            'description' => '手机端微信支付',
            'sdk_path' => defined('WECHAT_H5_SDK_PATH') ? WECHAT_H5_SDK_PATH : '',
            'app_id' => defined('WECHAT_H5_APPID') ? WECHAT_H5_APPID : '',
            'mch_id' => defined('WECHAT_H5_MCHID') ? WECHAT_H5_MCHID : '',
            'api_key' => defined('WECHAT_H5_API_KEY') ? WECHAT_H5_API_KEY : '',
            'app_key' => defined('WECHAT_H5_APP_KEY') ? WECHAT_H5_APP_KEY : '',
            'notify_url' => defined('WECHAT_H5_NOTIFY_URL') ? WECHAT_H5_NOTIFY_URL : '',
            'return_url' => defined('WECHAT_H5_RETURN_URL') ? WECHAT_H5_RETURN_URL : '',
            'cert_path' => defined('WECHAT_CERT_PATH') ? WECHAT_CERT_PATH : '',
            'cert_key_path' => defined('WECHAT_CERT_KEY_PATH') ? WECHAT_CERT_KEY_PATH : '',
            'cert_password' => defined('WECHAT_CERT_PASSWORD') ? WECHAT_CERT_PASSWORD : '',
            'cert_serial_no' => defined('WECHAT_CERT_SERIAL_NO') ? WECHAT_CERT_SERIAL_NO : ''
        ],
        'wechat_pc' => [
            'name' => '微信扫码',
            'icon' => 'fab fa-weixin',
            'color' => '#07c160',
            'device' => 'pc',
            'description' => '电脑端微信扫码',
            'sdk_path' => defined('WECHAT_PC_SDK_PATH') ? WECHAT_PC_SDK_PATH : '',
            'app_id' => defined('WECHAT_PC_APPID') ? WECHAT_PC_APPID : '',
            'mch_id' => defined('WECHAT_PC_MCHID') ? WECHAT_PC_MCHID : '',
            'api_key' => defined('WECHAT_PC_API_KEY') ? WECHAT_PC_API_KEY : '',
            'notify_url' => defined('WECHAT_PC_NOTIFY_URL') ? WECHAT_PC_NOTIFY_URL : '',
            'return_url' => defined('WECHAT_PC_RETURN_URL') ? WECHAT_PC_RETURN_URL : '',
            'cert_path' => defined('WECHAT_CERT_PATH') ? WECHAT_CERT_PATH : '',
            'cert_key_path' => defined('WECHAT_CERT_KEY_PATH') ? WECHAT_CERT_KEY_PATH : '',
            'cert_password' => defined('WECHAT_CERT_PASSWORD') ? WECHAT_CERT_PASSWORD : '',
            'cert_serial_no' => defined('WECHAT_CERT_SERIAL_NO') ? WECHAT_CERT_SERIAL_NO : ''
        ],
        'wechat_official' => [
            'name' => '微信公众号',
            'icon' => 'fab fa-weixin',
            'color' => '#07c160',
            'device' => 'official',
            'description' => '微信公众号内支付',
            'sdk_path' => defined('WECHAT_OFFICIAL_SDK_PATH') ? WECHAT_OFFICIAL_SDK_PATH : '',
            'app_id' => defined('WECHAT_OFFICIAL_APPID') ? WECHAT_OFFICIAL_APPID : '',
            'mch_id' => defined('WECHAT_OFFICIAL_MCHID') ? WECHAT_OFFICIAL_MCHID : '',
            'api_key' => defined('WECHAT_OFFICIAL_API_KEY') ? WECHAT_OFFICIAL_API_KEY : '',
            'app_key' => defined('WECHAT_OFFICIAL_APP_KEY') ? WECHAT_OFFICIAL_APP_KEY : '',
            'notify_url' => defined('WECHAT_OFFICIAL_NOTIFY_URL') ? WECHAT_OFFICIAL_NOTIFY_URL : '',
            'return_url' => defined('WECHAT_OFFICIAL_RETURN_URL') ? WECHAT_OFFICIAL_RETURN_URL : '',
            'cert_path' => defined('WECHAT_CERT_PATH') ? WECHAT_CERT_PATH : '',
            'cert_key_path' => defined('WECHAT_CERT_KEY_PATH') ? WECHAT_CERT_KEY_PATH : '',
            'cert_password' => defined('WECHAT_CERT_PASSWORD') ? WECHAT_CERT_PASSWORD : '',
            'cert_serial_no' => defined('WECHAT_CERT_SERIAL_NO') ? WECHAT_CERT_SERIAL_NO : ''
        ]
    ];
}

/**
 * 生成邀请码
 * @return string 生成的邀请码
 */
function generateInviteCode() {
    // 使用环境变量配置的字符集，提供默认值确保向下兼容
    $characters = env('INVITE_CODE_CHARSET', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789');
    $code = '';
    for ($i = 0; $i < INVITE_CODE_LENGTH; $i++) {
        $code .= $characters[rand(0, strlen($characters) - 1)];
    }
    return $code;
}

/**
 * 验证用户名格式
 * @param string $username 用户名
 * @return bool 是否有效
 */
function isValidUsername($username) {
    $length = strlen($username);
    return $length >= 3 && 
           $length <= 20 && 
           preg_match('/^[a-zA-Z0-9_]+$/', $username);
}

/**
 * 验证密码强度
 * @param string $password 密码
 * @return bool 是否有效
 */
function isValidPassword($password) {
    return is_string($password) && mb_strlen($password, 'UTF-8') >= max(6, (int) PASSWORD_MIN_LENGTH);
}

/**
 * 生成CSRF令牌
 * @return string CSRF令牌
 */
function generateCSRFToken() {
    if (session_status() == PHP_SESSION_NONE) {
        session_start();
    }
    
    // 与 verifyCSRFToken 的默认有效期一致；打开新表单不延长已有令牌的有效期。
    if (!is_string($_SESSION['csrf_token'] ?? null) || $_SESSION['csrf_token'] === ''
        || !is_int($_SESSION['csrf_token_time'] ?? null) || time() - $_SESSION['csrf_token_time'] > 3600) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }
    
    return $_SESSION['csrf_token'];
}

/**
 * 验证CSRF令牌
 * @return bool 是否有效
 */
function validateCSRFToken() {
    if (session_status() == PHP_SESSION_NONE) {
        session_start();
    }
    
    if (!isset($_POST['csrf_token']) || !isset($_SESSION['csrf_token'])) {
        return false;
    }
    
    return hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

/**
 * 获取CSRF令牌HTML字段
 * @return string HTML字段
 */
function getCSRFTokenField() {
    $token = generateCSRFToken();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token) . '">';
}

// ============================================================
// 多站点Session隔离配置
// ============================================================
// 确保不同子目录的Session不会互相干扰
// 使用场景：当多个站点部署在同一域名的不同子目录下时
// 例如：/site1/, /site2/, /site3/
$subdir_name = trim(SUBDIR, '/');
if (!empty($subdir_name)) {
    // 设置Session Cookie路径，防止不同站点Session互相干扰
    // 例如：/site1/的Session只在/site1/路径下有效
    ini_set('session.cookie_path', SUBDIR);
}

// 安全头部将在包含functions.php后设置

?>
