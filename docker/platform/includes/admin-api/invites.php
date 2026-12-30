<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const PLATFORM_INVITE_STATUS = "CASE WHEN status = 'active' AND (used_by IS NOT NULL OR recipient_user_id IS NOT NULL OR used_at IS NOT NULL) THEN 'inconsistent' ELSE status END";
require_once __DIR__ . '/invite-generation.php';

function platform_invite_status_filter(string $status, array &$params): string
{
    if ($status === 'inconsistent') {
        $params[] = $status;
        return PLATFORM_INVITE_STATUS . ' = ?';
    }
    if ($status === 'active') {
        return "status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL";
    }
    $params[] = $status;
    return 'status = ?';
}

function platform_admin_invite_read_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listInviteCodes', 'getInviteCode', 'getInviteStats', 'exportInviteCodes'], true)) {
        if ($operation === 'listInviteCodes') {
            [$page, $per_page, $offset] = platform_api_page();
            $status = platform_api_query_string('status');
            if ($status !== null && !preg_match('/\A[a-z_]{1,20}\z/', $status)) {
                throw new InvalidArgumentException();
            }
            $order_id = platform_api_query_string('order_id');
            if ($order_id !== null) {
                $order_id = platform_api_order_id($order_id);
            }
            $search_code = platform_api_search('search_code');
            $search_user = platform_api_search('search_user');
            $where = [];
            $params = [];
            if ($status !== null) {
                $where[] = platform_invite_status_filter($status, $params);
            }
            if ($order_id !== null) {
                $where[] = 'order_id = ?';
                $params[] = $order_id;
            }
            if ($search_code !== null) {
                $where[] = 'code LIKE ?';
                $params[] = platform_api_like($search_code);
            }
            if ($search_user !== null) {
                $where[] = 'used_by LIKE ?';
                $params[] = platform_api_like($search_user);
            }
            $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM invite_codes' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT id, code, order_id, amount, ' . PLATFORM_INVITE_STATUS . ' AS status, used_by, used_at, created_at
                 FROM invite_codes' . $where_sql . '
                 ORDER BY created_at DESC, id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'invites' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getInviteCode') {
            $id = platform_api_query_id('id');
            $query = $db->prepare(
                'SELECT id, code, order_id, amount, ' . PLATFORM_INVITE_STATUS . ' AS status, used_by, used_at, created_at
                 FROM invite_codes WHERE id = ?'
            );
            $query->execute([$id]);
            $invite = $query->fetch();
            if ($invite === false) {
                platform_api_response(404, ['error' => '本站没有这个邀请码。']);
            }
            platform_api_response(200, ['site' => $site, 'invite' => $invite]);
        }

        if ($operation === 'getInviteStats') {
            $rows = $db->query(
                'SELECT ' . PLATFORM_INVITE_STATUS . ' AS status, COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount
                 FROM invite_codes GROUP BY 1'
            )->fetchAll();
            $by_status = [];
            $stats = [
                'total' => 0,
                'unused' => 0,
                'active' => 0,
                'used' => 0,
                'revoked' => 0,
                'refund_hold' => 0,
                'inconsistent' => 0,
                'expired' => 0,
                'amount_total' => 0.0,
                'active_amount' => 0.0,
                'used_by_count' => 0,
            ];
            foreach ($rows as $row) {
                $status = (string) $row['status'];
                $count = (int) $row['total'];
                $amount = (float) $row['amount'];
                $by_status[$status] = $count;
                $stats['total'] += $count;
                $stats['amount_total'] += $amount;
                if (array_key_exists($status, $stats)) {
                    $stats[$status] += $count;
                }
                if ($status === 'active') {
                    $stats['active_amount'] += $amount;
                }
            }
            $stats['used_by_count'] = (int) $db->query(
                "SELECT COUNT(DISTINCT recipient_user_id) FROM invite_codes
                 WHERE status = 'used' AND recipient_user_id IS NOT NULL"
            )->fetchColumn();
            $trend = $db->query(
                "SELECT DATE(used_at) AS date, COUNT(*) AS count
                 FROM invite_codes
                 WHERE status = 'used' AND used_at >= UTC_DATE() - INTERVAL 6 DAY AND used_at < UTC_DATE() + INTERVAL 1 DAY
                 GROUP BY DATE(used_at) ORDER BY date DESC"
            )->fetchAll();
            foreach ($trend as &$day) {
                $day['count'] = (int) $day['count'];
            }
            unset($day);
            platform_api_response(200, [
                'site' => $site,
                'stats' => $stats,
                'by_status' => $by_status,
                'usage_trend' => $trend,
            ]);
        }

        if ($operation === 'exportInviteCodes') {
            [$page, $per_page, $offset] = platform_api_export_page();
            $status = platform_api_query_string('status');
            if ($status !== null && !preg_match('/\A[a-z_]{1,20}\z/', $status)) {
                throw new InvalidArgumentException();
            }
            $order_id = platform_api_query_string('order_id');
            if ($order_id !== null) {
                $order_id = platform_api_order_id($order_id);
            }
            $search_code = platform_api_search('search_code');
            $search_user = platform_api_search('search_user');
            $date_from = platform_api_date('date_from');
            $date_to = platform_api_date('date_to');
            $where = [];
            $params = [];
            if ($status !== null) {
                $where[] = platform_invite_status_filter($status, $params);
            }
            if ($order_id !== null) {
                $where[] = 'order_id = ?';
                $params[] = $order_id;
            }
            if ($search_code !== null) {
                $where[] = 'code LIKE ?';
                $params[] = platform_api_like($search_code);
            }
            if ($search_user !== null) {
                $where[] = 'used_by LIKE ?';
                $params[] = platform_api_like($search_user);
            }
            if ($date_from !== null) {
                $where[] = 'created_at >= ?';
                $params[] = $date_from . ' 00:00:00';
            }
            if ($date_to !== null) {
                $where[] = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                $params[] = $date_to;
            }
            $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM invite_codes' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT id, code, order_id, amount, ' . PLATFORM_INVITE_STATUS . ' AS status, used_by, used_at, created_at
                 FROM invite_codes' . $where_sql . '
                 ORDER BY created_at DESC, id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            $invites = $query->fetchAll();
            platform_api_response(200, [
                'site' => $site,
                'invites' => $invites,
                'total' => $total,
                'exported' => count($invites),
                'page' => $page,
                'per_page' => $per_page,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }
    }
}

function platform_admin_invite_write_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['generateInviteCodes', 'deleteInviteCode', 'batchDeleteInviteCodes'], true)) {
        if ($operation === 'generateInviteCodes') {
            ['count' => $count] = platform_api_input(['count' => 'int']);
            if ($count < 1 || $count > 100) {
                throw new InvalidArgumentException();
            }
            $actor = platform_actor_id($db);
            $codes = platform_transact($db, function () use ($db, $count, $actor) {
                $generated = platform_generate_invite_code_batch($db, $count);
                platform_log_operation($db, $actor, 'generate_invite_codes', 'invite_code', 0, ['count' => $count]);
                return $generated;
            });
            platform_api_response(201, ['site' => $site, 'count' => count($codes), 'codes' => $codes]);
        }

        if ($operation === 'deleteInviteCode' || $operation === 'batchDeleteInviteCodes') {
            if ($operation === 'deleteInviteCode') {
                ['id' => $id] = platform_api_input(['id' => 'int']);
                if ($id < 1) {
                    throw new InvalidArgumentException();
                }
                $exists = $db->prepare('SELECT 1 FROM invite_codes WHERE id = ?');
                $exists->execute([$id]);
                if ($exists->fetchColumn() === false) {
                    platform_api_response(404, ['error' => '本站没有这个邀请码。']);
                }
                $actor = platform_actor_id($db);
                platform_transact($db, function () use ($db, $id, $actor) {
                    $query = $db->prepare('SELECT id, ' . PLATFORM_INVITE_STATUS . ' AS status, order_id FROM invite_codes WHERE id = ? FOR UPDATE');
                    $query->execute([$id]);
                    $invite = $query->fetch();
                    if ($invite === false) {
                        throw new DomainException('邀请码不存在。');
                    }
                    if ($invite['order_id'] !== null) {
                        throw new DomainException('订单关联的邀请码不能删除。');
                    }
                    if ($invite['status'] !== 'active') {
                        throw new DomainException('只有未使用的邀请码可以删除。');
                    }
                    $db->prepare('DELETE FROM invite_codes WHERE id = ?')->execute([$id]);
                    platform_log_operation($db, $actor, 'delete_invite_code', 'invite_code', $id);
                });
                platform_api_response(200, ['site' => $site, 'id' => $id, 'deleted' => true]);
            }
            ['ids' => $ids] = platform_api_input(['ids' => 'ids']);
            $actor = platform_actor_id($db);
            $deleted = platform_transact($db, function () use ($db, $ids, $actor) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare(
                    "DELETE FROM invite_codes WHERE id IN ($placeholders) AND order_id IS NULL AND status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL"
                );
                $query->execute($ids);
                $count = $query->rowCount();
                platform_log_operation($db, $actor, 'batch_delete_invite_codes', 'invite_code', 0, [
                    'requested' => count($ids),
                    'deleted' => $count,
                ]);
                return $count;
            });
            platform_api_response(200, ['site' => $site, 'requested' => count($ids), 'deleted' => $deleted]);
        }
    }
}
