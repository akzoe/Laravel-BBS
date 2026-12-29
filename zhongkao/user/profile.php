<?php
/**
 * 个人资料页
 */
if (!defined('MVP_INIT')) exit;
?>


<div class="stats-grid">
    <div class="stat-card">
        <span class="stat-number"><?php echo safeOutput($user_stats['thread_count'] ?? 0); ?></span>
        <div class="stat-label">公开帖子</div>
    </div>
    <div class="stat-card">
        <span class="stat-number"><?php echo safeOutput($user_stats['reply_count'] ?? 0); ?></span>
        <div class="stat-label">公开回复</div>
    </div>
    <div class="stat-card">
        <span class="stat-number"><?php echo safeOutput($user_stats['unlocked_count'] ?? 0); ?></span>
        <div class="stat-label">回复解锁</div>
    </div>
    <div class="stat-card">
        <span class="stat-number"><?php echo safeOutput($current_user['credit_score'] ?? 0); ?></span>
        <div class="stat-label">信用分</div>
    </div>
</div>

<div class="content-card">
    <h2 class="card-header">个人头像</h2>
    <form class="card-body" method="post" action="<?= safeOutput(memberUrl()) ?>" aria-label="修改头像">
        <?= getCSRFTokenField() ?>
        <input type="hidden" name="action" value="update_profile">
        <fieldset class="avatar-picker">
            <legend>选择本站头像</legend>
            <?php foreach ($avatarChoices as $label => $url): ?>
                <label>
                    <input type="radio" name="avatar" value="<?= safeOutput($label) ?>" required <?= ($current_user['avatar_url'] ?: null) === $url ? 'checked' : '' ?>>
                    <img src="<?= safeOutput($url ?? SUBDIR . '/assets/img/default_avatar.svg') ?>" width="32" height="32" alt="">
                    <?= safeOutput($label) ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn btn-primary">保存头像</button>
    </form>
</div>

<section class="content-card">
    <h2 class="card-header">基本信息</h2>
    <dl class="profile-details">
        <dt>用户名</dt><dd><?= safeOutput($current_user['username']) ?></dd>
        <dt>注册时间</dt><dd><?= safeOutput($current_user['created_at']) ?></dd>
        <dt>账户状态</dt><dd><?= $current_user['status'] === 'active' ? '正常' : safeOutput($current_user['status']) ?></dd>
        <dt>最后登录</dt><dd><?= $current_user['last_login_at'] ? formatTime($current_user['last_login_at']) : '暂无记录' ?></dd>
    </dl>
</section>
