<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 写入日志
 * @param string $message 日志消息
 * @param string $level 日志级别 (debug, info, warning, error)
 * @param array $context 上下文数据
 */
function writeLog($message, $level = 'info', $context = []) {
    // 生产环境跳过 debug 级别日志
    // 通过环境变量 DEBUG_MODE 控制是否记录 debug 日志
    $debug_mode = env('DEBUG_MODE', 'false') === 'true';
    
    if (!$debug_mode && $level === 'debug') {
        return; // 生产环境不记录 debug 级别日志
    }
    
    $log_file = SITE_LOG_DIR . date('Y-m-d') . '.log';

    // 过滤敏感信息
    $filtered_context = filterSensitiveData($context);
    
    $timestamp = date('Y-m-d H:i:s');
    $context_str = empty($filtered_context) ? '' : ' ' . json_encode($filtered_context, JSON_UNESCAPED_UNICODE);
    $log_entry = "[{$timestamp}] [{$level}] {$message}{$context_str}" . PHP_EOL;
    
    file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);
}

/**
 * 过滤敏感数据，防止敏感信息泄露到日志中
 * @param array $data 原始数据
 * @return array 过滤后的数据
 */
function filterSensitiveData($data) {
    if (!is_array($data)) {
        return $data;
    }
    
    // 定义敏感字段关键词
    $sensitive_keys = [
        'password', 'passwd', 'pwd',
        'private_key', 'privatekey', 'rsa_private_key',
        'public_key', 'publickey', 'rsa_public_key', 
        'secret', 'app_secret', 'api_secret',
        'token', 'access_token', 'refresh_token',
        'key', 'api_key', 'app_key', 'mch_key',
        'cert', 'certificate', 'cert_password',
        'sign', 'signature', 'auth_code',
        'openid', 'unionid',
        'invite', 'invite_code'
    ];
    
    $filtered = [];
    foreach ($data as $key => $value) {
        $key_lower = strtolower($key);
        $is_sensitive = false;
        
        foreach ($sensitive_keys as $sensitive_key) {
            if (strpos($key_lower, $sensitive_key) !== false) {
                $is_sensitive = true;
                break;
            }
        }
        
        if ($is_sensitive) {
            $filtered[$key] = '***';
        } else if (is_array($value)) {
            $filtered[$key] = filterSensitiveData($value);
        } else {
            $filtered[$key] = $value;
        }
    }
    
    return $filtered;
}

/**
 * 获取日志目录中的所有日志文件
 * @return array
 */
function getLogFiles() {
    $log_dir = SITE_LOG_DIR;
    $files = [];
    
    if (!is_dir($log_dir)) {
        return $files;
    }
    
    $dir_items = scandir($log_dir);
    foreach ($dir_items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        
        $file_path = $log_dir . $item;
        $ext = pathinfo($item, PATHINFO_EXTENSION);
        
        // 支持 .log 和 .gz 文件
        if (is_file($file_path) && ($ext === 'log' || $ext === 'gz')) {
            $mtime = filemtime($file_path);
            $files[] = [
                'name' => $item,
                'path' => $file_path,
                'size' => filesize($file_path),
                'mtime' => $mtime,
                'modified' => $mtime,
                'active' => isActiveLog($item),
                'age_days' => floor((time() - $mtime) / 86400),
                'is_compressed' => ($ext === 'gz')
            ];
        }
    }
    
    // 按修改时间倒序排列
    usort($files, function($a, $b) {
        return $b['modified'] - $a['modified'];
    });
    
    return $files;
}

/**
 * 压缩日志文件
 * @param string $filename 文件名
 * @return array 压缩结果
 */
function compressLogFile($filename) {
    $path = SITE_LOG_DIR . $filename;
    $archive = $path . '.gz';
    $result = ['success' => false, 'message' => '', 'original_size' => 0, 'compressed_size' => 0, 'ratio' => 0];
    if (!is_file($path) || !str_ends_with($filename, '.log') || isActiveLog($filename)) {
        $result['message'] = '只能压缩已停止写入的日志。';
        return $result;
    }
    if (file_exists($archive)) {
        $result['message'] = '压缩文件已存在';
        return $result;
    }

    $source = fopen($path, 'rb');
    $temp = null;
    $output = null;
    try {
        if (!$source || !flock($source, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('日志正在使用或无法读取。');
        }
        $size = fstat($source)['size'];
        if (!$size) {
            throw new RuntimeException('空日志无需压缩。');
        }
        $result['original_size'] = $size;
        $temp = tempnam(SITE_LOG_DIR, 'archive-');
        $output = $temp ? gzopen($temp, 'wb6') : false;
        if (!$output || stream_copy_to_stream($source, $output) !== $size || !gzclose($output)) {
            throw new RuntimeException('写入压缩文件失败。');
        }
        $expected = hash_file('sha256', $path);
        if (!$expected || hash_file('sha256', 'compress.zlib://' . $temp) !== $expected) {
            throw new RuntimeException('压缩文件校验失败。');
        }
        if (!link($temp, $archive)) {
            throw new RuntimeException('无法保存压缩文件。');
        }
        $result['compressed_size'] = filesize($archive);
        $result['ratio'] = round((1 - $result['compressed_size'] / $size) * 100, 1);
        if (!unlink($path)) {
            throw new RuntimeException('压缩文件已保存，原文件未删除。');
        }
        $result['success'] = true;
        $result['message'] = '压缩成功';
    } catch (Throwable $error) {
        $result['message'] = $error->getMessage();
    } finally {
        if (is_resource($output)) gzclose($output);
        if (is_resource($source)) fclose($source);
        if ($temp) unlink($temp);
    }
    writeLog('压缩日志文件', $result['success'] ? 'info' : 'error', ['file' => $filename] + $result);
    return $result;
}

function isActiveLog($filename) {
    return $filename === date('Y-m-d') . '.log' || $filename === 'php_errors.log';
}

/**
 * 删除单个日志文件
 * @param string $filename 文件名
 * @return array 删除结果
 */
function deleteLogFile($filename) {
    $log_dir = SITE_LOG_DIR;
    $file_path = $log_dir . $filename;
    
    $result = [
        'success' => false,
        'message' => '',
        'freed_space' => 0
    ];
    
    if (!file_exists($file_path)) {
        $result['message'] = '文件不存在';
        return $result;
    }
    
    if (isActiveLog($filename)) {
        $result['message'] = '不能删除正在写入的日志。';
        return $result;
    }
    
    try {
        $result['freed_space'] = filesize($file_path);
        
        if (unlink($file_path)) {
            $result['success'] = true;
            $result['message'] = '删除成功';
            
            writeLog('删除日志文件', 'info', [
                'file' => $filename,
                'size' => $result['freed_space']
            ]);
        } else {
            $result['message'] = '删除失败';
        }
    } catch (Exception $e) {
        $result['message'] = '删除失败: ' . $e->getMessage();
        writeLog('删除日志文件失败', 'error', [
            'file' => $filename,
            'error' => $e->getMessage()
        ]);
    }
    
    return $result;
}

/**
 * 下载日志文件
 * @param string $filename 文件名
 */
function downloadLogFile($filename) {
    $log_dir = SITE_LOG_DIR;
    $file_path = $log_dir . $filename;
    
    if (!file_exists($file_path)) {
        die('文件不存在');
    }
    
    // 安全检查：只允许下载 .log 和 .gz 文件
    $ext = pathinfo($filename, PATHINFO_EXTENSION);
    if (!in_array($ext, ['log', 'gz'])) {
        die('不允许下载此类型文件');
    }
    
    // 设置下载头
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($file_path));
    header('Pragma: no-cache');
    header('Expires: 0');
    
    readfile($file_path);
    exit;
}

/**
 * 清理旧日志文件
 * @param int $days 保留最近N天的日志
 * @return array 清理结果
 */
function cleanOldLogs($days = 30) {
    $log_dir = SITE_LOG_DIR;
    $result = [
        'success' => true,
        'deleted_count' => 0,
        'freed_space' => 0,
        'errors' => []
    ];
    
    if (!is_dir($log_dir)) {
        $result['success'] = false;
        $result['errors'][] = '日志目录不存在';
        return $result;
    }
    
    $cutoff_time = time() - ($days * 86400);
    $dir_items = scandir($log_dir);
    
    foreach ($dir_items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        
        $file_path = $log_dir . $item;
        if (!isActiveLog($item) && is_file($file_path) && pathinfo($item, PATHINFO_EXTENSION) === 'log') {
            $file_time = filemtime($file_path);
            if ($file_time < $cutoff_time) {
                $file_size = filesize($file_path);
                if (unlink($file_path)) {
                    $result['deleted_count']++;
                    $result['freed_space'] += $file_size;
                } else {
                    $result['errors'][] = "无法删除文件: $item";
                }
            }
        }
    }
    
    if (!empty($result['errors'])) {
        $result['success'] = false;
    }
    
    return $result;
}
