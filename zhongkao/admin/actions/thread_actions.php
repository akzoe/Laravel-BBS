<?php
/**
 * 帖子管理业务逻辑
 */

require_once __DIR__ . '/../includes/action-bootstrap.php';

$action = $_POST['action'] ?? '';
$pdo = getDatabase();
if (!$pdo) jsonResponse(false, '数据库连接失败');

switch ($action) {
    case 'approve_thread':
    case 'reject_thread':
    case 'delete_thread':
    case 'restore_thread':
    case 'batch_approve_threads':
    case 'batch_delete_threads':
    case 'empty_trash_threads':
        require_once __DIR__ . '/../includes/moderation.php';
        adminContentAction($pdo, 'thread', $action, (int)$current_user['id']);
        break;

    case 'toggle_lock':
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        $locked = $_POST['locked'] ?? null;
        if ($id < 1 || !in_array($locked, ['0', '1'], true)) {
            jsonResponse(false, '请指定帖子和目标锁定状态。');
        }
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE threads SET is_locked = ?, updated_at = updated_at
                                   WHERE id = ? AND status = 'normal' AND is_locked = ?");
            $stmt->execute([$locked, $id, 1 - (int)$locked]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                jsonResponse(false, '帖子不存在或状态已变更，请刷新核对。');
            }
            if (!logAdminAction($action, 'thread', $id, ['is_locked' => (int)$locked])) {
                throw new RuntimeException('无法记录锁帖操作。');
            }
            $pdo->commit();
            jsonResponse(true, $locked === '1' ? '已锁帖，暂停回复。' : '已解锁，允许回复。');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(false, '未能保存锁帖状态，请刷新后重试。');
        }
        break;

    case 'update_thread':
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$id) jsonResponse(false, '无效的帖子ID');
        
        $title = trim($_POST['title'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $hidden_content = trim($_POST['hidden_content'] ?? '');
        $category_id = filter_var($_POST['category_id'] ?? 0, FILTER_VALIDATE_INT);
        
        if (empty($title)) jsonResponse(false, '标题不能为空');
        if (empty($content)) jsonResponse(false, '内容不能为空');
        if ($category_id <= 0) jsonResponse(false, '请选择栏目');
        
        try {
            // 只保存Markdown，不再保存HTML（HTML在显示时动态渲染）
            $sql = "UPDATE threads SET title = ?, content = ?, category_id = ?";
            $params = [$title, $content, $category_id];
            
            // 处理隐藏内容
            if (!empty($hidden_content)) {
                    $sql .= ", hidden_content = ?";
                    $params[] = $hidden_content;
            } else {
                $sql .= ", hidden_content = NULL";
            }
            
            $sql .= " WHERE id = ?";
            $params[] = $id;
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            logAdminAction('update_thread', 'thread', $id, ['title' => $title, 'has_hidden' => !empty($hidden_content)]);
            jsonResponse(true, '帖子已更新');
        } catch (Exception $e) {
            writeLog('更新帖子失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '更新失败');
        }
        break;
    
    case 'get_thread_data':
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$id) jsonResponse(false, '无效的帖子ID');
        
        try {
            $stmt = $pdo->prepare("SELECT content, hidden_content FROM threads WHERE id = ?");
            $stmt->execute([$id]);
            $thread = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($thread) {
                jsonResponse(true, '数据获取成功', [
                    'content' => $thread['content'] ?? '',
                    'hidden_content' => $thread['hidden_content'] ?? '',
                ]);
            } else {
                jsonResponse(false, '帖子不存在');
            }
        } catch (PDOException $e) {
            writeLog('获取帖子数据失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '获取数据失败');
        }
        break;
    
    default:
        jsonResponse(false, '未知操作');
}
