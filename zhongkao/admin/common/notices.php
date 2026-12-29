<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * 显示成功消息
 * @param string $message
 * @return string HTML
 */
function showSuccessMessage($message) {
    return '<div class="alert alert-success"><i class="fas fa-check-circle"></i> ' . safeOutput($message) . '</div>';
}

/**
 * 显示错误消息
 * @param string $message
 * @return string HTML
 */
function showErrorMessage($message) {
    return '<div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> ' . safeOutput($message) . '</div>';
}
