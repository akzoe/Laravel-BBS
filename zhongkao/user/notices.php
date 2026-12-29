<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}
?>
<div class="content-card">
    <div class="card-header">审核结果与新回复</div>
    <div class="card-body">
        <?php if (!$data['items']): ?>
            <p>暂无审核结果或新回复。</p>
        <?php endif; ?>
        <?php foreach ($data['items'] as $event): ?>
            <?php
            $rejected = $event['action'] === 'rejected';
            $label = $event['kind'] === 'reply' ? '回复' : '帖子';
            $messageText = $event['kind'] === 'activity' ? '有新回复' : $label . ($rejected ? '未通过审核' : '已通过审核');
            $url = userHistoryUrl($event['thread_id'], $event['reply_id']);
            if ($rejected) {
                $url = $event['kind'] === 'thread' ? SUBDIR . '/post.html?resubmit=' . $event['thread_id'] : memberUrl('replies');
            }
            ?>
            <article class="notice">
                <time><?= safeOutput($event['created_at']) ?></time>
                <strong><?= $messageText ?></strong>
                <a href="<?= safeOutput($url) ?>"><?= safeOutput($event['title']) ?></a>
                <?php if ($rejected): ?>
                    <p>原因　<?= safeOutput(trim($event['reason'] ?? '') ?: '未提供原因。如有疑问，请通过“帮助与售后”申请复核。') ?></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</div>
