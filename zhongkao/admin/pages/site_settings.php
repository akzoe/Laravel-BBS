<?php
defined('ADMIN_INIT') || exit;
require_once __DIR__ . '/../includes/site-settings.php';

try {
    $settings = adminReadSettings(getDatabase());
} catch (Throwable $error) {
    echo showErrorMessage('读取设置失败，请刷新后重试。');
    return;
}
$salesEnabled = ($settings['sales_enabled']['setting_value'] ?? '') === '1';
?>
<div class="page-header"><h3><i class="fas fa-cog"></i> 站点设置</h3></div>
<div class="card">
    <div class="card-header"><h3 class="card-title" id="settings-title">基本设置</h3></div>
    <div class="card-body">
        <form method="POST" action="?page=site_settings" aria-labelledby="settings-title">
            <?php echo adminCSRFField(); ?>
            <input type="hidden" name="action" value="update_site_settings">
            <input type="hidden" name="settings_version" value="<?php echo adminSettingsVersion($settings); ?>">
            <div class="form-group">
                <label for="site_name">站点名称（必填）</label>
                <input id="site_name" name="site_name" required maxlength="128" class="form-control"
                       value="<?php echo safeOutput($settings['site_name']['setting_value'] ?? SITE_NAME); ?>">
            </div>
            <div class="form-group">
                <label for="site_title">站点标题</label>
                <input id="site_title" name="site_title" class="form-control"
                       value="<?php echo safeOutput($settings['site_title']['setting_value'] ?? SITE_TITLE); ?>">
            </div>
            <div class="form-group">
                <label for="site_keywords">站点关键词</label>
                <input id="site_keywords" name="site_keywords" class="form-control"
                       value="<?php echo safeOutput($settings['site_keywords']['setting_value'] ?? SITE_KEYWORDS); ?>">
            </div>
            <div class="form-group">
                <label for="site_description">站点描述</label>
                <textarea id="site_description" name="site_description" class="form-control" rows="3"><?php echo safeOutput($settings['site_description']['setting_value'] ?? SITE_DESCRIPTION); ?></textarea>
            </div>
            <div class="form-group">
                <label for="invite_code_price">邀请码价格（元，必填）</label>
                <input id="invite_code_price" name="invite_code_price" class="form-control" type="number"
                       min="0.01" max="99999999.99" step="0.01" required inputmode="decimal"
                       value="<?php echo safeOutput($settings['invite_code_price']['setting_value'] ?? INVITE_CODE_PRICE); ?>">
            </div>
            <div class="form-group">
                <label for="sales_enabled">邀请码销售</label>
                <select id="sales_enabled" name="sales_enabled" class="form-control" aria-describedby="sales-help">
                    <option value="0" <?php if (!$salesEnabled) echo 'selected'; ?>>停售</option>
                    <option value="1" <?php if ($salesEnabled) echo 'selected'; ?>>开放购买</option>
                </select>
                <small id="sales-help">停售仅停止新订单。原订单仍可交付，已有邀请码仍可注册。</small>
            </div>
            <div style="margin-top:20px; display:flex; gap:10px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> 保存设置</button>
                <button type="button" id="clear-cache" class="btn btn-warning"><i class="fas fa-sync"></i> 清除缓存</button>
            </div>
        </form>
    </div>
</div>
<script>
document.getElementById('clear-cache').addEventListener('click', () => {
    if (confirm('确定要清除缓存吗？')) adminAjax('clear_cache', {});
});
</script>
