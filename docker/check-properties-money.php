<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

require __DIR__ . '/check-payment-proof.php';
require __DIR__ . '/../zhongkao/includes/live_checkout.php';

const SITE_URL = 'https://example.invalid/trial';
const ALIPAY_PRIVATE_KEY = 'synthetic';
const WECHAT_CERT_KEY_PATH = __FILE__;
const WECHAT_CERT_SERIAL_NO = 'synthetic';
const WECHAT_APP_KEY = 'synthetic';

function generateInviteCode(): string
{
    static $next = 0;
    return 'trial-' . ++$next;
}

function writeLog(string $message, string $level, array $context): void {}

final class PaymentLedger extends PDO
{
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement
    {
        return parent::query(str_replace(' LOCK IN SHARE MODE', '', $query), $fetchMode, ...$args);
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return parent::prepare(strtr($query, [
            ' FOR UPDATE' => '', 'UNHEX(?)' => '?', 'UTC_TIMESTAMP()' => 'CURRENT_TIMESTAMP',
            'o.created_at + INTERVAL 5 MINUTE' => "datetime(o.created_at, '+5 minutes')",
        ]), $options);
    }

    public function snapshot(): array
    {
        return array_map(fn ($table) => $this->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC),
            ['payment_orders', 'live_payment_receipts', 'invite_codes']);
    }
}

$db = new PaymentLedger('sqlite::memory:');
$db->exec("CREATE TABLE site_settings(setting_key TEXT PRIMARY KEY, setting_value TEXT);
    INSERT INTO site_settings VALUES ('sales_enabled', '1'), ('invite_code_price', '0.29');
    CREATE TABLE payment_orders(id INTEGER PRIMARY KEY, order_id TEXT UNIQUE, payment_type, device_type,
        amount TEXT, status, created_at, paid_at);
    CREATE TABLE live_payment_receipts(purchase_id TEXT PRIMARY KEY, order_id TEXT UNIQUE, receipt_digest,
        created_at, provider, trade_id, paid_at);
    CREATE TABLE invite_codes(code TEXT PRIMARY KEY, order_id, amount TEXT, status, created_at)");

$methods = ['alipay_h5', 'alipay_pc', 'wechat_pc', 'wechat_official'];
foreach ([0, 1] as $local) {
    putenv("FORUM_LOCAL_CHECKOUT=$local");
    foreach ([0, 1] as $enabled) {
        $db->exec("UPDATE site_settings SET setting_value = '$enabled' WHERE setting_key = 'sales_enabled'");
        foreach (range(0, 15) as $mask) {
            $allowed = array_values(array_filter($methods, fn ($i) => $mask & (1 << $i), ARRAY_FILTER_USE_KEY));
            $list = implode(', ', array_reverse($allowed));
            $GLOBALS['test_payment_settings']['FORUM_LIVE_METHODS'] = "$list, unknown, $list";
            $offered = $enabled && !$local ? $allowed : [];
            proof_check(live_checkout_offer($db) === ['price' => $offered ? '0.29' : null, 'methods' => $offered],
                "offer local=$local sales=$enabled mask=$mask");
        }
    }
}
putenv('FORUM_LOCAL_CHECKOUT=0');
$priceUpdate = $db->prepare("UPDATE site_settings SET setting_value = ? WHERE setting_key = 'invite_code_price'");
$number = 0;
$previousTrade = [];
foreach ($methods as $channel) {
    foreach ([1, 29, 100, 201, 230, 1999, 2147483648, 9999999999] as $cents) {
        $case = "$channel $cents";
        $price = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
        $priceUpdate->execute([rtrim(rtrim($price, '0'), '.')]);
        $quote = live_checkout_offer($db)['price'];
        proof_check($quote === $price, "quote $case");
        $arguments = [$db, $channel, hash('sha256', $case), sprintf('%032x', ++$number), $quote];
        $priceUpdate->execute([$cents === 1 ? '0.02' : '0.01']);
        $before = $db->snapshot();
        try {
            live_checkout_create(...$arguments);
            throw new LogicException("stale quote $case");
        } catch (LiveCheckoutPriceChanged) {
            proof_check(!$db->inTransaction() && $before === $db->snapshot(), "stale writes $case");
        }
        $priceUpdate->execute([$price]);
        $id = live_checkout_create(...$arguments);
        $order = ['payment_type' => $channel, 'order_id' => $id, 'amount' => $price];
        if (str_starts_with($channel, 'wechat')) {
            $native = $channel === 'wechat_pc';
            $request = live_payment_wechat_request($id, $price, '2026-12-31 23:59:59', '127.0.0.1', $native ? null : 'trial');
            proof_check($request['amount']['total'] === $cents, "request $case");
            $response = ['out_trade_no' => $id, 'transaction_id' => "trade-$number", 'amount' => $request['amount'],
                'trade_type' => $native ? 'NATIVE' : 'JSAPI'] + $transaction;
            $notice = live_payment_proof(...proof_test_wechat($response, $wx, $key, $time));
        } else {
            $response = ['out_trade_no' => $id, 'trade_no' => "trade-$number", 'total_amount' => $quote] + $alipay;
            $notice = live_payment_proof(proof_test_alipay($response, $ali), [], $form);
            $response['code'] = '10000';
        }
        $query = live_payment_query_result($order, $response)['proof'];
        proof_check($notice === $query && $notice['cents'] === $cents, "query/notice $case");
        $closed = $notice['provider'] === 'wechat'
            ? ['trade_state' => 'CLOSED'] + $response
            : ['trade_status' => 'TRADE_CLOSED', 'receipt_amount' => '0.00'] + $response;
        foreach ([-1, 0, 1] as $delta) {
            $clock = ['expires_at' => '2027-01-01 00:00:00', 'now_utc' => gmdate('Y-m-d H:i:s', strtotime('2027-01-01 UTC') + $delta)];
            $expected = $delta < 0 ? 'pending' : 'cancelled';
            proof_check(live_payment_query_result($clock + $order, $closed)['status'] === $expected,
                "expiry $case delta=$delta");
            $paidAt = $notice['provider'] === 'wechat' ? 'success_time' : 'send_pay_date';
            $uncertain = [$paidAt => $clock['now_utc']] + $closed;
            proof_check(live_payment_query_result($clock + $order, $uncertain)['status'] === 'pending',
                "ambiguous closure $case delta=$delta");
        }
        $before = $db->snapshot();
        $changes = [['cents' => $cents + 1], ['provider' => 'other'], ['method' => 'other']];
        $provider = $notice['provider'];
        if (isset($previousTrade[$provider])) $changes[] = ['trade_id' => $previousTrade[$provider]];
        $previousTrade[$provider] = $notice['trade_id'];
        foreach ($changes as $change) {
            proof_reject(fn () => live_checkout_settle($db, $change + $notice), "mismatch $case " . key($change));
            proof_check(!$db->inTransaction() && $before === $db->snapshot(), "mismatch writes $case");
        }
        live_checkout_settle($db, $number % 2 ? $notice : $query);
        $paid = $db->snapshot();
        proof_check(count($paid[2]) === $number && $paid[2][$number - 1]['order_id'] === $id
            && $paid[2][$number - 1]['amount'] === $price && $paid[2][$number - 1]['status'] === 'active'
            && $paid[0][$number - 1]['status'] === 'paid', "issue $case");
        foreach (['paid', 'refund_pending', 'refunded'] as $state) {
            $db->prepare('UPDATE payment_orders SET status = ? WHERE order_id = ?')->execute([$state, $id]);
            $before = $db->snapshot();
            live_checkout_settle($db, $query);
            live_checkout_settle($db, $notice);
            proof_reject(fn () => live_checkout_settle($db, ['trade_id' => 'different'] + $notice), "trade mismatch $case $state");
            proof_check(!$db->inTransaction() && $before === $db->snapshot(), "replay $case $state");
        }
    }
}
echo "PASS payment properties: 64 offers, $number signed orders, notification/query replay across three states\n";
