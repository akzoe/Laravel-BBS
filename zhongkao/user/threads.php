<?php
/**
 * 我的帖子页
 */

if (!defined('MVP_INIT')) exit;

?>

<div class="content-card tl">
    <div class="card-header">
        <span>共 <?php echo $data['total']; ?> 个帖子</span>
    </div>
    <div class="card-body">
        <?php if (empty($data['items'])): ?>
            <div class="history-empty">
                <p>还没有帖子。点击“发新帖”开始写作。</p>
            </div>
        <?php else: ?>
            <div class="history-table" role="region" tabindex="0" aria-label="我的帖子记录">
            <table class="user-table">
                <thead>
                    <tr>
                        <th scope="col">标题</th>
                        <?php if ($current_user['role'] === 'admin'): ?>
                        <th scope="col">浏览数</th>
                        <?php endif; ?>
                        <th scope="col">回复数</th>
                        <th scope="col">提交时间</th>
                        <th scope="col">状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($data['items'] as $thread): ?>
                    <tr>
                        <td>
                            <?php if ($thread['status'] === 'hidden'): ?>
                                <?= safeOutput($thread['title']) ?>
                            <?php else: ?>
                                <a href="<?= safeOutput(userHistoryUrl($thread['id'])) ?>"><?= safeOutput($thread['title']) ?></a>
                            <?php endif; ?>
                            <?php if ($thread['status'] === 'rejected'): ?>
                                <p>拒稿原因　<?= safeOutput(trim($thread['reason'] ?? '') ?: '未提供原因。如有疑问，请通过“帮助与售后”申请复核。') ?></p>
                                <a href="<?= safeOutput(SUBDIR) ?>/post.html?resubmit=<?= (int)$thread['id'] ?>">修改并重投</a>
                            <?php endif; ?>
                            <?php if ($thread['is_sticky']): ?>
                                <span class="status-badge status-reviewing">置顶</span>
                            <?php endif; ?>
                            <?php if ($thread['is_essence']): ?>
                                <span class="status-badge status-normal">精华</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($current_user['role'] === 'admin'): ?>
                        <td data-label="浏览"><?php echo safeOutput($thread['view_count']); ?></td>
                        <?php endif; ?>
                        <td data-label="回复"><?php echo safeOutput($thread['reply_count']); ?></td>
                        <td><?php echo formatTime($thread['created_at']); ?></td>
                        <td>
                            <?php if ($thread['status'] === 'normal'): ?>
                                <span class="status-badge status-normal">已公开</span>
                            <?php elseif ($thread['status'] === 'reviewing'): ?>
                                <span class="status-badge status-reviewing">待审核</span>
                            <?php elseif ($thread['status'] === 'rejected'): ?>
                                <span class="status-badge status-hidden">未通过审核</span>
                            <?php elseif ($thread['status'] === 'hidden'): ?>
                                <span class="status-badge status-hidden">已隐藏</span>
                            <?php else: ?>
                                <span class="status-badge"><?php echo safeOutput($thread['status']); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </div>
</div>

