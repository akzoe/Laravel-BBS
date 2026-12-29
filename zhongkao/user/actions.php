<?php
/**
 * 用户中心操作处理
 */

// 确保只能通过 POST 访问
if (!defined('MVP_INIT') || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    exit('Access denied');
}

// 处理不同的操作
switch ($action) {
    case 'update_profile':
        $choice = $_POST['avatar'] ?? '';
        if (!is_string($choice) || !array_key_exists($choice, $avatarChoices)) {
            $error = '请从列表中选择头像。';
            break;
        }
        $avatar = $avatarChoices[$choice];
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE users SET avatar_url = ? WHERE id = ? AND status = 'active'");
        $stmt->execute([$avatar, $current_user['id']]);
        $stmt = $pdo->prepare("SELECT avatar_url FROM users WHERE id = ? AND status = 'active'");
        $stmt->execute([$current_user['id']]);
        if ($stmt->fetchColumn() !== $avatar) {
            $pdo->rollBack();
            $error = '头像未保存，请稍后重试。';
            break;
        }
        $pdo->commit();
        $current_user['avatar_url'] = $avatar;
        $message = '头像已保存';

        break;
        
    case 'change_password':
        $old_password = $_POST['old_password'] ?? '';
        $new_password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        
        if (!is_string($old_password) || !is_string($new_password) || $old_password === '' || $new_password === '') {
            $error = '请填写完整信息';
        } elseif ($new_password !== $confirm_password) {
            $error = '两次输入的新密码不一致';
        } elseif (!isValidPassword($new_password)) {
            $error = '新密码至少需要 ' . max(6, (int) PASSWORD_MIN_LENGTH) . ' 个字符。';
        } else {
            $password_valid = forumPasswordVerify($old_password, $current_user['password']);
            
            if ($password_valid) {
                $pdo = getDatabase();
                $new_hash = forumPasswordHash($new_password);
                $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ? AND BINARY password = ? AND status = 'active'");
                if (is_string($new_hash) && $new_hash !== '' && $stmt->execute([$new_hash, $current_user['id'], $current_user['password']]) && $stmt->rowCount() === 1) {
                    $message = '密码修改成功';
                    writeLog("用户修改密码", 'info', ['user_id' => $current_user['id']]);
                } else {
                    $error = '密码修改失败';
                }
            } else {
                $error = '原密码错误';
            }
        }
        break;
        
    default:
        $error = '未知操作';
        break;
}

