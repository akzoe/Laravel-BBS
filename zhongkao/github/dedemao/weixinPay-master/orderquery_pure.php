<?php

define('MVP_INIT', true);
require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/../../../includes/functions.php');
require_once(__DIR__ . '/../../../includes/local_checkout.php');
require_once(__DIR__ . '/../../../includes/live_checkout.php');

setSecurityHeaders();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (LOCAL_CHECKOUT_ENABLED) {
    http_response_code(404);
    exit(json_encode(['code' => 2, 'msg' => '接口不可用']));
}

$order_id = $_GET['out_trade_no'] ?? $_POST['out_trade_no'] ?? '';
if (!is_string($order_id)) {
    $order_id = '';
}

try {
    $state = live_checkout_status($order_id);
} catch (Throwable $error) {
    http_response_code(503);
    exit(json_encode(['code' => 2, 'msg' => '订单服务暂时不可用'], JSON_UNESCAPED_UNICODE));
}

if ($state === null) {
    exit(json_encode(['code' => 2, 'msg' => '订单不存在或不属于当前浏览器'], JSON_UNESCAPED_UNICODE));
}

if ($state['status'] === 'paid') {
    echo json_encode(['code' => 0, 'msg' => '支付成功'], JSON_UNESCAPED_UNICODE);
} elseif ($state['status'] === 'checking') {
    echo json_encode(['code' => 3, 'msg' => '支付结果待核对，请查看原单，勿重复付款'], JSON_UNESCAPED_UNICODE);
} elseif ($state['status'] === 'pending') {
    echo json_encode(['code' => 1, 'msg' => '等待支付中'], JSON_UNESCAPED_UNICODE);
} else {
    echo json_encode(['code' => 2, 'msg' => '订单已结束'], JSON_UNESCAPED_UNICODE);
}
