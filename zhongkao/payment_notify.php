<?php

define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/live_payment_proof.php';
require_once 'includes/local_checkout.php';
require_once 'includes/live_checkout.php';

if (LOCAL_CHECKOUT_ENABLED || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    exit;
}

$body = file_get_contents('php://input');
if ($body === false) {
    http_response_code(400);
    exit;
}
$headers = [];
foreach (['HTTP_WECHATPAY_TIMESTAMP' => 'wechatpay-timestamp', 'HTTP_WECHATPAY_NONCE' => 'wechatpay-nonce',
    'HTTP_WECHATPAY_SERIAL' => 'wechatpay-serial', 'HTTP_WECHATPAY_SIGNATURE' => 'wechatpay-signature',
    'HTTP_WECHATPAY_SIGNATURE_TYPE' => 'wechatpay-signature-type'] as $server => $name) {
    if (isset($_SERVER[$server])) {
        $headers[$name] = $_SERVER[$server];
    }
}
$content_type = $_SERVER['CONTENT_TYPE'] ?? '';

try {
    $proof = live_payment_proof($body, $headers, $content_type);
} catch (Throwable $error) {
    writeLog('支付通知拒绝', 'warning', ['error' => $error->getMessage()]);
    http_response_code(400);
    exit;
}

try {
    live_checkout_settle(getDatabase(), $proof);
} catch (Throwable $error) {
    writeLog('支付通知待重试', 'error', ['order_id' => $proof['order_id']]);
    http_response_code(503);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
if ($proof['provider'] === 'alipay') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'success';
} else {
    echo json_encode(['code' => 'SUCCESS', 'message' => '成功'], JSON_UNESCAPED_UNICODE);
}
