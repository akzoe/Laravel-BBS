<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * JSON 响应
 * @param bool $success
 * @param string $message
 * @param mixed $data
 */
function jsonResponse($success, $message = '', $data = null) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
