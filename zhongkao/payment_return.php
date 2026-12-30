<?php

define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/local_checkout.php';
require_once 'includes/live_payment_proof.php';
require_once 'includes/live_checkout.php';

setSecurityHeaders();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
live_checkout_require_secure();

if (LOCAL_CHECKOUT_ENABLED || !in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(404);
    exit('页面未找到。');
}

$order_id = is_string($_GET['order_id'] ?? null) ? $_GET['order_id'] : '';
$order_url = live_checkout_return_url($order_id);
$state = null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['redeliver']) || !is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        http_response_code(403);
        $error = '表单验证失败，请重新查询原订单。';
    } else {
        try {
            live_checkout_redeliver(local_checkout_database(), $order_id);
            header('Location: ' . $order_url, true, 303);
            exit;
        } catch (Throwable $exception) {
            $error = '邀请码待处理，请重新查询或联系人工客服，不要重复付款。';
        }
    }
} else {
    try {
        $state = live_checkout_status($order_id);
        if ($state && $state['verified'] && $state['invite_status'] === null) {
            $redelivery_token = getCSRFTokenField();
        }
    } catch (Throwable $exception) {
        $error = '支付结果待核对，请稍后再查原订单，不要重复付款。';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>订单查询 · <?= safeOutput(getSiteConfig('site_name')) ?></title>
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/green.css')) ?>">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
<main class="container member-service member-checkout">
    <h1><?= safeOutput(getSiteConfig('site_name')) ?> · 订单查询</h1>
    <?php if ($error !== ''): ?>
        <p role="alert"><?= safeOutput($error) ?></p>
    <?php elseif ($state === null): ?>
        <p role="alert">未找到可查询的订单。请使用发起购买的浏览器打开原订单。</p>
    <?php else: ?>
        <p>本站注册邀请码 1 个 · ¥<?= safeOutput($state['amount']) ?></p>
        <p>订单号 <bdi style="overflow-wrap:anywhere"><?= safeOutput($state['order_id']) ?></bdi></p>
        <h2><?= safeOutput(live_checkout_buyer_label($state)) ?></h2>
        <?php if ($state['status'] === 'paid' && $state['verified']): ?>
            <?php if ($state['invite_status'] === null): ?>
                <p>付款已确认。点击下方按钮找回本单邀请码，请勿重复付款。</p>
                <form method="post" action="<?= safeOutput($order_url) ?>">
                    <?= $redelivery_token ?>
                    <button type="submit" name="redeliver">找回本单邀请码</button>
                </form>
            <?php elseif ($state['invite_status'] === 'active'): ?>
                <p>邀请码 <strong><?= safeOutput($state['code']) ?></strong></p>
                <p>请回到注册页，选择或填写这个邀请码。每个码仅限本站注册一次。</p>
            <?php elseif ($state['invite_status'] !== 'used'): ?>
                <p>请联系人工客服核对原码状态，不要重复付款。</p>
            <?php endif; ?>
        <?php elseif ($state['status'] === 'cancelled'): ?>
            <p>已确认未付款。如仍需要邀请码，可回注册页重新下单。</p>
        <?php elseif ($state['status'] === 'pending'): ?>
            <p>支付期限为下单后五分钟。如已扣款，请稍后再查原订单，不要重复付款。</p>
        <?php elseif ($state['status'] === 'refund_pending'): ?>
            <p>退款结果确认前，原码暂时冻结。</p>
        <?php elseif ($state['status'] === 'refunded'): ?>
            <p>本单已退款，原码已作废。</p>
        <?php else: ?>
            <p>请稍后再查原订单，不要重复付款。一直待核对时，请在售后选择“支付问题、投诉或其他”并填写订单号，由客服核对渠道记录。</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($state || $error !== ''): ?>
        <p><a href="<?= safeOutput($order_url) ?>">重新查询原订单</a></p>
    <?php endif; ?>
    <p><a href="<?= safeOutput(SUBDIR) ?>/register.html">返回注册页</a></p>
    <p>换了设备或找不到邀请码？请保留付款记录，无需登录即可提交找回申请。</p>
    <p><a href="<?= safeOutput(SUBDIR) ?>/support.html">找回邀请码与售后</a>
        · <a href="<?= safeOutput(getSubdirPath('/legal/payment_refund_rules.html')) ?>">购买与退款规则</a></p>
</main>
<?php require __DIR__ . '/includes/trust-nav.php'; ?>
</body>
</html>
