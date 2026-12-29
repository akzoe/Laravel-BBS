<?php
/**
 * 用户管理业务逻辑
 * 处理用户相关操作
 */

require_once __DIR__ . '/../includes/action-bootstrap.php';

$action = $_POST['action'] ?? '';
$pdo = getDatabase();

if (!$pdo) {
    jsonResponse(false, '数据库连接失败');
}

switch ($action) {
    case 'ban_user':
        $user_id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$user_id) {
            jsonResponse(false, '无效的用户ID');
        }
        
        try {
            $stmt = $pdo->prepare("UPDATE users SET status = 'banned' WHERE id = ? AND role != 'admin'");
            $result = $stmt->execute([$user_id]);
            
            if ($result && $stmt->rowCount() === 1) {
                logAdminAction('ban_user', 'user', $user_id, ['user_id' => $user_id]);
                jsonResponse(true, '用户已封禁');
            } else {
                jsonResponse(false, '封禁失败');
            }
        } catch (PDOException $e) {
            writeLog('封禁用户失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '操作失败');
        }
        break;
    
    case 'unban_user':
        $user_id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$user_id) {
            jsonResponse(false, '无效的用户ID');
        }
        
        try {
            $stmt = $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ? AND status = 'banned'");
            $result = $stmt->execute([$user_id]);
            
            if ($result && $stmt->rowCount() === 1) {
                logAdminAction('unban_user', 'user', $user_id, ['user_id' => $user_id]);
                jsonResponse(true, '用户已解封');
            } else {
                jsonResponse(false, '解封失败');
            }
        } catch (PDOException $e) {
            writeLog('解封用户失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '操作失败');
        }
        break;
    
    case 'delete_user':
        $user_id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$user_id) {
            jsonResponse(false, '无效的用户ID');
        }
        
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$user_id]);
            $role = $stmt->fetchColumn();
            if ($role === false || $role === 'admin') {
                $pdo->rollBack();
                jsonResponse(false, $role === false ? '用户不存在' : '不能删除管理员账号');
            }
            foreach (['threads', 'replies', 'user_stats', 'operation_logs', 'moderation_logs'] as $table) {
                $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE user_id = ? LIMIT 1");
                $stmt->execute([$user_id]);
                if ($stmt->fetchColumn() !== false) {
                    $pdo->rollBack();
                    jsonResponse(false, '用户仍有关联内容或日志，不能删除。');
                }
            }
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$user_id]);
            $pdo->commit();
            
            logAdminAction('delete_user', 'user', $user_id, ['user_id' => $user_id]);
            jsonResponse(true, '用户已删除');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (($e->errorInfo[1] ?? null) === 1451) {
                jsonResponse(false, '用户仍有关联内容或日志，不能删除。');
            }
            writeLog('删除用户失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '删除失败');
        }
        break;
    
    case 'update_user':
        $user_id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$user_id) {
            jsonResponse(false, '无效的用户ID');
        }
        
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $role = $_POST['role'] ?? '';
        $status = $_POST['status'] ?? '';
        $credit_score = filter_var($_POST['credit_score'] ?? null, FILTER_VALIDATE_INT);
        
        // 验证数据
        if ($username === '' || mb_strlen($username, 'UTF-8') > 32) {
            jsonResponse(false, '用户名应为 1 到 32 个字符');
        }
        if ($credit_score === false || $credit_score < -2147483648 || $credit_score > 2147483647) {
            jsonResponse(false, '积分必须是有效的整数');
        }

        if (!in_array($role, ['user', 'admin', 'moderator'], true)) {
            jsonResponse(false, '无效的角色');
        }
        
        if (!in_array($status, ['active', 'banned', 'pending'], true)) {
            jsonResponse(false, '无效的状态');
        }
        
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$user_id]);
            if (!$stmt->fetchColumn()) {
                $pdo->rollBack();
                jsonResponse(false, '用户不存在');
            }

            // 检查用户名是否被其他用户占用
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $stmt->execute([$username, $user_id]);
            if ($stmt->fetch()) {
                $pdo->rollBack();
                jsonResponse(false, '用户名已被占用');
            }
            
            $stmt = $pdo->prepare("UPDATE users SET username = ?, role = ?, status = ?, credit_score = ? WHERE id = ?");
            $result = $stmt->execute([$username, $role, $status, $credit_score, $user_id]);

            if ($result) {
                $pdo->commit();
                logAdminAction('update_user', 'user', $user_id, [
                    'username' => $username,
                    'role' => $role,
                    'status' => $status,
                    'credit_score' => $credit_score
                ]);
                jsonResponse(true, '用户信息已更新');
            } else {
                $pdo->rollBack();
                jsonResponse(false, '更新失败');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            writeLog('更新用户失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '操作失败');
        }
        break;
    
    case 'batch_ban_users':
        $ids = $_POST['ids'] ?? [];
        if (empty($ids)) {
            header('Location: ?page=users&error=' . urlencode('请选择要操作的用户'));
            exit;
        }
        
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("UPDATE users SET status = 'banned' WHERE id IN ($placeholders) AND role != 'admin'");
            $result = $stmt->execute($ids);
            
            if ($result) {
                $count = $stmt->rowCount();
                logAdminAction('batch_ban_users', 'user', 0, ['count' => $count, 'ids' => $ids]);
                header('Location: ?page=users&message=' . urlencode("已封禁 {$count} 个用户。"));
            } else {
                header('Location: ?page=users&error=' . urlencode('批量封禁失败'));
            }
        } catch (PDOException $e) {
            writeLog('批量封禁用户失败', 'error', ['error' => $e->getMessage()]);
            header('Location: ?page=users&error=' . urlencode('操作失败'));
        }
        exit;
        break;
    
    default:
        jsonResponse(false, '未知操作');
}
