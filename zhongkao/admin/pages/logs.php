<?php
/**
 * 日志管理页面
 * 
 * 功能：
 * - 显示系统日志文件列表
 * - 下载日志文件
 * - 压缩日志文件（.log → .log.gz）
 * - 删除日志文件
 * - 批量清理旧日志
 * 
 * 安全措施：
 * - ADMIN_INIT 常量验证
 * - XSS 防护（htmlspecialchars + safeOutput）
 * - CSRF 保护（adminAjax 自动处理）
 * - 文件类型白名单（.log, .gz）
 * 
 * @version 2.0
 * @date 2025-10-14
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// ============================================================
// 数据准备
// ============================================================

// 获取日志文件列表
$log_files = getLogFiles();
$total_size = array_sum(array_column($log_files, 'size'));
$total_count = count($log_files);

// 统计分类
$normal_logs = array_filter($log_files, fn($f) => !$f['is_compressed']);
$compressed_logs = array_filter($log_files, fn($f) => $f['is_compressed']);

?>

<!-- 页面标题 -->
<div class="page-header">
    <h1>
        <i class="fas fa-file-alt"></i> 日志管理
    </h1>
</div>

<!-- 统计信息 -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-icon blue">
            <i class="fas fa-file-alt"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $total_count; ?></h3>
            <p>日志文件总数</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon green">
            <i class="fas fa-hdd"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo formatFileSize($total_size); ?></h3>
            <p>占用空间</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon orange">
            <i class="fas fa-file-archive"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo count($compressed_logs); ?></h3>
            <p>已压缩文件</p>
        </div>
    </div>
</div>

<!-- 日志文件列表 -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">
            日志文件列表
        </h3>
        <div class="page-actions">
            <button onclick="cleanOldLogs(1)" class="btn btn-danger btn-sm" title="删除1天前的日志">
                <i class="fas fa-fire"></i> 清理1天前
            </button>
            <button onclick="cleanOldLogs(7)" class="btn btn-warning btn-sm" title="删除7天前的日志">
                <i class="fas fa-broom"></i> 清理7天前
            </button>
            <button onclick="cleanOldLogs(30)" class="btn btn-secondary btn-sm" title="删除30天前的日志">
                <i class="fas fa-calendar-alt"></i> 清理30天前
            </button>
        </div>
    </div>
    
    <div class="card-body">
        <?php if (empty($log_files)): ?>
            <!-- 空状态 -->
            <div class="text-center py-4">
                <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                <p class="text-muted">暂无日志文件</p>
            </div>
        <?php else: ?>
            <!-- 数据表格 -->
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th width="40%">文件名</th>
                            <th width="15%">大小</th>
                            <th width="10%">天数</th>
                            <th width="20%">修改时间</th>
                            <th width="15%">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($log_files as $file): ?>
                            <tr>
                                <!-- 文件名 -->
                                <td>
                                    <?php if ($file['is_compressed']): ?>
                                        <i class="fas fa-file-archive" style="color: #ff9800;"></i>
                                    <?php else: ?>
                                        <i class="fas fa-file-alt" style="color: #2196f3;"></i>
                                    <?php endif; ?>
                                    <code><?php echo safeOutput($file['name']); ?></code>
                                </td>
                                
                                <!-- 文件大小 -->
                                <td>
                                    <?php echo formatFileSize($file['size']); ?>
                                </td>
                                
                                <!-- 文件天数 -->
                                <td>
                                    <?php if ($file['age_days'] == 0): ?>
                                        <span class="badge badge-success">今天</span>
                                    <?php elseif ($file['age_days'] <= 7): ?>
                                        <span class="badge badge-info"><?php echo $file['age_days']; ?> 天</span>
                                    <?php elseif ($file['age_days'] <= 30): ?>
                                        <span class="badge badge-warning"><?php echo $file['age_days']; ?> 天</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger"><?php echo $file['age_days']; ?> 天</span>
                                    <?php endif; ?>
                                </td>
                                
                                <!-- 修改时间 -->
                                <td>
                                    <?php echo date('Y-m-d H:i:s', $file['modified']); ?>
                                </td>
                                
                                <!-- 操作按钮 -->
                                <td>
                                    <div class="action-buttons">
                                        <!-- 下载 -->
                                        <button 
                                            class="btn btn-primary btn-sm" 
                                            data-file="<?= safeOutput($file['name']) ?>" onclick="downloadLog(this.dataset.file)"
                                            title="下载此文件">
                                            <i class="fas fa-download"></i> 下载
                                        </button>
                                        
                                        <!-- 压缩（仅未压缩文件） -->
                                        <?php if (!$file['active'] && !$file['is_compressed']): ?>
                                            <button 
                                                class="btn btn-info btn-sm" 
                                                data-file="<?= safeOutput($file['name']) ?>" onclick="compressLog(this.dataset.file)"
                                                title="压缩此文件">
                                                <i class="fas fa-file-archive"></i> 压缩
                                            </button>
                                        <?php endif; ?>
                                        
                                        <?php if (!$file['active']): ?>
                                        <button 
                                            class="btn btn-danger btn-sm" 
                                            data-file="<?= safeOutput($file['name']) ?>" onclick="deleteLog(this.dataset.file)"
                                            title="删除此文件">
                                            <i class="fas fa-trash-alt"></i> 删除
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
/**
 * 日志管理 JavaScript 模块
 * 
 * 职责：
 * - 处理用户交互
 * - AJAX 请求封装
 * - 操作反馈展示
 */

function reloadLogList(result) {
    if (result.success) setTimeout(() => location.reload(), 1000);
}

/**
 * 下载日志文件
 * @param {string} name 文件名
 */
function downloadLog(name) {
    if (!name) {
        showMessage('error', '文件名不能为空');
        return;
    }
    
    // 使用 GET 请求下载文件
    const url = '?page=logs&action=download_log&file=' + encodeURIComponent(name);
    window.open(url, '_blank');
}

/**
 * 压缩日志文件
 * @param {string} name 文件名
 */
function compressLog(name) {
    if (!name) {
        showMessage('error', '文件名不能为空');
        return;
    }
    
    // 二次确认
    if (!confirm('确定要压缩此日志文件吗？\n\n注意：压缩后原文件将被删除。')) {
        return;
    }
    
    // 显示进度
    showMessage('info', '正在压缩 ' + name + '...');
    
    adminAjax('compress_log', {file: name}, reloadLogList);
}

/**
 * 删除日志文件
 * @param {string} name 文件名
 */
function deleteLog(name) {
    if (!name) {
        showMessage('error', '文件名不能为空');
        return;
    }
    
    // 二次确认
    if (!confirm('确定要删除此日志文件吗？\n\n警告：此操作不可恢复！')) {
        return;
    }
    
    // 显示进度
    showMessage('info', '正在删除 ' + name + '...');
    
    adminAjax('delete_log', {file: name}, reloadLogList);
}

/**
 * 清理旧日志
 * @param {number} days 保留最近N天的日志
 */
function cleanOldLogs(days) {
    // 参数验证
    days = parseInt(days);
    if (isNaN(days) || days < 1) {
        showMessage('error', '无效的天数参数');
        return;
    }
    
    // 根据天数显示不同的提示
    let warningText = '';
    if (days === 1) {
        warningText = '确定要清理1天前的日志吗？\n\n警告：这将删除昨天及更早的所有日志！';
    } else if (days === 7) {
        warningText = '确定要清理7天前的日志吗？\n\n警告：这将删除一周前及更早的所有日志！';
    } else if (days === 30) {
        warningText = '确定要清理30天前的日志吗？\n\n建议：这是推荐的清理周期。';
    } else {
        warningText = `确定要清理${days}天前的日志吗？\n\n警告：此操作不可恢复！`;
    }
    
    // 二次确认
    if (!confirm(warningText)) {
        return;
    }
    
    // 显示进度
    showMessage('info', `正在清理${days}天前的日志，请稍候...`);
    
    adminAjax('clean_old_logs', {days}, reloadLogList);
}
</script>

