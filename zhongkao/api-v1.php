<?php

declare(strict_types=1);

use Forum\Api;
use Forum\Knowledge;
use Forum\SiteApi;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
define('FORUM_INCLUDES', __DIR__ . '/includes');
require_once FORUM_INCLUDES . '/support.php';
require '/opt/forum-api/vendor/autoload.php';

Api::run(SUBDIR . '/api/v1', function (Router $router, Request $request) {
    $pdo = getDatabase();
    if (!$pdo) {
        throw new HttpException(503, '本站暂不可用。');
    }
    $user = getCurrentUser();
    if (($user['status'] ?? '') !== 'active') {
        $user = null;
    }
    $knowledge = new Knowledge($pdo, trim(SUBDIR, '/'), $user);
    if ($request->segment(1) === 'admin') {
        // Dynamic sites have no site-admin console or settings write grants.
        if (!in_array(SUBDIR, ['/zhongkao', '/coffee', '/sheying'], true)) {
            throw new HttpException(404);
        }
        if (!$user || $user['role'] !== 'admin') {
            throw new HttpException($user ? 403 : 401, '需要本站管理员权限。');
        }
        require_once '/opt/forum-api/platform-settings.php';
        require_once '/opt/forum-api/platform-categories.php';
        if (time() - ($_SESSION['admin_csrf_token_time'] ?? 0) > 3600) {
            unset($_SESSION['admin_csrf_token']);
        }
        if (!isset($_SESSION['admin_csrf_token'])) {
            $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
            $_SESSION['admin_csrf_token_time'] = time();
        }
        $token = $_SESSION['admin_csrf_token'];
        $router->get('admin/session', fn() => ['csrf' => $token]);
        Api::management($router, 'admin', fn() => $knowledge, $token);
        return;
    }
    (new SiteApi($knowledge, $user))->routes($router);
});
