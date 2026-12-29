<?php

declare(strict_types=1);

define('MVP_INIT', true);
require __DIR__ . '/includes/platform.php';
require __DIR__ . '/includes/order-review.php';
require_once __DIR__ . '/includes/page-helpers.php';
require_once __DIR__ . '/includes/platform-overview.php';

header_remove('X-Powered-By');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

if (!preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', $_SERVER['HTTP_HOST'] ?? '')) {
    stop_platform(403, '请使用本机管理地址。');
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$versionedApi = str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/v1/');
if (!$versionedApi && $method !== 'GET' && $method !== 'HEAD' && $method !== 'POST') {
    header('Allow: GET, HEAD, POST');
    stop_platform(405, '不支持此请求方法。');
}

try {
    $password = read_platform_secret(getenv('FORUM_PLATFORM_PASSWORD_FILE') ?: '');
    if (strlen($password) < 24) {
        throw new RuntimeException('Platform password is too short');
    }
} catch (RuntimeException $e) {
    error_log('Forum platform: invalid administrator password configuration');
    stop_platform(503, '平台管理员密码未配置。');
}
$auth_key = hash_hmac('sha256', 'forum-platform-auth', $password);
$cookie = [
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
];
session_name('ForumPlatformSession');
session_cache_limiter('');
session_set_cookie_params($cookie);
if (!session_start(['use_only_cookies' => 1, 'use_strict_mode' => 1])) {
    stop_platform(503, '无法建立管理员会话。');
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$authenticated = isset($_SESSION['auth_key'], $_SESSION['expires_at'])
    && hash_equals($auth_key, $_SESSION['auth_key'])
    && $_SESSION['expires_at'] > time();

require __DIR__ . '/includes/admin-api.php';
if ($versionedApi) {
    require __DIR__ . '/includes/api-v1.php';
}
if (array_key_exists('api', $_GET)) {
    run_platform_admin_api($method, $_GET['api'], $authenticated);
}

if ($authenticated && $method === 'GET' && isset($_GET['knowledge'])) {
    session_write_close();
    $nonce = bin2hex(random_bytes(16));
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    $knowledgeBase = '/api/v1';
    ?>
    <!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>知识库管理 · 论坛平台</title>
    <style>body{margin:0;background:#edf2f5;font:1rem/1.55 system-ui,sans-serif}main{max-width:70rem;margin:auto;padding:1.25rem}a{color:#124f60}</style></head>
    <body><main><a href="/">← 返回平台管理</a>
    <?php require '/opt/forum-api/src/panel.php'; ?>
    </main></body></html>
    <?php
    exit;
}
require __DIR__ . '/includes/page-controller.php';

session_write_close();
$status_labels = [
    'pending' => '待付款或核实', 'checking' => '待核实', 'paid' => '已支付', 'cancelled' => '已取消', 'failed' => '失败',
    'refund_pending' => '退款待确认', 'refunded' => '已退款',
];
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>论坛平台管理</title>
    <style>
        body { margin: 0; color: #142634; background: #edf2f5; font: 1rem/1.55 system-ui, sans-serif; }
        main { max-inline-size: 66rem; margin-inline: auto; padding: 1.5rem; }
        header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .5rem 1rem; }
        h1, h2, h3 { line-height: 1.2; }
        section { background: white; border: 1px solid #aebfc9; border-radius: .6rem; padding: 1rem 1.25rem; margin-block: 1.25rem; }
        label { font-weight: 600; }
        form p > label { display: block; }
        form p > label.check { display: inline; }
        input, select, button { font: inherit; }
        input:not([type=checkbox]), select, button { box-sizing: border-box; max-inline-size: 100%; min-block-size: 2.75rem; padding: .4rem .65rem; border: 1px solid #647b8a; border-radius: .4rem; }
        button { background: #124f60; color: white; cursor: pointer; }
        a { color: #124f60; }
        :focus-visible { outline: .2rem solid #a64b00; outline-offset: .15rem; }
        table { inline-size: 100%; border-collapse: collapse; text-align: start; }
        th, td { padding: .5rem .75rem; text-align: start; border-block-end: 1px solid #aebfc9; }
        td, th, .content, h3 { overflow-wrap: anywhere; }
        .content { white-space: pre-wrap; }
        nav a { display: inline-block; padding-block: .75rem; }
        #moderation form { margin-block: 1rem; }
        #moderation button { min-block-size: 3rem; }
        #moderation .reject { background: #8c2b19; }
        textarea { font: inherit; display: block; box-sizing: border-box; inline-size: 100%; padding: .5rem; margin-block: .5rem; }
        .table-wrap { max-block-size: 34rem; overflow: auto; }
        thead { position: sticky; inset-block-start: 0; background: white; }
        .message { background: #e4f4eb; padding: .65rem 1rem; }
        .error { background: #f9e7e3; padding: .65rem 1rem; }
        .inline { display: flex; flex-wrap: wrap; align-items: center; gap: .55rem; }
    </style>
</head>
<body>
<main>
    <header>
        <h1>论坛平台管理</h1>
        <?php if ($authenticated): ?>
            <form action="/" method="post" aria-label="退出平台管理">
                <?php platform_form_fields('logout'); ?>
                <button type="submit">退出登录</button>
            </form>
        <?php endif; ?>
    </header>
    <?php foreach ($errors as $error): ?>
        <p class="error" role="alert"><?= escape_html($error) ?></p>
    <?php endforeach; ?>
    <?php if ($notice !== ''): ?>
        <p class="message" role="status"><?= escape_html($notice) ?></p>
    <?php endif; ?>
    <?php if ($released_code !== null): ?>
        <p>原邀请码：<code><?= escape_html($released_code) ?></code></p>
    <?php endif; ?>

    <?php if (!$authenticated): ?>
        <section>
            <h2 id="sign-in">平台管理员登录</h2>
            <p>请使用独立的平台密码。论坛会员和站内管理员不能用论坛账号登录。</p>
            <form action="/" method="post" aria-labelledby="sign-in">
                <?php platform_form_fields('login'); ?>
                <p><label for="password">平台管理员密码</label>
                    <input id="password" type="password" name="password" autocomplete="current-password" required></p>
                <button type="submit">登录</button>
            </form>
        </section>
    <?php else: ?>
        <nav><a href="/?knowledge=1&amp;site=<?= escape_html($selected) ?>">知识库管理</a> · <a href="#moderation">内容审核</a></nav>
        <p><?= $pool_enabled ? '可从建站模板开设本地子站。本平台不连接支付渠道。' : '此入口仅管理清单中已有的本地测试站点。不创建子站，不连接支付渠道。' ?></p>
        <section>
            <h2 id="orders">站点总览</h2>
            <search>
                <form action="/" method="get" aria-labelledby="orders" class="inline">
                    <label for="site">按站筛选</label>
                    <select id="site" name="site">
                        <option value="">全部站点</option>
                        <?php foreach ($site_names as $slug => $name): ?>
                            <option value="<?= escape_html($slug) ?>" <?= $slug === $selected ? 'selected' : '' ?>><?= escape_html($name === $slug ? $slug : "$name ($slug)") ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">查看</button>
                </form>
            </search>
            <p>显示<?= $selected === '' ? '各站' : '本站' ?>全部历史订单，含模拟订单。收款含退款中的订单和已退款订单，净额只扣已退款金额。用码人数按可识别的注册账号去重，赠码指未关联订单的零元码。</p>
            <p>后台读取成功 <?= count($summaries) ?> 站。前台能否打开尚未检测。</p>
            <?php if ($site_errors): ?>
                <div class="error" role="alert">
                    <strong>以下站点或记录未计入总览</strong>
                    <ul>
                        <?php foreach ($site_errors as $slug => $error): ?>
                            <li><?= escape_html((string) $slug) ?> · <?= escape_html($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php if ($summaries): ?>
                <div class="table-wrap" role="region" aria-labelledby="orders" tabindex="0">
                    <table>
                        <thead><tr>
                            <th scope="col">站点</th><th scope="col">待审帖 / 回复</th><th scope="col">订单数</th>
                            <th scope="col">收款笔数 / 元</th><th scope="col">退款笔数 / 元</th><th scope="col">净额（元）</th>
                            <th scope="col">用码人数 / 未识别码</th><th scope="col">已用码 / 其中赠码</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($summaries as $slug => $row): ?>
                            <tr>
                                <th scope="row"><a href="/?site=<?= escape_html($slug) ?>"><?= escape_html($site_names[$slug]) ?> (<?= escape_html($slug) ?>)</a></th>
                                <td><a href="/?site=<?= escape_html($slug) ?>#moderation"><?= (int) $row['pending_threads'] ?> 帖</a>
                                    / <a href="/?site=<?= escape_html($slug) ?>&amp;type=reply#moderation"><?= (int) $row['pending_replies'] ?> 回复</a></td>
                                <td><a href="/?site=<?= escape_html($slug) ?>#details"><?= (int) $row['total'] ?> 笔</a></td>
                                <td><?= (int) $row['payments'] ?> / <?= escape_html((string) $row['received']) ?></td>
                                <td><?= (int) $row['refunds'] ?> / <?= escape_html((string) $row['refunded']) ?></td>
                                <td><?= escape_html((string) $row['net']) ?></td>
                                <td><?= (int) $row['recipients'] ?> / <?= (int) $row['unidentified'] ?></td>
                                <td><?= (int) $row['used_codes'] ?> / <?= (int) $row['used_gifts'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($selected !== ''): ?>
                <nav class="inline" aria-label="本站管理">
                    <a href="/">全部站点</a>
                    <a href="/support.php?site=<?= rawurlencode($selected) ?>">客服与售后</a>
                    <?php if ($settings !== null): ?>
                        <a href="#moderation">内容审核</a>
                        <a href="#details">订单明细</a>
                        <a href="#manage">站点设置</a>
                        <?php if ($categories !== null): ?><a href="#categories">栏目</a><?php endif; ?>
                        <a href="#review">模拟订单审核</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($defaults !== null): ?>
        <section id="site-pool">
            <h2>本地建站</h2>
            <h3 id="create-site">创建子站</h3>
            <form action="/" method="post" aria-labelledby="create-site">
                <?php platform_form_fields('create_site'); ?>
                <p><label for="new-site-slug">固定站点标识</label>
                    <input id="new-site-slug" name="site_slug" maxlength="63" spellcheck="false" autocapitalize="none" aria-describedby="site-slug-hint" required></p>
                <p id="site-slug-hint">用小写字母开头，可包含数字和连字符。标识用于子站地址。</p>
                <button type="submit">按模板创建子站</button>
            </form>
            <h3 id="save-defaults">建站模板</h3>
            <p>保存模板只影响以后创建的站点。</p>
            <form action="/" method="post" aria-labelledby="save-defaults">
                <?php platform_form_fields('save_defaults'); ?>
                <p><label for="default-name">默认站名</label>
                    <input id="default-name" name="site_name" maxlength="128" value="<?= escape_html($defaults['site_name']) ?>" required></p>
                <p><label for="default-price">默认注册价（元）</label>
                    <input id="default-price" name="invite_code_price" inputmode="decimal" maxlength="11" value="<?= escape_html($defaults['invite_code_price']) ?>" required></p>
                <fieldset>
                    <legend>默认栏目</legend>
                    <p>成对填写固定标识和名称。留空则跳过该行。</p>
                    <?php foreach (array_merge($defaults['categories'], array_fill(0, 4, ['slug' => '', 'name' => ''])) as $row => $category): ?>
                        <p class="inline">
                            <label for="default-category-slug-<?= $row ?>">栏目 <?= $row + 1 ?> 标识</label>
                            <input id="default-category-slug-<?= $row ?>" name="category_slugs[]" maxlength="96" spellcheck="false" autocapitalize="none" value="<?= escape_html($category['slug']) ?>">
                            <label for="default-category-name-<?= $row ?>">名称</label>
                            <input id="default-category-name-<?= $row ?>" name="category_names[]" maxlength="128" value="<?= escape_html($category['name']) ?>">
                        </p>
                    <?php endforeach; ?>
                </fieldset>
                <p><button type="submit">保存建站模板</button></p>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($settings !== null): ?>
        <section id="moderation">
            <h2>内容审核 · <?= escape_html($selected) ?></h2>
            <nav class="inline" aria-label="待审类型">
                <?php foreach (['thread' => '帖子', 'reply' => '回复'] as $type => $label): ?>
                    <a href="/?site=<?= escape_html($selected) ?>&amp;type=<?= $type ?>#moderation" <?= $type === $review_type ? 'aria-current="page"' : '' ?>>待审<?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <?php $kind = $review_type === 'thread' ? '帖子' : '回复'; ?>
            <?php if ($review_item !== null): ?>
                <?php $item = $review_item; $states = ['normal' => '已通过', 'reviewing' => '待审核', 'rejected' => '已拒绝', 'deleted' => '已删除']; ?>
                <article id="review-item">
                    <h3><?= $kind ?> #<?= $review_id ?> · <?= escape_html((string) ($item['title'] ?? $item['thread_title'] ?? '')) ?></h3>
                    <p role="status">当前状态为<?= escape_html($states[$item['status']] ?? $item['status']) ?></p>
                    <p>作者 <?= escape_html((string) $item['username']) ?> · <?= escape_html($item['created_at']) ?>
                        <?php if ($review_type === 'thread'): ?>
                            · <?= escape_html((string) $item['category_name']) ?> · <?= escape_html((string) $item['tags']) ?>
                        <?php else: ?>
                            · 原帖 #<?= (int) $item['thread_id'] ?>
                        <?php endif; ?>
                    </p>
                    <div class="content"><?= escape_html($item['content']) ?></div>
                    <?php if (($item['hidden_content'] ?? '') !== ''): ?>
                        <h4>隐藏内容</h4>
                        <div class="content"><?= escape_html($item['hidden_content']) ?></div>
                    <?php endif; ?>
                    <?php if ($item['status'] === 'reviewing'): ?>
                        <?php foreach (['approve' => '通过', 'reject' => '拒绝'] as $decision => $label): ?>
                            <form method="post" action="/?review_page=<?= $review_page ?>" aria-label="<?= $label . $kind ?> #<?= $review_id ?>">
                                <?php platform_form_fields('moderate', $selected); ?>
                                <input type="hidden" name="type" value="<?= $review_type ?>">
                                <input type="hidden" name="id" value="<?= $review_id ?>">
                                <input type="hidden" name="version" value="<?= platform_review_version($selected, $review_type, $item) ?>">
                                <?php if ($decision === 'reject'): ?>
                                    <label for="reason">拒绝原因（拒绝时必填，最多 255 字）</label>
                                    <textarea id="reason" name="reason" rows="3" maxlength="255" required<?= $reason_error ? ' aria-invalid="true" aria-describedby="reason-error"' : '' ?>><?= $reason_error ? escape_html(post_value('reason')) : '' ?></textarea>
                                    <?php if ($reason_error): ?><p id="reason-error" class="error">请填写拒绝原因，不能只填空格。</p><?php endif; ?>
                                <?php endif; ?>
                                <button type="submit" name="decision" value="<?= $decision ?>" class="<?= $decision ?>"><?= $label . $kind ?> #<?= $review_id ?></button>
                            </form>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </article>
            <?php endif; ?>
            <?php if ($review_queue !== null): ?>
                <h3>待审<?= $kind ?>（<?= $review_total ?>）</h3>
                <?php if (!$review_queue): ?><p>暂无待审<?= $kind ?>。</p><?php else: ?>
                    <ul>
                        <?php foreach ($review_queue as $entry): ?>
                            <li><a href="/?<?= escape_html(http_build_query($review_params + ['id' => $entry['id']])) ?>#review-item">查看<?= $kind ?> #<?= (int) $entry['id'] ?> · <?= escape_html($entry['title']) ?></a> · <?= escape_html($entry['created_at']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php platform_pages('审核分页', ['site' => $selected, 'type' => $review_type], 'review_page', $review_page, $review_pages, 'moderation'); ?>
            <?php endif; ?>
        </section>

        <section id="details">
            <h2 id="order-list">订单明细 · <?= escape_html($selected) ?></h2>
            <?php if ($orders === null): ?>
                <p>订单明细不可用。</p>
            <?php elseif (!$orders): ?>
                <p>没有可显示的订单。</p>
            <?php else: ?>
                <div class="table-wrap" role="region" aria-labelledby="order-list" tabindex="0">
                    <table>
                        <thead><tr><th scope="col">订单号</th><th scope="col">下单时间</th><th scope="col">支付方式</th><th scope="col">金额（元）</th><th scope="col">状态</th></tr></thead>
                        <tbody>
                        <?php foreach ($orders as $order): ?>
                            <tr>
                                <th scope="row"><?= escape_html($order['order_id']) ?></th>
                                <td><?= escape_html($order['created_at']) ?></td>
                                <td><?= escape_html($order['payment_type']) ?></td>
                                <td><?= escape_html((string) $order['amount']) ?></td>
                                <td data-state="<?= escape_html($order['status']) ?>"><?= escape_html($status_labels[$order['status']] ?? $order['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php platform_pages('订单分页', ['site' => $selected], 'page', $order_page, $order_pages, 'details'); ?>
            <?php endif; ?>
        </section>

        <section id="manage">
            <h2 id="site-settings">站点设置：<?= escape_html($settings['site_name']) ?> (<?= escape_html($selected) ?>)</h2>
            <form action="/" method="post" aria-labelledby="site-settings">
                <?php platform_form_fields('save_settings', $selected); ?>
                <input type="hidden" name="version" value="<?= escape_html($settings['version']) ?>">
                <p><label for="site-name">站名</label>
                    <input id="site-name" name="name" maxlength="128" value="<?= escape_html($settings['site_name']) ?>" required></p>
                <p><label for="invite-price">注册价（元）</label>
                    <input id="invite-price" name="invite_code_price" inputmode="decimal" maxlength="11" value="<?= escape_html($settings['invite_code_price']) ?>" required></p>
                <p><label for="sales">售码状态</label>
                    <select id="sales" name="sales_enabled">
                        <option value="1" <?= $settings['sales_enabled'] ? 'selected' : '' ?>>售码中</option>
                        <option value="0" <?= !$settings['sales_enabled'] ? 'selected' : '' ?>>停售</option>
                    </select></p>
                <button type="submit">保存本站设置</button>
            </form>
        </section>

        <?php if ($categories !== null): ?>
        <section>
            <h2 id="categories">本站栏目</h2>
            <?php if (!$categories): ?><p>暂无栏目。</p><?php endif; ?>
            <?php foreach ($categories as $category): ?>
                <form action="/" method="post" class="inline" aria-labelledby="category-<?= (int) $category['id'] ?>-label">
                    <?php platform_form_fields('rename_category', $selected); ?>
                    <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                    <label id="category-<?= (int) $category['id'] ?>-label" for="category-<?= (int) $category['id'] ?>">
                        <?= escape_html($category['slug']) ?><?= (int) $category['is_active'] ? '' : '（停用）' ?>
                    </label>
                    <input id="category-<?= (int) $category['id'] ?>" name="name" maxlength="128" value="<?= escape_html($category['name']) ?>" required>
                    <button type="submit">保存新名称</button>
                </form>
            <?php endforeach; ?>
            <h3 id="add-category">添加栏目</h3>
            <form action="/" method="post" aria-labelledby="add-category">
                <?php platform_form_fields('add_category', $selected); ?>
                <p><label for="category-name">栏目名称</label>
                    <input id="category-name" name="name" maxlength="128" required></p>
                <p><label for="category-slug">固定栏目标识</label>
                    <input id="category-slug" name="category_slug" maxlength="96" spellcheck="false" autocapitalize="none" aria-describedby="category-hint" required></p>
                <p id="category-hint">使用小写字母、数字和连字符。例如 photo-talk。</p>
                <button type="submit">添加栏目</button>
            </form>
        </section>

        <?php endif; ?>

        <section id="review">
            <h2 id="review-heading">本地模拟订单审核</h2>
            <p>本区不发起真实退款。先核对模拟交易记录和购买者凭证。订单号不是购买凭证。</p>
            <form action="/" method="post" aria-labelledby="review-heading">
                <?php platform_form_fields('review_order', $selected); ?>
                <p><label for="review-order">本站订单号</label>
                    <input id="review-order" name="order_id" maxlength="64" spellcheck="false" autocapitalize="none" value="<?= escape_html($review_order) ?>" required></p>
                <p><label for="review-action">操作</label>
                    <select id="review-action" name="review_action" required>
                        <option value="">选择审核操作</option>
                        <?php foreach (ORDER_REVIEW_ACTIONS as $value => $label): ?>
                            <option value="<?= escape_html($value) ?>"><?= escape_html($label) ?></option>
                        <?php endforeach; ?>
                    </select></p>
                <p><label for="review-ref">非敏感审核编号</label>
                    <input id="review-ref" name="review_ref" pattern="R-[0-9]{4,12}" maxlength="14" spellcheck="false" aria-describedby="review-hint" required></p>
                <p id="review-hint">使用 R- 加 4 到 12 位数字，例如 R-1001。确认同一次退款时沿用编号。不要填写支付凭证或原码。</p>
                <p><input id="verify-channel" type="checkbox" name="verified_channel" value="1" required>
                    <label class="check" for="verify-channel">我已核对模拟交易记录</label></p>
                <p><input id="verify-buyer" type="checkbox" name="verified_buyer" value="1" required>
                    <label class="check" for="verify-buyer">我已核对购买者凭证</label></p>
                <button type="submit">记录审核并执行</button>
            </form>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
