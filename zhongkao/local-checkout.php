<?php

define('MVP_INIT', true);
require_once __DIR__ . '/includes/local_checkout.php';

if (!LOCAL_CHECKOUT_ENABLED) {
    http_response_code(404);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "本地模拟购码未启用。\n");
        exit(1);
    }
    exit('页面未找到。');
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

if (PHP_SAPI === 'cli') {
    try {
        if ($argc === 2 && $argv[1] === 'expire') {
            printf("已取消 %d 笔确认未付的到期订单。\n", local_checkout_expire(local_checkout_database()));
            exit;
        }

        $order_id = $argv[1] ?? '';
        $result = $argv[2] ?? '';
        $paid_at = $argv[3] ?? null;
        if (!preg_match('/\ALOCAL-[0-9a-f]{32}\z/', $order_id) || !in_array($result, ['paid', 'unpaid', 'unknown'], true)
            || $argc > 4 || ($paid_at !== null && $result !== 'paid')) {
            throw new DomainException('用法：php local-checkout.php ORDER_ID paid ["YYYY-MM-DD HH:MM:SS" UTC] | ORDER_ID unpaid | ORDER_ID unknown | expire');
        }
        if ($paid_at !== null) {
            $parsed_time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $paid_at, new DateTimeZone('UTC'));
            if (!$parsed_time || $parsed_time->format('Y-m-d H:i:s') !== $paid_at) {
                throw new DomainException('付款时间应为 UTC：YYYY-MM-DD HH:MM:SS。');
            }
        }
        $status = local_checkout_record_result(local_checkout_database(), $order_id, $result, $paid_at);
        printf("%s %s\n", $order_id, $status);
        exit;
    } catch (DomainException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    } catch (Throwable $error) {
        fwrite(STDERR, "无法记录本站模拟支付结果。\n");
        exit(1);
    }
}

setSecurityHeaders();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$checkout_path = SUBDIR . '/local-checkout.html';
$method = $_SERVER['REQUEST_METHOD'];
$receipt_digest = local_checkout_receipt_digest();
$order_id = $_GET['order_id'] ?? null;
$price = null;
$orders = [];
$csrf_field = '';
$error_message = '';

try {
    if ($method === 'POST') {
        if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken() || $receipt_digest === null) {
            http_response_code(403);
            exit('请启用 Cookie，并从本站模拟购码页面重试。');
        }
        if (($_POST['action'] ?? null) !== 'create') {
            http_response_code(400);
            exit('不支持该操作。');
        }
        $quoted = is_string($_POST['price'] ?? null) ? $_POST['price'] : '';
        $order_id = local_checkout_create_order(local_checkout_database(), $receipt_digest, $quoted);
        if ($order_id !== null) {
            header('Location: ' . $checkout_path . '?order_id=' . rawurlencode($order_id), true, 303);
            exit;
        }
        http_response_code(409);
        $error_message = '价格或售码状态已变化，未创建订单。请重新打开购码页确认。';
    } elseif ($method !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }

    $db = local_checkout_database();
    if ($receipt_digest !== null) {
        $orders = local_checkout_buyer_orders($db, $receipt_digest);
    }
    if ($order_id !== null) {
        if (!is_string($order_id) || !isset($orders[$order_id])) {
            http_response_code(404);
            exit('未找到可查询的订单。请使用下单时的浏览器。');
        }
        $orders = [$order_id => $orders[$order_id]];
    } else {
        $price = local_checkout_price($db);
        if ($method === 'GET' && $price !== null) {
            $csrf_field = getCSRFTokenField();
            if ($receipt_digest === null) {
                local_checkout_set_receipt();
            }
        }
    }
} catch (Throwable $error) {
    http_response_code(503);
    $error_message = '暂时无法读取本站模拟购码信息，请稍后再试。';
}

$status_messages = [
    'pending' => '等待模拟付款。付款期限是下单后五分钟。',
    'unknown' => '付款待确认。请继续查看原订单，不要为这笔订单重新付款。',
    'cancelled' => '已确认未付款，订单已取消。',
    'refund_pending' => '退款待确认，原邀请码暂停使用。',
    'refunded' => '已退款，原邀请码已作废。',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>本地模拟购码</title>
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/green.css')) ?>">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
<main class="container member-service member-checkout">
    <h1><?= safeOutput(getSiteConfig('site_name')) ?> · 本地模拟购码</h1>
    <p>这里不会扣款。测试人员在本地记录模拟渠道结果。</p>
    <?php if ($error_message !== ''): ?>
        <p role="alert"><?= safeOutput($error_message) ?></p>
    <?php elseif ($order_id === null): ?>
        <?php if ($price === null): ?>
            <p>本站暂停售码。既有订单仍可查询，有效邀请码仍可注册。</p>
        <?php else: ?>
            <form action="<?= safeOutput($checkout_path) ?>" method="post">
                <?= $csrf_field ?>
                <input type="hidden" name="price" value="<?= safeOutput($price) ?>">
                <button type="submit" name="action" value="create">创建模拟订单 · ¥<?= safeOutput($price) ?></button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($orders): ?>
        <h2>原浏览器的订单</h2>
        <ul>
            <?php foreach ($orders as $id => $order): ?>
                <li>
                    <a href="<?= safeOutput($checkout_path . '?order_id=' . rawurlencode($id)) ?>"><?= safeOutput($id) ?></a>
                    · ¥<?= safeOutput($order['amount']) ?>
                    <?php if ($order['status'] === 'paid'): ?>
                        <?php if ($order['invite_status'] === 'active'): ?>
                            · 模拟付款已确认。<a href="<?= safeOutput(SUBDIR) ?>/register.html">回注册页查看邀请码</a>
                        <?php elseif ($order['invite_status'] === 'used'): ?>
                            · 邀请码已使用。
                        <?php else: ?>
                            · 邀请码当前不可用。
                        <?php endif; ?>
                    <?php else: ?>
                        · <?= safeOutput($status_messages[$order['status']] ?? '订单状态暂不可用。') ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($order_id !== null): ?>
        <p><a href="<?= safeOutput($checkout_path . '?order_id=' . rawurlencode($order_id)) ?>">刷新订单状态</a></p>
        <p><a href="<?= safeOutput($checkout_path) ?>">查看本浏览器的全部订单</a></p>
    <?php endif; ?>
    <nav aria-label="购码帮助">
        <a href="<?= safeOutput(SUBDIR) ?>/register.html">回本站注册</a>
        <a href="<?= safeOutput(getSubdirPath('/legal/payment_refund_rules.html')) ?>">购买与退款</a>
        <a href="<?= safeOutput(SUBDIR) ?>/support.html">帮助与售后</a>
    </nav>
</main>
<?php require __DIR__ . '/includes/trust-nav.php'; ?>
</body>
</html>
