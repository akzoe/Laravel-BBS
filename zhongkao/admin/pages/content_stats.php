<?php
/**
 * 经营统计页面
 * 数据可视化 - 图表化BI展示
 * 
 * @version 4.0 (Chart Integration)
 * @date 2025-10-13
 */

if (!defined('ADMIN_INIT')) die('Access denied');

require_once __DIR__ . '/../includes/content-stats-data.php';
?>

<!-- 页面头部 -->
<div class="page-header">
    <h3><i class="fas fa-chart-line"></i> 经营统计</h3>
    <div style="margin-top:10px; display:flex; gap:10px;">
        <a href="?page=content_stats&period=today" class="btn btn-sm <?php echo $period==='today'?'btn-primary':'btn-secondary'; ?>">
            <i class="fas fa-calendar-day"></i> 今日
        </a>
        <a href="?page=content_stats&period=week" class="btn btn-sm <?php echo $period==='week'?'btn-primary':'btn-secondary'; ?>">
            <i class="fas fa-calendar-week"></i> 近7天
        </a>
        <a href="?page=content_stats&period=month" class="btn btn-sm <?php echo $period==='month'?'btn-primary':'btn-secondary'; ?>">
            <i class="fas fa-calendar-alt"></i> 近30天
        </a>
        <a href="?page=content_stats&period=total" class="btn btn-sm <?php echo $period==='total'?'btn-primary':'btn-secondary'; ?>">
            <i class="fas fa-infinity"></i> 累计
        </a>
    </div>
</div>

<p>统计按 UTC 自然日划分。待审核数量显示当前积压。</p>
<?php if ($business_stats['unavailable'] || !empty($trend_data['unavailable'])): ?>
    <p class="alert alert-danger" role="alert">
        <?php echo $business_stats['unavailable'] ? '部分统计不可用。' : ''; ?>
        <?php echo !empty($trend_data['unavailable']) ? '趋势图不可用。' : ''; ?>
        <a href="?page=content_stats&amp;period=<?php echo $period; ?>&amp;trend=<?php echo $trend_period; ?>">重新加载统计</a>
    </p>
<?php endif; ?>
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-icon blue">
            <i class="fas fa-users"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $formatMetric($stats['users']); ?></h3>
            <p>用户数</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon green">
            <i class="fas fa-comments"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $formatMetric($stats['threads']); ?></h3>
            <p>帖子数</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon orange">
            <i class="fas fa-comment-dots"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $formatMetric($stats['replies']); ?></h3>
            <p>回复数</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon red">
            <i class="fas fa-shopping-cart"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $formatMetric($stats['orders']); ?></h3>
            <p>支付笔数</p>
        </div>
    </div>
</div>

<!-- 趋势图表区域 -->
<?php if ($period !== 'total' && !empty($trend_data['dates'])): ?>
<div class="card mb-4">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h3 class="card-title">
                <i class="fas fa-chart-area"></i> 数据趋势
            </h3>
            <div class="btn-group btn-group-sm">
                <a href="?page=content_stats&period=<?php echo $period; ?>&trend=week" class="btn btn-sm <?php echo $trend_period === 'week' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    近7天
                </a>
                <a href="?page=content_stats&period=<?php echo $period; ?>&trend=month" class="btn btn-sm <?php echo $trend_period === 'month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    近30天
                </a>
                <a href="?page=content_stats&period=<?php echo $period; ?>&trend=current_month" class="btn btn-sm <?php echo $trend_period === 'current_month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    本月
                </a>
                <a href="?page=content_stats&period=<?php echo $period; ?>&trend=last_month" class="btn btn-sm <?php echo $trend_period === 'last_month' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    上月
                </a>
            </div>
        </div>
    </div>
    <div class="card-body">
        <canvas id="trendChart" style="height: 300px;"></canvas>
    </div>
</div>
<?php endif; ?>

<!-- 详细统计（2列布局）-->
<div style="display:grid; grid-template-columns: repeat(2, 1fr); gap:20px;">
    
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-yen-sign" aria-hidden="true"></i> 收款与退款</h3>
        </div>
        <div class="card-body">
            <?php foreach ([
                'gross_revenue' => '收款金额',
                'refund_amount' => '已确认退款',
                'net_revenue' => '净额',
                'avg_order_value' => '平均支付金额',
            ] as $key => $label): ?>
                <div class="stat-row">
                    <span class="stat-label"><?php echo $label; ?></span>
                    <span class="stat-value"><?php echo $formatMetric($business_stats['revenue'][$key], 2, '¥'); ?></span>
                </div>
            <?php endforeach; ?>
            <p>按支付时间选取订单。退款按这些订单的当前状态计算，待确认退款仍计入净额。</p>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-user-tag" aria-hidden="true"></i> 邀请码使用</h3>
        </div>
        <div class="card-body">
            <?php foreach ([
                'used_codes' => '用码数',
                'identified_users' => '可识别的用码人数',
                'unidentified_codes' => '无法关联账号的用码数',
                'free_codes_used' => '用码中含免费赠码',
                'free_codes_issued' => '发放的免费赠码',
            ] as $key => $label): ?>
                <div class="stat-row">
                    <span class="stat-label"><?php echo $label; ?></span>
                    <span class="stat-value"><?php echo $formatMetric($business_stats['user_value'][$key]); ?></span>
                </div>
            <?php endforeach; ?>
            <p>用码按使用时间统计，赠码发放按创建时间统计。现有订单无法确认付款人数。</p>
        </div>
    </div>

    <!-- 内容质量 -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fas fa-star"></i> 内容质量
            </h3>
        </div>
        <div class="card-body">
            <div class="stat-row">
                <span class="stat-label">总帖子：</span>
                <span class="stat-value"><?php echo $formatMetric($business_stats['content_quality']['total_threads']); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">高级帖：</span>
                <span class="stat-value text-warning"><?php echo $formatMetric($business_stats['content_quality']['premium_threads']); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">高级帖占比：</span>
                <span class="stat-value text-primary"><?php echo $formatMetric($business_stats['content_quality']['premium_rate'], 1, '', '%'); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">回复数 / 帖子数：</span>
                <span class="stat-value"><?php echo $formatMetric($business_stats['content_quality']['avg_replies_per_thread'], 1); ?></span>
            </div>
        </div>
    </div>
    
    <!-- 运营效率 -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fas fa-tachometer-alt"></i> 运营效率
            </h3>
        </div>
        <div class="card-body">
            <div class="stat-row">
                <span class="stat-label">当前待审核帖子：</span>
                <span class="stat-value text-danger"><?php echo $formatMetric($business_stats['operation_efficiency']['pending_threads']); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">当前待审核回复：</span>
                <span class="stat-value text-danger"><?php echo $formatMetric($business_stats['operation_efficiency']['pending_replies']); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">正常帖占正常和拒绝帖比例（累计）：</span>
                <span class="stat-value text-success"><?php echo $formatMetric($business_stats['operation_efficiency']['approval_rate'], 1, '', '%'); ?></span>
            </div>
            <div class="stat-row">
                <span class="stat-label">期间发帖或回复人数：</span>
                <span class="stat-value text-info"><?php echo $formatMetric($business_stats['operation_efficiency']['active_users']); ?></span>
            </div>
        </div>
    </div>
    
</div>

<!-- 收入趋势图表（仅显示订单数据）-->
<?php if ($period !== 'total' && !empty($trend_data['dates']) && !in_array(null, $stats, true)): ?>
<div class="row" style="margin-bottom: 20px;">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">
                    <i class="fas fa-chart-pie"></i> 内容分布
                </h3>
            </div>
            <div class="card-body">
                <canvas id="contentPieChart" style="height: 250px;"></canvas>
            </div>
        </div>
    </div>
    
    <div class="col-md-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">
                    <i class="fas fa-chart-bar"></i> 数据对比
                </h3>
            </div>
            <div class="card-body">
                <canvas id="compareBarChart" style="height: 250px;"></canvas>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Chart.js -->
<script src="<?= htmlspecialchars((defined('SUBDIR') ? SUBDIR : '') . '/assets/js/chart.js-3.7.1/chart.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>

<!-- 页面专用样式 -->
<style>
.stat-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 10px 0;
    border-bottom: 1px solid #f0f0f0;
}

.stat-row:last-child {
    border-bottom: none;
}

.stat-label {
    font-size: 14px;
    color: #666;
}

.stat-value {
    font-size: 16px;
    font-weight: 600;
    color: #333;
}

.mb-4 {
    margin-bottom: 1.5rem;
}

.row {
    display: flex;
    flex-wrap: wrap;
    margin-left: -10px;
    margin-right: -10px;
}

.col-md-6 {
    flex: 0 0 50%;
    max-width: 50%;
    padding-left: 10px;
    padding-right: 10px;
}

@media (max-width: 768px) {
    .col-md-6 {
        flex: 0 0 100%;
        max-width: 100%;
        margin-bottom: 20px;
    }
}
</style>

<!-- 图表渲染脚本 -->
<?php if ($period !== 'total' && !empty($trend_data['dates'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // 准备图表数据
    const trendData = {
        dates: <?php echo json_encode($trend_data['dates']); ?>,
        users: <?php echo json_encode($trend_data['users']); ?>,
        threads: <?php echo json_encode($trend_data['threads']); ?>,
        replies: <?php echo json_encode($trend_data['replies']); ?>,
        orders: <?php echo json_encode($trend_data['orders']); ?>
    };
    
    // 格式化日期显示
    const formattedDates = trendData.dates.map(date => {
        const d = new Date(date);
        return (d.getMonth() + 1) + '/' + d.getDate();
    });
    
    // 创建趋势图表
    const ctx = document.getElementById('trendChart').getContext('2d');
    const trendChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: formattedDates,
            datasets: [
                {
                    label: '用户注册',
                    data: trendData.users,
                    borderColor: '#3498db',
                    backgroundColor: 'rgba(52, 152, 219, 0.1)',
                    tension: 0.4,
                    fill: true
                },
                {
                    label: '帖子发布',
                    data: trendData.threads,
                    borderColor: '#2ecc71',
                    backgroundColor: 'rgba(46, 204, 113, 0.1)',
                    tension: 0.4,
                    fill: true
                },
                {
                    label: '回复数',
                    data: trendData.replies,
                    borderColor: '#f39c12',
                    backgroundColor: 'rgba(243, 156, 18, 0.1)',
                    tension: 0.4,
                    fill: true
                },
                {
                    label: '支付笔数',
                    data: trendData.orders,
                    borderColor: '#e74c3c',
                    backgroundColor: 'rgba(231, 76, 60, 0.1)',
                    tension: 0.4,
                    fill: true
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
                        font: {
                            size: 12
                        }
                    }
                },
                title: {
                    display: true,
                    text: '<?php 
                        $titles = [
                            'today' => '今日数据趋势',
                            'week' => '近7天数据趋势',
                            'month' => '近30天数据趋势'
                        ];
                        echo $titles[$period] ?? '数据趋势';
                    ?>',
                    font: {
                        size: 16,
                        weight: 'bold'
                    },
                    padding: {
                        top: 10,
                        bottom: 20
                    }
                },
                tooltip: {
                    backgroundColor: 'rgba(0, 0, 0, 0.8)',
                    padding: 12,
                    titleFont: {
                        size: 14
                    },
                    bodyFont: {
                        size: 13
                    },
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
                    ticks: {
                        precision: 0
                    },
                    grid: {
                        color: 'rgba(0, 0, 0, 0.05)'
                    }
                },
                x: {
                    grid: {
                        display: false
                    }
                }
            }
        }
    });
    
    // 创建饼图 - 内容分布
    if (!document.getElementById('contentPieChart')) return;
    const pieCtx = document.getElementById('contentPieChart').getContext('2d');
    const contentPieChart = new Chart(pieCtx, {
        type: 'doughnut',
        data: {
            labels: ['帖子', '回复'],
            datasets: [{
                data: [
                    <?php echo json_encode($stats['threads']); ?>,
                    <?php echo json_encode($stats['replies']); ?>
                ],
                backgroundColor: [
                    'rgba(46, 204, 113, 0.8)',
                    'rgba(243, 156, 18, 0.8)'
                ],
                borderColor: [
                    '#2ecc71',
                    '#f39c12'
                ],
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: {
                        padding: 15,
                        font: {
                            size: 13
                        }
                    }
                },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            const total = context.dataset.data.reduce((a, b) => a + b, 0);
                            const percentage = total ? ((context.parsed / total) * 100).toFixed(1) : '0.0';
                            return context.label + ': ' + context.parsed + ' (' + percentage + '%)';
                        }
                    }
                }
            }
        }
    });
    
    // 创建柱状图 - 数据对比
    const barCtx = document.getElementById('compareBarChart').getContext('2d');
    const compareBarChart = new Chart(barCtx, {
        type: 'bar',
        data: {
            labels: ['用户', '帖子', '回复', '支付笔数'],
            datasets: [{
                label: '数量',
                data: [
                    <?php echo json_encode($stats['users']); ?>,
                    <?php echo json_encode($stats['threads']); ?>,
                    <?php echo json_encode($stats['replies']); ?>,
                    <?php echo json_encode($stats['orders']); ?>
                ],
                backgroundColor: [
                    'rgba(52, 152, 219, 0.7)',
                    'rgba(46, 204, 113, 0.7)',
                    'rgba(243, 156, 18, 0.7)',
                    'rgba(231, 76, 60, 0.7)'
                ],
                borderColor: [
                    '#3498db',
                    '#2ecc71',
                    '#f39c12',
                    '#e74c3c'
                ],
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: false
                },
                tooltip: {
                    backgroundColor: 'rgba(0, 0, 0, 0.8)',
                    padding: 12
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        precision: 0
                    },
                    grid: {
                        color: 'rgba(0, 0, 0, 0.05)'
                    }
                },
                x: {
                    grid: {
                        display: false
                    }
                }
            }
        }
    });
});
</script>
<?php endif; ?>
