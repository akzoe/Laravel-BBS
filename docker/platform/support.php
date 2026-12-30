<?php

declare(strict_types=1);

define('MVP_INIT', true);
require_once __DIR__ . '/includes/platform.php';
require_once __DIR__ . '/includes/page-helpers.php';
require_once __DIR__ . '/includes/support-actions.php';

header_remove('X-Powered-By');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
if (!preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', $_SERVER['HTTP_HOST'] ?? '')) {
    stop_platform(403, '请使用本机管理地址。');
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    stop_platform(405, '不支持此请求方法。');
}
session_name('ForumPlatformSession');
session_cache_limiter('');
session_set_cookie_params(['path' => '/', 'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true, 'samesite' => 'Strict']);
if (!session_start(['use_only_cookies' => 1, 'use_strict_mode' => 1])) {
    stop_platform(503, '无法建立管理员会话。');
}
try {
    $password = read_platform_secret(getenv('FORUM_PLATFORM_PASSWORD_FILE') ?: '');
    if (strlen($password) < 24) {
        stop_platform(503, '管理员密码配置不可用。');
    }
    $authenticated = isset($_SESSION['auth_key'], $_SESSION['expires_at'], $_SESSION['csrf'])
        && hash_equals(hash_hmac('sha256', 'forum-platform-auth', $password), $_SESSION['auth_key'])
        && $_SESSION['expires_at'] > time();
    unset($password);
    if (!$authenticated) {
        stop_platform(403, '请先返回平台首页登录，再打开工单。');
    }
    $site = $_GET['site'] ?? '';
    $number = $_GET['ticket'] ?? '';
    if (!is_string($site) || !platform_site_slug($site)
        || !is_string($number) || ($number !== '' && !preg_match('/\A[A-F0-9]{16}\z/', $number))) {
        stop_platform(400, '请先在平台选择站点，再查看工单。');
    }
    if ($method === 'POST' && (!hash_equals($_SESSION['csrf'], post_value('csrf')) || post_value('site') !== $site
        || !$number || post_value('ticket') !== $number)) {
        stop_platform(403, '站点、工单或表单不匹配，请重新打开。');
    }
    $pool = getenv('FORUM_SITE_POOL_INCLUDE');
    if ($pool) {
        if (!str_starts_with($pool, '/') || !is_file($pool) || !is_readable($pool)) {
            stop_platform(503, '站点目录不可用。');
        }
        require_once $pool;
    }
    $sites = platform_sites($pool ? pool_sites() : []);
    if (!isset($sites[$site])) {
        stop_platform(404, '没有这个受管站点。');
    }
    $db = platform_db($sites[$site]);
    $base = '/support.php?site=' . rawurlencode($site);
    $detail = $base . '&ticket=' . rawurlencode($number);
    $error = '';
    $released = null;
    if ($method === 'POST') {
        try {
            $released = support_handle($db, $number, array_filter($_POST, 'is_string'));
            if ($released === null) {
                redirect_platform($detail);
            }
        } catch (DomainException $e) {
            http_response_code(409);
            $error = $e->getMessage();
        }
    }
    if ($number !== '') {
        $query = $db->prepare('SELECT * FROM support_tickets WHERE ticket_no = ?');
        $query->execute([$number]);
        $ticket = $query->fetch();
        if (!$ticket) {
            stop_platform(404, '本站没有这份工单。');
        }
        $query = $db->prepare('SELECT * FROM support_events WHERE ticket_id = ? ORDER BY revision');
        $query->execute([$ticket['id']]);
        $events = $query->fetchAll();
        $actions = support_actions($ticket);
    } else {
        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
        if (!$page) {
            stop_platform(400, '页码无效。');
        }
        $rows = support_ticket_list($db, $page);
    }
} catch (Throwable $e) {
    stop_platform(503, '工单服务不可用，请检查站点配置、数据库和迁移记录。请先查进度，避免重复办理退款。');
}
session_write_close();
$topics = ['recover' => '找回邀请码', 'refund' => '申请退款', 'account' => '账号求助', 'other' => '其他求助'];
?>
<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>售后工单 · <?= escape_html($site) ?></title>
<style>
body{font:1rem/1.6 system-ui,sans-serif;margin:auto;padding:1rem;max-width:52rem;color:#183129;overflow-wrap:anywhere}
a{color:#075d4b}h1{font-size:1.6rem}h2{font-size:1.2rem}li,section{padding:.8rem 0;border-bottom:1px solid #c6d3ce}
label{display:block;margin-top:.8rem}input,select,textarea,button{font:inherit;color:inherit;background:white;box-sizing:border-box;width:100%;padding:.65rem;border:1px solid #697773;border-radius:.3rem;min-height:3rem}
input[type=checkbox]{width:1.25rem;min-height:1.25rem;vertical-align:middle}button{cursor:pointer;margin-top:1rem;background:#075d4b;color:white}
[role=alert],aside{padding:1rem;background:#fff3de;color:#792d0d}fieldset{border:1px solid #a1b6ac;margin:1rem 0;min-width:0}legend{font-weight:bold}code{user-select:all}
</style></head><body><main>
<nav><a href="/?site=<?= escape_html($site) ?>#manage">返回本站管理</a> · <a href="<?= escape_html($base) ?>">工单列表</a></nav>
<h1><?= escape_html($site) ?> · 售后工单</h1>
<p>时间均为 UTC。先核对本站、购买人及支付凭据。切勿索取密码、验证码或证件照片。</p>
<?php if ($number === ''): ?>
<p>待办优先，每页 25 条。第 <?= $page ?> 页。</p>
<?php if (!$rows): ?><p>本页没有工单。</p><?php endif; ?>
<ul>
<?php foreach (array_slice($rows, 0, 25) as $row): ?>
<li><a href="<?= escape_html($base . '&ticket=' . $row['ticket_no']) ?>"><?= escape_html($row['ticket_no']) ?> · <?= escape_html($topics[$row['topic']]) ?></a>
 · <?= escape_html(SUPPORT_STATES[$row['status']]) ?> · <?= escape_html($row['updated_at']) ?></li>
<?php endforeach; ?>
</ul>
<?php if ($page > 1): ?><a href="<?= escape_html($base) ?>&amp;page=<?= $page - 1 ?>">上一页</a><?php endif; ?>
<?php if (count($rows) > 25): ?><a href="<?= escape_html($base) ?>&amp;page=<?= $page + 1 ?>">下一页</a><?php endif; ?>
<?php else: ?>
<?php if ($error !== ''): ?><p role="alert" tabindex="-1" autofocus><?= escape_html($error) ?></p><?php endif; ?>
<?php if ($released !== null): ?><aside>仅本次显示。只交给已通过核验的购买人，勿写入工单。邀请码 <code><?= escape_html($released) ?></code></aside><?php endif; ?>
<section><h2><?= escape_html($number) ?> · <?= escape_html($topics[$ticket['topic']]) ?> · <?= escape_html(SUPPORT_STATES[$ticket['status']]) ?></h2>
<p><?= escape_html($ticket['created_at']) ?> · 联系邮箱 <?= escape_html($ticket['contact']) ?></p>
<p>申请人填写的订单号 <?= escape_html($ticket['claimed_order'] === '' ? '未提供' : $ticket['claimed_order']) ?></p>
<p><?= nl2br(escape_html($ticket['description'])) ?></p>
<?php if ($ticket['order_id'] !== null): ?>
<p>已核对 <?= escape_html($ticket['order_id']) ?> · <?= escape_html($ticket['provider'] === 'local' ? '模拟订单' : $ticket['provider']) ?> · <?= escape_html($ticket['amount']) ?> 元 · 原交易 <?= escape_html($ticket['trade_id'] ?? ($ticket['provider'] === 'local' ? '模拟' : '无交易流水')) ?></p>
<?php endif; ?>
<?php if ($ticket['refund_ref']): ?>
<p>退款申请号 <code><?= escape_html($ticket['refund_ref']) ?></code> · 渠道结果编号 <?= escape_html($ticket['result_ref'] ?? '待确认') ?></p>
<?php endif; ?></section>
<h2>处理记录</h2>
<ol><?php foreach ($events as $event): ?>
<li><?= escape_html($event['created_at']) ?> · <?= escape_html($event['action']) ?> · 经办 <?= escape_html($event['operator_ref']) ?> · 凭据 <?= escape_html($event['evidence_ref']) ?><br><?= escape_html($event['public_message']) ?></li>
<?php endforeach; ?></ol>
<?php if ($actions): require __DIR__ . '/includes/support-form.php'; endif; ?>
<?php endif; ?>
</main></body></html>
