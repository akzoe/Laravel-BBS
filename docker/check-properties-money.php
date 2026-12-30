<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

require __DIR__ . '/check-payment-proof.php';
require __DIR__ . '/../zhongkao/includes/live_checkout.php';
require __DIR__ . '/../zhongkao/includes/local_checkout.php';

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
            ' FOR UPDATE' => '', ' LOCK IN SHARE MODE' => '', 'UNHEX(?)' => '?', 'UTC_TIMESTAMP()' => 'CURRENT_TIMESTAMP',
            'p.created_at + INTERVAL 5 MINUTE' => "datetime(p.created_at, '+5 minutes')",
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
        created_at, provider, trade_id, paid_at, dispatch_state);
    CREATE TABLE invite_codes(id INTEGER PRIMARY KEY, code TEXT UNIQUE, order_id UNIQUE, amount TEXT, status, created_at, used_by, recipient_user_id, used_at)");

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
            $response['send_pay_date'] = $response['gmt_payment'];
        }
        $query = live_payment_query_result($order, $response)['proof'];
        proof_check($notice === $query && $notice['cents'] === $cents, "query/notice $case");
        $closed = $notice['provider'] === 'wechat'
            ? ['trade_state' => 'CLOSED'] + $response
            : ['trade_status' => 'TRADE_CLOSED', 'receipt_amount' => '0.00'] + $response;
        unset($closed['success_time'], $closed['send_pay_date']);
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
        proof_check($paid[0][$number - 1]['paid_at'] === '2026-01-01 23:59:59'
            && $paid[1][$number - 1]['paid_at'] === '2026-01-01 23:59:59', "payment date $case");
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
$digest = hash('sha256', 'abandoned');
$newOrder = fn () => live_checkout_create($db, 'wechat_pc', $digest, bin2hex(random_bytes(16)), $price);
$expire = $db->prepare("UPDATE payment_orders SET created_at = datetime('now', '-5 minutes') WHERE order_id = ?");
$oauth = live_checkout_create($db, 'wechat_official', $digest, bin2hex(random_bytes(16)), $price);
proof_check(live_checkout_dispatch($db, $oauth, $digest, 'wechat_official', false)['order_id'] === $oauth,
    'OAuth preflight should validate the browser and order');
$expire->execute([$oauth]);
proof_check(live_checkout_buyer_orders($db, $digest, $oauth)[0]['status'] === 'cancelled'
    && live_checkout_dispatch($db, $oauth, $digest, 'wechat_official') === null, 'expired OAuth return must not dispatch');
$jsapi = file_get_contents(__DIR__ . '/../zhongkao/github/dedemao/weixinPay-master/jsapi-v3.php');
proof_check(preg_match("/live_checkout_load\('wechat_official', dispatch: false\).*?->GetOpenid\(\).*?live_checkout_load\('wechat_official'\).*?->doPay\(/s", $jsapi) === 1,
    'OAuth must finish before the SDK marks dispatch');
$authorized = live_checkout_create($db, 'wechat_official', hash('sha256', 'authorized'), bin2hex(random_bytes(16)), $price);
foreach ([false, true, true] as $dispatch) {
    $prepared = live_checkout_dispatch($db, $authorized, hash('sha256', 'authorized'), 'wechat_official', $dispatch);
    proof_check($prepared['order_id'] === $authorized && $prepared['amount'] === $price, 'authorized SDK dispatch');
}
$expire->execute([$authorized]);
proof_check(live_checkout_buyer_orders($db, hash('sha256', 'authorized'))[0]['status'] === 'checking', 'authorized payment became local');
$never = $newOrder();
try {
    live_checkout_dispatch($db, $never, hash('sha256', 'wrong'), 'wechat_pc');
    throw new LogicException('foreign receipt allowed');
} catch (DomainException) {
    proof_check(!$db->inTransaction(), 'dispatch lock leak');
}
$expire->execute([$never]);
proof_check(live_checkout_buyer_orders($db, $digest)[0]['status'] === 'cancelled', 'abandoned checkout still blocks signup');
proof_check(live_checkout_dispatch($db, $never, $digest, 'wechat_pc') === null, 'cancelled order dispatched');
$abandoned = $newOrder();
$expire->execute([$abandoned]);
$started = $newOrder();
proof_check($started !== $abandoned && live_checkout_buyer_orders($db, $digest, $abandoned)[0]['status'] === 'cancelled',
    'direct checkout retry did not release local order');
foreach ([1, 2] as $attempt) {
    proof_check(live_checkout_dispatch($db, $started, $digest, 'wechat_pc')['order_id'] === $started, 'dispatch retry');
}
$expire->execute([$started]);
proof_check(live_checkout_buyer_orders($db, $digest)[0]['status'] === 'checking', 'dispatched order cancelled');
$db->exec('UPDATE live_payment_receipts SET dispatch_state = NULL');
proof_check(live_checkout_buyer_orders($db, $digest)[0]['status'] === 'checking', 'legacy order cancelled');
$db->exec("CREATE TABLE support_tickets(order_id);
    CREATE TABLE local_checkout_receipts(order_id, receipt_digest, channel_state);
    INSERT INTO payment_orders(order_id,payment_type,amount,status,paid_at) VALUES ('L','local_checkout','1.00','paid',CURRENT_TIMESTAMP);
    INSERT INTO local_checkout_receipts VALUES ('L','local','paid');
    INSERT INTO invite_codes(code,order_id,status,recipient_user_id) VALUES ('taken','L','active',7)");
proof_check(!local_checkout_available_codes($db, 'local')
    && local_checkout_buyer_orders($db, 'local')['L']['invite_status'] === 'inconsistent', 'local recipient cannot be reused');
$db->exec("UPDATE payment_orders SET status='paid' WHERE order_id='$id';
    UPDATE invite_codes SET recipient_user_id=7 WHERE order_id='$id'");
$buyer = fn () => live_checkout_buyer_orders($db, $arguments[2], $id)[0];
proof_check($buyer()['invite_status'] === 'inconsistent' && $buyer()['code'] === null, 'live recipient cannot be reused');
$db->exec("DELETE FROM invite_codes WHERE order_id='$id'");
proof_check($buyer()['invite_status'] === null, 'missing code eligible without prior ticket');
$db->exec("INSERT INTO support_tickets VALUES ('$id')");
proof_check($buyer()['invite_status'] === 'inconsistent', 'prior ticket must suppress self-service recovery');
echo "PASS payment properties: 64 offers, $number signed orders, notification/query replay across three states\n";
