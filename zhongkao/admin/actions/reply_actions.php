<?php
require_once __DIR__ . '/../includes/action-bootstrap.php';
require_once __DIR__ . '/../includes/moderation.php';

$action = $_POST['action'] ?? '';
$pdo = getDatabase();
if (!$pdo) jsonResponse(false, '数据库连接失败');

switch ($action) {
    case 'approve_reply':
    case 'reject_reply':
    case 'delete_reply':
    case 'batch_approve_replies':
    case 'batch_delete_replies':
    case 'empty_trash_replies':
        adminContentAction($pdo, 'reply', $action, (int)$current_user['id']);
        break;
    default:
        jsonResponse(false, '未知操作');
}
