/**
 * 管理后台 JavaScript
 * @version 2.0
 */

// 切换用户菜单
function toggleUserMenu() {
    const dropdown = document.getElementById('userDropdown');
    dropdown.classList.toggle('active');
}

// 点击外部关闭下拉菜单
document.addEventListener('click', function(e) {
    if (!e.target.closest('.user-menu')) {
        const dropdown = document.getElementById('userDropdown');
        if (dropdown) {
            dropdown.classList.remove('active');
        }
    }
});

// 全选/取消全选
document.addEventListener('DOMContentLoaded', function() {
    const nav = document.querySelector('.sidebar-nav');
    const current = nav?.querySelector('[aria-current="page"]');
    if (current && nav.scrollWidth > nav.clientWidth) {
        nav.scrollLeft = current.offsetLeft - (nav.clientWidth - current.offsetWidth) / 2;
    }

    const selectAll = document.getElementById('selectAll');
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(cb => cb.checked = this.checked);
        });
    }
});

// 批量操作确认
function confirmBatchAction(action, message) {
    const checkboxes = document.querySelectorAll('.row-checkbox:checked');
    
    if (checkboxes.length === 0) {
        alert('请选择至少一项');
        return false;
    }
    
    if (!confirm(message || `确定要对选中的 ${checkboxes.length} 项执行此操作吗？`)) {
        return false;
    }
    
    return true;
}

// AJAX 请求封装
function adminAjax(action, data, callback) {
    // 添加 CSRF Token
    data.csrf_token = ADMIN_CSRF_TOKEN;
    data.action = action;
    
    const formData = new FormData();
    for (let key in data) {
        if (Array.isArray(data[key])) {
            data[key].forEach(value => formData.append(key + '[]', value));
        } else {
            formData.append(key, data[key]);
        }
    }
    
    return fetch(ADMIN_URL, {method: 'POST', body: formData})
        .then(response => response.json())
        .then(result => {
            if (typeof result?.success !== 'boolean') throw new Error();
            return result;
        })
        .catch(() => ({success: false, message: '未收到操作结果，请刷新页面核对后再试。'}))
        .then(result => {
            const message = result.message || result.error || (result.success ? '操作成功' : '操作失败');
            if (callback?.(result) !== false) {
                showMessage(result.success ? 'success' : 'error', message);
            }
            return result;
        });
}

// 显示消息提示
function showMessage(type, message) {
    const alertClass = {
        'success': 'alert-success',
        'error': 'alert-danger',
        'warning': 'alert-warning',
        'info': 'alert-info'
    }[type] || 'alert-info';
    
    const iconClass = {
        'success': 'fa-check-circle',
        'error': 'fa-exclamation-circle',
        'warning': 'fa-exclamation-triangle',
        'info': 'fa-info-circle'
    }[type] || 'fa-info-circle';
    
    const alert = document.createElement('div');
    alert.className = `alert ${alertClass}`;
    alert.setAttribute('role', type === 'error' ? 'alert' : 'status');
    const icon = document.createElement('i');
    icon.className = 'fas ' + iconClass;
    alert.append(icon, ' ' + message);
    
    const mainContent = document.querySelector('.admin-main-content');
    mainContent.insertBefore(alert, mainContent.firstChild);
    
    // 3秒后自动消失
    setTimeout(() => {
        alert.style.opacity = '0';
        setTimeout(() => alert.remove(), 300);
    }, 3000);
}

// 单项操作
function singleAction(action, id, message) {
    if (message && !confirm(message)) {
        return;
    }
    
    const data = { id };
    if (action === 'reject_thread' || action === 'reject_reply') {
        const reason = prompt('请填写拒绝原因，最多 255 字。作者可查看。');
        if (reason === null) return;
        data.reason = reason.trim();
        if (!data.reason || Array.from(data.reason).length > 255) {
            alert('请填写 1 到 255 字的拒绝原因。');
            return;
        }
    }
    adminAjax(action, data, function(result) {
        if (result.success) {
            setTimeout(() => location.reload(), 1000);
        }
    });
}


