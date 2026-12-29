<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require __DIR__ . '/admin-api/bootstrap.php';
require __DIR__ . '/admin-api/query.php';
require __DIR__ . '/admin-api/audit.php';
require __DIR__ . '/admin-api/sites.php';
require __DIR__ . '/admin-api/categories.php';
require __DIR__ . '/admin-api/orders.php';
require __DIR__ . '/admin-api/threads.php';
require __DIR__ . '/admin-api/replies.php';
require __DIR__ . '/admin-api/users.php';
require __DIR__ . '/admin-api/invites.php';
require __DIR__ . '/admin-api/stats.php';
require __DIR__ . '/admin-api/logs.php';

function run_platform_admin_api(string $method, mixed $operation, bool $authenticated): never
{
    if (!$authenticated) {
        platform_api_response(401, ['error' => '请先登录平台管理。']);
    }
    $methods = [
        'getSession' => 'GET',
        'logout' => 'POST',
        'listSites' => 'GET',
        'createSite' => 'POST',
        'getSiteTemplate' => 'GET',
        'updateSiteTemplate' => 'POST',
        'getSite' => 'GET',
        'updateSiteSettings' => 'POST',
        'listCategories' => 'GET',
        'getCategory' => 'GET',
        'createCategory' => 'POST',
        'updateCategory' => 'POST',
        'deleteCategory' => 'POST',
        'listOrders' => 'GET',
        'listAllOrders' => 'GET',
        'getOrder' => 'GET',
        'reviewOrder' => 'POST',
        'listThreads' => 'GET',
        'getThread' => 'GET',
        'listReplies' => 'GET',
        'getReply' => 'GET',
        'listUsers' => 'GET',
        'getUser' => 'GET',
        'listInviteCodes' => 'GET',
        'getInviteCode' => 'GET',
        'getInviteStats' => 'GET',
        'getDashboardStats' => 'GET',
        'getContentStats' => 'GET',
        'getBusinessStats' => 'GET',
        'listOperationLogs' => 'GET',
        'getOperationLog' => 'GET',
        'listModerationLogs' => 'GET',
        'getModerationLog' => 'GET',
        'createThread' => 'POST',
        'updateThread' => 'POST',
        'approveThread' => 'POST',
        'rejectThread' => 'POST',
        'deleteThread' => 'POST',
        'restoreThread' => 'POST',
        'batchApproveThreads' => 'POST',
        'batchDeleteThreads' => 'POST',
        'emptyTrashThreads' => 'POST',
        'approveReply' => 'POST',
        'rejectReply' => 'POST',
        'deleteReply' => 'POST',
        'batchApproveReplies' => 'POST',
        'emptyTrashReplies' => 'POST',
        'updateUser' => 'POST',
        'banUser' => 'POST',
        'unbanUser' => 'POST',
        'batchBanUsers' => 'POST',
        'deleteUser' => 'POST',
        'generateInviteCodes' => 'POST',
        'deleteInviteCode' => 'POST',
        'batchDeleteInviteCodes' => 'POST',
        'exportInviteCodes' => 'GET',
        'exportUsers' => 'GET',
        'cleanupExpiredOrders' => 'POST',
        'downloadLogs' => 'GET',
        'refreshSiteCache' => 'POST',
    ];
    if (!is_string($operation) || !isset($methods[$operation])) {
        platform_api_response(404, ['error' => '没有这个操作。']);
    }
    if ($methods[$operation] !== $method) {
        header('Allow: ' . $methods[$operation]);
        platform_api_response(405, ['error' => '不支持此请求方法。']);
    }
    if ($method === 'POST' && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        platform_api_response(403, ['error' => '表单已过期。']);
    }
    if ($operation === 'logout') {
        $_SESSION = [];
        session_destroy();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        platform_api_response(200, ['logged_out' => true]);
    }
    $csrf = $_SESSION['csrf'];
    if ($operation === 'getSession') {
        platform_api_response(200, ['authenticated' => true, 'csrf' => $csrf]);
    }
    session_write_close();
    try {
        $include = getenv('FORUM_SITE_POOL_INCLUDE');
        $pool = $include !== false && $include !== '';
        if ($pool) {
            if (!str_starts_with($include, '/') || !is_file($include) || !is_readable($include)) {
                throw new RuntimeException();
            }
            require_once $include;
        }
        $sites = platform_sites($pool ? pool_sites() : []);
        platform_admin_pool_ops($operation, $sites, $pool, $csrf);
        platform_admin_all_orders($operation, $sites);

        $site = $_GET['site'] ?? null;
        if (!is_string($site) || !isset($sites[$site])) {
            platform_api_response(404, ['error' => '没有这个受管站点。']);
        }
        $db = platform_db($sites[$site]);

        platform_admin_site_ops($operation, $db, $site);
        platform_admin_category_ops($operation, $db, $site);
        platform_admin_order_ops($operation, $db, $site);
        platform_admin_thread_read_ops($operation, $db, $site);
        platform_admin_thread_write_ops($operation, $db, $site);
        platform_admin_reply_read_ops($operation, $db, $site);
        platform_admin_reply_write_ops($operation, $db, $site);
        platform_admin_user_read_ops($operation, $db, $site);
        platform_admin_user_write_ops($operation, $db, $site);
        platform_admin_invite_read_ops($operation, $db, $site);
        platform_admin_invite_write_ops($operation, $db, $site);
        platform_admin_stats_ops($operation, $db, $site);
        platform_admin_log_ops($operation, $db, $site);
        platform_admin_review_order($operation, $db, $site);

        platform_api_response(404, ['error' => '没有这个操作。']);
    } catch (JsonException | InvalidArgumentException) {
        platform_api_response(400, ['error' => '请求参数无效。']);
    } catch (DomainException $e) {
        error_log('Forum platform: management API conflict: ' . $e->getMessage());
        platform_api_response(409, ['error' => '请求与现有数据冲突。']);
    } catch (Throwable) {
        error_log('Forum platform: management API operation failed');
        platform_api_response(503, ['error' => '暂时无法完成操作。']);
    }
}
