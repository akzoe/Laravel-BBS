<?php

declare(strict_types=1);

define('ADMIN_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/common/functions.php';

header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    jsonResponse(false, '只允许提交预览表单');
}

if (!is_string($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    jsonResponse(false, '表单验证失败，请重新提交。');
}
require_once __DIR__ . '/common/auth.php';

$markdown = $_POST['markdown'] ?? null;
if (!is_string($markdown)) {
    http_response_code(400);
    jsonResponse(false, '预览内容必须为文本');
}

jsonResponse(true, '', ['html' => renderMarkdown($markdown)]);
