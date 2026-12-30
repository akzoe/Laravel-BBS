<?php

declare(strict_types=1);

if (!defined('MVP_INIT')) {
    http_response_code(404);
    exit;
}

function live_payment_query_http(string $url, array $headers, ?string $form = null): array
{
    $response_headers = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_USERAGENT => 'ForumCheckout/1.0',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$response_headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $response_headers[strtolower(trim($key))] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($form !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $form);
    }
    $body = curl_exec($curl);
    if (!is_string($body) || strlen($body) > 65536 || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Payment query unavailable');
    }
    return [$body, $response_headers];
}

function live_payment_sign(string $message, string $key): string
{
    if (!openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Payment signing failed');
    }
    return base64_encode($signature);
}

function live_payment_alipay_sign(string $message, string $key): string
{
    if (!str_starts_with(trim($key), '-----BEGIN ')) {
        $key = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(preg_replace('/\s+/', '', $key), 64, "\n")
            . "-----END PRIVATE KEY-----\n";
    }
    return live_payment_sign($message, $key);
}

function live_payment_query_wechat(string $id): array
{
    $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($id) . '?mchid=' . rawurlencode(WECHAT_MCH_ID);
    $timestamp = time();
    $nonce = bin2hex(random_bytes(16));
    $signature = live_payment_sign("GET\n$path\n$timestamp\n$nonce\n\n", file_get_contents(WECHAT_CERT_KEY_PATH));
    $authorization = sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%d",serial_no="%s",signature="%s"',
        WECHAT_MCH_ID, $nonce, $timestamp, WECHAT_CERT_SERIAL_NO, $signature);
    [$body, $headers] = live_payment_query_http('https://api.mch.weixin.qq.com' . $path,
        ['Accept: application/json', 'Authorization: ' . $authorization]);
    live_payment_verify_wechat($body, $headers);
    return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
}

function live_payment_alipay_response(string $body): array
{
    if (!preg_match('/\A\s*\{\s*"alipay_trade_query_response"\s*:\s*(\{.*\})\s*,\s*"sign"\s*:\s*"([a-zA-Z0-9+\/=]+)"\s*\}\s*\z/s', $body, $match)) {
        throw new RuntimeException('Invalid payment query response');
    }
    $signature = base64_decode($match[2], true);
    if ($signature === false || openssl_verify($match[1], $signature, live_payment_verification_key(ALIPAY_PUBLIC_KEY), OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('Invalid payment query signature');
    }
    return json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
}

function live_payment_query_alipay(string $id): array
{
    $params = [
        'app_id' => ALIPAY_APP_ID,
        'biz_content' => json_encode(['out_trade_no' => $id], JSON_THROW_ON_ERROR),
        'charset' => 'utf-8',
        'format' => 'JSON',
        'method' => 'alipay.trade.query',
        'sign_type' => 'RSA2',
        'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s'),
        'version' => '1.0',
    ];
    $parts = [];
    foreach ($params as $key => $value) {
        $parts[] = $key . '=' . $value;
    }
    $params['sign'] = live_payment_alipay_sign(implode('&', $parts), ALIPAY_PRIVATE_KEY);
    [$body] = live_payment_query_http('https://openapi.alipay.com/gateway.do', ['Accept: application/json'], http_build_query($params));
    return live_payment_alipay_response($body);
}

function live_payment_query_result(array $order, array $response): array
{
    if (!in_array($order['payment_type'], LIVE_PAYMENT_METHODS, true)
        || ($response['out_trade_no'] ?? null) !== $order['order_id']) {
        throw new RuntimeException('Unexpected payment order');
    }
    $cents = live_payment_cents($order['amount']);
    if (str_starts_with($order['payment_type'], 'wechat_')) {
        if (($response['appid'] ?? null) !== WECHAT_APP_ID || ($response['mchid'] ?? null) !== WECHAT_MCH_ID
            || (isset($response['trade_type']) && $response['trade_type'] !== ($order['payment_type'] === 'wechat_pc' ? 'NATIVE' : 'JSAPI'))
            || ($response['amount']['total'] ?? null) !== $cents || ($response['amount']['currency'] ?? null) !== 'CNY') {
            throw new RuntimeException('Unexpected WeChat transaction');
        }
        $state = $response['trade_state'] ?? null;
        if ($state === 'SUCCESS') {
            return ['status' => 'paid', 'proof' => live_payment_wechat_transaction($response)];
        }
        $closed = $state === 'CLOSED' && empty($response['success_time']);
    } else {
        if (($response['code'] ?? null) !== '10000' || ($response['app_id'] ?? ALIPAY_APP_ID) !== ALIPAY_APP_ID
            || ($response['seller_id'] ?? env('ALIPAY_SELLER_ID')) !== env('ALIPAY_SELLER_ID')
            || !is_string($response['total_amount'] ?? null) || live_payment_cents($response['total_amount']) !== $cents) {
            throw new RuntimeException('Unexpected Alipay transaction');
        }
        foreach (['currency', 'trans_currency', 'settle_currency', 'pay_currency', 'order_currency'] as $key) {
            if (isset($response[$key]) && $response[$key] !== 'CNY') {
                throw new RuntimeException('Unexpected Alipay currency');
            }
        }
        $state = $response['trade_status'] ?? null;
        if (in_array($state, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            if (!is_string($response['trade_no'] ?? null) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $response['trade_no'])) {
                throw new RuntimeException('Invalid Alipay transaction');
            }
            return ['status' => 'paid', 'proof' => [
                'provider' => 'alipay', 'app_id' => ALIPAY_APP_ID, 'merchant_id' => env('ALIPAY_SELLER_ID'),
                'currency' => 'CNY', 'paid_at' => live_payment_paid_at($response['send_pay_date'] ?? null, 'alipay'),
                'order_id' => $order['order_id'], 'trade_id' => $response['trade_no'], 'cents' => $cents, 'method' => null,
            ]];
        }
        $closed = $state === 'TRADE_CLOSED' && empty($response['send_pay_date']) && empty($response['fund_bill_list'])
            && in_array($response['receipt_amount'] ?? null, ['0', '0.00'], true)
            && in_array($response['buyer_pay_amount'] ?? '0', ['0', '0.00'], true);
    }
    return ['status' => $closed && $order['now_utc'] >= $order['expires_at'] ? 'cancelled' : 'pending'];
}
