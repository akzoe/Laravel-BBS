<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/check-payment-proof.php';
require __DIR__ . '/../zhongkao/includes/live_checkout.php';

define('SITE_URL', 'https://example.invalid/forum');
define('SUBDIR', '/forum');
proof_check(live_checkout_return_url('test-order') === '/forum/payment-return.html?order_id=test-order', '支付返回路径错误');
define('ALIPAY_PRIVATE_KEY', 'synthetic');
define('WECHAT_CERT_KEY_PATH', '');
putenv('FORUM_LOCAL_CHECKOUT=0');

function generateInviteCode(): string
{
    return 'TEST-CODE';
}

function writeLog(string $message, string $level, array $context): void {}

final class CheckoutSample extends PDO
{
    public bool $locked = false;
    public int $issued = 0;
    public array $order = [];

    public function __construct(public string $price, public string $enabled = '1') {}
    public function beginTransaction(): bool { return $this->locked = true; }
    public function inTransaction(): bool { return $this->locked; }
    public function commit(): bool { $this->locked = false; return true; }
    public function rollBack(): bool { $this->locked = false; return true; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement
    {
        proof_check(str_contains($query, 'site_settings') && (!$this->locked || str_contains($query, 'LOCK IN SHARE MODE')), '提交时未锁定站点价格');
        return $this->prepare($query);
    }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            public function __construct(private CheckoutSample $sample, private string $sql) {}
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return ['sales_enabled' => $this->sample->enabled, 'invite_code_price' => $this->sample->price];
            }
            public function execute(?array $params = null): bool
            {
                proof_check($this->sample->locked, '交付未在事务内执行');
                if (str_starts_with($this->sql, 'INSERT INTO invite_codes')) {
                    ++$this->sample->issued;
                } elseif (str_starts_with($this->sql, 'UPDATE live_payment_receipts')) {
                    [$this->sample->order['provider'], $this->sample->order['trade_id']] = $params;
                } elseif (str_starts_with($this->sql, 'UPDATE payment_orders')) {
                    $this->sample->order['status'] = 'paid';
                } elseif (!str_starts_with($this->sql, 'SELECT')) {
                    throw new LogicException('非预期写入');
                }
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                proof_check(str_contains($this->sql, 'FOR UPDATE'), '交付未锁定原单');
                return $this->sample->order;
            }
            public function fetchColumn(int $column = 0): mixed { return false; }
            public function rowCount(): int { return 1; }
        };
    }
}

$closed = ['price' => null, 'methods' => []];
$sample = new CheckoutSample('2.30');
proof_check(live_checkout_offer($sample) === $closed, '未配置名单时不应开放购买');
$GLOBALS['test_payment_settings']['FORUM_LIVE_METHODS'] = ' wechat_pc,unknown,alipay_pc,alipay_pc ';
proof_check(live_checkout_offer($sample) === ['price' => '2.30', 'methods' => ['alipay_pc']], '渠道未按名单和配置过滤');
proof_check(live_checkout_offer(new CheckoutSample('19.99'))['price'] === '19.99', '跨站报价错误');
proof_check(live_checkout_offer(new CheckoutSample('2.30', '0')) === $closed, '停售时仍有报价');
proof_check(live_checkout_offer(new CheckoutSample('0')) === $closed, '零价仍可售');
try {
    live_checkout_create($sample, 'alipay_pc', str_repeat('a', 64), str_repeat('b', 32), '2.01');
    throw new LogicException('改价后没有重新确认');
} catch (LiveCheckoutPriceChanged $error) {
    proof_check(!$sample->locked, '价格变动没有回滚');
}

$expiry = '2026-12-17 00:05:00';
proof_check(live_payment_deadline($expiry, 'alipay') === '2026-12-17 08:05:00', '支付宝截止时间错误');
for ($n = 1; $n <= 10000; ++$n) {
    $price = sprintf('%d.%02d', intdiv($n, 100), $n % 100);
    proof_check(live_checkout_cents($price) === $n, '到账金额错误 ' . $price);
    foreach ([null, 'sample-openid'] as $openid) {
        $request = live_payment_wechat_request('test-order', $price, $expiry, '127.0.0.1', $openid);
        proof_check($request['amount'] === ['total' => $n, 'currency' => 'CNY']
            && $request['notify_url'] === SITE_URL . '/payment_notify.php'
            && $request['time_expire'] === '2026-12-17T08:05:00+08:00'
            && ($request['payer']['openid'] ?? null) === $openid, '微信下单错误 ' . $price);
    }
}

$order = ['order_id' => 'test-order', 'status' => 'pending', 'amount' => '2.01', 'payment_type' => 'wechat_pc',
    'expires_at' => $expiry, 'now_utc' => '2026-12-17 00:06:00', 'purchase_id' => 'test-purchase'];
foreach (['0.29', '2.01', '2.30', '19.99'] as $price) {
    $sample = new CheckoutSample('30.00', '0');
    $sample->order = ['amount' => $price] + $order;
    $paid = ['success_time' => '2026-12-17T08:04:00+08:00', 'amount' => live_payment_wechat_request('test-order', $price, $expiry, '127.0.0.1')['amount']] + $transaction;
    $body = json_encode($paid, JSON_THROW_ON_ERROR);
    $headers = ['wechatpay-timestamp' => (string) $time, 'wechatpay-nonce' => 'sample', 'wechatpay-serial' => 'test-key',
        'wechatpay-signature' => proof_test_signature("$time\nsample\n$body\n", $wx)];
    live_payment_verify_wechat($body, $headers);
    proof_reject(fn () => live_payment_verify_wechat($body . ' ', $headers), '微信查单签名错误未拒绝');
    $result = live_payment_query_result($sample->order, $paid);
    proof_check($result['status'] === 'paid', '迟到查单不能入账');
    live_checkout_settle($sample, $result['proof']);
    $notification = live_payment_proof(...proof_test_wechat($paid, $wx, $key, $time));
    live_checkout_settle($sample, $notification);
    live_checkout_settle($sample, $notification);
    proof_check($sample->issued === 1 && $sample->order['status'] === 'paid', '重复发码或漏发 ' . $price);
}
foreach (['NOTPAY' => 'pending', 'USERPAYING' => 'pending', 'CLOSED' => 'cancelled'] as $state => $expected) {
    $response = ['trade_state' => $state] + $transaction;
    unset($response['success_time']);
    proof_check(live_payment_query_result($order, $response)['status'] === $expected, '微信查单状态错误 ' . $state);
}
proof_check(live_payment_query_result(['now_utc' => '2026-12-17 00:04:59'] + $order, $response)['status'] === 'pending', '截止前错误取消');
foreach (['out_trade_no' => 'other', 'mchid' => 'other', 'amount' => ['total' => 200, 'currency' => 'CNY'], 'trade_type' => 'JSAPI'] as $field => $value) {
    proof_reject(fn () => live_payment_query_result($order, [$field => $value] + $transaction), '微信查单未拒绝 ' . $field);
}

$ali_order = ['payment_type' => 'alipay_pc'] + $order;
$ali_response = ['send_pay_date' => '2026-01-02 07:59:59', 'code' => '10000', 'out_trade_no' => 'test-order', 'trade_no' => 'ali-receipt', 'trade_status' => 'TRADE_SUCCESS', 'total_amount' => '2.01'];
$raw = json_encode($ali_response, JSON_THROW_ON_ERROR);
$envelope = '{"alipay_trade_query_response":' . $raw . ',"sign":"' . proof_test_signature($raw, $ali) . '"}';
$verified = live_payment_alipay_response($envelope);
proof_check(live_payment_query_result($ali_order, $verified)['proof']['cents'] === 201, '支付宝查单凭据无效');
proof_reject(fn () => live_payment_alipay_response(str_replace('2.01', '2.00', $envelope)), '支付宝查单签名错误未拒绝');
proof_check(live_payment_query_result($ali_order, $verified)['proof']['paid_at'] === '2026-01-01 23:59:59', '跨日查单付款时间');
foreach ([null, '', '2026-02-30 00:00:00'] as $invalid) {
    proof_reject(fn () => live_payment_query_result($ali_order, ['send_pay_date' => $invalid] + $verified), '支付宝查单时间异常');
    proof_reject(fn () => live_payment_query_result($order, ['success_time' => $invalid] + $transaction), '微信查单时间异常');
}
$ali_closed = ['trade_status' => 'TRADE_CLOSED'] + $verified;
unset($ali_closed['send_pay_date']);
proof_check(live_payment_query_result($ali_order, $ali_closed)['status'] === 'pending', '关闭但未确认收款金额时错误取消');
$ali_closed['receipt_amount'] = '0.00';
proof_check(live_payment_query_result($ali_order, $ali_closed)['status'] === 'cancelled', '支付宝关闭未生效');
proof_check(live_payment_query_result($ali_order, ['send_pay_date' => '2026-12-17 08:04:00'] + $ali_closed)['status'] === 'pending', '已付款关闭误当未付');
proof_reject(fn () => live_payment_query_result($ali_order, ['seller_id' => 'other'] + $verified), '支付宝未拒绝错误商户');
proof_check(openssl_pkey_export($ali, $pem), '合成签名准备失败');
$encoded = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
proof_check(live_payment_alipay_sign($raw, $encoded) === proof_test_signature($raw, $ali), '支付宝签名失败');
echo "PASS live checkout, 10000 prices x 2, late and repeated delivery, signed queries, closed and unknown states\n";
