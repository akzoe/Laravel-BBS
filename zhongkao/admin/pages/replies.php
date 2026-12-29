<?php
/**
 * 回复管理页面
 */
if (!defined('ADMIN_INIT')) die('Access denied');

require_once __DIR__ . '/../includes/replies-data.php';
?>

<div class="page-header">
    <h3><i class="fas fa-comment-dots"></i> 回复管理</h3>
    <div style="margin-top:10px; display:flex; gap:10px;">
        <a href="?page=replies" class="btn btn-sm <?php echo $filter_status === '' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-list"></i> 全部
        </a>
        <a href="?page=replies&status=normal" class="btn btn-sm <?php echo $filter_status === 'normal' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-check-circle"></i> 正常
        </a>
        <a href="?page=replies&status=reviewing" class="btn btn-sm <?php echo $filter_status === 'reviewing' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-clock"></i> 待审核
        </a>
        <a href="?page=replies&status=deleted" class="btn btn-sm <?php echo $filter_status === 'deleted' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-trash-alt"></i> 回收站
        </a>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <?php echo renderSearchForm([
            'search' => [
                'type' => 'text',
                'label' => '搜索',
                'placeholder' => '内容/作者/帖子标题/ID'
            ],
            'status' => [
                'type' => 'select',
                'label' => '状态',
                'options' => [
                    'normal' => '正常',
                    'reviewing' => '审核中',
                    'rejected' => '已拒绝',
                    'deleted' => '已删除'
                ]
            ]
        ]); ?>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3 class="card-title">回复列表（共 <?php echo number_format($total); ?> 个）</h3>
        <?php if ($filter_status === 'deleted'): ?>
        <button onclick="emptyTrashReplies()" class="btn btn-danger btn-sm"><i class="fas fa-trash-alt"></i> 清空回收站</button>
        <?php else: ?>
        <button onclick="batchApproveReplies()" class="btn btn-success btn-sm"><i class="fas fa-check"></i> 批量审核</button>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form id="batchForm" method="POST">
            <?php echo adminCSRFField(); ?>
            <?php echo renderDataTable([
                ['key' => 'id', 'label' => 'ID', 'width' => '60'],
                ['key' => 'content', 'label' => '内容', 'render' => fn($v) => mb_substr(strip_tags($v), 0, $reply_preview_length) . '...'],
                ['key' => 'username', 'label' => '作者'],
                ['key' => 'thread_title', 'label' => '所属帖子', 'render' => function($v, $r) { return '<a href="' . rtrim(SITE_URL, '/') . '/thread.php?id=' . $r['thread_id'] . '" target="_blank">' . safeOutput($v) . '</a>'; }],
                ['key' => 'status', 'label' => '状态', 'render' => function($v) { return renderStatusBadge($v); }],
                ['key' => 'created_at', 'label' => '时间', 'render' => function($v) { return date('Y-m-d H:i', strtotime($v)); }]
            ], $replies, [
                'checkbox' => true,
                'actions' => function($row) {
                    $buttons = [];
                    if ($row['status'] === 'reviewing') {
                        $buttons[] = ['text' => '通过', 'class' => 'btn-success', 'onclick' => "singleAction('approve_reply', {$row['id']})"];
                        $buttons[] = ['text' => '拒绝', 'class' => 'btn-warning', 'onclick' => "singleAction('reject_reply', {$row['id']})"];
                    }
                    if ($row['status'] !== 'deleted') {
                        $buttons[] = ['text' => '删除', 'class' => 'btn-danger', 'onclick' => "singleAction('delete_reply', {$row['id']}, '确定删除？')"];
                    }
                    return renderActionButtons($buttons);
                }
            ]); ?>
        </form>
    </div>
    <div class="card-footer">
        <?php echo renderAdminPagination($total, $page_num, $per_page); ?>
    </div>
</div>

<script>
function batchApproveReplies() {
    if (!confirmBatchAction('batch_approve_replies', '只会通过仍待审核的回复，确定继续吗？')) return;
    const input = document.createElement('input');
    input.type = 'hidden'; input.name = 'action'; input.value = 'batch_approve_replies';
    document.getElementById('batchForm').appendChild(input);
    document.getElementById('batchForm').submit();
}

function emptyTrashReplies() {
    if (!confirm('⚠️ 警告：即将永久删除回收站中的所有回复！\n\n此操作不可恢复，确定继续吗？')) {
        return;
    }
    
    // 二次确认
    if (!confirm('⚠️ 最后确认：真的要永久删除回收站中的所有回复吗？\n\n删除后无法恢复！')) {
        return;
    }
    
    const form = document.getElementById('batchForm');
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'action';
    input.value = 'empty_trash_replies';
    form.appendChild(input);
    form.submit();
}
</script>
