<?php

define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/local_checkout.php';
require_once 'includes/live_checkout.php';

setSecurityHeaders();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
live_checkout_require_secure();

if (LOCAL_CHECKOUT_ENABLED) {
    showError('本站暂未开放在线支付', 404);
}

$payment_methods = getPaymentMethods();
$method = $_GET['type'] ?? '';
if (!is_string($method) || !isset($payment_methods[$method]) || !live_checkout_valid_method($method)) {
    showError('该支付方式暂未开放', 404);
}
$db = getDatabase();
if (!$db) {
    showError('订单服务暂时不可用，请稍后再试。', 503);
}

$changed = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $receipt_digest = live_checkout_receipt_digest();
    if (!$receipt_digest || !is_string($_POST['purchase_id'] ?? null)
        || !preg_match('/\A[0-9a-f]{32}\z/', $_POST['purchase_id'])
        || !is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        showError('请允许浏览器保存本站 Cookie，再打开购买页面。', 403);
    }
    $confirmed = is_string($_POST['confirmed_price'] ?? null) ? $_POST['confirmed_price'] : '';
    try {
        $order_id = live_checkout_create($db, $method, $receipt_digest, $_POST['purchase_id'], $confirmed);
        live_checkout_invalidate_csrf();
        header('Location: ' . getSubdirPath('/' . $payment_methods[$method]['sdk_path'] . '?order_id=' . $order_id), true, 303);
        exit;
    } catch (LiveCheckoutPriceChanged $error) {
        $changed = true;
        http_response_code(409);
    } catch (Throwable $error) {
        writeLog('创建订单失败', 'error', ['payment_type' => $method]);
        showError('本站暂时无法创建订单。请先到注册页查看原订单。', 503);
    }
}

$offer = live_checkout_offer($db);
if (!in_array($method, $offer['methods'], true)) {
    showError('本站暂未开放购买。已付款请到注册页查看原订单。', 503);
}
if (live_checkout_receipt_digest() === null) {
    live_checkout_set_receipt();
}
$purchase_id = bin2hex(random_bytes(16));
$token_field = getCSRFTokenField();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>确认购买</title>
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/green.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
<main class="container member-service member-checkout">
    <h1><?= safeOutput(getSiteConfig('site_name')) ?> · 确认购买注册邀请码</h1>
    <?php if ($changed): ?>
        <p role="alert">价格已变动，本次没有创建订单。请核对新价格后再确认。</p>
    <?php endif; ?>
    <form method="post" action="<?= safeOutput(SUBDIR . '/redirect.html?type=' . rawurlencode($method)) ?>">
        <?php echo $token_field; ?>
        <input type="hidden" name="purchase_id" value="<?php echo safeOutput($purchase_id); ?>">
        <input type="hidden" name="confirmed_price" value="<?php echo safeOutput($offer['price']); ?>">
        <p><?php echo safeOutput($payment_methods[$method]['name']); ?>，应付 ¥<?php echo safeOutput($offer['price']); ?></p>
        <p>请在下单后五分钟内付款。若有待确认的订单，将先打开原单。</p>
        <p><a href="<?php echo safeOutput(getSubdirPath('/legal/payment_refund_rules.html')); ?>">购买与退款规则</a>
            <a href="<?= safeOutput(SUBDIR) ?>/support.html">联系客服</a></p>
        <button type="submit">创建订单并去支付</button>
        <a href="<?= safeOutput(SUBDIR) ?>/register.html">返回注册页</a>
    </form>
</main>
<?php require __DIR__ . '/includes/trust-nav.php'; ?>
</body>
</html>
