<?php

declare(strict_types=1);

use Forum\Api;
use Forum\Knowledge;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;

defined('MVP_INIT') || exit;
require '/opt/forum-api/vendor/autoload.php';

Api::run('/api/v1', function (Router $router, Request $request) use ($authenticated, $method) {
    if (!$authenticated) {
        throw new HttpException(401, '请先登录平台管理。');
    }
    $csrf = $_SESSION['csrf'];
    $router->get('session', fn() => ['csrf' => $csrf]);
    // Keep the original strict payload, export and audit rules for platform operations.
    $router->match(['get', 'post'], 'operations/{operation}',
        fn($operation) => run_platform_admin_api($method, $operation, true));
    $router->get('sites', fn() => run_platform_admin_api('GET', 'listSites', true));
    $router->post('sites', fn() => run_platform_admin_api('POST', 'createSite', true));

    $site = $request->segment(2);
    if ($request->segment(1) !== 'sites' || !$site || !platform_site_slug($site)) {
        return;
    }
    session_write_close();
    $include = getenv('FORUM_SITE_POOL_INCLUDE');
    if ($include) {
        require_once $include;
    }
    $sites = platform_sites($include ? pool_sites() : []);
    if (!isset($sites[$site])) {
        throw new HttpException(404);
    }
    $resolve = fn() => new Knowledge(platform_db($sites[$site]), $site);
    Api::management($router, "sites/$site", $resolve, $csrf);
});
