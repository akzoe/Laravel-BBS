<?php
/**
 * 用户管理页面
 * 用户列表、搜索、筛选、操作
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

require_once __DIR__ . '/../includes/users-data.php';

?>

<div class="page-header">
    <h3><i class="fas fa-users"></i> 用户管理</h3>
</div>

<!-- 搜索筛选 -->
<div class="card">
    <div class="card-body">
        <?php echo renderSearchForm([
            'search' => [
                'type' => 'text',
                'label' => '搜索',
                'placeholder' => '用户名或编号'
            ],
            'status' => [
                'type' => 'select',
                'label' => '状态',
                'options' => [
                    'active' => '正常',
                    'banned' => '已封禁',
                    'pending' => '待审核'
                ]
            ],
            'role' => [
                'type' => 'select',
                'label' => '角色',
                'options' => [
                    'user' => '普通用户',
                    'admin' => '管理员',
                    'moderator' => '审核员'
                ]
            ]
        ]); ?>
    </div>
</div>

<!-- 用户列表 -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">用户列表（共 <?php echo number_format($total); ?> 个）</h3>
        <div class="card-actions">
            <form method="POST" style="display:inline">
                <?php echo adminCSRFField(); ?>
                <input type="hidden" name="action" value="export_data">
                <input type="hidden" name="type" value="users">
                <button type="submit" class="btn btn-secondary btn-sm">导出全部用户 CSV</button>
            </form>
            <button onclick="batchBan()" class="btn btn-warning btn-sm">
                <i class="fas fa-ban"></i> 批量封禁
            </button>
        </div>
    </div>
    <div class="card-body">
        <form id="batchForm" method="POST">
            <?php echo adminCSRFField(); ?>
            
            <?php
            echo renderDataTable(
                [
                    ['key' => 'id', 'label' => 'ID', 'width' => '60'],
                    ['key' => 'username', 'label' => '用户名', 'render' => function($value, $row) {
                        return '<strong>' . safeOutput($value) . '</strong>';
                    }],
                    ['key' => 'role', 'label' => '角色', 'render' => function($value) {
                        $role_map = ['admin' => '管理员', 'moderator' => '审核员', 'user' => '用户'];
                        return $role_map[$value] ?? $value;
                    }],
                    ['key' => 'status', 'label' => '状态', 'render' => function($value) {
                        return renderStatusBadge($value);
                    }],
                    ['key' => 'credit_score', 'label' => '积分', 'width' => '80'],
                    ['key' => 'created_at', 'label' => '注册时间', 'render' => function($value) {
                        return date('Y-m-d', strtotime($value));
                    }]
                ],
                $users,
                [
                    'checkbox' => true,
                    'actions' => function($row) {
                        $buttons = [];
                        
                        // 编辑按钮（所有用户都可编辑）
                        $buttons[] = [
                            'text' => '编辑',
                            'class' => 'btn-primary',
                            'icon' => 'fas fa-edit',
                            'onclick' => 'editUser(...' . json_encode([
                                $row['id'], $row['username'], $row['role'], $row['status'],
                                $row['credit_score'], $row['created_at']
                            ], JSON_UNESCAPED_UNICODE) . ')'
                        ];
                        
                        if ($row['status'] === 'active' && $row['role'] !== 'admin') {
                            $buttons[] = [
                                'text' => '封禁',
                                'class' => 'btn-warning',
                                'icon' => 'fas fa-ban',
                                'onclick' => "singleAction('ban_user', {$row['id']}, '确定要封禁此用户吗？')"
                            ];
                        } else if ($row['status'] === 'banned') {
                            $buttons[] = [
                                'text' => '解封',
                                'class' => 'btn-success',
                                'icon' => 'fas fa-check',
                                'onclick' => "singleAction('unban_user', {$row['id']})"
                            ];
                        }
                        
                        if ($row['role'] !== 'admin') {
                            $buttons[] = [
                                'text' => '删除',
                                'class' => 'btn-danger',
                                'icon' => 'fas fa-trash',
                                'onclick' => "singleAction('delete_user', {$row['id']}, '确定要删除此用户吗？')"
                            ];
                        }
                        
                        return renderActionButtons($buttons);
                    }
                ]
            );
            ?>
        </form>
    </div>
    <div class="card-footer">
        <?php echo renderAdminPagination($total, $page_num, $per_page); ?>
    </div>
</div>

<!-- 编辑用户模态框 -->
<dialog id="editUserModal" aria-labelledby="editModalTitle" style="width:min(600px,95%); border:0; border-radius:8px; padding:0; margin:auto;">
    <div style="padding:30px;">
        <h3 id="editModalTitle" style="margin-bottom:20px;">编辑用户信息</h3>
        <form id="editUserForm" method="POST" aria-labelledby="editModalTitle">
            <div role="alert" id="editError"></div>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(getAdminCSRFToken()); ?>">
            <input type="hidden" name="action" value="update_user">
            <input type="hidden" name="id" id="editUserId">
            
            <div class="form-group">
                <label for="displayUserId">用户ID（不可编辑）</label>
                <input type="text" id="displayUserId" class="form-control" readonly style="background:#f5f5f5;">
            </div>
            
            <div class="form-group">
                <label for="editUsername">用户名 *</label>
                <input type="text" name="username" id="editUsername" class="form-control" maxlength="32" required>
            </div>
            
            <div class="form-group">
                <label for="editRole">角色 *</label>
                <select name="role" id="editRole" class="form-control" required>
                    <option value="user">普通用户</option>
                    <option value="moderator">审核员</option>
                    <option value="admin">管理员</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="editStatus">状态 *</label>
                <select name="status" id="editStatus" class="form-control" required>
                    <option value="active">正常</option>
                    <option value="banned">已封禁</option>
                    <option value="pending">待审核</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="editCreditScore">积分 *</label>
                <input type="number" name="credit_score" id="editCreditScore" class="form-control" required>
            </div>
            
            <div class="form-group">
                <label for="displayCreatedAt">注册时间（不可编辑）</label>
                <input type="text" id="displayCreatedAt" class="form-control" readonly style="background:#f5f5f5;">
            </div>
            
            <div style="margin-top:25px; display:flex; gap:10px;">
                <button type="submit" class="btn btn-primary" style="flex:1;">
                    <i class="fas fa-save"></i> 保存
                </button>
                <button type="button" onclick="closeEditModal()" class="btn btn-secondary" style="flex:1;">
                    <i class="fas fa-times"></i> 取消
                </button>
            </div>
        </form>
    </div>
</dialog>

<script>
// 打开编辑模态框
function editUser(id, username, role, status, credit_score, created_at) {
    document.getElementById('editUserId').value = id;
    document.getElementById('displayUserId').value = id;
    document.getElementById('editUsername').value = username;
    document.getElementById('editRole').value = role;
    document.getElementById('editStatus').value = status;
    document.getElementById('editCreditScore').value = credit_score;
    document.getElementById('displayCreatedAt').value = created_at;
    
    document.getElementById('editError').textContent = '';
    document.getElementById('editUserModal').showModal();
    document.getElementById('editUsername').focus();
}

// 关闭编辑模态框
function closeEditModal() {
    document.getElementById('editUserModal').close();
}

// 处理编辑表单提交
document.getElementById('editUserForm')?.addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const data = {};
    formData.forEach((value, key) => data[key] = value);
    
    adminAjax('update_user', data, function(result) {
        if (result.success) {
            closeEditModal();
            setTimeout(() => location.reload(), 1000);
        } else {
            document.getElementById('editError').textContent = result.message || result.error || '保存失败，请重试。';
        }
    });
});

// 批量封禁
function batchBan() {
    if (!confirmBatchAction('batch_ban_users', '确定要封禁选中的用户吗？')) {
        return;
    }
    
    const form = document.getElementById('batchForm');
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'action';
    input.value = 'batch_ban_users';
    form.appendChild(input);
    form.submit();
}

// 点击模态框外部关闭
document.getElementById('editUserModal')?.addEventListener('click', function(e) {
    if (e.target === this) {
        closeEditModal();
    }
});
</script>
