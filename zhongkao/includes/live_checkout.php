<?php

if (!defined('MVP_INIT')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/live_payment_proof.php';
require_once __DIR__ . '/live_payment_query.php';

const LIVE_PAYMENT_RECEIPT_COOKIE = 'forum_live_receipt';
const LIVE_PAYMENT_METHODS = ['alipay_h5', 'alipay_pc', 'wechat_pc', 'wechat_official'];

function live_checkout_methods(): array
{
    if (getenv('FORUM_LOCAL_CHECKOUT') === '1') {
        return [];
    }
    $allowed = array_map('trim', explode(',', (string) env('FORUM_LIVE_METHODS')));
    return array_values(array_filter(array_intersect(LIVE_PAYMENT_METHODS, $allowed), 'live_payment_configured'));
}

function live_checkout_offer(PDO $db): array
{
    $closed = ['price' => null, 'methods' => []];
    $methods = live_checkout_methods();
    if (!$methods || !live_checkout_secure()) {
        return $closed;
    }
    try {
        return ['price' => live_checkout_price($db), 'methods' => $methods];
    } catch (RuntimeException $error) {
        return $closed;
    }
}

function live_checkout_invalidate_csrf(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time']);
    }
}

function live_checkout_secure(): bool
{
    if (parse_url(SITE_URL, PHP_URL_SCHEME) === 'https') {
        return true;
    }
    $host = parse_url(SITE_URL, PHP_URL_HOST) ?: '';
    return in_array($host, ['localhost', '127.0.0.1'], true);
}

function live_checkout_require_secure(): void
{
    if (!live_checkout_secure()) {
        http_response_code(403);
        exit('请使用加密连接访问本站。');
    }
}

function live_checkout_set_receipt(): void
{
    setcookie(LIVE_PAYMENT_RECEIPT_COOKIE, bin2hex(random_bytes(32)), [
        'expires' => time() + 365 * 86400,
        'path' => SUBDIR . '/',
        'secure' => parse_url(SITE_URL, PHP_URL_SCHEME) === 'https',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function live_checkout_receipt_digest(): ?string
{
    $receipt = $_COOKIE[LIVE_PAYMENT_RECEIPT_COOKIE] ?? null;
    if (!is_string($receipt) || !preg_match('/\A[0-9a-f]{64}\z/', $receipt)) {
        return null;
    }
    return hash('sha256', DB_NAME . "\0" . SUBDIR . "\0" . $receipt);
}

function live_checkout_fail(int $status, string $message): void
{
    http_response_code($status);
    exit($message);
}

function live_checkout_amount(string $amount): string
{
    $cents = live_payment_cents($amount);
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
}

function live_checkout_cents(string $amount): int
{
    return live_payment_cents($amount);
}

function live_checkout_price(PDO $db, bool $lock_settings = false): string
{
    $sql = "SELECT setting_key, setting_value FROM site_settings
            WHERE setting_key IN ('invite_code_price', 'sales_enabled')";
    $settings = $db->query($sql . ($lock_settings ? ' LOCK IN SHARE MODE' : ''))->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($settings['sales_enabled'] ?? '') !== '1') {
        throw new RuntimeException('本站暂未开放购买，请稍后再试。');
    }
    return live_checkout_amount((string) ($settings['invite_code_price'] ?? ''));
}

function live_checkout_valid_method(string $method): bool
{
    return in_array($method, live_checkout_methods(), true);
}

final class LiveCheckoutPriceChanged extends RuntimeException {}

function live_checkout_create(PDO $db, string $method, string $receipt_digest, string $purchase_id, string $confirmed_price): string
{
    if (!live_checkout_valid_method($method)) {
        live_checkout_fail(400, '不支持的支付方式。');
    }
    if (!preg_match('/\A[0-9a-f]{64}\z/', $receipt_digest) || !preg_match('/\A[0-9a-f]{32}\z/', $purchase_id)) {
        live_checkout_fail(400, '购买请求无效，请重新打开购买页面。');
    }
    $db->beginTransaction();
    try {
        $price = live_checkout_price($db, true);
        if ($price !== $confirmed_price) {
            throw new LiveCheckoutPriceChanged();
        }
        live_checkout_expire_local($db, $receipt_digest);
        $stmt = $db->prepare("SELECT o.order_id, r.receipt_digest
                              FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
                              WHERE r.purchase_id = ? OR (r.receipt_digest = UNHEX(?) AND o.status = 'pending')
                              ORDER BY r.purchase_id = ? DESC, o.id DESC LIMIT 1 FOR UPDATE");
        $stmt->execute([$purchase_id, $receipt_digest, $purchase_id]);
        $order = $stmt->fetch();
        if ($order) {
            if (!hash_equals($order['receipt_digest'], hex2bin($receipt_digest))) {
                throw new RuntimeException('本次购买请求已失效。');
            }
            $db->commit();
            live_checkout_return($order['order_id']);
        }
        $order_id = bin2hex(random_bytes(16));
        $device = str_ends_with($method, '_pc') ? 'pc' : 'mobile';
        $stmt = $db->prepare('INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, created_at)
                              VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $stmt->execute([$order_id, $method, $device, $price, 'pending']);
        $stmt = $db->prepare('INSERT INTO live_payment_receipts (purchase_id, order_id, receipt_digest, created_at, dispatch_state)
                              VALUES (?, ?, UNHEX(?), UTC_TIMESTAMP(), ?)');
        $stmt->execute([$purchase_id, $order_id, $receipt_digest, 'local']);
        $db->commit();
        return $order_id;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function live_checkout_return_url(string $order_id): string
{
    return SUBDIR . '/payment-return.html?order_id=' . rawurlencode($order_id);
}

function live_checkout_return(string $order_id): never
{
    header('Location: ' . live_checkout_return_url($order_id), true, 303);
    exit;
}

function live_checkout_load(string $method, bool $dispatch = true): array
{
    live_checkout_require_secure();
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $order_id = $_GET['order_id'] ?? '';
    if (!is_string($order_id) || !preg_match('/\A[0-9a-f]{32}\z/', $order_id)) {
        live_checkout_fail(400, '订单不存在。');
    }
    $digest = live_checkout_receipt_digest();
    if ($digest === null) {
        live_checkout_fail(403, '请使用发起购买的浏览器继续。');
    }
    $db = getDatabase();
    if (!$db) {
        live_checkout_fail(503, '订单服务暂时不可用。');
    }
    try {
        $order = live_checkout_dispatch($db, $order_id, $digest, $method, $dispatch);
    } catch (DomainException $error) {
        live_checkout_fail(403, '订单不存在或不属于当前浏览器。');
    }
    return $order ?? live_checkout_return($order_id);
}

// Commit before any SDK can submit the order. A crash after this point leaves
// payment uncertain, as does a legacy receipt without a dispatch marker.
function live_checkout_dispatch(PDO $db, string $order_id, string $digest, string $method, bool $dispatch = true): ?array
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT o.amount, o.status, o.payment_type, o.created_at + INTERVAL 5 MINUTE AS expires_at,
                                     UTC_TIMESTAMP() AS now_utc, r.dispatch_state
                              FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
                              WHERE o.order_id = ? AND r.receipt_digest = UNHEX(?) FOR UPDATE");
        $stmt->execute([$order_id, $digest]);
        $order = $stmt->fetch();
        if (!$order || $order['payment_type'] !== $method) {
            throw new DomainException('订单不存在或不属于当前浏览器。');
        }
        $result = null;
        if ($order['status'] === 'pending' && $order['now_utc'] < $order['expires_at'] && live_checkout_valid_method($method)) {
            if ($dispatch && $order['dispatch_state'] === 'local') {
                $db->prepare("UPDATE live_payment_receipts SET dispatch_state = 'started' WHERE order_id = ?")
                    ->execute([$order_id]);
            }
            $result = ['order_id' => $order_id, 'amount' => live_checkout_amount($order['amount']), 'expires_at' => $order['expires_at']];
        }
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        live_checkout_error($db);
        throw $error;
    }
}

// Lock the same rows as dispatch and settlement before deciding an expired
// checkout is safe to release. Never infer non-payment from a failed query.
function live_checkout_expire_local(PDO $db, string $digest): void
{
    if (!$db->inTransaction()) {
        throw new LogicException('Checkout expiry requires an order lock');
    }
    $query = $db->prepare("SELECT o.order_id FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
        LEFT JOIN invite_codes i ON i.order_id = o.order_id
        WHERE i.id IS NULL AND r.receipt_digest = UNHEX(?) AND r.dispatch_state = 'local' AND o.status = 'pending'
          AND r.provider IS NULL AND r.trade_id IS NULL AND r.paid_at IS NULL AND o.paid_at IS NULL
          AND o.created_at + INTERVAL 5 MINUTE <= UTC_TIMESTAMP() FOR UPDATE");
    $query->execute([$digest]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $db->prepare("UPDATE payment_orders SET status = 'cancelled' WHERE order_id = ? AND status = 'pending'")
            ->execute([$id]);
    }
}

function live_checkout_code(PDO $db): string
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $code = generateInviteCode();
        $check = $db->prepare('SELECT 1 FROM invite_codes WHERE code = ?');
        $check->execute([$code]);
        if (!$check->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Invite code is unavailable');
}

function live_checkout_error(PDO $db): void
{
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

function live_checkout_transaction(string $action, callable $operation, ?PDO $db = null): void
{
    $db ??= getDatabase();
    if (!$db) {
        throw new RuntimeException('订单服务暂时不可用');
    }
    $db->beginTransaction();
    try {
        $operation($db);
        $db->commit();
    } catch (Throwable $error) {
        live_checkout_error($db);
        writeLog('支付交付失败', 'error', ['action' => $action, 'error' => $error->getMessage()]);
        throw new RuntimeException('订单交付暂未完成');
    }
}

function live_checkout_order(PDO $db, string $order_id): array
{
    $stmt = $db->prepare("SELECT o.amount, o.status, o.payment_type, o.paid_at, UTC_TIMESTAMP() AS now_utc,
                                 o.created_at + INTERVAL 5 MINUTE AS expires_at, r.provider, r.trade_id, r.purchase_id
                          FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
                          WHERE o.order_id = ? FOR UPDATE");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Unknown payment order');
    }
    return $order;
}

function live_checkout_expected_method(string $payment_type): string
{
    if (str_starts_with($payment_type, 'alipay')) {
        return 'alipay';
    }
    if (str_starts_with($payment_type, 'wechat')) {
        return 'wechat';
    }
    return $payment_type;
}

function live_checkout_trade_conflict(PDO $db, array $proof): bool
{
    $stmt = $db->prepare('SELECT order_id FROM live_payment_receipts
                          WHERE provider = ? AND trade_id = ?');
    $stmt->execute([$proof['provider'], $proof['trade_id']]);
    $existing = $stmt->fetchColumn();
    return is_string($existing) && $existing !== $proof['order_id'];
}

function live_checkout_validate(PDO $db, array $order, array $proof): void
{
    if (live_checkout_trade_conflict($db, $proof)) {
        throw new RuntimeException('Conflicting payment receipt');
    }
    if (live_checkout_expected_method($order['payment_type']) !== $proof['provider']
        || ($proof['method'] !== null && $order['payment_type'] !== $proof['method'])
        || live_checkout_cents($order['amount']) !== $proof['cents']) {
        throw new RuntimeException('Invalid payment receipt');
    }
}

function live_checkout_finish(PDO $db, array $order, array $proof): void
{
    if (!isset($proof['paid_at'])) {
        throw new RuntimeException('Missing payment time');
    }
    $stmt = $db->prepare('INSERT INTO invite_codes (code, order_id, amount, status, created_at)
                          VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
    $stmt->execute([live_checkout_code($db), $proof['order_id'], $order['amount'], 'active']);
    $stmt = $db->prepare("UPDATE live_payment_receipts SET provider = ?, trade_id = ?, paid_at = ?
                          WHERE purchase_id = ? AND provider IS NULL");
    $stmt->execute([$proof['provider'], $proof['trade_id'], $proof['paid_at'], $order['purchase_id']]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Payment receipt is already recorded');
    }
    $stmt = $db->prepare("UPDATE payment_orders SET status = 'paid', paid_at = ?
                          WHERE order_id = ? AND status = 'pending'");
    $stmt->execute([$proof['paid_at'], $proof['order_id']]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Payment order cannot finish');
    }
}

function live_checkout_reconcile(PDO $db, string $order_id): bool
{
    try {
        $digest = live_checkout_receipt_digest();
        if ($digest === null || !preg_match('/\A[0-9a-f]{32}\z/', $order_id)
            || getenv('FORUM_LOCAL_CHECKOUT') === '1' || $db->inTransaction()) {
            return false;
        }
        $own_session = session_status() === PHP_SESSION_NONE && !headers_sent();
        if ($own_session) {
            session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE || ($_SESSION['live_query_after'][$order_id] ?? 0) > time()) {
            return false;
        }
        $stmt = $db->prepare("SELECT o.order_id, o.amount, o.payment_type, UTC_TIMESTAMP() AS now_utc,
                                     o.created_at + INTERVAL 5 MINUTE AS expires_at
                              FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
                              WHERE o.order_id = ? AND r.receipt_digest = UNHEX(?) AND o.status = 'pending'
                                AND r.provider IS NULL AND r.trade_id IS NULL");
        $stmt->execute([$order_id, $digest]);
        $order = $stmt->fetch();
        if (!$order || !live_payment_configured($order['payment_type'])) {
            return false;
        }
        $_SESSION['live_query_after'] = array_filter($_SESSION['live_query_after'] ?? [], fn ($until) => $until > time());
        $_SESSION['live_query_after'][$order_id] = time() + 15;
        if ($own_session) {
            session_write_close();
        }
        $response = live_checkout_expected_method($order['payment_type']) === 'wechat'
            ? live_payment_query_wechat($order_id) : live_payment_query_alipay($order_id);
        $result = live_payment_query_result($order, $response);
        if ($result['status'] === 'paid') {
            live_checkout_settle($db, $result['proof']);
            return true;
        }
        if ($result['status'] === 'cancelled') {
            $stmt = $db->prepare("UPDATE payment_orders o JOIN live_payment_receipts r ON r.order_id = o.order_id
                                  SET o.status = 'cancelled'
                                  WHERE o.order_id = ? AND o.status = 'pending' AND o.payment_type = ? AND o.amount = ?
                                    AND r.provider IS NULL AND r.trade_id IS NULL AND o.paid_at IS NULL
                                    AND o.created_at + INTERVAL 5 MINUTE <= UTC_TIMESTAMP()");
            $stmt->execute([$order_id, $order['payment_type'], $order['amount']]);
            return true;
        }
    } catch (Throwable $error) {
        writeLog('渠道查单待重试', 'warning', ['order_id' => $order_id]);
    }
    return false;
}

function live_checkout_settle(PDO $db, array $proof): void
{
    live_checkout_transaction('settle', function (PDO $db) use ($proof): void {
        $order = live_checkout_order($db, $proof['order_id']);
        live_checkout_validate($db, $order, $proof);
        if (in_array($order['status'], ['paid', 'refund_pending', 'refunded'], true)) {
            if ($order['provider'] !== $proof['provider'] || $order['trade_id'] !== $proof['trade_id']) {
                throw new RuntimeException('Conflicting payment receipt');
            }
            return;
        }
        if ($order['status'] !== 'pending') {
            throw new RuntimeException('Payment order is unavailable');
        }
        live_checkout_finish($db, $order, $proof);
    }, $db);
}

function live_checkout_redeliver(PDO $db, string $order_id): void
{
    $digest = live_checkout_receipt_digest();
    if ($digest === null || !preg_match('/\A[0-9a-f]{32}\z/', $order_id)) {
        throw new DomainException('请使用发起购买的浏览器查询原订单。');
    }

    live_checkout_transaction('redeliver', function (PDO $db) use ($order_id, $digest): void {
        $order = live_checkout_buyer_orders($db, $digest, $order_id, true)[0] ?? null;
        if (!$order || $order['status'] !== 'paid' || !$order['verified']) {
            throw new DomainException('付款凭据待核对，请联系人工客服。');
        }
        if ($order['invite_status'] === 'inconsistent') {
            throw new DomainException('已有售后或领用记录，请联系人工客服核对交付情况。');
        }
        if ($order['invite_status'] === null) {
            $stmt = $db->prepare("INSERT INTO invite_codes (code, order_id, amount, status, created_at)
                                  VALUES (?, ?, ?, 'active', UTC_TIMESTAMP())");
            $stmt->execute([live_checkout_code($db), $order_id, $order['amount']]);
        }
    }, $db);
}

function live_checkout_buyer_state(array $order): array
{
    $status = $order['status'];
    if ($status === 'pending' && $order['now_utc'] >= $order['expires_at']) {
        $status = 'checking';
    }
    $verified = $status === 'paid' && $order['paid_at'] !== null && $order['receipt_paid_at'] !== null
        && in_array($order['payment_type'], LIVE_PAYMENT_METHODS, true)
        && live_checkout_expected_method($order['payment_type']) === $order['provider']
        && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $order['trade_id'] ?? '')
        && live_checkout_cents($order['amount']) > 0;

    $invite_status = $order['invite_status'];
    if ($invite_status === 'active' && (isset($order['used_by']) || isset($order['recipient_user_id']) || isset($order['used_at']))) {
        $invite_status = 'inconsistent';
    }
    $code = null;
    if ($verified && $invite_status === 'active') {
        $code = $order['code'];
    } elseif ($status === 'paid' && $invite_status === 'used') {
        $code = 'used';
    }
    return [
        'order_id' => $order['order_id'], 'status' => $status, 'amount' => $order['amount'],
        'verified' => $verified, 'invite_status' => $invite_status, 'code' => $code,
    ];
}

function live_checkout_buyer_orders(PDO $db, string $receipt_digest, ?string $order_id = null, bool $lock = false): array
{
    $sql = "SELECT o.order_id, o.status, o.amount, o.payment_type, o.paid_at, UTC_TIMESTAMP() AS now_utc,
                   o.created_at + INTERVAL 5 MINUTE AS expires_at, r.provider, r.trade_id,
                   r.paid_at AS receipt_paid_at, r.dispatch_state, d.code, d.status AS invite_status, d.used_by, d.recipient_user_id, d.used_at
            FROM live_payment_receipts r JOIN payment_orders o ON o.order_id = r.order_id
            LEFT JOIN invite_codes d ON d.order_id = o.order_id
            WHERE r.receipt_digest = UNHEX(?)";
    $params = [$receipt_digest];
    if ($order_id !== null) {
        $sql .= ' AND o.order_id = ?';
        $params[] = $order_id;
    }
    $stmt = $db->prepare($sql . ' ORDER BY o.id DESC' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (!$lock && $row['status'] === 'pending' && $row['dispatch_state'] === 'local' && $row['now_utc'] >= $row['expires_at']) {
            live_checkout_transaction('expire', fn (PDO $db) => live_checkout_expire_local($db, $receipt_digest), $db);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;
        }
    }
    // Missing rows after staff delivery or a refund are not proof of non-delivery.
    // Recheck under the order lock on POST, even when the page previously offered redelivery.
    foreach ($rows as $index => $row) {
        if ($row['status'] === 'paid' && $row['invite_status'] === null) {
            $prior ??= $db->prepare('SELECT 1 FROM support_tickets WHERE order_id = ? LIMIT 1' . ($lock ? ' LOCK IN SHARE MODE' : ''));
            $prior->execute([$row['order_id']]);
            if ($prior->fetchColumn()) {
                $rows[$index]['invite_status'] = 'inconsistent';
            }
        }
    }
    return array_map('live_checkout_buyer_state', $rows);
}

function live_checkout_status(string $order_id): ?array
{
    $digest = live_checkout_receipt_digest();
    if ($digest === null || !preg_match('/\A[0-9a-f]{32}\z/', $order_id)) {
        return null;
    }
    $db = getDatabase();
    if (!$db) {
        throw new RuntimeException('订单服务暂时不可用');
    }
    $state = live_checkout_buyer_orders($db, $digest, $order_id)[0] ?? null;
    if ($state && in_array($state['status'], ['pending', 'checking'], true)
        && live_checkout_reconcile($db, $order_id)) {
        $state = live_checkout_buyer_orders($db, $digest, $order_id)[0] ?? null;
    }
    return $state;
}

function live_checkout_buyer_label(array $state): string
{
    return match ($state['status']) {
        'pending' => '等待支付',
        'cancelled' => '已取消',
        'refund_pending' => '退款处理中',
        'refunded' => '已退款',
        'paid' => match (true) {
            !$state['verified'] => '付款记录待核对，请勿重复支付',
            $state['invite_status'] === 'used' => '邀请码已使用',
            $state['invite_status'] === 'active' => '已付款，邀请码可用',
            $state['invite_status'] === null => '已付款，可在订单页找回邀请码',
            default => '已付款，邀请码暂不可用',
        },
        default => '支付结果待核对',
    };
}
