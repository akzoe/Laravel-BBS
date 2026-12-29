<?php

declare(strict_types=1);

define('MVP_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/support.php';

setSecurityHeaders();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');
generateCSRFToken();
$supportPath = SUBDIR . '/support.html';
$form = array_filter($_POST, 'is_string');
$topic = $form['topic'] ?? ($_GET['topic'] ?? 'other');
$error = '';
$errorField = '';
$progress = [];
$receipt = '';
$now = time();
$_SESSION['support_confirmations'] = array_filter($_SESSION['support_confirmations'] ?? [],
    static fn(array $entry): bool => $entry['expires'] > $now);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($form['csrf_token']) || !validateCSRFToken()) {
            http_response_code(403);
            throw new DomainException('页面已过期，请重新提交。');
        }
        if (($form['action'] ?? '') === 'create') {
            $key = bin2hex(random_bytes(16));
            $_SESSION['support_confirmations'][$key] = [
                'receipt' => support_submit(getDatabase(), $form),
                'expires' => $now + 600,
            ];
            header('Location: ' . $supportPath . '?submitted=' . $key, true, 303);
            exit;
        }
        if (($form['action'] ?? '') !== 'lookup') {
            throw new DomainException('请重新选择操作。');
        }
        $progress = support_progress(getDatabase(), trim($form['receipt'] ?? ''));
    } catch (DomainException $e) {
        $error = $e->getMessage();
        $errorField = $e instanceof SupportFieldError ? $e->field : '';
    } catch (Throwable $e) {
        http_response_code(503);
        $error = '暂时无法连接客服系统，请稍后重试。';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && is_string($_GET['submitted'] ?? null)) {
    $key = $_GET['submitted'];
    $receipt = $_SESSION['support_confirmations'][$key]['receipt'] ?? '';
    unset($_SESSION['support_confirmations'][$key]);
}
$siteName = safeOutput(getSiteConfig('site_name'));
$invalid = static function (string $name, string $help) use ($errorField): string {
    return $errorField === $name ? 'aria-invalid="true" aria-describedby="' . $help . ' error"' : 'aria-describedby="' . $help . '"';
};
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>帮助与售后 · <?= $siteName ?></title>
<link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/green.css">
<link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
<link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
<?php
$breadcrumbs = [['name' => '首页', 'url' => '/'], ['name' => '帮助与售后']];
require __DIR__ . '/includes/forum-header.php';
?>
<main class="container member-service">
<h1>帮助与售后</h1>
<a href="./">返回<?= $siteName ?></a>
<p>无需登录。请在遇到问题的站点提交申请。已有查询凭证？<a href="#lookup">查询处理进度</a>。</p>
<?php if ($error !== ''): ?><p role="alert" id="error" tabindex="-1" autofocus><?= safeOutput($error) ?></p><?php endif; ?>
<?php if ($receipt !== ''): ?>
<div role="status">
<strong>已受理，编号 <?= safeOutput(substr($receipt, 0, 16)) ?></strong>
<p>请立即复制并保存下方的完整查询凭证。凭证只显示一次，仅凭受理编号无法查询。请勿转发。</p>
<code><?= safeOutput($receipt) ?></code>
</div>
<?php endif; ?>
<?php if ($progress): ?>
<section><h2>受理编号 <?= safeOutput($progress[0]['ticket_no']) ?></h2>
<p>以下时间均为 UTC。</p>
<ol><li><?= safeOutput($progress[0]['submitted']) ?> 已受理，等待人工核实。</li>
<?php foreach ($progress as $event): if ($event['public_message'] !== null): ?>
<li><?= safeOutput($event['created_at']) ?> <?= safeOutput($event['public_message']) ?></li>
<?php endif; endforeach; ?></ol></section>
<?php endif; ?>
<div class="member-requests">
<section><h2 id="create">提交新申请</h2>
<form action="<?= safeOutput($supportPath) ?>" method="post" aria-labelledby="create">
<?= getCSRFTokenField() ?>
<input type="hidden" name="action" value="create">
<label for="topic">求助类型（必选）</label>
<select id="topic" name="topic" required <?= $errorField === 'topic' ? 'aria-invalid="true" aria-describedby="error"' : '' ?>>
<?php foreach (SUPPORT_TOPICS as $key => $title): ?>
<option value="<?= $key ?>" <?= $topic === $key ? 'selected' : '' ?>><?= $title ?></option>
<?php endforeach; ?>
</select>
<label for="contact">联系邮箱（必填）</label>
<input type="email" id="contact" name="contact" required maxlength="254" autocomplete="email" value="<?= safeOutput($form['contact'] ?? '') ?>" <?= $invalid('contact', 'contact-help') ?>>
<small id="contact-help">供客服跟进本次申请。进度请用凭证查询。详见<a href="legal/privacy_policy.html">隐私政策</a>。</small>
<label for="order">本站订单号（选填）</label>
<input id="order" name="order_id" maxlength="64" spellcheck="false" autocapitalize="none" value="<?= safeOutput($form['order_id'] ?? '') ?>" <?= $invalid('order_id', 'order-help') ?>>
<small id="order-help">涉及付款但没有订单号时，请在问题说明中写明支付渠道、付款时间和金额。请保留付款记录。</small>
<label for="description">问题说明（必填，最多 1000 字）</label>
<textarea id="description" name="description" maxlength="1000" rows="4" required <?= $invalid('description', 'description-help') ?>><?= safeOutput($form['description'] ?? '') ?></textarea>
<small id="description-help">账号问题请写用户名。投诉或申诉请附相关页面地址。请勿填写密码、验证码、邀请码、查询凭证或证件号码。</small>
<button type="submit">提交并获取查询凭证</button>
</form></section>
<section><h2 id="lookup">查进度</h2>
<form action="<?= safeOutput($supportPath) ?>" method="post" aria-labelledby="lookup">
<?= getCSRFTokenField() ?>
<input type="hidden" name="action" value="lookup">
<label for="receipt">完整查询凭证（必填）</label>
<input id="receipt" name="receipt" required maxlength="49" autocomplete="off" autocapitalize="none" spellcheck="false" <?= $invalid('receipt', 'receipt-help') ?>>
<small id="receipt-help">粘贴提交申请后保存的完整凭证，包含中间的横线。仅凭受理编号无法查询。</small>
<button type="submit">查询处理记录</button>
</form></section>
</div>
</main>
<?php require __DIR__ . '/includes/forum-footer.php'; ?>
</body></html>
