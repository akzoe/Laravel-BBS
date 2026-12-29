<?php
/**
 * 帖子编辑页面（管理员） - Bootstrap 4.6.1 100%原生版
 * 完全基于Bootstrap官方checkout示例重构
 * @version 4.0.0 - 100% Bootstrap Native
 */

define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/post-edit-controller.php';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>编辑帖子 - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    
    <!-- Bootstrap 4.6.1 CSS -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/css/bootstrap-4.6.1/bootstrap.min.css')) ?>">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="<?= safeOutput(getSubdirPath('/assets/font-awesome/6.0.0/css/all.min.css')) ?>">
    
    
    <!-- Toast UI Editor CSS -->
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/toastui-editor.min.css'); ?>">
    
    <!-- Toast UI Editor JS -->
    <script src="<?php echo getSubdirPath('/assets/js/toastui-editor-all.min.js'); ?>"></script>
    
    <!-- Green Theme CSS -->
    <link rel="stylesheet" href="<?php echo getSubdirPath('/assets/css/green.css'); ?>">
</head>
<body>
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        ['name' => '管理后台', 'url' => '/admin.php'],
        ['name' => '编辑帖子']
    ];
    require_once 'includes/header.php';
    ?>

    <div class="container py-5">
        <?php if ($thread): ?>
            <div class="text-center mb-4">
                <i class="fas fa-edit fa-3x text-warning mb-3"></i>
                <h2>编辑帖子</h2>
                <p class="lead">修改帖子内容和设置（管理员模式）</p>
                </div>

            <div class="row">
                <div class="col-md-10 mx-auto">
                    <?php if ($error): ?>
                        <div class="alert alert-danger alert-dismissible fade show">
                            <i class="fas fa-exclamation-circle mr-2"></i><?php echo safeOutput($error); ?>
                            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($success): ?>
                        <div class="alert alert-success">
                            <i class="fas fa-check-circle mr-2"></i><?php echo safeOutput($success); ?>
                        </div>
                    <?php endif; ?>
                    
                    <form method="POST">
                        <?php echo getCSRFTokenField(); ?>
                        <div class="card bg-warning text-white mb-3">
                            <div class="card-body">
                                <h4 class="mb-3"><i class="fas fa-info-circle mr-2"></i>基本信息</h4>
                                
                                <div class="form-group">
                                    <label for="title" class="text-white">帖子标题 <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="title" name="title" required maxlength="<?php echo THREAD_TITLE_MAX_LENGTH; ?>" value="<?php echo safeOutput($thread['title']); ?>">
                                </div>

                                <div class="form-group mb-0">
                                    <label for="category_id" class="text-white">所属栏目 <span class="text-danger">*</span></label>
                                    <select class="custom-select" id="category_id" name="category_id" required>
                                                <?php foreach ($categories as $category): ?>
                                            <option value="<?php echo $category['id']; ?>" <?php echo $thread['category_id'] == $category['id'] ? 'selected' : ''; ?>>
                                                        <?php echo safeOutput($category['name']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                </div>
                            </div>

                        <div class="card mb-3">
                            <div class="card-body">
                                <h4 class="mb-3"><i class="fas fa-file-alt text-success mr-2"></i>帖子内容 <span class="text-danger">*</span></h4>
                                        <div id="content-editor"></div>
                                <input type="hidden" id="content" name="content" value="<?php echo safeOutput($thread['content'] ?? ''); ?>">
                            </div>
                        </div>

                        <div class="card mb-4">
                            <div class="card-body">
                                <h4 class="mb-3"><i class="fas fa-lock text-muted mr-2"></i>隐藏内容设置 <span class="badge badge-light ml-2">可选</span></h4>
                                        <div id="hidden-content-editor"></div>
                                        <input type="hidden" id="hidden_content" name="hidden_content" value="<?php echo safeOutput($thread['hidden_content'] ?? ''); ?>">
                                </div>
                            </div>

                        <div class="text-right mb-3">
                            <a href="<?php echo getSubdirPath('/admin.php?page=threads'); ?>" class="btn btn-outline-secondary btn-lg mr-2">
                                <i class="fas fa-times mr-2"></i>取消
                            </a>
                            <button type="submit" class="btn btn-warning btn-lg">
                                <i class="fas fa-save mr-2"></i>保存修改
                                    </button>
                            </div>
                        </form>
                        
                    <div class="card bg-light">
                        <div class="card-body">
                            <h6 class="card-title">快捷操作</h6>
                            <a href="<?php echo getSubdirPath('/thread.php?id=' . $thread_id); ?>" class="btn btn-outline-success btn-sm mr-2">
                                <i class="fas fa-eye mr-1"></i>查看帖子
                            </a>
                            <a href="<?php echo getSubdirPath('/admin.php?page=threads'); ?>" class="btn btn-outline-success btn-sm mr-2">
                                <i class="fas fa-list mr-1"></i>帖子管理
                            </a>
                            <a href="<?php echo getSubdirPath('/admin.php'); ?>" class="btn btn-outline-success btn-sm">
                                <i class="fas fa-tachometer-alt mr-1"></i>返回后台
                            </a>
                        </div>
                        </div>
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-danger text-center">
                <i class="fas fa-exclamation-triangle fa-3x mb-3 d-block"></i>
                <h4><?php echo safeOutput($error ?: '帖子不存在'); ?></h4>
                <hr>
                <a href="<?php echo getSubdirPath('/admin.php?page=threads'); ?>" class="btn btn-success btn-lg">
                    <i class="fas fa-arrow-left mr-2"></i>返回帖子列表
                </a>
            </div>
        <?php endif; ?>
        </div>
    
    <script>
        let contentEditor, hiddenContentEditor;
        
        const editorConfig = {height: '400px', initialEditType: 'wysiwyg', previewStyle: 'vertical', language: 'zh-CN', useCommandShortcut: true, usageStatistics: false, hideModeSwitch: false, toolbarItems: [['heading', 'bold', 'italic', 'strike'], ['hr', 'quote'], ['ul', 'ol', 'task', 'indent', 'outdent'], ['table', 'image', 'link'], ['code', 'codeblock'], ['scrollSync']]};
        const hiddenEditorConfig = {height: '200px', initialEditType: 'wysiwyg', previewStyle: 'vertical', language: 'zh-CN', useCommandShortcut: true, usageStatistics: false, hideModeSwitch: false, toolbarItems: [['bold', 'italic'], ['ul', 'ol'], ['link', 'code']]};
        
        document.addEventListener('DOMContentLoaded', function() {
            if (document.querySelector('#content-editor')) {
            const initialContent = document.getElementById('content').value;
            const initialHiddenContent = document.getElementById('hidden_content').value;
                
                contentEditor = new toastui.Editor({el: document.querySelector('#content-editor'), initialValue: initialContent, ...editorConfig});
                hiddenContentEditor = new toastui.Editor({el: document.querySelector('#hidden-content-editor'), initialValue: initialHiddenContent, ...hiddenEditorConfig});
                
                contentEditor.on('change', () => document.getElementById('content').value = contentEditor.getMarkdown());
                hiddenContentEditor.on('change', () => document.getElementById('hidden_content').value = hiddenContentEditor.getMarkdown());
                
                document.querySelector('form').addEventListener('submit', function() {
                    if (contentEditor) document.getElementById('content').value = contentEditor.getMarkdown();
                    if (hiddenContentEditor) document.getElementById('hidden_content').value = hiddenContentEditor.getMarkdown();
                });
            }
        });
    </script>
    
    <?php require_once 'includes/footer.php'; ?>
</body>
</html>
