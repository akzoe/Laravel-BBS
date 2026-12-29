<?php
/**
 * 邀请码管理页面
 * 原子级重构版本 - 纯视图层
 * 
 * @version 3.0 (Atomic Refactoring)
 * @date 2025-10-13
 */

if (!defined('ADMIN_INIT')) die('Access denied');

// 加载辅助函数
require_once __DIR__ . '/../includes/invites_helpers.php';

// 获取并验证筛选参数
$filters = getInviteFilters($_GET);

// 获取数据库连接
$pdo = adminPageDatabase();

// 构建查询条件
$where_data = buildInviteWhereClause($filters);

// 获取数据
$stats = getInviteStats($pdo, $where_data);
if ($stats === false) {
    echo '<p role="alert">暂时无法加载邀请码统计，请稍后重试。</p>';
    return;
}
$total = (int)$stats['total'];
$filters['page_num'] = max(1, min($filters['page_num'], (int)ceil($total / $filters['per_page'])));
$offset = ($filters['page_num'] - 1) * $filters['per_page'];
$invites = getInvitesList($pdo, $where_data, $filters['per_page'], $offset);

if ($invites === false) {
    echo '<p role="alert">暂时无法加载邀请码列表，请稍后重试。</p>';
    return;
}
?>

<!-- 页面头部 -->
<div class="page-header">
    <h3><i class="fas fa-ticket-alt"></i> 邀请码管理</h3>
    <div class="page-actions">
        <button onclick="InviteManager.showGenerateModal()" class="btn btn-primary">
            <i class="fas fa-plus"></i> 生成邀请码
        </button>
        <form method="post">
            <?= adminCSRFField() ?>
            <input type="hidden" name="action" value="export_invite_codes">
            <?php foreach (['search_code', 'search_user', 'status', 'date_from', 'date_to'] as $field): ?>
                <input type="hidden" name="<?= $field ?>" value="<?= safeOutput($filters[$field === 'status' ? 'filter_status' : $field]) ?>">
            <?php endforeach; ?>
            <button type="submit" class="btn btn-success">
                <i class="fas fa-download"></i> 导出数据
            </button>
        </form>
    </div>
</div>

<!-- 统计卡片 -->
<?php echo renderInviteStatsCards($stats); ?>

<!-- 搜索筛选 -->
<?php echo renderInviteSearchForm($filters); ?>

<!-- 邀请码列表 -->
<?php echo renderInviteTable($invites, $total, $filters['page_num'], $filters['per_page']); ?>

<!-- 生成邀请码模态框 -->
<?php echo renderGenerateModal(); ?>

<!-- 加载页面专用样式 -->
<link rel="stylesheet" href="<?php echo ADMIN_URL; ?>assets/css/pages/invites.css">

<!-- 加载页面专用脚本 -->
<script src="<?php echo ADMIN_URL; ?>assets/js/pages/invites.js?v=4"></script>
