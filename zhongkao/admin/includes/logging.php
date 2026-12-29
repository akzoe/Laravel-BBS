<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * Format one log column literal for the single-statement insert fast path.
 * Return null when the request must use the original bound statement.
 */
function adminLogSqlLiteral(PDO $pdo, $value, bool $allowNull = false): ?string
{
    if ($value === null) {
        return $allowNull ? 'NULL' : null;
    }
    if (is_int($value)) {
        return (string) $value;
    }
    if (!is_string($value) || str_contains($value, "\0")) {
        return null;
    }
    try {
        $quoted = $pdo->quote($value);
    } catch (PDOException $e) {
        return null;
    }
    return is_string($quoted) ? $quoted : null;
}

/**
 * 记录管理操作日志
 * @param string $action 操作类型
 * @param string $target_type 目标类型
 * @param int $target_id 目标ID
 * @param array $details 详细信息
 */
function logAdminAction($action, $target_type = null, $target_id = null, $details = []) {
    $pdo = getDatabase();
    if (!$pdo) {
        return false;
    }
    
    $user = getAdminUser();
    if (!$user) {
        return false;
    }

    $params = [
        $user['id'],
        $user['username'],
        $action,
        $target_type,
        $target_id ?? 0,
        json_encode($details, JSON_UNESCAPED_UNICODE),
        getClientIP(),
        mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500)
    ];

    try {
        $literals = [];
        foreach ($params as $index => $value) {
            $literal = adminLogSqlLiteral($pdo, $value, $index === 3);
            if ($literal === null) {
                $literals = null;
                break;
            }
            $literals[] = $literal;
        }
        if ($literals !== null) {
            $pdo->exec("
                INSERT INTO operation_logs
                (user_id, username, action, target_type, target_id, details, ip_address, user_agent, created_at)
                VALUES (" . implode(', ', $literals) . ", NOW())
            ");
            return true;
        }

        $stmt = $pdo->prepare("
            INSERT INTO operation_logs
            (user_id, username, action, target_type, target_id, details, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $stmt->execute($params);
        
        return true;
    } catch (PDOException $e) {
        writeLog('记录管理操作失败', 'error', [
            'action' => $action,
            'error' => $e->getMessage()
        ]);
        return false;
    }
}
