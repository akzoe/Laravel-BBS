<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_admin_log_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listOperationLogs', 'getOperationLog', 'listModerationLogs', 'getModerationLog', 'downloadLogs'], true)) {
        if ($operation === 'listOperationLogs') {
            [$page, $per_page, $offset] = platform_api_page();
            $action = platform_api_log_filter('action', operation_log: true);
            $target_type = platform_api_log_filter('target_type');
            $user_id = platform_api_optional_id('user_id');
            $date_from = platform_api_date('date_from');
            $date_to = platform_api_date('date_to');
            $where = [];
            $params = [];
            if ($action !== null) {
                $where[] = 'ol.action = ?';
                $params[] = $action;
            }
            if ($target_type !== null) {
                $where[] = 'ol.target_type = ?';
                $params[] = $target_type;
            }
            if ($user_id !== null) {
                $where[] = 'ol.user_id = ?';
                $params[] = $user_id;
            }
            if ($date_from !== null) {
                $where[] = 'ol.created_at >= ?';
                $params[] = $date_from . ' 00:00:00';
            }
            if ($date_to !== null) {
                $where[] = 'ol.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                $params[] = $date_to;
            }
            $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM operation_logs ol' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT ol.id, ol.user_id, ol.username, ol.action, ol.target_type, ol.target_id,
                        ol.details, ol.ip_address, ol.created_at
                 FROM operation_logs ol' . $where_sql . ' ORDER BY ol.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'logs' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getOperationLog') {
            $id = platform_api_query_id('id');
            $query = $db->prepare(
                'SELECT id, user_id, username, action, target_type, target_id, details, ip_address, created_at
                 FROM operation_logs WHERE id = ?'
            );
            $query->execute([$id]);
            $log = $query->fetch();
            if ($log === false) {
                platform_api_response(404, ['error' => '本站没有这条操作日志。']);
            }
            platform_api_response(200, ['site' => $site, 'log' => $log]);
        }

        if ($operation === 'listModerationLogs') {
            [$page, $per_page, $offset] = platform_api_page();
            $content_type = platform_api_log_filter('content_type');
            $content_id = platform_api_optional_id('content_id');
            $action = platform_api_log_filter('action');
            $date_from = platform_api_date('date_from');
            $date_to = platform_api_date('date_to');
            $where = [];
            $params = [];
            if ($content_type !== null) {
                $where[] = 'ml.content_type = ?';
                $params[] = $content_type;
            }
            if ($content_id !== null) {
                $where[] = 'ml.content_id = ?';
                $params[] = $content_id;
            }
            if ($action !== null) {
                $where[] = 'ml.action = ?';
                $params[] = $action;
            }
            if ($date_from !== null) {
                $where[] = 'ml.created_at >= ?';
                $params[] = $date_from . ' 00:00:00';
            }
            if ($date_to !== null) {
                $where[] = 'ml.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                $params[] = $date_to;
            }
            $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $count = $db->prepare('SELECT COUNT(*) FROM moderation_logs ml' . $where_sql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare(
                'SELECT ml.id, ml.content_type, ml.content_id, ml.user_id, u.username, ml.action,
                        ml.reason, ml.old_status, ml.new_status, ml.created_at
                 FROM moderation_logs ml
                 LEFT JOIN users u ON ml.user_id = u.id' . $where_sql . ' ORDER BY ml.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
            );
            $query->execute($params);
            platform_api_response(200, [
                'site' => $site,
                'logs' => $query->fetchAll(),
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'pages' => max(1, (int) ceil($total / $per_page)),
            ]);
        }

        if ($operation === 'getModerationLog') {
            $id = platform_api_query_id('id');
            $query = $db->prepare(
                'SELECT ml.id, ml.content_type, ml.content_id, ml.user_id, u.username, ml.action,
                        ml.reason, ml.old_status, ml.new_status, ml.created_at
                 FROM moderation_logs ml
                 LEFT JOIN users u ON ml.user_id = u.id
                 WHERE ml.id = ?'
            );
            $query->execute([$id]);
            $log = $query->fetch();
            if ($log === false) {
                platform_api_response(404, ['error' => '本站没有这条审核日志。']);
            }
            platform_api_response(200, ['site' => $site, 'log' => $log]);
        }

        if ($operation === 'downloadLogs') {
            $log_type = platform_api_filter('log_type', ['operation', 'moderation']);
            if ($log_type === null) {
                throw new InvalidArgumentException();
            }
            [$page, $per_page, $offset] = platform_api_export_page();
            $action = platform_api_log_filter('action', operation_log: $log_type === 'operation');
            $date_from = platform_api_date('date_from');
            $date_to = platform_api_date('date_to');
            if ($log_type === 'operation') {
                $target_type = platform_api_log_filter('target_type');
                $user_id = platform_api_optional_id('user_id');
                $where = [];
                $params = [];
                if ($action !== null) {
                    $where[] = 'ol.action = ?';
                    $params[] = $action;
                }
                if ($target_type !== null) {
                    $where[] = 'ol.target_type = ?';
                    $params[] = $target_type;
                }
                if ($user_id !== null) {
                    $where[] = 'ol.user_id = ?';
                    $params[] = $user_id;
                }
                if ($date_from !== null) {
                    $where[] = 'ol.created_at >= ?';
                    $params[] = $date_from . ' 00:00:00';
                }
                if ($date_to !== null) {
                    $where[] = 'ol.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                    $params[] = $date_to;
                }
                $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
                $logs = $db->prepare(
                    'SELECT ol.id, ol.user_id, ol.username, ol.action, ol.target_type, ol.target_id,
                            ol.details, ol.ip_address, ol.created_at
                     FROM operation_logs ol' . $where_sql . ' ORDER BY ol.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
                );
                $logs->execute($params);
                $rows = $logs->fetchAll();
            } else {
                $content_type = platform_api_log_filter('content_type');
                $content_id = platform_api_optional_id('content_id');
                $where = [];
                $params = [];
                if ($content_type !== null) {
                    $where[] = 'ml.content_type = ?';
                    $params[] = $content_type;
                }
                if ($content_id !== null) {
                    $where[] = 'ml.content_id = ?';
                    $params[] = $content_id;
                }
                if ($action !== null) {
                    $where[] = 'ml.action = ?';
                    $params[] = $action;
                }
                if ($date_from !== null) {
                    $where[] = 'ml.created_at >= ?';
                    $params[] = $date_from . ' 00:00:00';
                }
                if ($date_to !== null) {
                    $where[] = 'ml.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                    $params[] = $date_to;
                }
                $where_sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
                $logs = $db->prepare(
                    'SELECT ml.id, ml.content_type, ml.content_id, ml.user_id, u.username, ml.action,
                            ml.reason, ml.old_status, ml.new_status, ml.created_at
                     FROM moderation_logs ml
                     LEFT JOIN users u ON ml.user_id = u.id' . $where_sql . ' ORDER BY ml.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
                );
                $logs->execute($params);
                $rows = $logs->fetchAll();
            }
            platform_api_response(200, [
                'site' => $site,
                'log_type' => $log_type,
                'logs' => $rows,
                'count' => count($rows),
                'page' => $page,
                'per_page' => $per_page,
            ]);
        }
    }
}
