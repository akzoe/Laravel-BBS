<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

require_once __DIR__ . '/../includes/payments-data.php';
$filtered = $search !== '' || $filter_status !== '' || $filter_payment_type !== '';

?>

<div class="page-header">
    <h3><i class="fas fa-money-bill-wave"></i> 支付管理</h3>
</div>

<!-- 统计卡片 -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-icon blue">
            <i class="fas fa-receipt"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo number_format($stats['total']); ?></h3>
            <p>总订单数</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon green">
            <i class="fas fa-check-circle"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo number_format($stats['paid']); ?></h3>
            <p>付款笔数（含退款）</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon orange">
            <i class="fas fa-yen-sign"></i>
        </div>
        <div class="stat-info">
            <h3>¥<?php echo number_format($stats['revenue'], 2); ?></h3>
            <p>净收入</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon red">
            <i class="fas fa-percentage"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $stats['total'] > 0 ? round($stats['paid'] / $stats['total'] * 100, 1) : 0; ?>%</h3>
            <p>付款率</p>
        </div>
    </div>
</div>

<!-- 清除过期订单按钮 -->
<div class="card" style="margin-bottom: 1.5rem;">
    <div class="card-body" style="padding: 1rem;">
        <button type="button" class="btn btn-danger" onclick="clearExpiredOrders(this)" style="float: right;">
            <i class="fas fa-trash-alt"></i> 清理一小时前的已取消订单和过期测试单
        </button>
        <div style="clear: both;"></div>
    </div>
</div>

<!-- 搜索表单 -->
<div class="card">
    <div class="card-body">
        <form method="GET" class="search-form">
            <input type="hidden" name="page" value="payments">
            
            <div class="form-group">
                <label>搜索</label>
                <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" 
                       placeholder="订单号/订单ID" class="form-control">
            </div>
            
            <div class="form-group">
                <label>状态</label>
                <select name="status" class="form-control">
                    <option value="">全部状态</option>
                    <option value="pending" <?php echo $filter_status === 'pending' ? 'selected' : ''; ?>>待支付</option>
                    <option value="paid" <?php echo $filter_status === 'paid' ? 'selected' : ''; ?>>已支付</option>
                    <option value="failed" <?php echo $filter_status === 'failed' ? 'selected' : ''; ?>>支付失败</option>
                    <option value="cancelled" <?php echo $filter_status === 'cancelled' ? 'selected' : ''; ?>>已取消</option>
                    <option value="refund_pending" <?php echo $filter_status === 'refund_pending' ? 'selected' : ''; ?>>退款中</option>
                    <option value="refunded" <?php echo $filter_status === 'refunded' ? 'selected' : ''; ?>>已退款</option>
                </select>
            </div>
            
            <div class="form-group">
                <label>支付方式</label>
                <select name="payment_type" class="form-control">
                    <option value="">全部方式</option>
                    <?php foreach ($payment_types as $type): ?>
                        <option value="<?php echo htmlspecialchars($type); ?>" 
                                <?php echo $filter_payment_type === $type ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($type); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-search"></i> 搜索
                </button>
                <a href="?page=payments" class="btn btn-secondary">
                    <i class="fas fa-redo"></i> 重置
                </a>
            </div>
        </form>
    </div>
</div>

<!-- 订单列表 -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">
            订单列表（共 <?php echo number_format($total); ?> 个）
            <?php if ($filtered): ?>
                <small class="text-muted">
                    - 已筛选
                    <?php if ($search !== ''): ?>
                        <span class="badge badge-info">搜索: <?php echo htmlspecialchars($search); ?></span>
                    <?php endif; ?>
                    <?php if ($filter_status): ?>
                        <span class="badge badge-warning">状态: <?php echo htmlspecialchars($filter_status); ?></span>
                    <?php endif; ?>
                    <?php if ($filter_payment_type): ?>
                        <span class="badge badge-success">支付方式: <?php echo htmlspecialchars($filter_payment_type); ?></span>
                    <?php endif; ?>
                </small>
            <?php endif; ?>
        </h3>
    </div>
    
    <div class="card-body">
        <?php if (empty($payments)): ?>
            <div class="text-center py-4">
                <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                <p class="text-muted">没有找到匹配的订单记录</p>
                <?php if ($filtered): ?>
                    <a href="?page=payments" class="btn btn-secondary">
                        <i class="fas fa-redo"></i> 清除筛选
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th width="60">ID</th>
                            <th>订单号</th>
                            <th>支付方式</th>
                            <th>金额</th>
                            <th>状态</th>
                            <th>支付时间</th>
                            <th>创建时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td><?php echo intval($payment['id']); ?></td>
                                <td>
                                    <code><?php echo htmlspecialchars($payment['order_id']); ?></code>
                                </td>
                                <td><?php echo htmlspecialchars($payment['payment_type'] ?? '-'); ?></td>
                                <td>¥<?php echo number_format($payment['amount'], 2); ?></td>
                                <td><?php echo renderStatusBadge($payment['status'], ['pending' => ['text' => '待支付', 'class' => 'badge-warning']]); ?></td>
                                <td>
                                    <?php echo $payment['paid_at'] ? date('Y-m-d H:i', strtotime($payment['paid_at'])) : '-'; ?>
                                </td>
                                <td><?php echo date('Y-m-d H:i', strtotime($payment['created_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    
    <?php if ($total > $per_page): ?>
        <div class="card-footer">
            <?php echo renderAdminPagination($total, $page_num, $per_page); ?>
        </div>
    <?php endif; ?>
</div>

<script>
function clearExpiredOrders(btn) {
    if (!confirm('只清理一小时前创建、未付款的已取消订单和过期测试单。待核实、有凭据、有关联码或工单的订单会保留。\n此操作不可恢复！')) {
        return;
    }
    
    // 显示加载状态
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> 清除中...';
    
    const formData = new FormData();
    formData.append('action', 'clear_expired_orders');
    formData.append('csrf_token', '<?php echo getAdminCSRFToken(); ?>');
    
    fetch('<?php echo ADMIN_URL; ?>', {
        method: 'POST',
        body: formData
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('HTTP error! status: ' + response.status);
        }
        return response.json();
    })
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        
        if (data && data.success) {
            alert('成功清除 ' + (data.data ? data.data.count : 0) + ' 个过期订单');
            location.reload();
        } else {
            alert('清除失败: ' + (data && data.message ? data.message : '未知错误'));
        }
    })
    .catch(error => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        alert('操作失败: ' + (error.message || '网络错误'));
        console.error('Error:', error);
    });
}
</script>