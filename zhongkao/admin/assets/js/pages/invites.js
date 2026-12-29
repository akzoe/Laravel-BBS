const InviteManager = {
    showGenerateModal() {
        const form = document.getElementById('generateForm');
        if (document.getElementById('generateSubmit').disabled) return;
        form.reset();
        document.getElementById('generateError').textContent = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('generateModal')).show();
    },

    async confirmGenerate() {
        const button = document.getElementById('generateSubmit');
        if (button.disabled) return;
        const error = document.getElementById('generateError');
        error.textContent = '';
        button.disabled = true;
        const result = await adminAjax('generate_invite_codes', {
            count: document.getElementById('generateCount').value,
            note: document.getElementById('generateNote').value.trim()
        }, response => response.success || !document.querySelector('#generateModal.show'));
        if (!result.success) {
            button.disabled = false;
            error.textContent = result.message || result.error || '生成失败';
            return;
        }
        bootstrap.Modal.getInstance(document.getElementById('generateModal'))?.hide();
        setTimeout(() => location.reload(), 1000);
    },

    async deleteInvite(id, code, button) {
        if (button.disabled || !confirm(`确定删除邀请码 "${code}" 吗？\n\n此操作不可恢复！`)) return;
        button.disabled = true;
        const result = await adminAjax('delete_invite_code', {id});
        if (result.success) {
            setTimeout(() => location.reload(), 1000);
        } else {
            button.disabled = false;
        }
    },

    batchDelete() {
        const count = document.querySelectorAll('.invite-checkbox:checked').length;
        if (!count || !confirm(`确定删除选中的 ${count} 个邀请码吗？\n\n此操作不可恢复！`)) return;
        document.getElementById('batchForm').requestSubmit();
    },

    toggleSelectAll() {
        const checked = document.getElementById('selectAll').checked;
        for (const checkbox of document.querySelectorAll('.invite-checkbox')) {
            checkbox.checked = checked;
        }
        this.updateBatchButton();
    },

    updateBatchButton() {
        const total = document.querySelectorAll('.invite-checkbox').length;
        const count = document.querySelectorAll('.invite-checkbox:checked').length;
        const all = document.getElementById('selectAll');
        all.disabled = total === 0;
        all.checked = count > 0 && count === total;
        all.indeterminate = count > 0 && count < total;
        document.getElementById('batchDeleteBtn').disabled = count === 0;
        document.getElementById('selectedCount').textContent = count ? ` (${count})` : '';
    },

    async copyCode(code) {
        try {
            await navigator.clipboard.writeText(code);
        } catch {
            const field = document.createElement('textarea');
            field.value = code;
            field.style.position = 'fixed';
            field.style.opacity = '0';
            const previous = document.activeElement;
            document.body.append(field);
            field.select();
            try {
                if (!document.execCommand('copy')) throw new Error();
            } catch {
                showMessage('error', '复制失败，请手动复制');
                return;
            } finally {
                field.remove();
                previous?.focus();
            }
        }
        showMessage('success', '邀请码已复制到剪贴板');
    }
};

document.getElementById('generateForm').addEventListener('submit', event => {
    event.preventDefault();
    InviteManager.confirmGenerate();
});
window.addEventListener('pageshow', () => InviteManager.updateBatchButton());
