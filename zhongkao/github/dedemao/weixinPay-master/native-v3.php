<?php
header('Content-type:text/html; charset=UTF-8');

/** 配置信息 - 从config.php读取（支持多种环境路径） */
require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/../../../includes/functions.php');
require_once(__DIR__ . '/../../../includes/live_checkout.php');

// 订单号和金额只能来自服务端锁定的订单
$order = live_checkout_load('wechat_pc');
$orderId = $order['order_id'];
$payAmount = $order['amount'];
$orderName = '邀请码购买';

// 微信支付 V3 配置
$mchid = WECHAT_PC_MCHID;          // 微信支付商户号
$appid = WECHAT_PC_APPID;          // 公众号APPID
$apiKey = WECHAT_PC_API_KEY;       // APIv3密钥
$privateKeyPath = WECHAT_CERT_KEY_PATH;  // 私钥文件路径
$serialNumber = WECHAT_CERT_SERIAL_NO;   // 证书序列号

// 创建微信支付实例
$wxPay = new WxpayService($mchid, $appid, $apiKey, $privateKeyPath, $serialNumber);
$wxPay->setTotalFee($payAmount);
$wxPay->setOutTradeNo($orderId);

// 发起支付请求
$result = $wxPay->doPay($order['expires_at']);

$codeUrl = $result['code_url'] ?? '';
if (!is_string($codeUrl) || $codeUrl === '') {
    live_checkout_return($orderId);
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>微信扫码支付</title>
    <link rel="stylesheet" href="<?= safeOutput((defined('SUBDIR') ? SUBDIR : '') . '/assets/css/pure-2.0.6/pure-min.css') ?>">
    <link rel="stylesheet" href="<?= safeOutput((defined('SUBDIR') ? SUBDIR : '') . '/assets/css/pure-2.0.6/grids-responsive-min.css') ?>">
    <link rel="stylesheet" href="<?= safeOutput((defined('SUBDIR') ? SUBDIR : '') . '/assets/font-awesome/6.0.0/css/all.min.css') ?>">
    <style>
        :root {
            /* 主站统一色彩变量 */
            --primary-color: #007bff;
            --secondary-color: #6c757d;
            --success-color: #28a745;
            --warning-color: #ffc107;
            --danger-color: #dc3545;
            --info-color: #17a2b8;
            --light-color: #f8f9fa;
            --dark-color: #343a40;
            --white: #ffffff;
            --gray-100: #f8f9fa;
            --gray-200: #e9ecef;
            --gray-300: #dee2e6;
            --gray-400: #ced4da;
            --gray-500: #adb5bd;
            --gray-600: #6c757d;
            --gray-700: #495057;
            --gray-800: #343a40;
            --gray-900: #212529;
            
            /* 主站布局变量 */
            --header-bg: #2c3e50;
            --card-bg: #ffffff;
            --border-color: #e9ecef;
            --text-color: #333333;
            --text-secondary: #6c757d;
            --link-color: #007bff;
            --link-hover-color: #0056b3;
            
            /* 微信支付专用 */
            --wechat-green: #07C160;
            --wechat-dark-green: #06ad56;
            --shadow-light: 0 2px 10px rgba(0,0,0,0.1);
            --shadow-medium: 0 4px 20px rgba(0,0,0,0.15);
            --border-radius: 8px;
            --transition: all 0.3s ease;
        }
        
        body {
            background: var(--gray-100);
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            min-height: 100vh;
            margin: 0;
            color: var(--text-color);
        }
        
        .payment-container {
            max-width: 500px;
            margin: 0 auto;
            min-height: auto;
            background: var(--card-bg);
            border-radius: 12px;
            box-shadow: 0 8px 32px rgba(0,0,0,0.1);
            overflow: hidden;
        }
        
        .payment-header {
            background: var(--header-bg);
            color: white;
            padding: 30px 20px;
            text-align: center;
            position: relative;
            border-bottom: 1px solid #DDDDDD;
        }
        
        .payment-title {
            font-size: 28px;
            font-weight: 700;
            margin: 0 0 10px 0;
        }
        
        .payment-subtitle {
            font-size: 16px;
            opacity: 0.9;
            margin: 0;
        }
        
        .amount-display {
            background: rgba(255, 255, 255, 0.15);
            border-radius: 8px;
            padding: 20px;
            margin: 20px 0;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }
        
        .payment-amount {
            font-size: 32px;
            font-weight: 700;
            margin: 0;
        }
        
        .payment-desc {
            font-size: 0.85rem;
            opacity: 0.9;
            margin-top: 0.3rem;
        }
        
        .payment-body {
            padding: 30px;
        }
        
        .qr-section {
            margin-bottom: 1rem;
            text-align: center;
        }
        
        .qr-card {
            background: var(--card-bg);
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            text-align: center;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            border: 1px solid var(--border-color);
        }
        
        .qr-container {
            display: inline-block;
            padding: 1rem;
            background: var(--gray-100);
            border-radius: var(--border-radius);
            border: 2px dashed var(--border-color);
            margin-bottom: 0.5rem;
            transition: var(--transition);
        }
        
        .qr-container:hover {
            border-color: var(--wechat-green);
        }
        
        #qrcode {
            width: 160px;
            height: 160px;
        }
        
        .qr-tip {
            color: var(--wechat-green);
            font-size: 1rem;
            margin-bottom: 0.8rem;
            font-weight: 500;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }
        
        .status-card {
            background: var(--card-bg);
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            text-align: center;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            border: 1px solid var(--border-color);
        }
        
        .status-icon {
            font-size: 2rem;
            margin-bottom: 0.5rem;
            display: block;
            color: var(--wechat-green);
        }
        
        .status-text {
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 0.3rem;
            color: var(--text-color);
        }
        
        .status-desc {
            color: var(--text-secondary);
            line-height: 1.4;
            font-size: 0.9rem;
        }
        
        .countdown {
            color: var(--wechat-green);
            font-weight: 600;
            font-size: 1rem;
        }
        
        .info-card {
            background: var(--card-bg);
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            border: 1px solid var(--border-color);
        }
        
        .info-card-title {
            font-weight: 600;
            margin-bottom: 1rem;
            color: var(--text-color);
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 1rem;
        }
        
        .info-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.6rem 0;
            border-bottom: 1px solid var(--border-color);
        }
        
        .info-item:last-child {
            border-bottom: none;
        }
        
        .info-label {
            color: var(--text-secondary);
            font-weight: 500;
            font-size: 0.9rem;
        }
        
        .info-value {
            font-weight: 600;
            color: var(--text-color);
            font-size: 0.9rem;
        }
        
        .error {
            background: #fef2f2;
            color: #dc2626;
            padding: 15px;
            border-radius: 10px;
            margin: 20px 0;
            border: 1px solid #fecaca;
        }
        
        .success {
            background: #f0fdf4;
            color: #07C160;
            padding: 15px;
            border-radius: 10px;
            margin: 20px 0;
            border: 1px solid rgba(7, 193, 96, 0.3);
        }
        
        @keyframes pulse {
            0% { opacity: 1; }
            50% { opacity: 0.5; }
            100% { opacity: 1; }
        }
        
        /* 成功状态样式 */
        .status-success {
            color: #07C160 !important;
        }
        
        .status-success .status-dot {
            background: #07C160 !important;
        }
        
        /* 失败状态样式 */
        .status-error {
            color: #dc2626 !important;
        }
        
        .status-error .status-dot {
            background: #dc2626 !important;
        }
        
        /* PureCSS 替代 Bootstrap 工具类 */
        .text-center { text-align: center; }
        .text-success { color: var(--success-color); }
        .margin-bottom-3 { margin-bottom: 1rem; }
        .margin-bottom-4 { margin-bottom: 1.5rem; }
        .margin-right-2 { margin-right: 0.5rem; }
        
        /* PC端优化 - 确保一屏展示 */
        @media (min-width: 769px) {
            .payment-container {
                max-width: 450px;
                margin: 10px auto;
            }
            
            .payment-header {
                padding: 1.2rem 1.5rem;
            }
            
            .payment-body {
                padding: 1.2rem;
            }
            
            .qr-card, .status-card, .info-card {
                margin-bottom: 0.8rem;
                padding: 1rem;
            }
            
            .amount-display {
                margin: 0.8rem 0;
                padding: 0.8rem;
            }
            
            .payment-amount {
                font-size: 2rem;
            }
            
            .status-icon {
                font-size: 1.8rem;
                margin-bottom: 0.3rem;
            }
            
            .info-item {
                padding: 0.5rem 0;
            }
        }
        
        /* 移动端样式 */
        @media (max-width: 768px) {
            .payment-container {
                margin: 10px;
                border-radius: 8px;
            }
            
            .payment-header {
                padding: 20px;
            }
            
            .payment-body {
                padding: 20px;
            }
            
            .qr-card, .status-card, .info-card {
                padding: 15px;
                margin-bottom: 15px;
            }
            
            .amount-display {
                padding: 15px;
                margin: 15px 0;
            }
            
            .payment-amount {
                font-size: 28px;
            }
            
            .payment-title {
                font-size: 24px;
            }
        }
        
        @media (max-width: 576px) {
            .payment-container {
                margin: 0;
                border-radius: 0;
                min-height: 100vh;
            }
            
            .payment-header {
                padding: 1.5rem 1rem;
            }
            
            .payment-amount {
                font-size: 2rem;
            }
            
            .payment-body {
                padding: 1rem;
            }
            
            #qrcode {
                width: 180px;
                height: 180px;
            }
        }
    </style>
</head>
<body>
    <div class="payment-container">
        <!-- 支付头部 -->
        <div class="payment-header">
            <div class="payment-title">
                <i class="fab fa-weixin"></i> 微信扫码支付
            </div>
            <div class="payment-subtitle">安全便捷的移动支付</div>
            
            <div class="amount-display">
                <div class="payment-amount">¥<?php echo htmlspecialchars($payAmount); ?></div>
                <div class="payment-desc"><?php echo htmlspecialchars($orderName); ?></div>
            </div>
        </div>
        
        <!-- 支付内容 -->
        <div class="payment-body">
            <div class="qr-card">
                <div class="qr-tip">
                    <i class="fas fa-qrcode"></i>
                    请使用微信扫描下方二维码完成支付
                </div>
                <div class="qr-container">
                    <div id="qrcode"></div>
                </div>
            </div>
            
            <div class="status-card">
                <i class="fas fa-stopwatch status-icon"></i>
                <div class="status-text" id="status-text" role="status">等待支付中</div>
                <div class="status-desc">
                    支付剩余时间: <span class="countdown" id="countdown"></span><br>
                    <span class="payment-hint" id="paymentHint">请在规定时间内付款。到期后请查询原单，勿重复付款。</span>
                </div>
            </div>
            
            <div class="info-card">
                <div class="info-card-title">
                    <i class="fas fa-info-circle"></i> 订单信息
                </div>
                <div class="info-item">
                    <span class="info-label">订单号</span>
                    <span class="info-value"><?php echo htmlspecialchars($orderId); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">商品名称</span>
                    <span class="info-value"><?php echo htmlspecialchars($orderName); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">支付金额</span>
                    <span class="info-value">¥<?php echo htmlspecialchars($payAmount); ?></span>
                </div>
            </div>
        </div>
    </div>
    
    <!-- 引入QRCode.js库 -->
     <script src="../../../github/davidshimjs/qrcodejs/qrcode.min.js"></script>
    
    <script>
        const qrContainer = document.getElementById('qrcode');
        try {
            new QRCode(qrContainer, {
                text: <?php echo json_encode($codeUrl); ?>,
                width: 160,
                height: 160,
                correctLevel: QRCode.CorrectLevel.H
            });
        } catch (error) {
            qrContainer.textContent = '二维码加载失败，请刷新原单。';
        }
    </script>
    <?php require __DIR__ . '/../../../includes/live_wechat_monitor.php'; ?>
</body>
</html>

<?php
/**
 * 微信支付 V3 API 服务类
 */
class WxpayService
{
    protected $mchid;
    protected $appid;
    protected $apiKey;
    protected $privateKeyPath;
    protected $serialNumber;
    protected $totalFee;
    protected $outTradeNo;
    protected $auth;
    protected $gateWay = 'https://api.mch.weixin.qq.com/v3';

    public function __construct($mchid, $appid, $apikey, $privateKeyPath, $serialNumber)
    {
        $this->mchid = $mchid;
        $this->appid = $appid;
        $this->apiKey = $apikey;
        $this->privateKeyPath = $privateKeyPath;
        $this->serialNumber = $serialNumber;
    }

    public function setTotalFee($totalFee)
    {
        $this->totalFee = $totalFee;
    }

    public function setOutTradeNo($outTradeNo)
    {
        $this->outTradeNo = $outTradeNo;
    }

    /**
     * 发起支付
     */
    public function doPay(string $expires_at)
    {
        $reqParams = live_payment_wechat_request($this->outTradeNo, $this->totalFee, $expires_at,
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $reqUrl = $this->gateWay . '/pay/transactions/native';
        $this->getAuthStr($reqUrl, $reqParams);
        $response = $this->curlPost($reqUrl, $reqParams);
        return json_decode($response, true);
    }

    /**
     * CURL POST请求
     */
    public function curlPost($url = '', $postData = array(), $options = array())
    {
        if (is_array($postData)) {
            $postData = json_encode($postData);
        }
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Authorization:' . $this->auth,
            'Content-Type:application/json',
            'Accept:application/json',
            'User-Agent:' . (isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : 'WxPaySDK')
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        
        if (!empty($options)) {
            curl_setopt_array($ch, $options);
        }
        // HTTPS证书验证保持开启
        
        $data = curl_exec($ch);
        
        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            return json_encode(['code' => 'CURL_ERROR', 'message' => $error]);
        }
        
        curl_close($ch);
        return $data;
    }

    /**
     * 获取签名方案
     */
    private function getSchema()
    {
        return 'WECHATPAY2-SHA256-RSA2048';
    }

    /**
     * 获取授权字符串
     */
    public function getAuthStr($requestUrl, $reqParams = array())
    {
        $schema = $this->getSchema();
        $token = $this->getToken($requestUrl, $reqParams);
        $this->auth = $schema . ' ' . $token;
        return $this->auth;
    }

    /**
     * 生成随机字符串
     */
    private function getNonce()
    {
        static $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $charactersLength = strlen($characters);
        $randomString = '';
        for ($i = 0; $i < 32; $i++) {
            $randomString .= $characters[rand(0, $charactersLength - 1)];
        }
        return $randomString;
    }

    /**
     * 获取Token
     */
    public function getToken($requestUrl, $reqParams = array())
    {
        $body = $reqParams ? json_encode($reqParams) : '';
        $nonce = $this->getNonce();
        $timestamp = time();
        $message = $this->buildMessage($nonce, $timestamp, $requestUrl, $body);
        $sign = $this->sign($message);
        $serialNo = $this->serialNumber;
        
        return sprintf('mchid="%s",nonce_str="%s",timestamp="%d",serial_no="%s",signature="%s"',
            $this->mchid, $nonce, $timestamp, $serialNo, $sign
        );
    }

    /**
     * 构建签名消息
     */
    private function buildMessage($nonce, $timestamp, $requestUrl, $body = '')
    {
        $method = 'POST';
        $urlParts = parse_url($requestUrl);
        $canonicalUrl = ($urlParts['path'] . (!empty($urlParts['query']) ? "?{$urlParts['query']}" : ""));
        
        return strtoupper($method) . "\n" .
            $canonicalUrl . "\n" .
            $timestamp . "\n" .
            $nonce . "\n" .
            $body . "\n";
    }

    /**
     * 签名
     */
    private function sign($message)
    {
        if (!in_array('sha256WithRSAEncryption', openssl_get_md_methods(true))) {
            throw new \RuntimeException("当前PHP环境不支持SHA256withRSA");
        }
        $res = file_get_contents($this->privateKeyPath);
        if (!openssl_sign($message, $sign, $res, 'sha256WithRSAEncryption')) {
            throw new \UnexpectedValueException("签名验证过程发生了错误");
        }
        return base64_encode($sign);
    }
}
?>
