<?php

declare(strict_types=1);

if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit;
}

function live_payment_text($value): bool
{
    return is_string($value) && $value !== '' && trim($value) === $value;
}

function live_payment_verification_key($value)
{
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException('支付验签公钥未配置');
    }
    $value = trim($value);
    if (strpos($value, '-----BEGIN ') !== 0) {
        $encoded = preg_replace('/\s+/', '', $value);
        if (base64_decode($encoded, true) === false) {
            throw new RuntimeException('支付验签公钥格式错误');
        }
        $value = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($encoded, 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
    $key = openssl_pkey_get_public($value);
    $details = $key === false ? false : openssl_pkey_get_details($key);
    if (!is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
        throw new RuntimeException('支付验签公钥无效');
    }
    return $key;
}

function live_payment_cents(string $amount): int
{
    if (!preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', $amount, $parts)) {
        throw new RuntimeException('Invalid payment amount');
    }
    $cents = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    if ($cents < 1) {
        throw new RuntimeException('Invalid payment amount');
    }
    return $cents;
}

function live_payment_wechat_request(string $order_id, string $price, string $expires_at, string $client_ip, ?string $openid = null): array
{
    $fields = [
        'appid' => WECHAT_APP_ID,
        'mchid' => WECHAT_MCH_ID,
        'description' => '邀请码购买',
        'attach' => 'pay',
        'notify_url' => SITE_URL . '/payment_notify.php',
        'out_trade_no' => $order_id,
        'time_expire' => live_payment_deadline($expires_at, 'wechat'),
        'amount' => ['total' => live_payment_cents($price), 'currency' => 'CNY'],
        'scene_info' => ['payer_client_ip' => $client_ip],
    ];
    if ($openid !== null) {
        $fields['payer'] = ['openid' => $openid];
    }
    return $fields;
}

// Only use a provider payment timestamp from the verified payload. Missing or
// malformed times must be reconciled, never booked at notification time.
function live_payment_paid_at(mixed $value, string $provider): string
{
    $format = $provider === 'wechat' ? DateTimeInterface::RFC3339 : 'Y-m-d H:i:s';
    if (!is_string($value) || strlen($value) > 25 || str_contains($value, "\0")) {
        throw new RuntimeException('Missing payment time');
    }
    if ($provider === 'wechat' && str_ends_with($value, 'Z')) {
        $value = substr($value, 0, -1) . '+00:00';
    }
    $time = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('Asia/Shanghai'));
    if (!$time || $time->format($format) !== $value || abs($time->getOffset()) > 14 * 3600
        || $time->getTimestamp() < 0 || $time->getTimestamp() > time() + 300) {
        throw new RuntimeException('Invalid payment time');
    }
    return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function live_payment_deadline(string $utc, string $provider): string
{
    $time = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $time->setTimezone(new DateTimeZone('Asia/Shanghai'))
        ->format($provider === 'wechat' ? DATE_RFC3339 : 'Y-m-d H:i:s');
}

function live_payment_configured(string $method): bool
{
    if (in_array($method, ['alipay_h5', 'alipay_pc'], true)) {
        return live_payment_text(ALIPAY_APP_ID) && trim((string) ALIPAY_PRIVATE_KEY) !== ''
            && trim((string) ALIPAY_PUBLIC_KEY) !== '' && live_payment_text(env('ALIPAY_SELLER_ID'));
    }
    if (!in_array($method, ['wechat_pc', 'wechat_official'], true)) {
        return false;
    }
    return live_payment_text(WECHAT_APP_ID) && live_payment_text(WECHAT_MCH_ID)
        && live_payment_text(WECHAT_CERT_KEY_PATH) && live_payment_text(WECHAT_CERT_SERIAL_NO)
        && is_string(env('WECHAT_API_V3_KEY')) && strlen(env('WECHAT_API_V3_KEY')) === 32
        && live_payment_text(env('WECHAT_PLATFORM_KEY_ID'))
        && trim((string) env('WECHAT_PLATFORM_PUBLIC_KEY')) !== '' && is_file(WECHAT_CERT_KEY_PATH)
        && ($method !== 'wechat_official' || live_payment_text(WECHAT_APP_KEY));
}

function live_payment_form(string $body): array
{
    if ($body === '' || strlen($body) > 65536) {
        throw new RuntimeException('Invalid payment notification');
    }
    $fields = [];
    foreach (explode('&', $body) as $part) {
        if ($part === '' || strpos($part, '=') === false || preg_match('/%(?![0-9a-fA-F]{2})/', $part)) {
            throw new RuntimeException('Invalid payment notification');
        }
        [$name, $value] = explode('=', $part, 2);
        $name = urldecode($name);
        $value = urldecode($value);
        if (!preg_match('/\A[a-zA-Z0-9_]+\z/D', $name) || array_key_exists($name, $fields)
            || !preg_match('//u', $value) || strpos($value, "\0") !== false) {
            throw new RuntimeException('Invalid payment notification');
        }
        $fields[$name] = $value;
    }
    return $fields;
}

function live_payment_alipay(string $body): array
{
    $fields = live_payment_form($body);
    foreach (['sign', 'sign_type', 'app_id', 'seller_id', 'trade_status', 'notify_type', 'notify_time', 'out_trade_no', 'trade_no', 'total_amount'] as $name) {
        if (!isset($fields[$name]) || !live_payment_text($fields[$name])) {
            throw new RuntimeException('Invalid payment notification');
        }
    }
    if ($fields['sign_type'] !== 'RSA2'
        || $fields['app_id'] !== ALIPAY_APP_ID || $fields['seller_id'] !== env('ALIPAY_SELLER_ID')
        || $fields['notify_type'] !== 'trade_status_sync'
        || !in_array($fields['trade_status'], ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)
        || (isset($fields['charset']) && strtolower($fields['charset']) !== 'utf-8')
        || (isset($fields['currency']) && $fields['currency'] !== 'CNY')
        || (isset($fields['trans_currency']) && $fields['trans_currency'] !== 'CNY')
        || (isset($fields['settle_currency']) && $fields['settle_currency'] !== 'CNY')) {
        throw new RuntimeException('Invalid payment notification');
    }
    $signature = base64_decode($fields['sign'], true);
    unset($fields['sign'], $fields['sign_type']);
    ksort($fields, SORT_STRING);
    $parts = [];
    foreach ($fields as $name => $value) {
        if ($value !== '') {
            $parts[] = $name . '=' . $value;
        }
    }
    if ($signature === false || openssl_verify(implode('&', $parts), $signature, live_payment_verification_key(ALIPAY_PUBLIC_KEY), OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('Invalid payment signature');
    }
    $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fields['notify_time'], new DateTimeZone('Asia/Shanghai'));
    if ($time === false || $time->format('Y-m-d H:i:s') !== $fields['notify_time']
        || $time->getTimestamp() > time() + 300 || $time->getTimestamp() < time() - 172800) {
        throw new RuntimeException('Expired payment notification');
    }
    if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $fields['out_trade_no'])
        || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $fields['trade_no'])) {
        throw new RuntimeException('Invalid payment identifier');
    }
    $cents = live_payment_cents($fields['total_amount']);
    return ['provider' => 'alipay', 'app_id' => $fields['app_id'], 'merchant_id' => $fields['seller_id'], 'currency' => 'CNY',
        'paid_at' => live_payment_paid_at($fields['gmt_payment'] ?? null, 'alipay'),
        'order_id' => $fields['out_trade_no'], 'trade_id' => $fields['trade_no'], 'cents' => $cents, 'method' => null];
}

function live_payment_verify_wechat(string $body, array $headers): void
{
    foreach (['wechatpay-timestamp', 'wechatpay-nonce', 'wechatpay-serial', 'wechatpay-signature'] as $name) {
        if (!isset($headers[$name]) || !live_payment_text($headers[$name])) {
            throw new RuntimeException('Invalid payment notification');
        }
    }
    $timestamp = $headers['wechatpay-timestamp'];
    $nonce = $headers['wechatpay-nonce'];
    $serial = $headers['wechatpay-serial'];
    $signature = base64_decode($headers['wechatpay-signature'], true);
    if (!live_payment_text(WECHAT_MCH_ID) || !live_payment_text(WECHAT_APP_ID)
        || !live_payment_text(env('WECHAT_PLATFORM_KEY_ID'))
        || !is_string(env('WECHAT_API_V3_KEY')) || strlen(env('WECHAT_API_V3_KEY')) !== 32
        || strlen($body) > 65536
        || !preg_match('/\A[0-9]{10}\z/D', $timestamp)
        || abs(time() - (int) $timestamp) > 300
        || !preg_match('/\A[\x21-\x7e]{1,128}\z/D', $nonce)
        || !hash_equals(env('WECHAT_PLATFORM_KEY_ID'), $serial)
        || (isset($headers['wechatpay-signature-type']) && $headers['wechatpay-signature-type'] !== 'WECHATPAY2-SHA256-RSA2048')
        || $signature === false
        || openssl_verify($timestamp . "\n" . $nonce . "\n" . $body . "\n", $signature, live_payment_verification_key(env('WECHAT_PLATFORM_PUBLIC_KEY')), OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('Invalid payment signature');
    }
}

function live_payment_wechat(string $body, array $headers): array
{
    live_payment_verify_wechat($body, $headers);
    $notification = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($notification) || ($notification['event_type'] ?? null) !== 'TRANSACTION.SUCCESS'
        || ($notification['resource_type'] ?? null) !== 'encrypt-resource'
        || !isset($notification['resource']) || !is_array($notification['resource'])) {
        throw new RuntimeException('Invalid payment notification');
    }
    $resource = $notification['resource'];
    if (($resource['algorithm'] ?? null) !== 'AEAD_AES_256_GCM'
        || ($resource['original_type'] ?? null) !== 'transaction'
        || !isset($resource['ciphertext'], $resource['nonce'])
        || !is_string($resource['ciphertext']) || !is_string($resource['nonce'])
        || strlen($resource['nonce']) !== 12 || !is_string($resource['associated_data'] ?? '')) {
        throw new RuntimeException('Invalid payment resource');
    }
    $ciphertext = base64_decode($resource['ciphertext'], true);
    if ($ciphertext === false || strlen($ciphertext) <= 16) {
        throw new RuntimeException('Invalid payment resource');
    }
    $plain = openssl_decrypt(substr($ciphertext, 0, -16), 'aes-256-gcm', env('WECHAT_API_V3_KEY'), OPENSSL_RAW_DATA, $resource['nonce'], substr($ciphertext, -16), $resource['associated_data'] ?? '');
    if ($plain === false) {
        throw new RuntimeException('Invalid payment resource');
    }
    return live_payment_wechat_transaction(json_decode($plain, true, 32, JSON_THROW_ON_ERROR));
}

function live_payment_wechat_transaction(array $transaction): array
{
    if (!is_array($transaction) || ($transaction['appid'] ?? null) !== WECHAT_APP_ID
        || ($transaction['mchid'] ?? null) !== WECHAT_MCH_ID
        || ($transaction['trade_state'] ?? null) !== 'SUCCESS'
        || !isset($transaction['out_trade_no'], $transaction['transaction_id'], $transaction['amount'])
        || !is_string($transaction['out_trade_no']) || !is_string($transaction['transaction_id'])
        || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $transaction['out_trade_no'])
        || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $transaction['transaction_id'])
        || !is_array($transaction['amount']) || ($transaction['amount']['currency'] ?? null) !== 'CNY'
        || !isset($transaction['amount']['total']) || !is_int($transaction['amount']['total']) || $transaction['amount']['total'] <= 0) {
        throw new RuntimeException('Invalid payment transaction');
    }
    $methods = ['NATIVE' => 'wechat_pc', 'JSAPI' => 'wechat_official'];
    $trade_type = $transaction['trade_type'] ?? null;
    if (!is_string($trade_type) || !isset($methods[$trade_type])) {
        throw new RuntimeException('Invalid payment trade type');
    }
    return ['provider' => 'wechat', 'app_id' => $transaction['appid'], 'merchant_id' => $transaction['mchid'], 'currency' => 'CNY',
        'paid_at' => live_payment_paid_at($transaction['success_time'] ?? null, 'wechat'),
        'order_id' => $transaction['out_trade_no'], 'trade_id' => $transaction['transaction_id'], 'cents' => $transaction['amount']['total'], 'method' => $methods[$trade_type]];
}

function live_payment_proof(string $body, array $headers, string $content_type): array
{
    $type = strtolower(trim(explode(';', $content_type, 2)[0]));
    if ($type === 'application/x-www-form-urlencoded') {
        return live_payment_alipay($body);
    }
    if ($type === 'application/json') {
        return live_payment_wechat($body, $headers);
    }
    throw new RuntimeException('Unsupported payment notification');
}
