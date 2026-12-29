<?php
/**
 * 日志管理操作处理
 * 
 * 处理的操作：
 * - compress_log: 压缩日志文件
 * - delete_log: 删除日志文件
 * - clean_old_logs: 清理旧日志
 * - download_log: 下载日志文件（GET请求）
 * 
 * 安全措施：
 * - ADMIN_INIT 常量验证
 * - basename() 防止目录遍历
 * - 文件类型验证
 * - 输入参数验证
 * 
 * @version 2.0
 * @date 2025-10-14
 */

// 防止直接访问
require_once __DIR__ . '/../includes/action-bootstrap.php';

// ============================================================
// 请求处理
// ============================================================

// 获取操作类型（支持 POST 和 GET）
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ============================================================
// 操作分发
// ============================================================

switch ($action) {
    // --------------------------------------------------------
    // 压缩日志文件
    // --------------------------------------------------------
    case 'compress_log':
        // 参数验证
        $file = basename($_POST['file'] ?? '');
        
        if (empty($file)) {
            jsonResponse(false, '文件名不能为空');
        }
        
        // 执行压缩
        $result = compressLogFile($file);
        
        // 返回结果
        jsonResponse(
            $result['success'],
            $result['message'],
            [
                'original_size' => $result['original_size'],
                'compressed_size' => $result['compressed_size'],
                'ratio' => $result['ratio']
            ]
        );
        break;
    
    // --------------------------------------------------------
    // 删除日志文件
    // --------------------------------------------------------
    case 'delete_log':
        // 参数验证
        $file = basename($_POST['file'] ?? '');
        
        if (empty($file)) {
            jsonResponse(false, '文件名不能为空');
        }
        
        // 执行删除
        $result = deleteLogFile($file);
        
        // 返回结果
        jsonResponse(
            $result['success'],
            $result['message'],
            [
                'freed_space' => $result['freed_space']
            ]
        );
        break;
    
    // --------------------------------------------------------
    // 清理旧日志
    // --------------------------------------------------------
    case 'clean_old_logs':
        // 参数验证
        $days = filter_var($_POST['days'] ?? 30, FILTER_VALIDATE_INT);
        
        if ($days < 1 || $days > 365) {
            jsonResponse(false, '天数必须在 1-365 之间');
        }
        
        // 执行清理
        $result = cleanOldLogs($days);
        
        // 构建消息
        $message = sprintf(
            $result['success'] ? '清理完成，删除 %d 个文件，释放 %s' : '清理未全部完成，已删除 %d 个文件，释放 %s',
            $result['deleted_count'],
            formatFileSize($result['freed_space'])
        );
        
        // 返回结果
        jsonResponse(
            $result['success'],
            $message,
            [
                'deleted_count' => $result['deleted_count'],
                'freed_space' => $result['freed_space'],
                'errors' => $result['errors']
            ]
        );
        break;
    
    // --------------------------------------------------------
    // 下载日志文件（GET 请求）
    // --------------------------------------------------------
    case 'download_log':
        // 参数验证
        $file = basename($_GET['file'] ?? '');
        
        if (empty($file)) {
            die('文件名不能为空');
        }
        
        // 执行下载（此函数会设置 header 并 exit）
        downloadLogFile($file);
        break;
    
    // --------------------------------------------------------
    // 未知操作
    // --------------------------------------------------------
    default:
        jsonResponse(false, '未知的操作类型');
        break;
}

