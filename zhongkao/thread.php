<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/thread-controller.php';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?php echo safeOutput($thread['title']); ?> - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    <?php if ($thread['status'] === 'normal'): ?>
    <link rel="canonical" href="<?= safeOutput(forumCanonicalUrl(threadUrl($thread_id, $page))) ?>">
    <?php endif; ?>
    <meta name="description" content="<?php echo safeOutput(mb_substr(strip_tags($thread['content'] ?? ''), 0, 150, 'UTF-8')); ?>...">
    
    <!-- Bootstrap 4.6.1 CSS -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/bootstrap-4.6.1/bootstrap.min.css')) ?>">
    
<?php if ($is_logged_in): ?>
    <!-- Font Awesome -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/font-awesome/6.0.0/css/all.min.css')) ?>">
<?php endif; ?>
    
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/green.css'); ?>">
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/forum.css')) ?>">
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/forum-views.css')) ?>">
</head>
<body class="forum-thread">
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/']
    ];
    if ($thread && $thread['category_id']) {
        $forumComposeUrl = SUBDIR . '/post.html?category_id=' . (int)$thread['category_id'];
        $parent = boardParent(trim(SUBDIR, '/'), $thread['category_slug'] ?? '');
        if ($parent) $breadcrumbs[] = $parent;
        $breadcrumbs[] = ['name' => $thread['category_name'], 'href' => forumUrl($thread['category_id'], $previousPage)];
    }
    $breadcrumbs[] = ['name' => $thread['title']];
    
    require_once 'includes/forum-header.php';
    ?>

    <main class="container forum-view">
                <!-- Alert Messages -->
                <?php if ($reply_success): ?>
                    <div class="alert alert-success alert-dismissible" role="alert">
                        <?php echo safeOutput($reply_success); ?>
                        <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                <?php endif; ?>

                <?php if ($reply_error): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert">
                        <?php echo safeOutput($reply_error); ?>
                        <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                <?php endif; ?>

                <article id="postlist" class="pl post-panel">
                    <div class="post-heading">
                        <h1 class="card-title thread-detail-title"><?php echo safeOutput($thread['title']); ?></h1>
                        <?php if (!$thread['is_locked'] && $thread['status'] === 'normal'): ?>
                            <a href="<?= $is_logged_in ? '#reply-form' : $threadLoginUrl ?>"><?= $is_logged_in ? '发表回复' : '登录后回复' ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="post-floor">
                        <?php
                        $postAuthor = $thread;
                        require __DIR__ . '/includes/viewthread-author.php';
                        ?>
                        <div class="plc post-body">
                        <div class="pi post-meta">
                            <span>发表于 <?= formatTime($thread['created_at']) ?></span>
                            <span>
                                <?php if ($is_admin): ?>浏览 <?= (int)$thread['view_count'] ?> · <?php endif; ?>
                                回复 <?= (int)$thread['reply_count'] ?>
                            </span>
                        </div>
                        <?php if ($thread['status'] === 'reviewing'): ?>
                            <span class="badge badge-warning mb-3">
                                <i class="fas fa-clock mr-1"></i>待审核，通过后才会公开
                            </span>
                        <?php elseif ($thread['status'] === 'rejected'): ?>
                            <span class="badge badge-danger mb-3">未通过审核</span>
                            <?php if ($is_author): ?>
                                <a href="<?= getSubdirPath('/post.html?resubmit=' . $thread_id) ?>">查看原因并修改重投</a>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($is_author): ?>
                            <a class="d-inline-block mb-3" href="<?= safeOutput(memberUrl('threads')) ?>">我的帖子</a>
                        <?php endif; ?>
                        
                        <?php if ($can_edit): ?>
                            <div class="forum-actions">
                                <button onclick="editThread(<?php echo $thread_id; ?>)" class="forum-button">
                                    <i class="fas fa-edit mr-1"></i><?php echo $is_admin ? '编辑帖子' : '编辑并重新送审'; ?>
                                </button>
                                <?php if ($is_admin): ?>
                                    <form method="POST" action="<?= $threadUrl ?>" class="d-inline">
                                        <?php echo getCSRFTokenField(); ?>
                                        <input type="hidden" name="admin_action" value="delete_thread">
                                        <button type="button" onclick="confirmDelete(this.form, '确定删除此帖子吗？')" class="forum-button danger">
                                            <i class="fas fa-trash mr-1"></i>删除帖子
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <div class="post-text py-3">
                            <?php echo forumThreadLinks(renderMarkdown($thread['content'] ?? '')); ?>
                        </div>
                        
                        <!-- Hidden Content: Bootstrap Alert -->
                        <?php if (($thread['hidden_content'] ?? '') !== ''): ?>
                            <?php if ($is_logged_in && $has_replied): ?>
                                <div class="alert alert-info" role="alert">
                                    <h6 class="alert-heading">
                                        <i class="fas fa-unlock mr-2"></i>隐藏内容（已解锁）
                                    </h6>
                                    <hr>
                                    <div class="post-text"><?php echo forumThreadLinks(renderMarkdown($thread['hidden_content'] ?? '')); ?></div>
                                </div>
                            <?php elseif ($thread['is_locked'] || $thread['status'] !== 'normal'): ?>
                                <p class="alert alert-warning">此帖暂时无法回复，隐藏内容未解锁。</p>
                            <?php elseif ($is_logged_in): ?>
                                <div class="alert alert-warning" role="alert">
                                    <img src="<?php echo getSubdirPath('/assets/img/locked.gif'); ?>" alt="锁定" width="16" height="16" class="mr-2 align-middle">
                                    在本帖下<a href="#reply-form" class="font-weight-bold text-underline">发表回复</a>。回复公开可见时，即可查看隐藏内容。
                                </div>
                            <?php else: ?>
                                <div class="alert alert-warning" role="alert">
                                    <img src="<?php echo getSubdirPath('/assets/img/locked.gif'); ?>" alt="锁定" width="16" height="16" class="mr-2 align-middle">
                                    请先<a href="<?php echo $threadLoginUrl; ?>" class="font-weight-bold text-underline">登录</a>。在本帖下有公开可见的回复后，即可查看隐藏内容。
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                        </div>
                    </div>
                </article>

                <!-- Replies List -->
                <?php if (!empty($reply_data['failed'])): ?>
                    <p class="alert alert-warning" role="alert">暂时无法加载回复。<a href="<?= safeOutput($threadUrl) ?>">重试</a></p>
                <?php elseif (!empty($replies)): ?>
                    <section class="post-panel" aria-labelledby="replies-title">
                        <div class="board-bar">
                            <h2 id="replies-title">全部回复 (<?= (int)$reply_data['total'] ?>)</h2>
                            <a href="#forum-top">返回顶部</a>
                        </div>
                            <?php foreach ($replies as $index => $reply): ?>
                                <article id="reply-<?= (int)$reply['id'] ?>" class="post-floor">
                                    <?php
                                    $postAuthor = $reply;
                                    require __DIR__ . '/includes/viewthread-author.php';
                                    ?>
                                    <div class="plc post-body">
                                        <div class="pi post-meta">
                                            <span>发表于 <?= formatTime($reply['created_at']) ?></span>
                                            <a href="#reply-<?= (int)$reply['id'] ?>"><?= ($page - 1) * REPLIES_PER_PAGE + $index + 2 ?>楼</a>
                                        </div>
                                        
                                        <div class="post-text">
                                            <?php echo nl2br(safeOutput($reply['content'] ?? '')); ?>
                                        </div>
                                        
                                        <?php if ($reply['status'] === 'reviewing' && $is_logged_in && $reply['user_id'] == $current_user['id']): ?>
                                            <div class="alert alert-warning">
                                                <small>
                                                    <i class="fas fa-clock mr-1"></i>待审核，暂未公开
                                                </small>
                                            </div>
                                        <?php endif; ?>
                                        
                                        <!-- Admin Actions -->
                                        <?php if ($is_admin): ?>
                                            <div class="forum-actions">
                                                <button onclick="editReply(<?php echo $reply['id']; ?>)" class="forum-button">
                                                    <i class="fas fa-edit mr-1"></i>编辑
                                                </button>
                                                <form method="POST" action="<?= safeOutput($threadUrl) ?>" class="d-inline">
                                                    <?php echo getCSRFTokenField(); ?>
                                                    <input type="hidden" name="admin_action" value="delete_reply">
                                                    <input type="hidden" name="reply_id" value="<?php echo $reply['id']; ?>">
                                                    <button type="button" onclick="confirmDelete(this.form, '确定删除此回复吗？')" class="forum-button danger">
                                                        <i class="fas fa-trash mr-1"></i>删除
                                                    </button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                    </section>
                <?php endif; ?>
                <?php
                $currentPage = $page;
                $pageCount = $total_pages;
                $pageLink = static fn (int $number): string => threadUrl($thread_id, $number, $previousPage);
                require __DIR__ . '/includes/forum-pages.php';
                ?>

                <?php require __DIR__ . '/includes/viewthread-fastpost.php'; ?>
    </main>

    <?php if ($can_edit): ?>
    <dialog class="forum-dialog" id="editThreadModal" aria-labelledby="editThreadModalLabel">
        <header class="dialog-title">
            <h2 id="editThreadModalLabel">编辑帖子</h2>
            <button type="button" class="forum-close" onclick="this.closest('dialog').close()" aria-label="关闭编辑窗口">×</button>
        </header>
        <div class="dialog-body">
            <?php if (isset($editDraft) && $reply_error): ?>
                <p role="alert" class="alert alert-danger"><?= safeOutput($reply_error) ?></p>
            <?php endif; ?>
            <form method="POST" action="<?= $threadUrl ?>" id="editThreadForm">
                <?php echo getCSRFTokenField(); ?>
                <input type="hidden" name="admin_action" value="edit_thread">
                <div class="form-group">
                    <label for="edit_thread_title">标题</label>
                    <input type="text" name="title" id="edit_thread_title" class="form-control" maxlength="<?= THREAD_TITLE_MAX_LENGTH ?>" required>
                </div>
                <div class="form-group">
                    <label for="edit_thread_content">内容（Markdown 格式<?= $is_admin ? '' : '，至少 10 个字符' ?>）</label>
                    <textarea name="content" id="edit_thread_content" class="form-control" rows="10" <?= $is_admin ? '' : 'minlength="10"' ?> required></textarea>
                </div>
                <div class="form-group">
                    <label for="edit_thread_hidden_content">回复后可见的补充内容（Markdown 格式）</label>
                    <textarea name="hidden_content" id="edit_thread_hidden_content" class="form-control" rows="6"></textarea>
                </div>
            </form>
        </div>
        <footer class="forum-actions">
            <button type="submit" form="editThreadForm" class="forum-button primary"><?= $is_admin ? '保存' : '保存并提交审核' ?></button>
            <button type="button" class="forum-button" onclick="this.closest('dialog').close()">取消</button>
        </footer>
    </dialog>
    <?php endif; ?>
    <?php if ($is_admin): ?>
    <dialog class="forum-dialog" id="editReplyModal" aria-labelledby="editReplyModalLabel">
        <header class="dialog-title">
            <h2 id="editReplyModalLabel">编辑回复</h2>
            <button type="button" class="forum-close" onclick="this.closest('dialog').close()" aria-label="关闭编辑窗口">×</button>
        </header>
        <div class="dialog-body">
            <form method="POST" action="<?= $threadUrl ?>" id="editReplyForm">
                <?php echo getCSRFTokenField(); ?>
                <input type="hidden" name="admin_action" value="edit_reply">
                <input type="hidden" name="reply_id" id="edit_reply_id">
                <div class="form-group">
                    <label for="edit_reply_content">回复内容</label>
                    <textarea name="content" id="edit_reply_content" class="form-control" rows="6" required></textarea>
                </div>
            </form>
        </div>
        <footer class="forum-actions">
            <button type="submit" form="editReplyForm" class="forum-button primary">保存</button>
            <button type="button" class="forum-button" onclick="this.closest('dialog').close()">取消</button>
        </footer>
    </dialog>
    <dialog class="forum-dialog confirm-dialog" id="deleteDialog" aria-labelledby="deleteTitle" aria-describedby="deleteQuestion">
        <header class="dialog-title">
            <h2 id="deleteTitle">确认删除</h2>
            <button type="button" class="forum-close" onclick="this.closest('dialog').close()" aria-label="关闭">×</button>
        </header>
        <p class="alert alert-danger" id="deleteQuestion"></p>
        <footer class="forum-actions">
            <button type="button" class="forum-button" autofocus onclick="this.closest('dialog').close()">取消</button>
            <button type="button" class="forum-button danger" id="deleteConfirm">确认删除</button>
        </footer>
    </dialog>
    <?php endif; ?>

    <script>
        <?php if ($can_edit): ?>
        function openEditor(id) {
            const dialog = document.getElementById(id);
            dialog.showModal();
            dialog.querySelector('.dialog-body').scrollTop = 0;
        }

        function editThread(threadId) {
            document.getElementById('edit_thread_title').value = <?php echo json_encode($thread['title'] ?? '', JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            document.getElementById('edit_thread_content').value = <?php echo json_encode($thread['content'] ?? '', JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            document.getElementById('edit_thread_hidden_content').value = <?php echo json_encode($thread['hidden_content'] ?? '', JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            openEditor('editThreadModal');
        }

        <?php if (isset($editDraft) && $reply_error): ?>
        const draft = <?= json_encode($editDraft, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        for (const [field, value] of Object.entries(draft)) {
            document.getElementById('edit_thread_' + field).value = value;
        }
        openEditor('editThreadModal');
        document.getElementById('editThreadModal').addEventListener('close', event => {
            event.target.querySelector('.alert')?.remove();
        }, { once: true });
        <?php endif; ?>
        
        <?php endif; ?>
        <?php if ($is_admin): ?>
        function confirmDelete(form, question) {
            const dialog = document.getElementById('deleteDialog');
            document.getElementById('deleteQuestion').textContent = question;
            document.getElementById('deleteConfirm').onclick = () => {
                dialog.close();
                form.requestSubmit();
            };
            dialog.showModal();
        }

        function editReply(replyId) {
            const replies = <?php echo json_encode($replies, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            const reply = replies.find(r => r.id == replyId);
            
            if (reply) {
                document.getElementById('edit_reply_id').value = replyId;
                document.getElementById('edit_reply_content').value = reply.content || '';
                openEditor('editReplyModal');
            }
        }
        <?php endif; ?>

    </script>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>


