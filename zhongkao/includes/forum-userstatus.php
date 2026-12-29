<?php defined('MVP_INIT') || exit; ?>
<nav class="forum-account" aria-label="账号">
    <?php if ($forumViewer): ?>
        <a class="forum-identity" href="<?= safeOutput(memberUrl()) ?>">
            <img width="36" height="36" alt="" src="<?= safeOutput(($forumViewer['avatar_url'] ?? '') ?: SUBDIR . '/assets/img/default_avatar.svg') ?>">
            <strong><?= safeOutput($forumViewer['username']) ?></strong>
        </a>
        <div class="forum-shortcuts">
            <a href="<?= safeOutput(memberUrl('threads')) ?>">我的帖子</a>
            <a href="<?= safeOutput(memberUrl('notices')) ?>">站内提醒</a>
            <?php if ($forumViewer['role'] === 'admin'): ?>
                <a href="<?= $forumBase ?>/admin.php">管理后台</a>
            <?php endif; ?>
            <a href="<?= $forumBase ?>/logout.html">退出登录</a>
        </div>
    <?php else: ?>
        <a class="forum-login" href="<?= $forumBase ?>/login.html?callback=<?= $forumCallback ?>">登录</a>
        <a class="forum-register" href="<?= $forumBase ?>/register.html?callback=<?= $forumCallback ?>">注册</a>
    <?php endif; ?>
</nav>
