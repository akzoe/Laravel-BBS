<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/post-controller.php';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?= $postTitle ?> - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    
    <!-- Bootstrap 4.6.1 CSS -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/bootstrap-4.6.1/bootstrap.min.css')) ?>">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/font-awesome/6.0.0/css/all.min.css')) ?>">
    
    
    <!-- Toast UI Editor CSS -->
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/toastui-editor.min.css'); ?>">
    
    <!-- Toast UI Editor JS -->
    <script src="<?php echo getSubdirPath('/assets/js/toastui-editor-all.min.js'); ?>"></script>
    
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/green.css'); ?>">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/user/common/styles.css?v=2">
</head>
<body>
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        ['name' => '创作中心', 'href' => memberUrl('threads')],
        ['name' => $postTitle]
    ];
    require_once 'includes/forum-header.php';
    ?>

    <div id="ct" class="ct2_a container user-layout">
        <?php
        $page = 'post';
        require __DIR__ . '/user/common/sidebar.php';
        ?>
        <main class="mn member-post">
            <header class="member-heading">
                <h1 id="post-title"><?= $postTitle ?></h1>
                <a href="<?= safeOutput(memberUrl('threads')) ?>">我的帖子与审核结果</a>
            </header>
            <div class="member-post-body">
                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert">
                        <?php echo safeOutput($error); ?>
                        <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                            <span>&times;</span>
                        </button>
                    </div>
                <?php endif; ?>
                
                <?php if ($resubmitId): ?>
                    <div class="alert alert-warning">
                        <strong>拒稿原因</strong> <?= safeOutput(trim($draft['reason'] ?? '') ?: '未提供原因。如有疑问，请通过“帮助与售后”申请复核。') ?>
                        <p class="mb-0">重新提交后，帖子通过审核才会公开。</p>
                    </div>
                <?php endif; ?>

                <form id="thread-post-form" aria-labelledby="post-title" method="POST" action="<?= SUBDIR ?>/post.html<?= $resubmitId ? '?resubmit=' . $resubmitId : '' ?>">
                    <?php if ($resubmitId): ?>
                        <input type="hidden" name="resubmit_id" value="<?= $resubmitId ?>">
                        <input type="hidden" name="review_id" value="<?= (int)$postFields['review_id'] ?>">
                    <?php endif; ?>
                    <?php echo getCSRFTokenField(); ?>
                    
                    <div class="pbt">
                        <div class="form-group">
                            <label for="category_id">所属版块 <span class="text-danger">*</span></label>
                            <select class="custom-select" id="category_id" name="category_id" required>
                                <?php if (empty($categories)): ?>
                                    <option value="" disabled selected>暂无可用版块，请稍后再试</option>
                                <?php else: ?>
                                    <?php if ($resubmitId && !in_array($postFields['category_id'], array_column($categories, 'id'))): ?>
                                        <option value="" disabled selected>原版块已停用，请重新选择</option>
                                    <?php endif; ?>
                                    <?php if (!$resubmitId && empty($postFields['category_id'])): ?>
                                        <option value="" disabled selected>请选择版块</option>
                                    <?php endif; ?>
                                    <?php foreach (boardGroups(trim(SUBDIR, '/'), $categories) as $group): ?>
                                        <?php if ($group['name'] !== ''): ?><optgroup label="<?= safeOutput($group['name']) ?>"><?php endif; ?>
                                        <?php foreach ($group['children'] as $category): ?>
                                            <option value="<?= (int)$category['id'] ?>" <?= ($postFields['category_id'] ?? null) == $category['id'] ? 'selected' : '' ?>>
                                                <?= safeOutput($category['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <?php if ($group['name'] !== ''): ?></optgroup><?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <p id="title-error" role="alert" class="alert alert-danger" hidden>请输入帖子标题</p>
                            <label for="title">帖子标题 <span class="text-danger">*</span></label>
                            <input type="text"
                                   class="form-control"
                                   aria-describedby="titleCounter"
                                   id="title"
                                   name="title"
                                   placeholder="用一句话概括你的问题或经验"
                                   required
                                   maxlength="<?php echo THREAD_TITLE_MAX_LENGTH; ?>"
                                   value="<?php echo safeOutput($postFields['title'] ?? ''); ?>">
                            <small id="titleCounter" class="form-text char-counter">0/<?= THREAD_TITLE_MAX_LENGTH ?></small>
                        </div>
                    </div>

                    <section class="editor-field">
                        <h2>
                            <i class="fas fa-file-alt mr-2"></i>公开正文 <span class="text-danger">*</span>
                        </h2>

                        <div class="form-group mb-0">
                            <!-- Toast UI Editor -->
                            <p id="content-error" role="alert" class="alert alert-danger" hidden>公开正文至少需要 10 个字符。</p>
                            <div id="content-editor"></div>
                            <textarea class="form-control" id="content" name="content" rows="10" aria-label="公开正文（至少 10 个字符）"><?= safeOutput($postFields['content'] ?? '') ?></textarea>
                            <small class="form-text text-muted mt-2">
                                <i class="fas fa-info-circle mr-1"></i>
                                至少 10 个字符。支持 Markdown，例如用 **文字** 加粗。
                            </small>
                        </div>
                    </section>

                    <section class="editor-field">
                        <h2>
                            <i class="fas fa-lock text-muted mr-2"></i>回复后可见
                            <span class="badge badge-light ml-2">可选</span>
                        </h2>

                        <div class="form-group mb-0">
                            <label for="hidden_content" class="small">补充内容</label>
                            <!-- Toast UI Editor -->
                            <div id="hidden-content-editor"></div>
                            <textarea class="form-control" id="hidden_content" name="hidden_content" rows="5" aria-label="隐藏内容"><?= safeOutput($postFields['hidden_content'] ?? '') ?></textarea>
                            <small class="form-text text-muted">
                                <i class="fas fa-info-circle mr-1"></i>
                                其他读者登录后，须在本帖下有公开可见的回复才能查看。请勿填写密码或个人信息。
                            </small>
                        </div>
                    </section>

                    <?php if (!$resubmitId && !in_array($current_user['role'], ['admin', 'moderator'], true)): ?>
                        <p>帖子通过审核后才会公开。可在“我的帖子”查看进度。</p>
                    <?php endif; ?>
                    <div class="forum-actions">
                        <a href="<?= safeOutput($resubmitId ? memberUrl('threads') : forumHomeUrl()) ?>" class="forum-button">
                            <i class="fas fa-times mr-2"></i>取消
                        </a>
                        <button type="submit" name="submit_thread" class="forum-button primary">
                            <i class="fas fa-paper-plane mr-2"></i><?= $resubmitId ? '修改并重投' : '提交帖子' ?>
                        </button>
                    </div>
                </form>
            </div>
        </main>
    </div>
    
    <script>
        let contentEditor, hiddenContentEditor;
        
        const editorConfig = {
            height: '400px',
            initialEditType: 'wysiwyg',
            previewStyle: 'vertical',
            language: 'zh-CN',
            useCommandShortcut: true,
            usageStatistics: false,
            autofocus: false,
            hideModeSwitch: false,
            toolbarItems: [
                ['heading', 'bold', 'italic', 'strike'],
                ['hr', 'quote'],
                ['ul', 'ol', 'task', 'indent', 'outdent'],
                ['table', 'image', 'link'],
                ['code', 'codeblock'],
                ['scrollSync']
            ]
        };
        
        const hiddenEditorConfig = {
            height: '200px',
            initialEditType: 'wysiwyg',
            previewStyle: 'vertical',
            language: 'zh-CN',
            useCommandShortcut: true,
            usageStatistics: false,
            autofocus: false,
            hideModeSwitch: false,
            toolbarItems: [
                ['bold', 'italic'],
                ['ul', 'ol'],
                ['link', 'code']
            ]
        };
        
        function initToastUIEditor() {
            const initialContent = document.getElementById('content').value;
            const initialHiddenContent = document.getElementById('hidden_content').value;
            
            contentEditor = new toastui.Editor({
                el: document.querySelector('#content-editor'),
                initialValue: initialContent,
                placeholder: '说明你想解决的问题、试过的方法和实际结果。',
                ...editorConfig
            });
            
            hiddenContentEditor = new toastui.Editor({
                el: document.querySelector('#hidden-content-editor'),
                initialValue: initialHiddenContent,
                placeholder: '例如练习答案或补充步骤。没有补充内容可留空。',
                ...hiddenEditorConfig
            });
            
            contentEditor.on('change', function() {
                document.getElementById('content-error').hidden = true;
                document.getElementById('content').value = contentEditor.getMarkdown();
            });
            
            hiddenContentEditor.on('change', function() {
                document.getElementById('hidden_content').value = hiddenContentEditor.getMarkdown();
            });
        }
        
        function updateCharCounter(input, counter, maxLength) {
            const current = input.value.length;
            const counterElement = document.getElementById(counter);
            if (counterElement) {
                counterElement.textContent = `${current}/${maxLength}`;
                counterElement.className = 'form-text char-counter';
                
                if (current > maxLength * 0.9) {
                    counterElement.classList.add('warning');
                }
                if (current >= maxLength) {
                    counterElement.classList.add('error');
                }
            }
        }
        
        document.addEventListener('DOMContentLoaded', function() {
            const titleInput = document.getElementById('title');
            
            if (!window.toastui?.Editor) return;
            initToastUIEditor();
            for (const field of ['content', 'hidden_content']) {
                const input = document.getElementById(field);
                input.hidden = true;
                const editor = document.getElementById(field.replace('_', '-') + '-editor');
                editor.querySelectorAll('[contenteditable="true"]').forEach(el => {
                    el.setAttribute('aria-label', input.getAttribute('aria-label'));
                });
            }
            
            if (titleInput) {
                titleInput.addEventListener('input', function() {
                    document.getElementById('title-error').hidden = true;
                    updateCharCounter(this, 'titleCounter', <?php echo THREAD_TITLE_MAX_LENGTH; ?>);
                });
                updateCharCounter(titleInput, 'titleCounter', <?php echo THREAD_TITLE_MAX_LENGTH; ?>);
            }
            
            const postForm = document.getElementById('thread-post-form');
            if (postForm) {
                postForm.addEventListener('submit', function(e) {
                    const title = titleInput ? titleInput.value.trim() : '';
                    const content = contentEditor ? contentEditor.getMarkdown().trim() : '';
                    
                    if (!title) {
                        e.preventDefault();
                        const error = document.getElementById('title-error');
                        error.hidden = false;
                        if (titleInput) titleInput.focus();
                        error.scrollIntoView({ block: 'nearest' });
                        return false;
                    }
                    
                    if (!content || content.length < 10) {
                        e.preventDefault();
                        const error = document.getElementById('content-error');
                        error.hidden = false;
                        if (contentEditor) contentEditor.focus();
                        error.scrollIntoView({ block: 'nearest' });
                        return false;
                    }
                    
                    document.getElementById('content').value = contentEditor.getMarkdown();
                    document.getElementById('hidden_content').value = hiddenContentEditor.getMarkdown();
                });
            }
        });
    </script>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
