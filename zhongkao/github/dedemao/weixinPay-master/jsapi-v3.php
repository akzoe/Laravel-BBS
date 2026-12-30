<?php
/**
 * 微信支付V3 - JSAPI支付页面
 * 
 * 功能：微信公众号内JSAPI支付，集成统一配置和订单查询系统
 * 特点：
 * - 使用项目统一配置系统（zhongkao/config.php + .env）
 * - 集成统一订单查询接口（orderquery_pure.php）
 * - 支持智能支付状态轮询和自动跳转
 * - 完整的错误处理和用户反馈
 * 
 * @version 5.0 - 统一集成版本
 * @date 2025-09-28
 */

header('Content-type:text/html; charset=UTF-8');

require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/../../../includes/functions.php');
require_once(__DIR__ . '/../../../includes/live_checkout.php');

// 微信授权可能中断。先检查订单归属和有效期，不标记为已发起支付。
$order = live_checkout_load('wechat_official', dispatch: false);
$orderName = '邀请码购买';

// 验证必需的配置（使用微信公众号支付配置）
$requiredConfigs = [
    'WECHAT_OFFICIAL_APPID' => WECHAT_OFFICIAL_APPID,
    'WECHAT_OFFICIAL_MCHID' => WECHAT_OFFICIAL_MCHID, 
    'WECHAT_CERT_KEY_PATH' => WECHAT_CERT_KEY_PATH,
    'WECHAT_CERT_SERIAL_NO' => WECHAT_CERT_SERIAL_NO
];

foreach ($requiredConfigs as $key => $value) {
    if (empty($value)) {
        die("配置错误：缺少必需的配置项 {$key}");
    }
}

//①、获取用户openid（使用微信公众号支付配置）
$wxPay = new WxpayService(
    WECHAT_OFFICIAL_MCHID,      // 商户号
    WECHAT_OFFICIAL_APPID,      // 公众号APPID
    WECHAT_OFFICIAL_APP_KEY,    // 公众号APP密钥
    WECHAT_OFFICIAL_API_KEY,    // API密钥
    WECHAT_CERT_KEY_PATH,       // 证书密钥路径
    WECHAT_CERT_SERIAL_NO       // 证书序列号
);

$openId = $wxPay->GetOpenid();      //获取openid
if (!$openId) live_checkout_return($order['order_id']);

// 授权期间可能已过期或被核销。下单前重新锁定并记录发起状态。
$order = live_checkout_load('wechat_official');
$orderId = $order['order_id'];
$payAmount = $order['amount'];
$wxPay->setOutTradeNo($orderId);
$wxPay->setTotalFee($payAmount);
$wxPay->setOpenid($openId);
$result = $wxPay->doPay($order['expires_at']);
$jsApiParameters = json_encode($result);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1"/>
    <title>微信支付 - JSAPI支付</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
        .container { max-width: 400px; margin: 0 auto; background: white; border-radius: 10px; padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .amount { color: #f00; font-size: 48px; font-weight: bold; text-align: center; margin: 20px 0; }
        .order-info { background: #f8f8f8; padding: 15px; border-radius: 5px; margin: 20px 0; }
        .pay-button { width: 100%; height: 50px; border-radius: 15px; background-color: #07C160; border: none; color: white; font-size: 18px; cursor: pointer; margin: 20px 0; }
        .pay-button:hover { background-color: #06A050; }
        .status { text-align: center; margin: 20px 0; padding: 10px; border-radius: 5px; display: none; }
        .status.waiting { background: #fff3cd; color: #856404; border: 1px solid #ffeaa7; }
        .status.success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .status.error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .progress { width: 100%; height: 4px; background: #eee; border-radius: 2px; overflow: hidden; margin: 10px 0; }
        .progress-bar { height: 100%; background: #07C160; width: 0%; transition: width 0.3s; }
    </style>
</head>
<body>
    <div class="container">
        <h2 style="text-align: center; color: #333;">微信支付</h2>
        
        <div class="order-info">
            <div><strong>订单号：</strong><?php echo htmlspecialchars($orderId); ?></div>
            <div><strong>商品：</strong><?php echo htmlspecialchars($orderName); ?></div>
            <div><strong>支付方式：</strong>微信JSAPI支付</div>
        </div>
        
        <div class="amount">￥<?php echo htmlspecialchars($payAmount); ?></div>
        
        <button class="pay-button" id="pay-button" type="button">立即支付</button>
        <p id="status-text" role="status">请在微信内完成支付。</p>
        <p>支付剩余时间 <span id="countdown"></span></p>
    </div>
    <?php require __DIR__ . '/../../../includes/live_wechat_monitor.php'; ?>
    <script>
        const payButton = document.getElementById('pay-button');
        payButton.addEventListener('click', () => {
            if (Date.now() >= paymentDeadline) {
                openOrder();
                return;
            }
            if (typeof WeixinJSBridge === 'undefined') {
                document.getElementById('status-text').textContent = '请在微信内打开原订单。';
                return;
            }
            payButton.disabled = true;
            WeixinJSBridge.invoke('getBrandWCPayRequest', <?php echo $jsApiParameters; ?>, openOrder);
        });
    </script>
</body>
</html>

<?php
class WxpayService
{
    protected $mchid;
    protected $appid;
    protected $apiKey;
    protected $appKey;
    protected $privateKeyPath;
    protected $serialNumber;
    protected $totalFee;
    protected $outTradeNo;
    protected $auth;
    protected $openid;
    protected $gateWay='https://api.mch.weixin.qq.com/v3';

    public function __construct($mchid, $appid, $appkey,$apikey, $privateKeyPath, $serialNumber)
    {
        $this->mchid = $mchid;
        $this->appid = $appid;
        $this->apiKey = $apikey;
        $this->appKey = $appkey;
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

    public function setOpenid($openid)
    {
        $this->openid = $openid;
    }

    /**
     * 发起支付
     */
    public function doPay(string $expires_at)
    {
        $reqParams = live_payment_wechat_request($this->outTradeNo, $this->totalFee, $expires_at,
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $this->openid);
        $reqUrl = $this->gateWay.'/pay/transactions/jsapi';
        $this->getAuthStr($reqUrl,$reqParams);
        $response = $this->curlPost($reqUrl,$reqParams);
        $response = json_decode($response,true);

        if (empty($response['prepay_id'])) {
            live_checkout_return($this->outTradeNo);
        }
        $timestamp = time();
        $arr = array(
            "appId" => $this->appid,
            "timeStamp" => "$timestamp",        //这里是字符串的时间戳，不是int，所以需加引号
            "nonceStr" => $this->getNonce(),
            "package" => "prepay_id=" . $response['prepay_id'],
            "signType" => 'RSA',
        );
        $message = $this->appid . "\n" .
            $timestamp . "\n" .
            $arr['nonceStr'] . "\n" .
            "prepay_id=" . $response['prepay_id'] . "\n";
        $arr['paySign'] = $this->sign($message, 'RSA');
        return $arr;
    }

    private function sign($message,$signType='sha256WithRSAEncryption')
    {
        $res = file_get_contents($this->privateKeyPath);
        if($signType=='RSA'){
            $result = openssl_sign($message, $sign, $res,version_compare(PHP_VERSION,'5.4.0', '<') ? SHA256 : OPENSSL_ALGO_SHA256);
        }else{
            if (!in_array('sha256WithRSAEncryption', openssl_get_md_methods(true))) {
                throw new \RuntimeException("当前PHP环境不支持SHA256withRSA");
            }
            $result = openssl_sign($message, $sign, $res, 'sha256WithRSAEncryption');
        }
        if (!$result) {
            throw new \UnexpectedValueException("签名验证过程发生了错误");
        }
        return base64_encode($sign);
    }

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
            'Authorization:'.$this->auth,
            'Content-Type:application/json',
            'Accept:application/json',
            'User-Agent:'.($_SERVER['HTTP_USER_AGENT'] ?? 'WeChat-Pay-Client')
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30); //设置cURL允许执行的最长秒数
        if (!empty($options)) {
            curl_setopt_array($ch, $options);
        }
        // HTTPS证书验证保持开启
        $data = curl_exec($ch);
        curl_close($ch);
        return $data;
    }

    private function getSchema()
    {
        return 'WECHATPAY2-SHA256-RSA2048';
    }

    public function getAuthStr($requestUrl,$reqParams=array())
    {
        $schema = $this->getSchema();
        $token = $this->getToken($requestUrl,$reqParams);
        $this->auth = $schema.' '.$token;
        return $this->auth;
    }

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

    public function getToken($requestUrl,$reqParams=array())
    {
        $body = $reqParams ?  json_encode($reqParams) : '';
        $nonce = $this->getNonce();
        $timestamp = time();
        $message = $this->buildMessage($nonce, $timestamp, $requestUrl,$body);
        $sign = $this->sign($message);
        $serialNo = $this->serialNumber;
        return sprintf('mchid="%s",nonce_str="%s",timestamp="%d",serial_no="%s",signature="%s"',
            $this->mchid, $nonce, $timestamp, $serialNo, $sign
        );
    }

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
     * 通过跳转获取用户的openid，跳转流程如下：
     * 1、设置自己需要调回的url及其其他参数，跳转到微信服务器https://open.weixin.qq.com/connect/oauth2/authorize
     * 2、微信服务处理完成之后会跳转回用户redirect_uri地址，此时会带上一些参数，如：code
     * @return 用户的openid
     */
    public function GetOpenid()
    {
        //通过code获得openid
        if (!isset($_GET['code'])){
            //触发微信返回code码
            $currentUrl = SITE_URL . '/' . WECHAT_OFFICIAL_SDK_PATH . '?order_id=' . rawurlencode($_GET['order_id']);
            $baseUrl = urlencode($currentUrl);
            $url = $this->__CreateOauthUrlForCode($baseUrl);
            Header("Location: $url");
            exit();
        } else {
            //获取code码，以获取openid
            $code = $_GET['code'];
            $openid = $this->getOpenidFromMp($code);
            return $openid;
        }
    }

    /**
     * 构造获取code的url连接
     * @param string $redirectUrl 微信服务器回跳的url，需要url编码
     * @return 返回构造好的url
     */
    private function __CreateOauthUrlForCode($redirectUrl)
    {
        $urlObj["appid"] = $this->appid;
        $urlObj["redirect_uri"] = "$redirectUrl";
        $urlObj["response_type"] = "code";
        $urlObj["scope"] = "snsapi_base";
        $urlObj["state"] = "STATE"."#wechat_redirect";
        $bizString = $this->ToUrlParams($urlObj);
        return "https://open.weixin.qq.com/connect/oauth2/authorize?".$bizString;
    }

    /**
     * 通过code从工作平台获取openid机器access_token
     * @param string $code 微信跳转回来带上的code
     * @return openid
     */
    public function GetOpenidFromMp($code)
    {
        $url = $this->__CreateOauthUrlForOpenid($code);
        $res = self::curlGet($url);
        //取出openid
        $data = json_decode($res,true);
        $openid = $data['openid'] ?? null;
        return $openid;
    }

    public static function curlGet($url = '', $options = array())
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        if (!empty($options)) {
            curl_setopt_array($ch, $options);
        }
        // HTTPS证书验证保持开启
        $data = curl_exec($ch);
        curl_close($ch);
        return $data;
    }

    /**
     * 构造获取open和access_toke的url地址
     * @param string $code，微信跳转带回的code
     * @return 请求的url
     */
    private function __CreateOauthUrlForOpenid($code)
    {
        $urlObj["appid"] = $this->appid;
        $urlObj["secret"] = $this->appKey;
        $urlObj["code"] = $code;
        $urlObj["grant_type"] = "authorization_code";
        $bizString = $this->ToUrlParams($urlObj);
        return "https://api.weixin.qq.com/sns/oauth2/access_token?".$bizString;
    }

    /**
     * 拼接签名字符串
     * @param array $urlObj
     * @return 返回已经拼接好的字符串
     */
    private function ToUrlParams($urlObj)
    {
        $buff = "";
        foreach ($urlObj as $k => $v)
        {
            if($k != "sign") $buff .= $k . "=" . $v . "&";
        }
        $buff = trim($buff, "&");
        return $buff;
    }
}
?>