<?php defined('MVP_INIT') || exit; ?>
<footer id="ft" class="forum-footer">
    <nav id="flk" aria-label="页脚导航" class="forum-foot-links">
        <a href="<?= $forumBase ?>/">首页</a>
        <?php if ($forumViewer): ?>
            <a href="<?= safeOutput(memberUrl()) ?>">个人中心</a>
            <a href="<?= $forumBase ?>/post.html">发布帖子</a>
        <?php else: ?>
            <a href="<?= $forumBase ?>/login.html?callback=<?= $forumCallback ?>">登录</a>
            <a href="<?= $forumBase ?>/register.html?callback=<?= $forumCallback ?>">注册</a>
        <?php endif; ?>
        <a href="<?= $forumBase ?>/support.html">帮助与售后</a>
        <a href="<?= $forumBase ?>/legal/payment_refund_rules.html">购买与退款</a>
        <a href="<?= $forumBase ?>/legal/user_agreement.html">用户协议</a>
        <a href="#forum-top">返回顶部 ↑</a>
    </nav>
    <?php require __DIR__ . '/trust-nav.php'; ?>
    <div id="frt" class="forum-credits">
        <span>© <?= date('Y') ?> <?= $forumName ?></span>
        <a href="https://beian.miit.gov.cn" target="_blank" rel="noopener">粤ICP备2024177834号-1</a>
        <a href="https://beian.mps.gov.cn/#/query/webSearch?code=44030002005289" target="_blank" rel="noopener noreferrer">
            <img src="<?= $forumBase ?>/assets/img/gongan.png" alt="" width="16" height="17">
            粤公网安备44030002005289号
        </a>
    </div>
</footer>
