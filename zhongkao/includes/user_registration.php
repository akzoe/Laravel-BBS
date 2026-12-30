<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 用户注册函数
 * @param array $data 注册数据
 * @return array 结果数组
 */
function registerUser($data) {
    $pdo = getDatabase();
    if (!$pdo) {
        return ['success' => false, 'error' => '暂时无法注册，请稍后重试。'];
    }

    $username = trim($data['username'] ?? '');
    $password = $data['password'] ?? '';
    $confirm_password = $data['confirm_password'] ?? '';
    $invite_code = trim($data['invite_code'] ?? '');

    if (empty($username) || empty($password) || empty($invite_code)) {
        return ['success' => false, 'error' => '请填写完整信息'];
    }

    if (!isValidUsername($username)) {
        return ['success' => false, 'error' => '用户名须为 3–20 个字符，只能使用英文字母、数字和下划线。'];
    }

    if (!isValidPassword($password)) {
        return ['success' => false, 'error' => '密码至少需要 ' . max(6, (int) PASSWORD_MIN_LENGTH) . ' 个字符。'];
    }

    if ($password !== $confirm_password) {
        return ['success' => false, 'error' => '两次输入的密码不一致'];
    }

    try {
        // Reject unavailable usernames and invites before running Argon2. The
        // atomic UPDATE below still guards the claim against concurrent signups.
        $availability = $pdo->prepare("SELECT
                EXISTS(SELECT 1 FROM users WHERE username = ?) AS username_exists,
                EXISTS(SELECT 1 FROM invite_codes
                    WHERE code = ? AND status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL) AS invite_usable");
        $availability->execute([$username, $invite_code]);
        $availability_state = $availability->fetch(PDO::FETCH_NUM);
        if (!is_array($availability_state) || count($availability_state) !== 2) {
            throw new RuntimeException('注册预检失败');
        }
        [$usernameExists, $inviteUsable] = $availability_state;
        if ($usernameExists) {
            return ['success' => false, 'error' => '用户名已存在'];
        }
        if (!$inviteUsable) {
            return ['success' => false, 'error' => '邀请码无效或已被使用。请核对站点和邀请码，已注册请直接登录。'];
        }

        $passwordHash = forumPasswordHash($password);
        $pdo->beginTransaction();
        try {
            if ($pdo->exec("UPDATE forum_sequences
                SET value = LAST_INSERT_ID(GREATEST(value, (SELECT COALESCE(MAX(user_id), 0) FROM users)) + 1)
                WHERE name = 'user_id'") !== 1) {
                throw new RuntimeException('用户编号未初始化');
            }
            $new_user_id = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
            $claim = $pdo->prepare("UPDATE invite_codes
                SET status = 'used', used_by = ?, recipient_user_id = ?, used_at = NOW()
                WHERE code = ? AND status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL");
            $claim->execute([$username, $new_user_id, $invite_code]);
            if ($claim->rowCount() !== 1) {
                return ['success' => false, 'error' => '邀请码无效或已被使用。请核对站点和邀请码，已注册请直接登录。'];
            }

            $insert_user = $pdo->prepare("INSERT INTO users (user_id, username, password, credit_score) VALUES (?, ?, ?, 100)");
            $insert_user->execute([$new_user_id, $username, $passwordHash]);
            $user_id = $pdo->lastInsertId();
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    } catch (Throwable $e) {
        writeLog("用户注册失败", 'error', ['username' => $username, 'error' => $e->getMessage()]);
        return ['success' => false, 'error' => '注册失败，请稍后重试'];
    }

    writeLog("用户注册成功", 'info', ['username' => $username, 'user_id' => $user_id]);
    return ['success' => true, 'message' => '注册成功！请登录'];
}
