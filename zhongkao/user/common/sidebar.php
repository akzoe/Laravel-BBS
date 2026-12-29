<?php defined('MVP_INIT') || exit; ?>
<nav class="appl sidebar" aria-label="个人中心">
    <div class="sidebar-header">
        <div class="user-avatar">
            <img src="<?= safeOutput($current_user['avatar_url'] ?: SUBDIR . '/assets/img/default_avatar.svg') ?>" alt="" width="56" height="56">
        </div>
        <strong><?= safeOutput($current_user['username']) ?></strong>
        <p>注册于 <?= formatTime($current_user['created_at']) ?></p>
    </div>
    <div class="tbn">
        <h2 class="mt bbda">个人中心</h2>
        <ul class="sidebar-nav">
            <li><a href="<?= safeOutput(memberUrl()) ?>"<?= $page === 'profile' ? ' aria-current="page"' : '' ?>>个人资料</a></li>
            <li><a href="<?= safeOutput(memberUrl('notices')) ?>"<?= $page === 'notices' ? ' aria-current="page"' : '' ?>>站内提醒</a></li>
            <li><a href="<?= safeOutput(memberUrl('settings')) ?>"<?= $page === 'settings' ? ' aria-current="page"' : '' ?>>账户设置</a></li>
            <li><a href="<?= safeOutput(SUBDIR) ?>/support.html?topic=account#create">账号求助</a></li>
        </ul>
    </div>
    <div class="tbn">
        <h2 class="mt bbda">创作中心</h2>
        <ul class="sidebar-nav">
            <li><a href="<?= safeOutput(memberUrl('threads')) ?>"<?= ($page === 'threads' || ($page === 'post' && $resubmitId)) ? ' aria-current="page"' : '' ?>>我的帖子</a></li>
            <li><a href="<?= safeOutput(memberUrl('replies')) ?>"<?= $page === 'replies' ? ' aria-current="page"' : '' ?>>我的回复</a></li>
            <li><a href="<?= safeOutput(SUBDIR) ?>/post.html"<?= $page === 'post' && !$resubmitId ? ' aria-current="page"' : '' ?>>发新帖</a></li>
            <li><a href="<?= safeOutput(SUBDIR) ?>/legal/creator_rules.html">发帖规则</a></li>
        </ul>
    </div>
</nav>
