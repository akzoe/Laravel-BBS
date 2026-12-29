<?php
/**
 * 兼容性重定向文件
 * 将旧的 admin.php 访问重定向到新的 admin/ 目录结构
 */

// 获取查询字符串
$query_string = $_SERVER['QUERY_STRING'] ?? '';

// 重定向到新的管理后台
header('Location: admin/index.php' . ($query_string ? '?' . $query_string : ''));
exit;
