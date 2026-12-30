<?php

if (!defined('MVP_INIT')) {
    http_response_code(404);
    exit;
}

define('LOCAL_CHECKOUT_ENABLED', getenv('FORUM_LOCAL_CHECKOUT') === '1');
const LOCAL_CHECKOUT_RECEIPT_COOKIE = 'forum_local_receipt';

function local_checkout_database(): PDO
{
    $db = getDatabase();
    if (!$db) {
        throw new RuntimeException('暂时无法连接本站数据库。');
    }
    return $db;
}

function local_checkout_receipt_digest(): ?string
{
    $receipt = $_COOKIE[LOCAL_CHECKOUT_RECEIPT_COOKIE] ?? null;
    if (!is_string($receipt) || !preg_match('/\A[0-9a-f]{64}\z/', $receipt)) {
        return null;
    }
    return hash('sha256', DB_NAME . "\0" . SUBDIR . "\0" . $receipt);
}

function local_checkout_set_receipt(): void
{
    setcookie(LOCAL_CHECKOUT_RECEIPT_COOKIE, bin2hex(random_bytes(32)), [
        'expires' => time() + 365 * 86400,
        'path' => SUBDIR . '/',
        'secure' => parse_url(SITE_URL, PHP_URL_SCHEME) === 'https',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function local_checkout_price(PDO $db, bool $lock_settings = false): ?string
{
    $sql = "SELECT setting_key, setting_value FROM site_settings
            WHERE setting_key IN ('invite_code_price', 'sales_enabled')";
    $settings = $db->query($sql . ($lock_settings ? ' LOCK IN SHARE MODE' : ''))->fetchAll(PDO::FETCH_KEY_PAIR);
    $price = $settings['invite_code_price'] ?? '';
    if (($settings['sales_enabled'] ?? '') !== '1' || !preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', $price, $parts)) {
        return null;
    }
    $amount = $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
    return $amount === '0.00' ? null : $amount;
}

function local_checkout_create_order(PDO $db, string $receipt_digest, string $confirmed_price): ?string
{
    $db->beginTransaction();
    try {
        $price = local_checkout_price($db, true);
        if ($price === null || $price !== $confirmed_price) {
            $db->rollBack();
            return null;
        }

        $order_id = 'LOCAL-' . bin2hex(random_bytes(16));
        $stmt = $db->prepare("INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, created_at)
                              VALUES (?, 'local_checkout', 'browser', ?, 'pending', UTC_TIMESTAMP())");
        $stmt->execute([$order_id, $price]);
        $stmt = $db->prepare('INSERT INTO local_checkout_receipts (order_id, receipt_digest) VALUES (?, UNHEX(?))');
        $stmt->execute([$order_id, $receipt_digest]);
        $db->commit();
        return $order_id;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function local_checkout_buyer_orders(PDO $db, string $receipt_digest): array
{
    $stmt = $db->prepare("SELECT p.order_id, p.amount,
                                 CASE WHEN d.status = 'active' AND (d.used_by IS NOT NULL OR d.recipient_user_id IS NOT NULL OR d.used_at IS NOT NULL)
                                      THEN 'inconsistent' ELSE d.status END AS invite_status,
                                 CASE
                                     WHEN p.status <> 'pending' THEN p.status
                                     WHEN r.channel_state = 'unknown' THEN 'unknown'
                                     WHEN UTC_TIMESTAMP() >= p.created_at + INTERVAL 5 MINUTE THEN 'cancelled'
                                     ELSE 'pending'
                                 END AS status
                          FROM local_checkout_receipts r
                          JOIN payment_orders p ON p.order_id = r.order_id
                          LEFT JOIN invite_codes d ON d.order_id = p.order_id
                          WHERE r.receipt_digest = UNHEX(?) AND p.payment_type = 'local_checkout'
                          ORDER BY p.id DESC");
    $stmt->execute([$receipt_digest]);
    return $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function local_checkout_available_codes(PDO $db, string $receipt_digest): array
{
    $stmt = $db->prepare("SELECT d.code
                          FROM local_checkout_receipts r
                          JOIN payment_orders p ON p.order_id = r.order_id
                          JOIN invite_codes d ON d.order_id = p.order_id
                          WHERE r.receipt_digest = UNHEX(?) AND p.payment_type = 'local_checkout'
                                AND p.status = 'paid' AND d.status = 'active' AND d.used_by IS NULL AND d.recipient_user_id IS NULL AND d.used_at IS NULL
                          ORDER BY p.paid_at, p.id");
    $stmt->execute([$receipt_digest]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function local_checkout_expire(PDO $db): int
{
    return $db->exec("UPDATE payment_orders p JOIN local_checkout_receipts r ON r.order_id = p.order_id
                      SET p.status = 'cancelled'
                      WHERE p.payment_type = 'local_checkout' AND p.status = 'pending' AND r.channel_state = 'unpaid'
                            AND UTC_TIMESTAMP() >= p.created_at + INTERVAL 5 MINUTE");
}

function local_checkout_record_result(PDO $db, string $order_id, string $result, ?string $paid_at): string
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT p.status, r.channel_state, p.amount, p.created_at, UTC_TIMESTAMP() AS now_utc,
                                     p.created_at + INTERVAL 5 MINUTE AS expires_at
                              FROM payment_orders p JOIN local_checkout_receipts r ON r.order_id = p.order_id
                              WHERE p.order_id = ? AND p.payment_type = 'local_checkout' FOR UPDATE");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new DomainException('本站没有该模拟订单。');
        }

        $expired = $order['now_utc'] >= $order['expires_at'];
        $status = $order['status'];
        if ($status === 'cancelled' || ($status === 'pending' && $expired && $order['channel_state'] === 'unpaid')) {
            if ($result !== 'unpaid') {
                throw new DomainException('该订单已确认未付并取消。');
            }
            $status = 'cancelled';
        } elseif ($status === 'paid' && $result === 'paid') {
            $db->commit();
            return 'paid';
        } elseif ($status !== 'pending') {
            throw new DomainException('该订单已结束，不能更改渠道结果。');
        } elseif ($result === 'paid') {
            $paid_at = $paid_at ?? $order['now_utc'];
            if ($paid_at < $order['created_at'] || $paid_at >= $order['expires_at'] || $paid_at > $order['now_utc']) {
                throw new DomainException('付款时间必须在下单后五分钟内，且不能晚于当前时间。');
            }
            $stmt = $db->prepare("INSERT INTO invite_codes (code, order_id, amount, status, created_at)
                                  VALUES (?, ?, ?, 'active', UTC_TIMESTAMP())");
            $stmt->execute([strtoupper(bin2hex(random_bytes(16))), $order_id, $order['amount']]);
            $status = 'paid';
        } else {
            $stmt = $db->prepare('UPDATE local_checkout_receipts SET channel_state = ? WHERE order_id = ?');
            $stmt->execute([$result, $order_id]);
            if ($result === 'unpaid' && $expired) {
                $status = 'cancelled';
            }
        }
        if ($status !== $order['status']) {
            $stmt = $db->prepare('UPDATE payment_orders SET status = ?, paid_at = ? WHERE order_id = ?');
            $stmt->execute([$status, $paid_at, $order_id]);
        }
        $db->commit();
        return $status === 'pending' ? $result : $status;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
