<?php
require_once __DIR__ . '/../includes/action-bootstrap.php';
require_once __DIR__ . '/../includes/invites_data.php';
require_once __DIR__ . '/../includes/invite-generation.php';

$current_user = getAdminUser();
if (!$current_user) {
    jsonResponse(false, '用户信息获取失败');
}

$action = $_POST['action'] ?? '';
$pdo = getDatabase();

if (!$pdo) {
    jsonResponse(false, '数据库连接失败');
}

switch ($action) {
    case 'generate_invite_codes':
        $count = filter_var($_POST['count'] ?? 0, FILTER_VALIDATE_INT);
        $note = trim($_POST['note'] ?? '');

        if ($count < 1 || $count > 100) {
            jsonResponse(false, '数量必须在1-100之间');
        }

        try {
            $generated = generateInviteCodeBatch(
                $pdo,
                $count,
                fallbackInsertSql: "INSERT INTO invite_codes (code, amount, status, created_at) VALUES (?, 0, 'active', NOW())"
            );

            logAdminAction('generate_invite_codes', 'invite_code', null, [
                'count' => $count,
                'note' => $note
            ]);

            jsonResponse(true, "成功生成 {$count} 个邀请码", [
                'codes' => $generated,
                'count' => $count
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog('生成邀请码失败', 'error', ['error' => $e->getMessage()]);
            jsonResponse(false, '生成失败，请稍后重试');
        }
        break;

    case 'delete_invite_code':
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);

        if (!$id) {
            jsonResponse(false, '无效的邀请码ID');
        }

        try {
            $stmt = $pdo->prepare('SELECT ' . ADMIN_INVITE_STATUS . ' AS status, order_id FROM invite_codes WHERE id = ?');
            $stmt->execute([$id]);
            $invite = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invite) {
                jsonResponse(false, '邀请码不存在');
            }

            if ($invite['order_id'] !== null) {
                jsonResponse(false, '订单关联的邀请码不能删除');
            }

            if ($invite['status'] !== 'active') {
                jsonResponse(false, '只能删除未使用的邀请码');
            }

            $stmt = $pdo->prepare("DELETE FROM invite_codes WHERE id = ? AND status = 'active' AND order_id IS NULL AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL");
            $stmt->execute([$id]);

            if ($stmt->rowCount() > 0) {
                logAdminAction('delete_invite_code', 'invite_code', $id);
                jsonResponse(true, '删除成功');
            }

            jsonResponse(false, '删除失败');
        } catch (PDOException $e) {
            writeLog('删除邀请码失败', 'error', ['error' => $e->getMessage(), 'id' => $id]);
            jsonResponse(false, '删除失败，请稍后重试');
        }
        break;

    case 'batch_delete_invite_codes':
        $ids = $_POST['ids'] ?? [];

        if (empty($ids)) {
            header('Location: ?page=invites&error=' . urlencode('请选择要删除的邀请码'));
            exit;
        }

        $valid_ids = [];
        foreach ($ids as $id) {
            $clean_id = filter_var($id, FILTER_VALIDATE_INT);
            if ($clean_id) {
                $valid_ids[] = $clean_id;
            }
        }

        if (empty($valid_ids)) {
            header('Location: ?page=invites&error=' . urlencode('无效的邀请码ID'));
            exit;
        }

        try {
            $pdo->beginTransaction();

            $placeholders = implode(',', array_fill(0, count($valid_ids), '?'));
            $stmt = $pdo->prepare(
                "SELECT id FROM invite_codes WHERE id IN ($placeholders) AND status = 'active' AND order_id IS NULL AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL ORDER BY id FOR UPDATE"
            );
            $stmt->execute($valid_ids);
            $invites_to_delete = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($invites_to_delete)) {
                $pdo->rollBack();
                header('Location: ?page=invites&error=' . urlencode('没有可删除的未使用邀请码'));
                exit;
            }

            $delete_ids = array_column($invites_to_delete, 'id');
            $delete_placeholders = implode(',', array_fill(0, count($delete_ids), '?'));
            $stmt = $pdo->prepare(
                "DELETE FROM invite_codes WHERE id IN ($delete_placeholders) AND status = 'active' AND order_id IS NULL AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL"
            );
            $stmt->execute($delete_ids);
            $deleted_count = $stmt->rowCount();
            $pdo->commit();

            logAdminAction('batch_delete_invite_codes', 'invite_code', null, [
                'count' => $deleted_count,
                'ids' => $delete_ids
            ]);

            header('Location: ?page=invites&message=' . urlencode("成功删除 {$deleted_count} 个邀请码"));
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog('批量删除邀请码失败', 'error', ['error' => $e->getMessage(), 'ids' => $valid_ids]);
            header('Location: ?page=invites&error=' . urlencode('批量删除失败'));
        }

        exit;
        break;

    case 'export_invite_codes':
        $filters = getInviteFilters($_POST);
        $where = buildInviteWhereClause($filters);
        try {
            $sql = 'SELECT id, code, ' . ADMIN_INVITE_STATUS . ' AS status, used_by, amount, order_id, created_at, used_at
                    FROM invite_codes WHERE ' . $where['where'] . ' ORDER BY created_at DESC, id DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($where['params']);

            $filename = 'invite_codes_' . date('Y-m-d_H-i-s') . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-cache, must-revalidate');
            header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');

            echo "\xEF\xBB\xBF";
            $output = fopen('php://output', 'w');
            fputcsv($output, ['ID', '邀请码', '状态', '使用者', '金额', '订单号', '创建时间', '使用时间'], ',', '"', '');

            $status_names = getInviteStatusOptions();
            $count = 0;
            while ($invite = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $count++;
                fputcsv($output, [
                    $invite['id'],
                    $invite['code'],
                    $status_names[$invite['status']] ?? $invite['status'],
                    $invite['used_by'] ?? '',
                    $invite['amount'],
                    $invite['order_id'] ?? '',
                    $invite['created_at'],
                    $invite['used_at'] ?? ''
                ], ',', '"', '');
            }

            fclose($output);

            logAdminAction('export_invite_codes', 'invite_code', null, [
                'count' => $count,
                'filters' => array_keys($where['params'])
            ]);
            exit;
        } catch (PDOException $e) {
            writeLog('导出邀请码失败', 'error', ['error' => $e->getMessage()]);
            header('Location: ?page=invites&error=' . urlencode('导出失败'));
            exit;
        }
        break;

    case 'get_invite_stats':
        try {
            $stats = getInviteStats($pdo);
            if ($stats === false) {
                jsonResponse(false, '获取统计失败，请稍后重试');
            }

            $stmt = $pdo->prepare("
                SELECT DATE(used_at) as date, COUNT(*) as count
                FROM invite_codes
                WHERE used_at >= UTC_DATE() - INTERVAL 6 DAY AND used_at < UTC_DATE() + INTERVAL 1 DAY
                AND status = 'used'
                GROUP BY DATE(used_at)
                ORDER BY date DESC
            ");
            $stmt->execute();
            $usage_trend = $stmt->fetchAll(PDO::FETCH_ASSOC);

            jsonResponse(true, '获取统计成功', [
                'stats' => $stats,
                'usage_trend' => $usage_trend
            ]);
        } catch (PDOException $e) {
            jsonResponse(false, '获取统计失败，请稍后重试');
        }
        break;

    default:
        jsonResponse(false, '未知操作');
        break;
}
