<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

$errors = [];
$notice = $_SESSION['notice'] ?? '';
unset($_SESSION['notice']);
$selected = '';
$released_code = null;
$review_order = '';
$reason_error = false;
$action = '';
if ($method === 'POST') {
    if (!hash_equals($_SESSION['csrf'], post_value('csrf'))) {
        stop_platform(403, '表单已过期。请重新打开管理页面后再提交。');
    }
    $action = post_value('action');
    if ($action === 'login') {
        if (hash_equals($password, post_value('password'))) {
            if (!session_regenerate_id(true)) {
                stop_platform(503, '无法建立管理员会话。');
            }
            $_SESSION = ['csrf' => bin2hex(random_bytes(32)), 'auth_key' => $auth_key, 'expires_at' => time() + 3600];
            redirect_platform();
        }
        http_response_code(401);
        $errors[] = '平台管理员密码不正确。';
    } elseif (!$authenticated) {
        stop_platform(403, '请先登录平台管理。');
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        setcookie(session_name(), '', $cookie + ['expires' => 1]);
        redirect_platform();
    }
}
unset($password, $auth_key);

$sites = $site_names = $summaries = $categories = $site_errors = [];
$orders = $review_queue = $review_item = null;
$settings = $defaults = null;
$pool_enabled = false;
if ($authenticated) {
    try {
        $pool_include = getenv('FORUM_SITE_POOL_INCLUDE');
        if ($pool_include !== false && $pool_include !== '') {
            if (!str_starts_with($pool_include, '/') || !is_file($pool_include) || !is_readable($pool_include)) {
                throw new RuntimeException('Invalid site pool include path');
            }
            require_once $pool_include;
            $pool_enabled = true;
        }
        $sites = platform_sites($pool_enabled ? pool_sites() : []);
        $site_errors = $pool_enabled ? pool_site_errors() : [];
    } catch (Throwable $e) {
        error_log('Forum platform: invalid site allowlist or pool configuration');
        stop_platform(503, '站点清单或建站模块未正确配置。');
    }

    $pool_operation = $method === 'POST' && in_array($action, ['create_site', 'save_defaults'], true);
    if ($pool_operation) {
        if (!$pool_enabled) {
            stop_platform(404, '本地建站未启用。');
        }
        try {
            if ($action === 'create_site') {
                $new_slug = post_value('site_slug');
                if (!platform_site_slug($new_slug) || isset($sites[$new_slug])) {
                    throw new InvalidArgumentException('请输入未使用的有效站点标识。');
                }
                pool_create_site($new_slug);
                if (!isset(platform_sites(pool_sites())[$new_slug])) {
                    throw new RuntimeException('Created site is not published');
                }
                $_SESSION['notice'] = '已创建本地子站。';
                redirect_platform('/?site=' . rawurlencode($new_slug) . '#manage');
            }
            $default_categories = platform_default_categories($_POST['category_slugs'] ?? [], $_POST['category_names'] ?? []);
            pool_save_defaults(platform_name(post_value('site_name')), platform_price(post_value('invite_code_price')), $default_categories);
            $_SESSION['notice'] = '已保存建站模板。现有站点不变。';
            redirect_platform('/#site-pool');
        } catch (InvalidArgumentException | DomainException $e) {
            http_response_code(422);
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            http_response_code(503);
            error_log('Forum platform: site pool write unavailable');
            $errors[] = '未能完成本地建站操作。请检查建站配置和剩余名额。';
        }
    }

    $site_value = $method === 'POST' ? post_value('site') : ($_GET['site'] ?? '');
    if (!is_string($site_value) || ($site_value !== '' && !isset($sites[$site_value]))) {
        stop_platform(404, '没有这个受管站点。');
    }
    $selected = $site_value;
    $selected_db = null;
    $reviewing = $action === 'moderate';
    $review_type = $reviewing ? post_value('type') : ($_GET['type'] ?? 'thread');
    $review_id = $reviewing ? post_value('id') : ($_GET['id'] ?? null);
    if (!in_array($review_type, ['thread', 'reply'], true)
        || (($reviewing || $review_id !== null) && (!is_string($review_id) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $review_id)))) {
        stop_platform(400, '审核类型或编号无效。');
    }
    $review_id = (int) $review_id;
    $review_page = platform_page_number('review_page');
    $order_page = platform_page_number('page');
    $review_params = ['site' => $selected, 'type' => $review_type, 'review_page' => $review_page];
    if ($method === 'POST' && !$pool_operation && $action !== 'login') {
        if ($selected === '') {
            stop_platform(400, '请先选择要操作的站点。');
        }
        $review_order = $action === 'review_order' ? post_value('order_id') : '';
        try {
            $selected_db = platform_db($sites[$selected]);
            $name = post_value('name');
            switch ($action) {
                case 'moderate':
                    $_SESSION['notice'] = platform_submit_review($selected_db, $selected, $review_type, $review_id);
                    redirect_platform('/?' . http_build_query($review_params + ['id' => $review_id]) . '#moderation');
                case 'save_settings':
                    save_site_settings(
                        $selected_db, $name, post_value('invite_code_price'), post_value('sales_enabled'),
                        $selected, post_value('version')
                    );
                    $notice = '已保存本站设置。';
                    break;
                case 'add_category':
                    $slug = post_value('category_slug');
                    if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,95}\z/', $slug)) {
                        throw new InvalidArgumentException('栏目标识只接受小写字母、数字和连字符，最多 96 位。');
                    }
                    add_platform_category($selected_db, $slug, platform_name($name));
                    $notice = '已添加栏目。';
                    break;
                case 'rename_category':
                    $id = filter_var(post_value('category_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($id === false) {
                        throw new InvalidArgumentException('请选择要改名的栏目。');
                    }
                    rename_platform_category($selected_db, $id, platform_name($name));
                    $notice = '已修改栏目名称。';
                    break;
                case 'review_order':
                    $review_action = post_value('review_action');
                    $reference = post_value('review_ref');
                    if (!isset(ORDER_REVIEW_ACTIONS[$review_action]) || !preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $review_order)) {
                        throw new InvalidArgumentException('请输入有效的订单号并选择审核操作。');
                    }
                    if (!preg_match('/\AR-[0-9]{4,12}\z/', $reference)
                        || post_value('verified_channel') !== '1' || post_value('verified_buyer') !== '1') {
                        throw new InvalidArgumentException('须核对模拟交易记录和购买者凭证，并填写非敏感审核编号。');
                    }
                    [$notice, $released_code] = platform_order_review($selected_db, $review_order, $reference, $review_action);
                    break;
                default:
                    stop_platform(400, '未知操作。');
            }
            if ($released_code === null) {
                $_SESSION['notice'] = $notice;
                redirect_platform('/?site=' . rawurlencode($selected) . ($action === 'review_order' ? '#review' : '#manage'));
            }
        } catch (InvalidArgumentException | DomainException $e) {
            http_response_code($e instanceof DomainException ? 409 : 422);
            $reason_error = $reviewing && post_value('decision') === 'reject' && $e instanceof InvalidArgumentException;
            $errors[] = $e->getMessage();
        } catch (PDOException | RuntimeException $e) {
            http_response_code(503);
            error_log('Forum platform: write unavailable for ' . $selected);
            $errors[] = '未能完成操作。请检查本站数据库和本地审查表。';
        }
    }

    if ($pool_enabled && $selected === '') {
        try {
            $defaults = pool_defaults();
        } catch (Throwable $e) {
            error_log('Forum platform: site pool defaults unavailable');
            $errors[] = '未能读取本地建站模板。';
        }
    }

    $visible_sites = $selected === '' ? $sites : [$selected => $sites[$selected]];
    $site_names = array_combine(array_keys($sites), array_keys($sites));
    $summary_pool = null;
    if ($selected === '') {
        $summaries = platform_overview_all_sites($sites, $site_names, $site_errors);
    } else {
        foreach ($visible_sites as $slug => $site) {
            try {
                $db = $selected_db ?? platform_db($site);
                $site_settings = read_site_settings($db, $slug);
                $site_names[$slug] = $site_settings['site_name'];
                $summaries[$slug] = platform_order_summary($db) + platform_activity_summary($db);
            } catch (RuntimeException $e) {
                $summary_pool = null;
                error_log('Forum platform: read unavailable for ' . $slug);
                $site_errors[$slug] = '后台汇总不可用。';
                continue;
            }
            $settings = $site_settings;
            $order_pages = max(1, (int) ceil($summaries[$slug]['total'] / 20));
            $order_page = min($order_page, $order_pages);
            $review_total = (int) $summaries[$slug][$review_type === 'thread' ? 'pending_threads' : 'pending_replies'];
            $review_pages = max(1, (int) ceil($review_total / 20));
            $review_page = min($review_page, $review_pages);
            $review_params['review_page'] = $review_page;
            try {
                $orders = platform_order_rows($db, 20, ($order_page - 1) * 20);
            } catch (RuntimeException $e) {
                $errors[] = '本站订单明细暂时不可用。';
            }
            try {
                $review_queue = platform_review_queue($db, $review_type, ($review_page - 1) * 20);
                if ($review_id > 0) {
                    $review_item = $review_type === 'thread'
                        ? platform_thread_detail($db, $review_id)
                        : platform_reply_detail($db, $review_id);
                }
            } catch (DomainException $e) {
                $errors[] = $e->getMessage();
            } catch (RuntimeException $e) {
                $errors[] = '本站审核数据暂时不可用。';
            }
            try {
                $categories = $db->query('SELECT id, slug, name, is_active FROM categories ORDER BY sort_order, id')->fetchAll();
            } catch (RuntimeException $e) {
                $categories = null;
                $errors[] = '本站栏目暂时不可用。';
            }
        }
    }
}
