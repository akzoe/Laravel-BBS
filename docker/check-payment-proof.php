<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MVP_INIT', true);
require dirname(__DIR__) . '/zhongkao/includes/live_payment_proof.php';

function env(string $name): ?string
{
    return $GLOBALS['test_payment_settings'][$name] ?? null;
}

function proof_check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

function proof_reject(callable $check, string $label): void
{
    try {
        $check();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException($label);
}

function proof_test_signature(string $message, $key): string
{
    proof_check(openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256), '无法生成合成签名');
    return base64_encode($signature);
}

function proof_test_alipay(array $fields, $key): string
{
    ksort($fields, SORT_STRING);
    $parts = [];
    foreach ($fields as $name => $value) {
        $parts[] = $name . '=' . $value;
    }
    $fields['sign'] = proof_test_signature(implode('&', $parts), $key);
    $fields['sign_type'] = 'RSA2';
    return http_build_query($fields);
}

function proof_test_wechat(array $transaction, $key, string $encryption_key, int $time): array
{
    $nonce = bin2hex(random_bytes(6));
    $cipher = openssl_encrypt(json_encode($transaction, JSON_THROW_ON_ERROR), 'aes-256-gcm', $encryption_key, OPENSSL_RAW_DATA, $nonce, $tag, 'transaction');
    proof_check($cipher !== false, '无法生成合成通知');
    $body = json_encode(['event_type' => 'TRANSACTION.SUCCESS', 'resource_type' => 'encrypt-resource', 'resource' => [
        'algorithm' => 'AEAD_AES_256_GCM', 'original_type' => 'transaction', 'nonce' => $nonce,
        'associated_data' => 'transaction', 'ciphertext' => base64_encode($cipher . $tag),
    ]], JSON_THROW_ON_ERROR);
    $headers = ['wechatpay-timestamp' => (string) $time, 'wechatpay-nonce' => 'test-nonce', 'wechatpay-serial' => 'test-key',
        'wechatpay-signature' => proof_test_signature("$time\ntest-nonce\n$body\n", $key)];
    return [$body, $headers, 'application/json'];
}

$ali = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$wx = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
proof_check($ali !== false && $wx !== false, '无法创建测试密钥');
define('ALIPAY_APP_ID', 'test-ali-app');
define('WECHAT_APP_ID', 'test-wx-app');
define('WECHAT_MCH_ID', 'test-wx-merchant');
define('ALIPAY_PUBLIC_KEY', openssl_pkey_get_details($ali)['key']);
$GLOBALS['test_payment_settings'] = ['ALIPAY_SELLER_ID' => 'test-ali-seller', 'WECHAT_PLATFORM_KEY_ID' => 'test-key',
    'WECHAT_PLATFORM_PUBLIC_KEY' => openssl_pkey_get_details($wx)['key'], 'WECHAT_API_V3_KEY' => random_bytes(32)];
$time = time();
$alipay = ['gmt_payment' => '2026-01-02 07:59:59', 'app_id' => ALIPAY_APP_ID, 'seller_id' => env('ALIPAY_SELLER_ID'), 'trade_status' => 'TRADE_SUCCESS',
    'notify_type' => 'trade_status_sync', 'notify_time' => (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s'),
    'out_trade_no' => 'test-order', 'trade_no' => 'ali-receipt', 'total_amount' => '2.01'];
$form = 'application/x-www-form-urlencoded; charset=utf-8';
$body = proof_test_alipay($alipay, $ali);
$proof = live_payment_proof($body, [], $form);
proof_check($proof === ['provider' => 'alipay', 'app_id' => ALIPAY_APP_ID, 'merchant_id' => env('ALIPAY_SELLER_ID'), 'currency' => 'CNY', 'paid_at' => '2026-01-01 23:59:59',
    'order_id' => 'test-order', 'trade_id' => 'ali-receipt', 'cents' => 201, 'method' => null], '支付宝有效凭证不匹配');
foreach (['gmt_payment' => 'invalid', 'seller_id' => 'other', 'trade_status' => 'WAIT_BUYER_PAY', 'app_id' => 'other', 'total_amount' => '2.001', 'trans_currency' => 'USD'] as $field => $value) {
    proof_reject(fn () => live_payment_proof(proof_test_alipay([$field => $value] + $alipay, $ali), [], $form), '未拒绝支付宝字段 ' . $field);
}
proof_reject(fn () => live_payment_proof($body . '&seller_id=other', [], $form), '未拒绝重复字段');
proof_reject(fn () => live_payment_proof(proof_test_alipay($alipay, $wx), [], $form), '未拒绝错误的支付宝签名');
$transaction = ['success_time' => '2026-01-02T07:59:59+08:00', 'appid' => WECHAT_APP_ID, 'mchid' => WECHAT_MCH_ID, 'trade_state' => 'SUCCESS', 'trade_type' => 'NATIVE',
    'out_trade_no' => 'test-order', 'transaction_id' => 'wx-receipt', 'amount' => ['total' => 201, 'currency' => 'CNY']];
$key = env('WECHAT_API_V3_KEY');
foreach (['NATIVE' => 'wechat_pc', 'JSAPI' => 'wechat_official'] as $type => $method) {
    $proof = live_payment_proof(...proof_test_wechat(['trade_type' => $type] + $transaction, $wx, $key, $time));
    proof_check($proof === ['provider' => 'wechat', 'app_id' => WECHAT_APP_ID, 'merchant_id' => WECHAT_MCH_ID, 'currency' => 'CNY', 'paid_at' => '2026-01-01 23:59:59',
        'order_id' => 'test-order', 'trade_id' => 'wx-receipt', 'cents' => 201, 'method' => $method], '微信有效凭证不匹配');
}
foreach (['success_time' => 'invalid', 'mchid' => 'other', 'trade_state' => 'NOTPAY', 'amount' => ['total' => 201, 'currency' => 'USD']] as $field => $value) {
    proof_reject(fn () => live_payment_proof(...proof_test_wechat([$field => $value] + $transaction, $wx, $key, $time)), '未拒绝微信字段 ' . $field);
}
proof_reject(fn () => live_payment_proof(...proof_test_wechat($transaction, $ali, $key, $time)), '未拒绝错误的微信签名');
proof_reject(fn () => live_payment_proof(...proof_test_wechat($transaction, $wx, random_bytes(32), $time)), '未拒绝错误的微信加密密钥');
proof_reject(fn () => live_payment_proof(...proof_test_wechat($transaction, $wx, $key, $time - 3600)), '未拒绝过期通知');
proof_reject(fn () => live_payment_proof('', [], 'text/xml'), '未拒绝不支持的 V2 通知');
echo "支付通知校验通过（合成密钥和报文，无网络、数据库或商户配置）。\n";
