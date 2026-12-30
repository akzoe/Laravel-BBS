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

    case 'get_thread_data':
    case 'update_thread':
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if ($id < 1) jsonResponse(false, '无效的帖子ID');

        $readEdit = static function (bool $lock) use ($pdo, $id): ?array {
            $stmt = $pdo->prepare("SELECT id, title, category_id, content, hidden_content, status, updated_at
                FROM threads WHERE id = ? AND status <> 'deleted'" . ($lock ? ' FOR UPDATE' : ''));
            $stmt->execute([$id]);
            $thread = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$thread) return null;

            // updated_at 只有秒级精度，同一秒内的修改也要识别。
            $thread['version'] = hash('sha256', serialize($thread));
            $thread['hidden_content'] ??= '';
            unset($thread['status'], $thread['updated_at']);
            return $thread;
        };

        if ($action === 'get_thread_data') {
            try {
                $thread = $readEdit(false);
            } catch (PDOException $e) {
                writeLog('获取帖子数据失败', 'error', ['error' => $e->getMessage()]);
                jsonResponse(false, '获取数据失败');
            }
            if (!$thread) jsonResponse(false, '帖子不存在或已删除。');
            jsonResponse(true, '数据获取成功', $thread);
        }

        $version = $_POST['version'] ?? null;
        if (!is_string($version) || $version === '') {
            jsonResponse(false, '缺少帖子版本，未保存。请先复制草稿，再重新打开帖子核对。');
        }
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $content = is_string($_POST['content'] ?? null) ? trim($_POST['content']) : '';
        $category_id = filter_var($_POST['category_id'] ?? 0, FILTER_VALIDATE_INT);
        if ($title === '') jsonResponse(false, '标题不能为空');
        if ($content === '') jsonResponse(false, '内容不能为空');
        if ($category_id <= 0) jsonResponse(false, '请选择栏目');
        if (!is_string($_POST['hidden_content'] ?? null)) jsonResponse(false, '请核对隐藏内容。');
        $hidden_content = trim($_POST['hidden_content']);

        try {
            $pdo->beginTransaction();
            $current = $readEdit(true);
            if (!$current || !hash_equals($current['version'], $version)) {
                throw new DomainException('帖子已变更或已删除，未保存。请先复制草稿，再重新打开帖子核对。');
            }
            $stmt = $pdo->prepare('UPDATE threads SET title = ?, content = ?, category_id = ?, hidden_content = ? WHERE id = ?');
            $stmt->execute([$title, $content, $category_id, $hidden_content !== '' ? $hidden_content : null, $id]);
            if (!logAdminAction('update_thread', 'thread', $id, ['title' => $title, 'has_hidden' => $hidden_content !== ''])) {
                throw new RuntimeException('无法记录编辑操作。');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof DomainException) jsonResponse(false, $e->getMessage());
            writeLog('更新帖子失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '更新失败');
        }
        jsonResponse(true, '帖子已更新');
        break;
    
    default:
        jsonResponse(false, '未知操作');
}
