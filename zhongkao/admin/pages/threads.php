<?php
/**
 * 帖子管理页面
 * 完整重写版
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

require_once __DIR__ . '/../includes/threads-data.php';

?>

<div class="page-header">
    <h3><i class="fas fa-comments"></i> 帖子管理</h3>
    <div style="margin-top:10px; display:flex; gap:10px;">
        <a href="?page=threads" class="btn btn-sm <?php echo $filter_status === '' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-list"></i> 全部
        </a>
        <a href="?page=threads&status=normal" class="btn btn-sm <?php echo $filter_status === 'normal' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-check-circle"></i> 正常
        </a>
        <a href="?page=threads&status=reviewing" class="btn btn-sm <?php echo $filter_status === 'reviewing' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-clock"></i> 待审核
        </a>
        <a href="?page=threads&status=deleted" class="btn btn-sm <?php echo $filter_status === 'deleted' ? 'btn-primary' : 'btn-secondary'; ?>">
            <i class="fas fa-trash-alt"></i> 回收站
        </a>
    </div>
</div>

<!-- 搜索筛选 -->
<div class="card">
    <div class="card-body">
        <form method="GET" class="search-form">
            <input type="hidden" name="page" value="threads">
            
            <div class="form-group">
                <label>搜索</label>
                <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="标题/ID" class="form-control">
            </div>
            
            <div class="form-group">
                <label>状态</label>
                <select name="status" class="form-control">
                    <option value="">全部</option>
                    <option value="normal" <?php echo $filter_status === 'normal' ? 'selected' : ''; ?>>正常</option>
                    <option value="reviewing" <?php echo $filter_status === 'reviewing' ? 'selected' : ''; ?>>审核中</option>
                    <option value="rejected" <?php echo $filter_status === 'rejected' ? 'selected' : ''; ?>>已拒绝</option>
                    <option value="deleted" <?php echo $filter_status === 'deleted' ? 'selected' : ''; ?>>已删除</option>
                </select>
            </div>
            
            <div class="form-group">
                <label>栏目</label>
                <select name="category" class="form-control">
                    <option value="">全部</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['id']; ?>" <?php echo $filter_category == $cat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group" style="display:flex; gap:10px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> 搜索</button>
                <a href="?page=threads" class="btn btn-secondary"><i class="fas fa-redo"></i> 重置</a>
            </div>
        </form>
    </div>
</div>

<!-- 帖子列表 -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">帖子列表（共 <?php echo number_format($total); ?> 个）</h3>
        <div class="card-actions">
            <?php if ($filter_status === 'deleted'): ?>
            <button onclick="emptyTrash()" class="btn btn-danger btn-sm"><i class="fas fa-trash-alt"></i> 清空回收站</button>
            <?php else: ?>
            <button onclick="batchApprove()" class="btn btn-success btn-sm"><i class="fas fa-check"></i> 批量审核</button>
            <button onclick="batchDelete()" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> 批量删除</button>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <form id="batchForm" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(getAdminCSRFToken()); ?>">
            
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th width="40"><input type="checkbox" id="selectAll" aria-label="全选本页帖子"></th>
                            <th width="60">ID</th>
                            <th>标题</th>
                            <th>作者</th>
                            <th>栏目</th>
                            <th>状态</th>
                            <th width="60">回复</th>
                            <th>发布时间</th>
                            <th width="200">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($threads)): ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted">暂无帖子</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($threads as $thread): ?>
                                <tr>
                                    <td><input type="checkbox" name="ids[]" aria-label="选择帖子 <?php echo (int)$thread['id']; ?>" value="<?php echo $thread['id']; ?>" class="row-checkbox"></td>
                                    <td><?php echo $thread['id']; ?></td>
                                    <td>
                                        <?php if (!empty($thread['is_sticky'])): ?>
                                            <span class="badge badge-warning">置顶</span>
                                        <?php endif; ?>
                                        <?php if (!empty($thread['is_essence'])): ?>
                                            <span class="badge badge-success">精华</span>
                                        <?php endif; ?>
                                        <a href="<?php echo rtrim(SITE_URL, '/'); ?>/thread.php?id=<?php echo $thread['id']; ?>" target="_blank">
                                            <?php echo htmlspecialchars($thread['title']); ?>
                                        </a>
                                    </td>
                                    <td><?php echo htmlspecialchars($thread['username'] ?? '佚名'); ?></td>
                                    <td><?php echo htmlspecialchars($thread['category_name'] ?? ''); ?></td>
                                    <td><?php echo renderStatusBadge($thread['status']); ?></td>
                                    <td><?php echo intval($thread['reply_count'] ?? 0); ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($thread['created_at'])); ?></td>
                                    <td>
                                        <div class="action-buttons">
                                            <?php if ($thread['status'] !== 'deleted'): ?>
                                                <button type="button" class="btn btn-primary btn-sm"
                                                        data-thread-title="<?php echo safeOutput($thread['title']); ?>"
                                                        data-thread-id="<?php echo (int)$thread['id']; ?>">
                                                    <i class="fas fa-edit"></i> 编辑
                                                </button>
                                            <?php endif; ?>
                                            
                                            <?php if ($thread['status'] === 'normal'): ?>
                                                <button type="button" class="btn btn-info btn-sm"
                                                        data-lock-id="<?= (int)$thread['id'] ?>" data-locked="<?= $thread['is_locked'] ? 0 : 1 ?>">
                                                    <?= $thread['is_locked'] ? '解锁' : '锁帖' ?>
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($thread['status'] === 'reviewing'): ?>
                                                <button type="button" class="btn btn-success btn-sm" onclick="singleAction('approve_thread', <?php echo $thread['id']; ?>)">
                                                    <i class="fas fa-check"></i> 通过
                                                </button>
                                                <button type="button" class="btn btn-warning btn-sm" onclick="singleAction('reject_thread', <?php echo $thread['id']; ?>)">
                                                    <i class="fas fa-times"></i> 拒绝
                                                </button>
                                            <?php endif; ?>
                                            
                                            <?php if ($thread['status'] === 'deleted'): ?>
                                                <button type="button" class="btn btn-info btn-sm" onclick="singleAction('restore_thread', <?php echo $thread['id']; ?>, '确定要恢复此帖子吗？')">
                                                    <i class="fas fa-undo"></i> 恢复
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-danger btn-sm" onclick="singleAction('delete_thread', <?php echo $thread['id']; ?>, '确定删除此帖子吗？')">
                                                    <i class="fas fa-trash"></i> 删除
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </form>
    </div>
    
    <?php if ($total > $per_page): ?>
    <div class="card-footer">
        <?= renderAdminPagination($total, $page_num, $per_page) ?>
    </div>
    <?php endif; ?>
</div>

<!-- 编辑帖子模态框 -->
<div id="editThreadModal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.5); z-index:9999; overflow-y:auto;">
    <div style="background:white; max-width:800px; margin:50px auto; padding:30px; border-radius:8px; box-shadow:0 4px 20px rgba(0,0,0,0.3);">
        <h3 style="margin-bottom:20px;"><i class="fas fa-edit"></i> 编辑帖子</h3>
        <form id="editThreadForm">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(getAdminCSRFToken()); ?>">
            <input type="hidden" name="action" value="update_thread">
            <input type="hidden" name="id" id="editThreadId">
            <input type="hidden" name="version" id="editThreadVersion">
            
            <div class="form-group">
                <label>标题 *</label>
                <input type="text" name="title" id="editThreadTitle" class="form-control" required maxlength="200">
            </div>
            
            <div class="form-group">
                <label>栏目 *</label>
                <select name="category_id" id="editThreadCategory" class="form-control" required>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <label>内容（Markdown格式）*</label>
                <textarea name="content" id="editThreadContent" class="form-control" rows="12" required 
                          style="font-family: 'Courier New', monospace; font-size: 14px;"></textarea>
                <small style="color:#666;">支持Markdown语法。保存后会自动渲染为HTML显示。</small>
            </div>
            
            <div class="form-group">
                <label>隐藏内容（Markdown格式）</label>
                <textarea name="hidden_content" id="editThreadHiddenContent" class="form-control" rows="6" 
                          style="font-family: 'Courier New', monospace; font-size: 14px;"></textarea>
                <small style="color:#666;">用户需要回复后才能查看此内容（可选）</small>
            </div>
            
            <div class="form-group">
                <label>内容预览</label>
                <div id="markdownPreview" style="border:1px solid #ddd; padding:15px; border-radius:4px; min-height:100px; background:#f9f9f9;"></div>
                <small style="color:#666;">输入内容后点击"预览"查看渲染效果</small>
            </div>
            
            <div id="editThreadError" role="alert" tabindex="-1" style="color:var(--admin-danger)"></div>
            <div style="margin-top:25px; display:flex; gap:10px;">
                <button type="button" onclick="previewMarkdown()" class="btn btn-info" style="flex:0.5;">
                    <i class="fas fa-eye"></i> 预览
                </button>
                <button type="submit" class="btn btn-primary" style="flex:1;">
                    <i class="fas fa-save"></i> 保存
                </button>
                <button type="button" onclick="closeThreadModal()" class="btn btn-secondary" style="flex:0.5;">
                    <i class="fas fa-times"></i> 取消
                </button>
            </div>
        </form>
    </div>
</div>

<script>
let threadEditRequest = 0;

for (const button of document.querySelectorAll('button[data-lock-id]')) {
    button.addEventListener('click', () => {
        adminAjax('toggle_lock', { id: button.dataset.lockId, locked: button.dataset.locked }, result => {
            if (result.success) location.reload();
        });
    });
}
for (const button of document.querySelectorAll('button[data-thread-id]')) {
    button.addEventListener('click', () => editThread(button.dataset.threadId));
}

async function editThread(threadId) {
    const request = ++threadEditRequest;
    const formData = new FormData();
    formData.append('action', 'get_thread_data');
    formData.append('id', threadId);
    formData.append('csrf_token', ADMIN_CSRF_TOKEN);

    try {
        const response = await fetch(ADMIN_URL, {method: 'POST', body: formData});
        const result = await response.json();
        if (request !== threadEditRequest) {
            return;
        }
        if (!response.ok || !result.success || !result.data) {
            throw new Error('获取帖子失败');
        }

        const thread = result.data;
        if (String(thread.id) !== threadId || !thread.version || !thread.category_id ||
            typeof thread.title !== 'string' || typeof thread.content !== 'string' || typeof thread.hidden_content !== 'string') {
            throw new Error('帖子数据不完整');
        }
        document.getElementById('editThreadId').value = thread.id;
        document.getElementById('editThreadVersion').value = thread.version;
        document.getElementById('editThreadTitle').value = thread.title;
        document.getElementById('editThreadCategory').value = thread.category_id;
        document.getElementById('editThreadContent').value = thread.content;
        document.getElementById('editThreadHiddenContent').value = thread.hidden_content;
        document.getElementById('editThreadForm').inert = false;
        document.getElementById('editThreadError').textContent = '';
        document.getElementById('markdownPreview').replaceChildren();
        document.getElementById('editThreadModal').style.display = 'block';
    } catch {
        if (request === threadEditRequest) {
            alert('无法读取帖子，请刷新页面后重试。');
        }
    }
}

// 关闭模态框
function closeThreadModal() {
    threadEditRequest++;
    document.getElementById('editThreadModal').style.display = 'none';
}

async function previewMarkdown() {
    const preview = document.getElementById('markdownPreview');
    const content = document.getElementById('editThreadContent');
    const markdown = content.value;
    if (!markdown.trim()) {
        preview.textContent = '内容为空';
        return;
    }

    const request = threadEditRequest;
    const formData = new FormData();
    formData.append('markdown', markdown);
    formData.append('csrf_token', ADMIN_CSRF_TOKEN);

    try {
        const response = await fetch(ADMIN_URL + 'preview-markdown.php', {method: 'POST', body: formData});
        const result = await response.json();
        if (!response.ok || !result.success || typeof result.data?.html !== 'string') {
            throw new Error('预览失败');
        }
        if (request === threadEditRequest && markdown === content.value) {
            const rendered = new DOMParser().parseFromString(result.data.html, 'text/html');
            preview.replaceChildren(...rendered.body.childNodes);
        }
    } catch {
        if (request === threadEditRequest && markdown === content.value) {
            preview.textContent = '无法预览，请刷新页面后重试。';
        }
    }
}

// 处理编辑表单提交
document.getElementById('editThreadForm')?.addEventListener('submit', function(e) {
    e.preventDefault();
    
    const request = threadEditRequest;
    const data = Object.fromEntries(new FormData(this));
    this.inert = true;
    adminAjax('update_thread', data, result => {
        if (request !== threadEditRequest) return false;
        this.inert = false;
        if (!result.success) {
            const error = document.getElementById('editThreadError');
            error.textContent = result.message || '保存失败，请核对后重试。';
            error.focus();
            return false;
        }
        closeThreadModal();
        location.reload();
    });
});

// 点击外部关闭
document.getElementById('editThreadModal')?.addEventListener('click', function(e) {
    if (e.target === this) {
        closeThreadModal();
    }
});

function batchApprove() {
    const checkboxes = document.querySelectorAll('.row-checkbox:checked');
    if (checkboxes.length === 0) { 
        alert('请选择要操作的帖子'); 
        return; 
    }
    if (!confirm('已选 ' + checkboxes.length + ' 个帖子，确定通过其中仍待审核的帖子吗？')) return;
    
    // 收集选中的ID
    const ids = Array.from(checkboxes).map(cb => cb.value);
    
    // 使用AJAX方式提交（与单个操作保持一致）
    adminAjax('batch_approve_threads', { ids: ids }, function(result) {
        if (result.success) {
            setTimeout(() => location.reload(), 1000);
        }
    });
}

function batchDelete() {
    const checkboxes = document.querySelectorAll('.row-checkbox:checked');
    if (checkboxes.length === 0) { 
        alert('请选择要删除的帖子'); 
        return; 
    }
    if (!confirm('确定要删除选中的 ' + checkboxes.length + ' 个帖子吗？')) return;
    
    // 收集选中的ID
    const ids = Array.from(checkboxes).map(cb => cb.value);
    
    // 使用AJAX方式提交（与单个删除保持一致）
    adminAjax('batch_delete_threads', { ids: ids }, function(result) {
        if (result.success) {
            setTimeout(() => location.reload(), 1000);
        }
    });
}

function emptyTrash() {
    if (!confirm('⚠️ 警告：即将永久删除回收站中的所有帖子！\n\n此操作不可恢复，确定继续吗？')) {
        return;
    }
    
    // 二次确认
    if (!confirm('⚠️ 最后确认：真的要永久删除回收站中的所有帖子吗？\n\n删除后无法恢复！')) {
        return;
    }
    
    // 使用AJAX方式提交（与单个操作保持一致）
    adminAjax('empty_trash_threads', {}, function(result) {
        if (result.success) {
            setTimeout(() => location.reload(), 1000);
        }
    });
}
</script>
