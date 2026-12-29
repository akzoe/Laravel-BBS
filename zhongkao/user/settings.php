<?php
/**
 * 账户设置页
 */
if (!defined('MVP_INIT')) exit;
?>

<div class="content-card">
    <div class="card-header">
        <span><i class="fas fa-key"></i> 修改密码</span>
    </div>
    <div class="card-body">
        <form method="POST" action="<?= safeOutput(memberUrl('settings')) ?>" aria-label="修改密码">
            <?php echo getCSRFTokenField(); ?>
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label for="old_password">当前密码</label>
                <input type="password" id="old_password" autocomplete="current-password" name="old_password" class="form-control" required placeholder="请输入当前密码">
            </div>

            <div class="form-group">
                <label for="new_password">新密码</label>
                <input type="password" id="new_password" autocomplete="new-password" name="new_password" class="form-control" required placeholder="至少 <?= max(6, (int) PASSWORD_MIN_LENGTH) ?> 个字符">
            </div>

            <div class="form-group">
                <label for="confirm_password">确认新密码</label>
                <input type="password" id="confirm_password" autocomplete="new-password" name="confirm_password" class="form-control" required placeholder="请再次输入新密码">
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="fas fa-save"></i> 修改密码
            </button>
        </form>
    </div>
</div>

<p><a href="<?= safeOutput(SUBDIR) ?>/support.html?topic=account#create">忘记密码？提交账号求助</a></p>
