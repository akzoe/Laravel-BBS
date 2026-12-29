<?php
define('MVP_INIT', true);
require_once __DIR__ . '/includes/local_checkout.php';
require_once 'config.php';
require_once 'includes/functions.php';
setSecurityHeaders();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (!LOCAL_CHECKOUT_ENABLED) {
    require_once 'includes/live_payment_proof.php';
    require_once 'includes/live_checkout.php';
}

require_once __DIR__ . '/includes/register-controller.php';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>用户注册 - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    
    <!-- Bootstrap 4.6.1 CSS -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/bootstrap-4.6.1/bootstrap.min.css')) ?>">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/font-awesome/6.0.0/css/all.min.css')) ?>">
    
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/green.css'); ?>">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
</head>
<body>
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        ['name' => '用户注册']
    ];
    require_once 'includes/forum-header.php';
    ?>
    
    <main class="container form-register member-auth">
        <div id="main_message" class="bm member-panel">
            <header id="main_hnav" class="bm_h member-heading">
                <h1 id="register-title">用户注册</h1>
                <p><?= $forumName ?></p>
            </header>

            <!-- Body -->
            <div class="bm_c member-fields">
                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert">
                        <?php echo safeOutput($error); ?>
                        <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                            <span>&times;</span>
                        </button>
                    </div>
                <?php endif; ?>
                
                <?php if ($success): ?>
                    <div class="alert alert-success" role="alert">
                        <h5 class="alert-heading">注册成功</h5>
                        <p class="mb-0">请用刚注册的用户名和密码登录<?= $forumName ?>。</p>
                    </div>
                    <div class="text-center mt-4">
                        <a href="<?= safeOutput($login_url) ?>" class="btn btn-success btn-lg btn-block">
                            <i class="fas fa-sign-in-alt mr-2"></i>立即登录
                        </a>
                    </div>
                <?php else: ?>
                    <!-- Register Form -->
                    <form id="registerForm" method="POST" aria-labelledby="register-title" novalidate>
                        <?php echo getCSRFTokenField(); ?>
                        
                        <!-- Invite Code -->
                        <div class="form-group">
                            <label for="invite_code">
                                <i class="fas fa-ticket-alt text-success mr-1"></i>
                                <strong>邀请码</strong> <span class="text-danger">*</span>
                            </label>
                            <input type="text" 
                                   id="invite_code" 
                                   name="invite_code" 
                                   class="form-control form-control-lg"
                                   required
                                   placeholder="请输入本站邀请码"
                                   autocomplete="off"
                                   spellcheck="false"
                                   value="<?= $invite_code_value ?>">

                            <?php if ($local_codes): ?>
                                <p class="form-text">在此浏览器中找到 <?= count($local_codes) ?> 个可用邀请码。注册只使用输入框中的一个，也可以手动填写获赠的邀请码。</p>
                                <label for="localPurchasedCodes">已购邀请码</label>
                                <select id="localPurchasedCodes" class="form-control">
                                    <?php foreach ($local_codes as $code): ?>
                                        <option value="<?= safeOutput($code) ?>" <?= safeOutput($code) === $invite_code_value ? 'selected' : '' ?>><?= safeOutput($code) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" id="useLocalPurchasedCode" class="btn btn-link btn-sm">填入所选邀请码</button>
                                <button type="button" id="copyLocalInviteCode" class="btn btn-link btn-sm">复制输入框中的邀请码</button>
                                <span id="localInviteCopyStatus" role="status"></span>
                            <?php endif; ?>
                            <?php if ($checkout_notice !== ''): ?>
                                <p class="form-text" role="status"><?= safeOutput($checkout_notice) ?></p>
                            <?php endif; ?>
                            <?php if ($buyer_orders): ?>
                                <details class="my-2" <?= $checkout_notice !== '' ? 'open' : '' ?>>
                                    <summary>查看本浏览器的订单（<?= count($buyer_orders) ?>）</summary>
                                    <ul class="forum-options">
                                        <?php foreach ($buyer_orders as $order): ?>
                                            <li>
                                                <a href="<?= safeOutput(live_checkout_return_url($order['order_id'])) ?>">
                                                    尾号 <?= safeOutput(substr($order['order_id'], -8)) ?> · ¥<?= safeOutput($order['amount']) ?> · <?= safeOutput(live_checkout_buyer_label($order)) ?>
                                                </a>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details>
                            <?php endif; ?>
                            <?php if (LOCAL_CHECKOUT_ENABLED): ?>
                                <a href="<?= safeOutput(getSubdirPath('/local-checkout.html')) ?>">本地模拟购买或查询原订单</a>
                            <?php elseif ($can_purchase): ?>
                                <button type="button" id="openPurchaseModal" class="btn btn-link px-0" aria-haspopup="dialog">
                                    <i class="fas fa-shopping-cart mr-1"></i>购买本站邀请码 · ¥<?= safeOutput($offer['price']) ?>
                                </button>
                            <?php elseif (!$local_codes && $checkout_notice === ''): ?>
                                <p class="form-text">本站暂未开放购买。持有本站有效邀请码仍可注册。</p>
                            <?php endif; ?>
                        </div>

                        <!-- Username -->
                        <div class="form-group">
                            <label for="username">用户名</label>
                            <input type="text" 
                                   id="username" 
                                   name="username" 
                                   class="form-control form-control-lg"
                                   required
                                   aria-describedby="username-help"
                                   value="<?php echo getFormValue($form_data, 'username'); ?>"
                                   autocomplete="username">
                            <small class="form-text" id="username-help">3–20 个字符，仅限英文字母、数字和下划线。发帖和回复时会显示用户名。</small>
                        </div>

                        <!-- Password -->
                        <div class="form-group">
                            <label for="password">密码</label>
                            <input type="password" 
                                   id="password" 
                                   name="password" 
                                   class="form-control form-control-lg"
                                   required
                                   placeholder="至少 <?= max(6, (int) PASSWORD_MIN_LENGTH) ?> 个字符"
                                   autocomplete="new-password">
                        </div>

                        <!-- Confirm Password -->
                        <div class="form-group">
                            <label for="confirm_password">确认密码</label>
                            <input type="password" 
                                   id="confirm_password" 
                                   name="confirm_password" 
                                   class="form-control form-control-lg"
                                   required
                                   placeholder="请再次输入密码"
                                   autocomplete="new-password">
                        </div>

                        <p class="mb-2">注册前请阅读
                            <a href="<?= safeOutput(SUBDIR) ?>/legal/terms_of_service.html">服务条款</a>和<a href="<?= safeOutput(SUBDIR) ?>/legal/privacy_policy.html">隐私政策</a>。
                        </p>
                        <!-- Submit -->
                        <button type="submit" name="register" class="btn btn-success">
                            <i class="fas fa-user-plus mr-2"></i>立即注册
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Footer -->
            <aside class="member-help">
                <a href="<?= safeOutput($login_url) ?>">
                    <i class="fas fa-sign-in-alt mr-1"></i>已有账号？立即登录
                </a>
                <?php if (!$success): ?>
                    <p>阅读公开帖子无需注册。每个邀请码只能在本站注册一个账号。登录后可按标题搜索、发帖和回复。</p>
                    <p>找不到已购的邀请码？无需登录即可提交找回申请。请保留付款记录。</p>
                    <p>
                        <a href="<?= safeOutput(getSubdirPath('/legal/payment_refund_rules.html')) ?>">购买与退款规则</a>
                        · <a href="<?= safeOutput(getSubdirPath('/support.html')) ?>">找回邀请码与售后</a>
                    </p>
                <?php endif; ?>
            </aside>
        </div>
    </main>
    
    <?php if ($can_purchase): ?>
    <dialog id="purchaseModal" class="forum-dialog" aria-labelledby="purchaseTitle" closedby="any">
        <header class="dialog-title">
            <h2 id="purchaseTitle">购买本站邀请码</h2>
            <button id="closeModal" type="button" class="forum-close" aria-label="关闭">×</button>
        </header>
        <div class="dialog-body" id="modalContent">
            <p class="alert alert-warning">一个邀请码可在本站注册一个账号　<strong>¥<?= safeOutput($offer['price']) ?></strong></p>
            <h3>选择支付方式</h3>
            <div id="modalPaymentGrid" class="forum-options">
                <?php $payment_methods = getPaymentMethods(); ?>
                <?php foreach ($offer['methods'] as $method): ?>
                    <a href="<?= safeOutput(getSubdirPath('/redirect.html?type=' . rawurlencode($method))) ?>">
                        <i class="<?= safeOutput($payment_methods[$method]['icon']) ?>" aria-hidden="true"></i>
                        <?= safeOutput($payment_methods[$method]['name']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <p class="alert alert-info">
                <strong>付款后请用原浏览器查询订单。</strong>确认到账后，回到注册页选择可用的邀请码。如已扣款，请勿重复支付。
            </p>
        </div>
        <footer class="forum-actions">
            <a href="<?= safeOutput(getSubdirPath('/legal/payment_refund_rules.html')) ?>">购买与退款规则</a>
            <a href="<?= safeOutput(getSubdirPath('/support.html')) ?>">找回邀请码与售后</a>
        </footer>
    </dialog>

    <script>
        const purchaseDialog = document.getElementById('purchaseModal');
        document.getElementById('openPurchaseModal')?.addEventListener('click', () => purchaseDialog.showModal());
        document.getElementById('closeModal').addEventListener('click', () => purchaseDialog.close());

    </script>
    <?php endif; ?>

    <?php if (!$success): ?>
    <script>
        const confirmPassword = document.getElementById('confirm_password');
        document.getElementById('registerForm').addEventListener('submit', event => {
            const mismatch = confirmPassword.value !== document.getElementById('password').value;
            confirmPassword.setCustomValidity(mismatch ? '两次输入的密码不一致' : '');
            if (!event.currentTarget.reportValidity()) {
                event.preventDefault();
            }
        });
        confirmPassword.addEventListener('input', () => confirmPassword.setCustomValidity(''));

        const inviteCode = document.getElementById('invite_code');
        const purchasedCodes = document.getElementById('localPurchasedCodes');
        const copyStatus = document.getElementById('localInviteCopyStatus');
        if (purchasedCodes) {
            const fillPurchasedCode = () => {
                inviteCode.value = purchasedCodes.value;
                copyStatus.textContent = '已填入所选邀请码。';
            };
            purchasedCodes.addEventListener('change', fillPurchasedCode);
            document.getElementById('useLocalPurchasedCode').addEventListener('click', () => {
                fillPurchasedCode();
                inviteCode.focus();
            });
            inviteCode.addEventListener('input', () => copyStatus.textContent = '');
            document.getElementById('copyLocalInviteCode').addEventListener('click', async () => {
                inviteCode.focus();
                inviteCode.select();
                if (!inviteCode.value.trim()) {
                    copyStatus.textContent = '请先填入邀请码。';
                    return;
                }
                try {
                    await navigator.clipboard.writeText(inviteCode.value);
                    copyStatus.textContent = '已复制。';
                } catch {
                    copyStatus.textContent = '已选中邀请码，请手动复制。';
                }
            });
        }
    </script>
    <?php endif; ?>

    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
