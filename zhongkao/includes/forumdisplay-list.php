<?php
defined('MVP_INIT') || exit;
$showViews = $listType === 'home' || ($forumViewer['role'] ?? null) === 'admin';
$listPage = $listType === 'category' ? $page : 1;
$listTitle = ['home' => '论坛主题', 'category' => '版块主题', 'search' => '搜索结果'][$listType];
?>
<table id="threadlist" class="tl board-topics" aria-label="<?= safeOutput($listTitle) ?>">
    <thead>
        <tr>
            <th scope="col">主题</th>
            <th scope="col" class="by">作者</th>
            <th scope="col" class="num">回复<?= $showViews ? ' / 浏览' : '' ?></th>
            <th scope="col" class="by"><?= $listType === 'home' ? '最新动态' : '发布时间' ?></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($topics as $topic): ?>
            <tr class="thread-card">
                <th scope="row">
                    <?php if ($topic['is_sticky']): ?><span class="topic-pin">置顶</span><?php endif; ?>
                    <?php if ($topic['is_essence']): ?><span class="topic-pick">精华</span><?php endif; ?>
                    <?php if ($listType === 'home' && !empty($topic['category_name'])): ?>
                        <span class="topic-category">[<?= safeOutput($topic['category_name']) ?>]</span>
                    <?php endif; ?>
                    <a href="<?= safeOutput(threadUrl($topic['id'], 1, $listPage)) ?>"><?= safeOutput($topic['title']) ?></a>
                    <?php if ($listType !== 'search' && !empty($topic['content'])): ?>
                        <p class="thread-preview"><?= safeOutput(forumTopicPreview($topic['content'])) ?></p>
                    <?php endif; ?>
                </th>
                <td class="by">
                    <span class="topic-author">
                        <img src="<?= safeOutput($topic['avatar_url'] ?: SUBDIR . '/assets/img/default_avatar.svg') ?>" alt="" width="24" height="24">
                        <?= safeOutput(forumAuthorName($topic['username'])) ?>
                    </span>
                </td>
                <td class="num">
                    <strong><?= number_format($topic['reply_count']) ?></strong> 回复
                    <?php if ($showViews): ?>/ <?= number_format($topic['view_count']) ?> 浏览<?php endif; ?>
                </td>
                <td class="by"><?= isset($topic['last_reply_at']) ? '回复于 ' : '发布于 ' ?><?= formatTime($topic['last_reply_at'] ?? $topic['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
