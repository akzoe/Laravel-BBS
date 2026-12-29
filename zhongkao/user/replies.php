<?php
/**
 * 我的回复页
 */

if (!defined('MVP_INIT')) exit;

?>

<div class="content-card tl">
    <div class="card-header">
        <span>共 <?php echo $data['total']; ?> 条回复</span>
    </div>
    <div class="card-body">
        <?php if (empty($data['items'])): ?>
            <div class="history-empty">
                <p>还没有回复。可以先找一个感兴趣的话题。</p>
                <a href="<?php echo SUBDIR . '/'; ?>" class="btn btn-primary">浏览帖子</a>
            </div>
        <?php else: ?>
            <div class="history-table" role="region" tabindex="0" aria-label="我的回复记录">
            <table class="user-table">
                <thead>
                    <tr>
                        <th scope="col">回复内容</th>
                        <th scope="col">所属帖子</th>
                        <th scope="col">回复时间</th>
                        <th scope="col">状态</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($data['items'] as $reply): ?>
                    <tr>
                        <td>
                            <?php 
                            $reply_text = !empty($reply['content']) 
                                ? $reply['content'] 
                                : '';
                            echo safeOutput(mb_substr($reply_text, 0, 100, 'UTF-8')); 
                            if (mb_strlen($reply_text, 'UTF-8') > 100) echo '...'; 
                            ?>
                        </td>
                        <td class="reply-source" data-label="所属帖子">
                            <?php if ($reply['thread_title'] !== null): ?>
                                <a href="<?= safeOutput(userHistoryUrl($reply['thread_id'], $reply['status'] === 'normal' ? $reply['id'] : 0)) ?>">
                                    <?= safeOutput($reply['thread_title']) ?>
                                </a>
                            <?php else: ?>
                                原帖暂不可见
                            <?php endif; ?>
                        </td>
                        <td><?php echo formatTime($reply['created_at']); ?></td>
                        <td>
                            <?php if ($reply['status'] === 'reviewing'): ?>
                                <span class="status-badge status-reviewing">待审核</span>
                            <?php elseif ($reply['status'] === 'normal'): ?>
                                <span class="status-badge status-normal">已公开</span>
                            <?php elseif ($reply['status'] === 'rejected'): ?>
                                <span class="status-badge status-hidden">未通过审核</span>
                            <?php elseif ($reply['status'] === 'hidden'): ?>
                                <span class="status-badge status-hidden">已隐藏</span>
                            <?php else: ?>
                                <span class="status-badge"><?php echo safeOutput($reply['status']); ?></span>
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

