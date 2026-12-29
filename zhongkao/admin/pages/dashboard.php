<?php
/**
 * 仪表盘页面 - 增强版
 * 显示全局信息、增量、趋势
 * 
 * @version 4.0 (Enhanced Dashboard)
 * @date 2025-10-13
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

require_once __DIR__ . '/../includes/dashboard-data.php';
?>

<!-- 页面头部 -->
<div class="page-header">
    <h3><i class="fas fa-tachometer-alt"></i> 仪表盘</h3>
    <p style="color: #7f8c8d; margin-top: 5px;">
        欢迎回来，<?php echo safeOutput($current_user['username']); ?>！
        <span style="margin-left: 15px; font-size: 13px;">
            <i class="fas fa-clock"></i> <?php echo date('Y年m月d日 H:i'); ?>
        </span>
    </p>
</div>

<!-- 快速操作 -->
<div class="card" style="margin-bottom: 25px;">
    <div class="card-header">
        <h3 class="card-title">
            <i class="fas fa-bolt"></i> 快速操作
        </h3>
    </div>
    <div class="card-body">
        <div class="quick-actions-grid">
            <a href="?page=users" class="quick-action-btn" style="background: linear-gradient(135deg, #16b998 0%, #12a082 100%);">
                <i class="fas fa-users"></i>
                <span>用户管理</span>
            </a>
            <a href="?page=threads" class="quick-action-btn" style="background: linear-gradient(135deg, #567895 0%, #3f5a75 100%);">
                <i class="fas fa-comments"></i>
                <span>帖子管理</span>
            </a>
            <a href="?page=replies" class="quick-action-btn" style="background: linear-gradient(135deg, #f57f59 0%, #e36948 100%);">
                <i class="fas fa-comment-dots"></i>
                <span>回复管理</span>
            </a>
            <a href="?page=categories" class="quick-action-btn" style="background: linear-gradient(135deg, #52c41a 0%, #389e0d 100%);">
                <i class="fas fa-folder"></i>
                <span>栏目管理</span>
            </a>
            <a href="?page=invites" class="quick-action-btn" style="background: linear-gradient(135deg, #faad14 0%, #d48806 100%);">
                <i class="fas fa-ticket-alt"></i>
                <span>邀请码</span>
            </a>
            <a href="?page=payments" class="quick-action-btn" style="background: linear-gradient(135deg, #1890ff 0%, #096dd9 100%);">
                <i class="fas fa-money-bill-wave"></i>
                <span>支付管理</span>
            </a>
            <a href="?page=content_stats" class="quick-action-btn" style="background: linear-gradient(135deg, #722ed1 0%, #531dab 100%);">
                <i class="fas fa-chart-line"></i>
                <span>经营统计</span>
            </a>
            <a href="?page=site_settings" class="quick-action-btn" style="background: linear-gradient(135deg, #8b8e9d 0%, #5a5c66 100%);">
                <i class="fas fa-cog"></i>
                <span>站点设置</span>
            </a>
        </div>
    </div>
</div>

<!-- 核心统计卡片（6个）-->
<div class="dashboard-stats-grid">
    
    <!-- 卡片1：用户数 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #16b998 0%, #12a082 100%);">
            <i class="fas fa-users"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">用户数</div>
            <div class="stat-value"><?php echo number_format($dashboard_stats['users']['total']); ?></div>
            <div class="stat-detail">
                <span class="stat-today">今日 +<?php echo $dashboard_stats['users']['today']; ?></span>
                <span class="stat-growth <?php echo $dashboard_stats['users']['growth_rate'] >= 0 ? 'positive' : 'negative'; ?>">
                    <i class="fas fa-arrow-<?php echo $dashboard_stats['users']['growth_rate'] >= 0 ? 'up' : 'down'; ?>"></i>
                    <?php echo abs($dashboard_stats['users']['growth_rate']); ?>%
                </span>
            </div>
        </div>
    </div>
    
    <!-- 卡片2：帖子数 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #567895 0%, #3f5a75 100%);">
            <i class="fas fa-comments"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">帖子数</div>
            <div class="stat-value"><?php echo number_format($dashboard_stats['threads']['total']); ?></div>
            <div class="stat-detail">
                <span class="stat-today">今日 +<?php echo $dashboard_stats['threads']['today']; ?></span>
                <span class="stat-growth <?php echo $dashboard_stats['threads']['growth_rate'] >= 0 ? 'positive' : 'negative'; ?>">
                    <i class="fas fa-arrow-<?php echo $dashboard_stats['threads']['growth_rate'] >= 0 ? 'up' : 'down'; ?>"></i>
                    <?php echo abs($dashboard_stats['threads']['growth_rate']); ?>%
                </span>
            </div>
        </div>
    </div>
    
    <!-- 卡片3：回复数 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #f57f59 0%, #e36948 100%);">
            <i class="fas fa-comment-dots"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">回复数</div>
            <div class="stat-value"><?php echo number_format($dashboard_stats['replies']['total']); ?></div>
            <div class="stat-detail">
                <span class="stat-today">今日 +<?php echo $dashboard_stats['replies']['today']; ?></span>
                <span class="stat-growth <?php echo $dashboard_stats['replies']['growth_rate'] >= 0 ? 'positive' : 'negative'; ?>">
                    <i class="fas fa-arrow-<?php echo $dashboard_stats['replies']['growth_rate'] >= 0 ? 'up' : 'down'; ?>"></i>
                    <?php echo abs($dashboard_stats['replies']['growth_rate']); ?>%
                </span>
            </div>
        </div>
    </div>
    
    <!-- 卡片4：订单数 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #1890ff 0%, #096dd9 100%);">
            <i class="fas fa-shopping-cart"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">订单数</div>
            <div class="stat-value"><?php echo number_format($dashboard_stats['orders']['total']); ?></div>
            <div class="stat-detail">
                <span class="stat-today">今日 +<?php echo $dashboard_stats['orders']['today']; ?></span>
                <span class="stat-growth <?php echo $dashboard_stats['orders']['growth_rate'] >= 0 ? 'positive' : 'negative'; ?>">
                    <i class="fas fa-arrow-<?php echo $dashboard_stats['orders']['growth_rate'] >= 0 ? 'up' : 'down'; ?>"></i>
                    <?php echo abs($dashboard_stats['orders']['growth_rate']); ?>%
                </span>
            </div>
        </div>
    </div>
    
    <!-- 卡片5：邀请码 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #faad14 0%, #d48806 100%);">
            <i class="fas fa-ticket-alt"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">邀请码库存</div>
            <div class="stat-value"><?php echo number_format($dashboard_stats['invites']['unused']); ?></div>
            <div class="stat-detail">
                <span class="stat-today">总数 <?php echo $dashboard_stats['invites']['total']; ?></span>
                <span class="stat-growth positive">
                    <i class="fas fa-chart-line"></i>
                    使用率 <?php echo $dashboard_stats['invites']['usage_rate']; ?>%
                </span>
            </div>
        </div>
    </div>
    
    <!-- 卡片6：收入 -->
    <div class="dashboard-stat-card">
        <div class="stat-icon" style="background: linear-gradient(135deg, #52c41a 0%, #389e0d 100%);">
            <i class="fas fa-yen-sign"></i>
        </div>
        <div class="stat-content">
            <div class="stat-label">今日收入</div>
            <div class="stat-value">¥<?php echo number_format($dashboard_stats['revenue']['today'], 2); ?></div>
            <div class="stat-detail">
                <span class="stat-today">累计 ¥<?php echo number_format($dashboard_stats['revenue']['total'], 0); ?></span>
                <span class="stat-growth <?php echo $dashboard_stats['revenue']['growth_rate'] >= 0 ? 'positive' : 'negative'; ?>">
                    <i class="fas fa-arrow-<?php echo $dashboard_stats['revenue']['growth_rate'] >= 0 ? 'up' : 'down'; ?>"></i>
                    <?php echo abs($dashboard_stats['revenue']['growth_rate']); ?>%
                </span>
            </div>
        </div>
    </div>
    
</div>

<!-- 趋势图表 -->
<div class="card mb-4">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h3 class="card-title">
                <i class="fas fa-chart-area"></i> 数据趋势
            </h3>
            <div class="btn-group btn-group-sm">
                <a href="?page=dashboard&trend=week" class="btn btn-sm <?php echo $trend_period === 'week' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    近7天
                </a>
                <a href="?page=dashboard&trend=month" class="btn btn-sm <?php echo $trend_period === 'month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    近30天
                </a>
                <a href="?page=dashboard&trend=current_month" class="btn btn-sm <?php echo $trend_period === 'current_month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    本月
                </a>
                <a href="?page=dashboard&trend=last_month" class="btn btn-sm <?php echo $trend_period === 'last_month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    上月
                </a>
            </div>
        </div>
    </div>
    <div class="card-body">
        <canvas id="dashboardTrendChart" style="height: 280px;"></canvas>
    </div>
</div>

<!-- 待处理任务 + 最近活动（2列布局）-->
<div class="dashboard-grid-2col">
    
    <!-- 左侧：待处理任务 -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fas fa-exclamation-circle text-warning"></i> 待处理事项
            </h3>
        </div>
        <div class="card-body">
            <?php
            if ($pending_unavailable) {
                echo showErrorMessage('待审核数量暂时不可用，请打开帖子和回复列表核对。');
            }
            if ($pending_tasks['pending_threads'] > 0 || $pending_tasks['pending_replies'] > 0): ?>
            <ul class="task-list">
                <?php if ($pending_tasks['pending_threads'] > 0): ?>
                <li class="task-item">
                    <i class="fas fa-clock text-warning"></i>
                    <span class="task-text">
                        <strong><?php echo $pending_tasks['pending_threads']; ?></strong> 个待审核帖子
                    </span>
                    <a href="?page=threads&status=reviewing" class="task-action">
                        去处理 <i class="fas fa-arrow-right"></i>
                    </a>
                </li>
                <?php endif; ?>
                
                <?php if ($pending_tasks['pending_replies'] > 0): ?>
                <li class="task-item">
                    <i class="fas fa-clock text-warning"></i>
                    <span class="task-text">
                        <strong><?php echo $pending_tasks['pending_replies']; ?></strong> 个待审核回复
                    </span>
                    <a href="?page=replies&status=reviewing" class="task-action">
                        去处理 <i class="fas fa-arrow-right"></i>
                    </a>
                </li>
                <?php endif; ?>
            </ul>
            <?php elseif (!$pending_unavailable): ?>
            <div class="text-center text-muted py-4">
                <i class="fas fa-check-circle fa-3x mb-3" style="opacity: 0.3;"></i>
                <p>暂无待处理事项</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- 右侧：最近活动 -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fas fa-history text-info"></i> 最近活动
            </h3>
        </div>
        <div class="card-body">
            <?php if (!empty($recent_activities)): ?>
            <ul class="activity-list">
                <?php foreach ($recent_activities as $activity): ?>
                <li class="activity-item">
                    <div class="activity-icon" style="background-color: <?php echo $activity['color']; ?>;">
                        <i class="fas <?php echo $activity['icon']; ?>"></i>
                    </div>
                    <div class="activity-content">
                        <a href="<?php echo $activity['link']; ?>" class="activity-title">
                            <?php echo safeOutput($activity['title']); ?>
                        </a>
                        <div class="activity-time">
                            <i class="fas fa-clock"></i>
                            <?= formatTime($activity['time']) ?>
                        </div>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <div class="text-center text-muted py-4">
                <i class="fas fa-inbox fa-3x mb-3" style="opacity: 0.3;"></i>
                <p>暂无最近活动</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
</div>

<!-- Chart.js -->
<script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/chart.js-3.7.1/chart.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>

<!-- 页面专用样式 -->
<style>
/* 统计卡片网格 */
.dashboard-stats-grid {
    display: grid;
    grid-template-columns: repeat(6, 1fr);
    gap: 15px;
    margin-bottom: 25px;
}

/* 增强版统计卡片 */
.dashboard-stat-card {
    background: white;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
    overflow: hidden;
    display: flex;
    align-items: center;
    padding: 15px 12px;
    transition: all 0.3s ease;
}

.dashboard-stat-card:hover {
    box-shadow: 0 4px 16px rgba(0,0,0,0.12);
    transform: translateY(-2px);
}

.dashboard-stat-card .stat-icon {
    width: 55px;
    height: 55px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 24px;
    color: white;
    margin-right: 12px;
    flex-shrink: 0;
}

.dashboard-stat-card .stat-content {
    flex: 1;
    min-width: 0;
}

.dashboard-stat-card .stat-label {
    font-size: 11px;
    color: #999;
    margin-bottom: 6px;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.dashboard-stat-card .stat-value {
    font-size: 24px;
    font-weight: 700;
    color: #2c3e50;
    line-height: 1.1;
    margin-bottom: 8px;
}

.dashboard-stat-card .stat-detail {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    font-size: 11px;
}

.dashboard-stat-card .stat-today {
    color: #7f8c8d;
    white-space: nowrap;
}

.dashboard-stat-card .stat-growth {
    font-weight: 600;
    padding: 2px 6px;
    border-radius: 4px;
    white-space: nowrap;
}

.dashboard-stat-card .stat-growth.positive {
    color: #27ae60;
    background: #d5f4e6;
}

.dashboard-stat-card .stat-growth.negative {
    color: #e74c3c;
    background: #fadbd8;
}

/* 2列网格布局 */
.dashboard-grid-2col {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 20px;
    margin-bottom: 20px;
}

/* 待处理任务列表 */
.task-list {
    list-style: none;
    padding: 0;
    margin: 0;
}

.task-item {
    display: flex;
    align-items: center;
    padding: 15px;
    border-bottom: 1px solid #f0f0f0;
    transition: background 0.2s;
}

.task-item:last-child {
    border-bottom: none;
}

.task-item:hover {
    background: #f8f9fa;
}

.task-item i:first-child {
    font-size: 20px;
    margin-right: 12px;
}

.task-item .task-text {
    flex: 1;
    color: #333;
}

.task-item .task-action {
    color: #0d6efd;
    text-decoration: none;
    font-size: 13px;
    font-weight: 500;
    white-space: nowrap;
}

.task-item .task-action:hover {
    color: #0a58ca;
}

/* 活动列表 */
.activity-list {
    list-style: none;
    padding: 0;
    margin: 0;
}

.activity-item {
    display: flex;
    align-items: center;
    padding: 12px 0;
    border-bottom: 1px solid #f0f0f0;
}

.activity-item:last-child {
    border-bottom: none;
}

.activity-icon {
    width: 36px;
    height: 36px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 16px;
    margin-right: 12px;
    flex-shrink: 0;
}

.activity-content {
    flex: 1;
    min-width: 0;
}

.activity-title {
    display: block;
    color: #333;
    text-decoration: none;
    font-size: 14px;
    font-weight: 500;
    margin-bottom: 4px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.activity-title:hover {
    color: #0d6efd;
}

.activity-time {
    font-size: 12px;
    color: #999;
}

.activity-time i {
    margin-right: 4px;
}

/* 快速操作网格 */
.quick-actions-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 15px;
}

.quick-action-btn {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 25px 15px;
    border-radius: 10px;
    color: white;
    text-decoration: none;
    transition: all 0.3s ease;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}

.quick-action-btn:hover {
    transform: translateY(-3px);
    box-shadow: 0 4px 16px rgba(0,0,0,0.15);
    color: white;
}

.quick-action-btn i {
    font-size: 32px;
    margin-bottom: 10px;
}

.quick-action-btn span {
    font-size: 14px;
    font-weight: 500;
}

/* 响应式设计 */
@media (max-width: 1199px) {
    .dashboard-stats-grid {
        grid-template-columns: repeat(3, 1fr);
    }
}

@media (max-width: 768px) {
    .dashboard-stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .dashboard-grid-2col {
        grid-template-columns: 1fr;
    }
    
    .quick-actions-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .dashboard-stat-card {
        padding: 12px 10px;
    }
    
    .dashboard-stat-card .stat-icon {
        width: 45px;
        height: 45px;
        font-size: 20px;
    }
    
    .dashboard-stat-card .stat-value {
        font-size: 20px;
    }
}

@media (max-width: 480px) {
    .dashboard-stats-grid {
        grid-template-columns: 1fr;
    }
}

.mb-4 {
    margin-bottom: 1.5rem;
}
</style>

<!-- 图表渲染脚本 -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    // 准备趋势数据
    const trendData = {
        dates: <?php echo json_encode($trend_data['dates']); ?>,
        users: <?php echo json_encode($trend_data['users']); ?>,
        threads: <?php echo json_encode($trend_data['threads']); ?>,
        replies: <?php echo json_encode($trend_data['replies']); ?>,
        orders: <?php echo json_encode($trend_data['orders']); ?>
    };
    
    // 格式化日期
    const formattedDates = trendData.dates.map(date => {
        const d = new Date(date);
        return (d.getMonth() + 1) + '/' + d.getDate();
    });
    
    // 创建趋势折线图
    const ctx = document.getElementById('dashboardTrendChart');
    if (ctx) {
        new Chart(ctx.getContext('2d'), {
            type: 'line',
            data: {
                labels: formattedDates,
                datasets: [
                    {
                        label: '用户注册',
                        data: trendData.users,
                        borderColor: '#667eea',
                        backgroundColor: 'rgba(102, 126, 234, 0.1)',
                        tension: 0.4,
                        fill: true,
                        borderWidth: 3
                    },
                    {
                        label: '帖子发布',
                        data: trendData.threads,
                        borderColor: '#2ecc71',
                        backgroundColor: 'rgba(46, 204, 113, 0.1)',
                        tension: 0.4,
                        fill: true,
                        borderWidth: 3
                    },
                    {
                        label: '回复数',
                        data: trendData.replies,
                        borderColor: '#f39c12',
                        backgroundColor: 'rgba(243, 156, 18, 0.1)',
                        tension: 0.4,
                        fill: true,
                        borderWidth: 3
                    },
                    {
                        label: '订单数',
                        data: trendData.orders,
                        borderColor: '#e74c3c',
                        backgroundColor: 'rgba(231, 76, 60, 0.1)',
                        tension: 0.4,
                        fill: true,
                        borderWidth: 3
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false,
                },
                plugins: {
                    legend: {
                        display: true,
                        position: 'top',
                        labels: {
                            usePointStyle: true,
                            padding: 15,
                            font: { size: 12 }
                        }
                    },
                    tooltip: {
                        backgroundColor: 'rgba(0, 0, 0, 0.8)',
                        padding: 12,
                        titleFont: { size: 13 },
                        bodyFont: { size: 12 },
                        callbacks: {
                            label: function(context) {
                                return context.dataset.label + ': ' + context.parsed.y;
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        grid: { color: 'rgba(0, 0, 0, 0.05)' }
                    },
                    x: {
                        grid: { display: false }
                    }
                }
            }
        });
    }
});
</script>
