<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

require __DIR__ . '/all-orders.php';

function platform_order_summary(PDO $db, ?string $status = null): array
{
    $query = $db->prepare(
        "SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0.00) AS total_amount,
                COUNT(CASE WHEN status IN ('paid','refund_pending','refunded') THEN 1 END) AS payments,
                COALESCE(SUM(CASE WHEN status IN ('paid','refund_pending','refunded') THEN amount END), 0.00) AS received,
                COUNT(CASE WHEN status = 'refunded' THEN 1 END) AS refunds,
                COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount END), 0.00) AS refunded,
                COALESCE(SUM(CASE WHEN status IN ('paid','refund_pending') THEN amount END), 0.00) AS net
         FROM payment_orders" . ($status === null ? '' : ' WHERE status = ?')
    );
    $query->execute($status === null ? [] : [$status]);
    return $query->fetch();
}

function platform_order_rows(PDO $db, int $limit, int $offset, ?string $status = null): array
{
    $query = $db->prepare(
        'SELECT order_id, payment_type, device_type, amount, status, paid_at, created_at
         FROM payment_orders' . ($status === null ? '' : ' WHERE status = ?') . '
         ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $query->execute($status === null ? [] : [$status]);
    return $query->fetchAll();
}

function platform_summary_db(stdClass $site, ?PDO &$pool): PDO
{
    if (!function_exists('pool_admin_entry') || (array) $site !== (array) pool_admin_entry($site->database)) {
        return platform_db($site);
    }
    if (!preg_match('/\Asite[a-f0-9]{24}\z/', $site->database)) {
        throw new RuntimeException('站点池数据库名无效。');
    }
    if ($pool === null) {
        return $pool = platform_db($site);
    }
    $pool->exec("USE `{$site->database}`");
    return $pool;
}

function platform_admin_all_orders(string $operation, array $sites): void
{
    if ($operation !== 'listAllOrders') {
        return;
    }
    $page = platform_api_query_int('page', 1, 1, 1000000);
    $per_page = platform_api_query_int('per_page', 100, 1, 100);
    $offset = ($page - 1) * $per_page;
    $total = 0;
    $orders = $summaries = [];
    $errors = function_exists('pool_site_errors') ? pool_site_errors() : [];
    ksort($sites);
    $pool = null;
    $slugs = array_keys($sites);
    $position = 0;
    $count = count($slugs);
    while ($position < $count) {
        $slug = $slugs[$position];
        $database = platform_all_orders_pool_database($sites[$slug]);
        if ($database === null) {
            platform_admin_all_orders_read_site(
                $sites[$slug], $slug, $pool, $offset, $total, $orders, $summaries, $errors, $per_page
            );
            ++$position;
            continue;
        }

        $run = [];
        while ($position < $count && count($run) < PLATFORM_ALL_ORDERS_BATCH_SIZE) {
            $nextSlug = $slugs[$position];
            $nextDatabase = platform_all_orders_pool_database($sites[$nextSlug]);
            if ($nextDatabase === null) {
                break;
            }
            $run[$nextSlug] = $nextDatabase;
            ++$position;
        }
        if (count($run) < 2) {
            foreach ($run as $runSlug => $runDatabase) {
                platform_admin_all_orders_read_site(
                    $sites[$runSlug], $runSlug, $pool, $offset, $total, $orders, $summaries, $errors, $per_page
                );
            }
            continue;
        }

        $firstSlug = array_key_first($run);
        try {
            if ($pool === null) {
                $pool = platform_db(pool_admin_entry($run[$firstSlug]));
            }
        } catch (RuntimeException $e) {
            $pool = null;
            $errors[$firstSlug] = '订单读取失败。';
            unset($run[$firstSlug]);
            foreach ($run as $runSlug => $runDatabase) {
                platform_admin_all_orders_read_site(
                    $sites[$runSlug], $runSlug, $pool, $offset, $total, $orders, $summaries, $errors, $per_page
                );
            }
            continue;
        }

        $startOffset = $offset;
        $startTotal = $total;
        $startOrders = $orders;
        $startSummaries = $summaries;
        try {
            [$offset, $total, $orders, $summaries] = platform_admin_all_orders_batch_chunk(
                $run, $pool, $offset, $total, $orders, $summaries, $per_page
            );
        } catch (RuntimeException $e) {
            $offset = $startOffset;
            $total = $startTotal;
            $orders = $startOrders;
            $summaries = $startSummaries;
            foreach ($run as $runSlug => $runDatabase) {
                platform_admin_all_orders_read_site(
                    $sites[$runSlug], $runSlug, $pool, $offset, $total, $orders, $summaries, $errors, $per_page
                );
            }
        }
    }
    platform_api_response(200, [
        'orders' => $orders, 'page' => $page, 'per_page' => $per_page,
        'total' => $total, 'pages' => max(1, (int) ceil($total / $per_page)),
        'summaries' => $summaries, 'site_errors' => $errors, 'partial' => $errors !== [],
        'order_by' => 'site ASC, id DESC',
    ]);
}

function platform_admin_order_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listOrders', 'getOrder', 'cleanupExpiredOrders'], true)) {
        if ($operation === 'listOrders') {
            $page = platform_api_query_int('page', 1, 1, 1000000);
            $per_page = platform_api_query_int('per_page', 20, 1, 100);
            $status = platform_api_query_string('status');
            if ($status !== null && !preg_match('/\A[a-z_]{1,20}\z/', $status)) {
                throw new InvalidArgumentException();
            }
            $summary = platform_order_summary($db, $status);
            $total = (int) $summary['total'];
            $offset = ($page - 1) * $per_page;
            platform_api_response(200, [
                'site' => $site,
                'orders' => platform_order_rows($db, $per_page, $offset, $status),
                'summary' => $summary,
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getOrder') {
            $order_id = platform_api_query_string('order_id');
            if ($order_id === null) {
                throw new InvalidArgumentException();
            }
            platform_api_order_id($order_id);
            $query = $db->prepare(
                'SELECT order_id, payment_type, device_type, amount, status, paid_at, created_at
                 FROM payment_orders WHERE order_id = ?'
            );
            $query->execute([$order_id]);
            $order = $query->fetch();
            if ($order === false) {
                platform_api_response(404, ['error' => '本站没有这个订单。']);
            }
            $invite = $db->prepare('SELECT id, ' . PLATFORM_INVITE_STATUS . ' AS status, used_by, used_at, created_at FROM invite_codes WHERE order_id = ?');
            $invite->execute([$order_id]);
            platform_api_response(200, ['site' => $site, 'order' => $order, 'invite' => $invite->fetch() ?: null]);
        }

        if ($operation === 'cleanupExpiredOrders') {
            platform_api_input([]);
            $actor = platform_actor_id($db);
            $deleted = platform_transact($db, function () use ($db, $actor) {
                $query = $db->prepare(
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
                $query->execute();
                $count = $query->rowCount();
                platform_log_operation($db, $actor, 'cleanup_expired_orders', 'payment_order', 0, ['deleted' => $count]);
                return $count;
            });
            platform_api_response(200, ['site' => $site, 'deleted' => $deleted]);
        }
    }
}

function platform_admin_review_order(string $operation, PDO $db, string $site): void
{
    if ($operation === 'reviewOrder') {
        $input = platform_api_input([
            'order_id' => 'string',
            'review_action' => 'string',
            'review_ref' => 'string',
            'verified_channel' => 'bool',
            'verified_buyer' => 'bool',
        ]);
        $order_id = platform_api_order_id($input['order_id']);
        if (!isset(ORDER_REVIEW_ACTIONS[$input['review_action']])
            || !preg_match('/\AR-[0-9]{4,12}\z/', $input['review_ref'])
            || !$input['verified_channel'] || !$input['verified_buyer']) {
            throw new InvalidArgumentException();
        }
        [$notice, $code] = platform_order_review($db, $order_id, $input['review_ref'], $input['review_action']);
        $body = [
            'site' => $site,
            'order_id' => $order_id,
            'action' => $input['review_action'],
            'notice' => $notice,
        ];
        if ($code !== null) {
            $body['invite_code'] = $code;
        }
        platform_api_response(200, $body);
    }
}
