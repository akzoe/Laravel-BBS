<?php defined('MVP_INIT') || exit; ?>
<div class="pls post-author">
    <strong><?= safeOutput(forumAuthorName($postAuthor['username'])) ?></strong>
    <img src="<?= safeOutput($postAuthor['avatar_url'] ?: SUBDIR . '/assets/img/default_avatar.svg') ?>" alt="" width="64" height="64">
    <?php if ($postAuthor['user_id'] == $thread['user_id']): ?><span>楼主</span><?php endif; ?>
</div>
