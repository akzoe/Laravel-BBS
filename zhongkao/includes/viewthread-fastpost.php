<?php defined('MVP_INIT') || exit; ?>
<?php if ($is_logged_in && $thread['status'] !== 'normal'): ?>
    <p class="board-empty">帖子公开后才能回复。</p>
<?php elseif ($is_logged_in && $thread['is_locked']): ?>
    <p class="alert alert-warning">此帖已被锁定，暂时无法回复</p>
<?php else: ?>
    <section id="f_pst" class="pl bm post-panel" aria-label="发表回复">
        <?php if ($is_logged_in): ?>
            <div id="reply-form" class="post-floor">
                <?php
                $postAuthor = [
                    'user_id' => $current_user['id'],
                    'username' => $current_user['username'],
                    'avatar_url' => $current_user['avatar_url'],
                ];
                require __DIR__ . '/viewthread-author.php';
                ?>
                <form id="fastpostform" class="plc" method="post" action="<?= safeOutput($threadUrl) ?>">
                    <?= getCSRFTokenField() ?>
                    <label for="fastposteditor">回复内容</label>
                    <textarea id="fastposteditor" name="content" rows="5" placeholder="针对本帖分享你的想法或提问。" required><?= safeOutput($replyDraft ?? '') ?></textarea>
                    <button type="submit" name="reply" class="forum-button primary">发表回复</button>
                </form>
            </div>
        <?php else: ?>
            <p class="board-empty">
                <?= $thread['is_locked'] ? '此帖已被锁定，暂时无法回复。' : '登录后即可参与讨论。' ?>
                <a href="<?= safeOutput($threadLoginUrl) ?>">登录</a>
                <a href="<?= $forumBase ?>/register.html?callback=<?= $forumCallback ?>">注册</a>
            </p>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($is_logged_in && ($thread['status'] !== 'normal' || $thread['is_locked']) && ($replyDraft ?? '') !== ''): ?>
    <label for="failed-reply">回复未发送，请复制并保存草稿。</label>
    <textarea id="failed-reply" rows="5" readonly><?= safeOutput($replyDraft) ?></textarea>
<?php endif; ?>
