<?php
header('Content-type:text/html; charset=UTF-8');
/*** 配置信息 - 从config.php读取（刚性不可变SDK标准字段名） ***/
require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/../../../includes/functions.php');
require_once(__DIR__ . '/../../../includes/live_checkout.php');

// 使用刚性不可变SDK标准字段名
$appid = ALIPAY_PC_APPID;                                                    // $appid - 支付宝应用ID
$returnUrl = ALIPAY_PC_RETURN_URL;                                           // $returnUrl - 付款成功后的同步回调地址
$notifyUrl = ALIPAY_PC_NOTIFY_URL;                                           // $notifyUrl - 付款成功后的异步回调地址
// 订单号和金额只能来自服务端锁定的订单
$order = live_checkout_load('alipay_pc');
$outTradeNo = $order['order_id'];
$payAmount = $order['amount'];
$orderName = '邀请码购买';

$rsaPrivateKey = ALIPAY_PC_RSA_PRIVATE_KEY;                                  // $rsaPrivateKey - 商户私钥
/*** 配置结束 ***/
$aliPay = new AlipayService();
$aliPay->setAppid($appid);
$aliPay->setReturnUrl($returnUrl . '?order_id=' . rawurlencode($outTradeNo));
$aliPay->setNotifyUrl($notifyUrl);
$aliPay->setRsaPrivateKey($rsaPrivateKey);
$aliPay->setTotalFee($payAmount);
$aliPay->setOutTradeNo($outTradeNo);
$aliPay->setOrderName($orderName);
$sHtml = $aliPay->doPay($order['expires_at']);

// 显示支付页面
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,user-scalable=0">
    <title>支付宝PC支付</title>
    <!-- PureCSS 框架 - 本站资源 -->
    <link rel="stylesheet" href="<?= safeOutput((defined('SUBDIR') ? SUBDIR : '') . '/assets/css/pure-2.0.6/pure-min.css') ?>">
    <link rel="stylesheet" href="<?= safeOutput((defined('SUBDIR') ? SUBDIR : '') . '/assets/css/pure-2.0.6/grids-responsive-min.css') ?>">
    <!-- Font Awesome 图标 - 本站资源 -->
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
            
            /* 支付宝专用 */
            --alipay-blue: #1677ff;
            --alipay-dark-blue: #0958d9;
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
        
        .amount {
            font-size: 32px;
            font-weight: 700;
            margin: 0;
        }
        
        .payment-body {
            padding: 30px;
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
            font-size: 3rem;
            margin-bottom: 1rem;
            display: block;
            color: var(--alipay-blue);
        }
        
        .status-text {
            font-size: 1.2rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }
        
        .status-desc {
            color: var(--text-secondary);
            line-height: 1.5;
            font-size: 0.9rem;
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
            padding: 0.75rem 0;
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
        
        .loading-spinner {
            display: inline-block;
            width: 1.5rem;
            height: 1.5rem;
            border: 3px solid var(--border-color);
            border-radius: 50%;
            border-top-color: var(--alipay-blue);
            animation: spin 1s linear infinite;
            margin-right: 0.75rem;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        .pc-notice {
            background: var(--info-color);
            color: white;
            padding: 1rem;
            border-radius: 6px;
            margin-bottom: 1.5rem;
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        /* 移动端样式 */
        @media (max-width: 767px) {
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
            
            .status-card, .info-card {
                padding: 15px;
                margin-bottom: 15px;
            }
            
            .amount-display {
                padding: 15px;
                margin: 15px 0;
            }
            
            .amount {
                font-size: 28px;
            }
            
            .payment-title {
                font-size: 24px;
            }
        }
    </style>
</head>
<body>
<div class="payment-container">
    <!-- 支付头部 -->
    <div class="payment-header">
        <div class="payment-title">
            <i class="fab fa-alipay"></i> 支付宝PC支付
        </div>
        <div class="payment-subtitle">电脑端安全支付</div>
        
        <div class="amount-display">
            <div class="amount">¥<?php echo htmlspecialchars($payAmount); ?></div>
        </div>
    </div>
    
    <!-- 支付内容 -->
    <div class="payment-body">
        <div class="pc-notice">
            <i class="fas fa-info-circle"></i>
            PC端支付将在新窗口中打开支付宝页面，请确保浏览器允许弹出窗口
        </div>
        
        <div class="status-card">
            <i class="fas fa-hourglass-half status-icon"></i>
            <div class="status-text">正在跳转到支付宝</div>
            <div class="status-desc">
                <div class="loading-spinner"></div>
                请稍候，正在为您跳转到支付宝PC端安全支付页面...
            </div>
        </div>
        
        <div class="info-card">
            <div class="info-card-title">
                <i class="fas fa-info-circle"></i> 订单信息
            </div>
            <div class="info-item">
                <span class="info-label">订单号</span>
                <span class="info-value"><?php echo htmlspecialchars($outTradeNo); ?></span>
            </div>
            <div class="info-item">
                <span class="info-label">商品名称</span>
                <span class="info-value"><?php echo htmlspecialchars(urldecode($orderName)); ?></span>
            </div>
            <div class="info-item">
                <span class="info-label">支付金额</span>
                <span class="info-value">¥<?php echo htmlspecialchars($payAmount); ?></span>
            </div>
        </div>
    </div>
</div>

<script>
// 3秒后自动提交表单
setTimeout(function() {
    var form = document.createElement('div');
    form.innerHTML = <?php echo json_encode($sHtml); ?>;
    document.body.appendChild(form);
    // 查找并提交表单
    var submitForm = form.querySelector('form');
    if (submitForm) {
        submitForm.submit();
    }
}, 3000);
</script>
</body>
</html>
<?php

class AlipayService
{
    protected $appId;
    protected $returnUrl;
    protected $notifyUrl;
    protected $charset;
    //私钥值
    protected $rsaPrivateKey;
    protected $totalFee;
    protected $outTradeNo;
    protected $orderName;

    public function __construct()
    {
        $this->charset = 'utf8';
    }

    public function setAppid($appid)
    {
        $this->appId = $appid;
    }

    public function setReturnUrl($returnUrl)
    {
        $this->returnUrl = $returnUrl;
    }

    public function setNotifyUrl($notifyUrl)
    {
        $this->notifyUrl = $notifyUrl;
    }

    public function setRsaPrivateKey($saPrivateKey)
    {
        $this->rsaPrivateKey = $saPrivateKey;
    }

    public function setTotalFee($payAmount)
    {
        $this->totalFee = $payAmount;
    }

    public function setOutTradeNo($outTradeNo)
    {
        $this->outTradeNo = $outTradeNo;
    }

    public function setOrderName($orderName)
    {
        $this->orderName = $orderName;
    }

    /**
     * 发起订单
     * @return array
     */
    public function doPay(string $expires_at)
    {
        //请求参数
        $requestConfigs = array(
            'out_trade_no'=>$this->outTradeNo,
            'product_code'=>'FAST_INSTANT_TRADE_PAY',
            'total_amount'=>$this->totalFee, //单位 元
            'subject'=>$this->orderName,  //订单标题
            'time_expire'=>live_payment_deadline($expires_at, 'alipay'),
        );
        $commonConfigs = array(
            //公共参数
            'app_id' => $this->appId,
            'method' => 'alipay.trade.page.pay',             //接口名称
            'format' => 'JSON',
            'return_url' => $this->returnUrl,
            'charset'=>$this->charset,
            'sign_type'=>'RSA2',
            'timestamp'=>live_payment_deadline(gmdate('Y-m-d H:i:s'), 'alipay'),
            'version'=>'1.0',
            'notify_url' => $this->notifyUrl,
            'biz_content'=>json_encode($requestConfigs),
        );
        $commonConfigs["sign"] = $this->generateSign($commonConfigs, $commonConfigs['sign_type']);
        return $this->buildRequestForm($commonConfigs);
    }

    /**
     * 建立请求，以表单HTML形式构造（默认）
     * @param $para_temp 请求参数数组
     * @return 提交表单HTML文本
     */
    protected function buildRequestForm($para_temp) {

        $sHtml = "正在跳转至支付页面...<form id='alipaysubmit' name='alipaysubmit' action='https://openapi.alipay.com/gateway.do?charset=".$this->charset."' method='POST'>";
		foreach($para_temp as $key=>$val){
            if (false === $this->checkEmpty($val)) {
                $val = str_replace("'","&apos;",$val);
                $sHtml.= "<input type='hidden' name='".$key."' value='".$val."'/>";
            }	
		}
        //submit按钮控件请不要含有name属性
        $sHtml = $sHtml."<input type='submit' value='ok' style='display:none;'></form>";
        $sHtml = $sHtml."<script>document.forms['alipaysubmit'].submit();</script>";
        return $sHtml;
    }

    public function generateSign($params, $signType = "RSA") {
        return $this->sign($this->getSignContent($params), $signType);
    }

    protected function sign($data, $signType = "RSA") {
        return live_payment_alipay_sign($data, $this->rsaPrivateKey);
    }

    /**
     * 校验$value是否非空
     *  if not set ,return true;
     *    if is null , return true;
     **/
    protected function checkEmpty($value) {
        if (!isset($value))
            return true;
        if ($value === null)
            return true;
        if (trim($value) === "")
            return true;

        return false;
    }

    public function getSignContent($params) {
        ksort($params);
        $stringToBeSigned = "";
        $i = 0;
        foreach ($params as $k => $v) {
            if (false === $this->checkEmpty($v) && "@" != substr($v, 0, 1)) {
                // 转换成目标字符集
                $v = $this->characet($v, $this->charset);
                if ($i == 0) {
                    $stringToBeSigned .= "$k" . "=" . "$v";
                } else {
                    $stringToBeSigned .= "&" . "$k" . "=" . "$v";
                }
                $i++;
            }
        }

        unset ($k, $v);
        return $stringToBeSigned;
    }

    /**
     * 转换字符集编码
     * @param $data
     * @param $targetCharset
     * @return string
     */
    function characet($data, $targetCharset) {
        if (!empty($data)) {
            $fileType = $this->charset;
            if (strcasecmp($fileType, $targetCharset) != 0) {
                $data = mb_convert_encoding($data, $targetCharset, $fileType);
                //$data = iconv($fileType, $targetCharset.'//IGNORE', $data);
            }
        }
        return $data;
    }
}
