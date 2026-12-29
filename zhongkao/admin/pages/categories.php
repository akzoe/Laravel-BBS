<?php if (!defined('ADMIN_INIT')) die('Access denied');
require_once __DIR__ . '/../includes/categories-data.php';
?>
<div class="page-header"><h3><i class="fas fa-folder"></i> 栏目管理</h3></div>
<div class="card"><div class="card-header"><h3 class="card-title">栏目列表（共 <?php echo count($categories); ?> 个）</h3>
<button onclick="showAddForm()" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> 添加栏目</button></div>
<div class="card-body"><?php echo renderDataTable([
    ['key' => 'id', 'label' => 'ID', 'width' => '60'],
    ['key' => 'name', 'label' => '名称', 'render' => function($v) { return '<strong>' . safeOutput($v) . '</strong>'; }],
    ['key' => 'slug', 'label' => 'Slug'],
    ['key' => 'thread_count', 'label' => '帖子数', 'width' => '80'],
    ['key' => 'sort_order', 'label' => '排序', 'width' => '60'],
    ['key' => 'is_active', 'label' => '状态', 'render' => function($v) { return $v ? '<span class="badge badge-success">启用</span>' : '<span class="badge badge-secondary">禁用</span>'; }]
], $categories, ['actions' => function($row) {
    return renderActionButtons([
        ['text' => '编辑', 'class' => 'btn-primary', 'onclick' => "editCategory({$row['id']})"],
        ['text' => $row['is_active'] ? '禁用' : '启用', 'class' => $row['is_active'] ? 'btn-warning' : 'btn-success', 'onclick' => "toggleStatus({$row['id']})"],
        ['text' => '删除', 'class' => 'btn-danger', 'onclick' => "singleAction('delete_category', {$row['id']}, '确定删除？')"]
    ]);
}]); ?></div></div>
<div id="categoryModal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.5); z-index:9999; backdrop-filter: blur(4px);">
<div style="background:white; max-width:500px; margin:50px auto; padding:30px; border-radius:12px; box-shadow: 0 20px 60px rgba(0,0,0,0.3);">
<h3 id="modalTitle" style="color: var(--admin-primary); margin-bottom: 20px; font-size: 20px;">添加栏目</h3><form id="categoryForm" method="POST">
<?php echo adminCSRFField(); ?><input type="hidden" name="action" id="formAction" value="create_category">
<input type="hidden" name="id" id="categoryId"><div class="form-group"><label>名称*</label><input type="text" name="name" id="categoryName" class="form-control" required></div>
<div class="form-group"><label>Slug*</label><input type="text" name="slug" id="categorySlug" class="form-control" required></div>
<div class="form-group"><label>描述</label><textarea name="description" id="categoryDesc" class="form-control" rows="3"></textarea></div>
<div class="form-group"><label>排序</label><input type="number" name="sort_order" id="categorySort" class="form-control" value="0"></div>
<div style="margin-top:20px; display:flex; gap:10px;"><button type="submit" class="btn btn-primary">保存</button>
<button type="button" onclick="closeModal()" class="btn btn-secondary">取消</button></div></form></div></div>
<script>
// 栏目数据
const categoriesData = <?php echo json_encode($categories, JSON_UNESCAPED_UNICODE); ?>;

function showAddForm() { document.getElementById('categoryModal').style.display='block'; document.getElementById('modalTitle').textContent='添加栏目'; document.getElementById('formAction').value='create_category'; document.getElementById('categoryForm').reset(); }

function editCategory(id) {
    // 查找栏目数据
    const category = categoriesData.find(c => c.id == id);
    if (!category) {
        alert('栏目不存在');
        return;
    }
    
    // 填充表单
    document.getElementById('categoryId').value = category.id;
    document.getElementById('categoryName').value = category.name;
    document.getElementById('categorySlug').value = category.slug;
    document.getElementById('categoryDesc').value = category.description || '';
    document.getElementById('categorySort').value = category.sort_order;
    
    // 显示浮窗
    document.getElementById('categoryModal').style.display='block';
    document.getElementById('modalTitle').textContent='编辑栏目';
    document.getElementById('formAction').value='update_category';
}

function closeModal() { document.getElementById('categoryModal').style.display='none'; }
function toggleStatus(id) { singleAction('toggle_category_status', id); }
</script>
