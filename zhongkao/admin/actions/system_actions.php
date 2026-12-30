<?php
require_once __DIR__ . '/../includes/action-bootstrap.php';

$action = $_POST['action'] ?? '';
$pdo = getDatabase();
if (!$pdo) jsonResponse(false, '数据库连接失败');

switch ($action) {
    case 'update_site_settings':
        require_once __DIR__ . '/../includes/site-settings.php';
        try {
            $saved = adminSaveSettings($pdo, $_POST);
            clearSiteConfigCache();
            logAdminAction('update_site_settings', 'system', 0, ['keys' => array_keys($saved)]);
            header('Location: ?page=site_settings&message=' . urlencode('设置已保存并核对。'));
        } catch (InvalidArgumentException | DomainException $error) {
            header('Location: ?page=site_settings&error=' . urlencode($error->getMessage()));
        } catch (Throwable $error) {
            writeLog('保存站点设置失败', 'error', ['error' => $error->getMessage()]);
            header('Location: ?page=site_settings&error=' . urlencode('保存失败，请核对当前设置后重试。'));
        }
        exit;

    case 'clear_cache':
        try {
            clearSiteConfigCache();
            $pdo->exec('DELETE FROM count_cache');
            if (!clearSiteFileCache()) {
                throw new RuntimeException('无法清除本站统计缓存');
            }
            logAdminAction('clear_cache', 'system', 0);
            jsonResponse(true, '本站缓存已清除');
        } catch (Throwable $error) {
            writeLog('清除缓存失败', 'error', ['error' => $error->getMessage()]);
            jsonResponse(false, '未能清除全部缓存，请稍后重试。');
        }
        break;

    case 'clear_expired_orders':
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "DELETE po FROM payment_orders po
                 WHERE (po.status = 'cancelled' OR (po.status = 'pending' AND po.payment_type = 'fixture'))
                   AND po.paid_at IS NULL
                   AND po.created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)
                   AND NOT EXISTS (SELECT 1 FROM invite_codes ic WHERE ic.order_id = po.order_id)
                   AND NOT EXISTS (SELECT 1 FROM local_checkout_receipts r WHERE r.order_id = po.order_id)
                   AND NOT EXISTS (SELECT 1 FROM live_payment_receipts lr WHERE lr.order_id = po.order_id)
                   AND NOT EXISTS (SELECT 1 FROM support_tickets st WHERE st.order_id = po.order_id)
                   AND NOT EXISTS (SELECT 1 FROM support_tickets sc WHERE sc.claimed_order = po.order_id)
                   AND NOT EXISTS (SELECT 1 FROM local_platform_order_reviews rv WHERE rv.order_id = po.order_id)"
            );
            $stmt->execute();
            $count = $stmt->rowCount();
            if (!logAdminAction('clear_expired_orders', 'payment_orders', 0, ['deleted_count' => $count])) {
                throw new RuntimeException('清理审计未写入');
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            writeLog('清除过期订单失败', 'error', ['error' => $error->getMessage()]);
            jsonResponse(false, '清理失败，请稍后重试。');
        }
        jsonResponse(true, '成功清除过期订单', ['count' => $count]);

    default:
        jsonResponse(false, '未知操作');
}
