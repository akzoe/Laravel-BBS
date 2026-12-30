<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

const ADMIN_INVITE_STATUS = "CASE WHEN status = 'active' AND (used_by IS NOT NULL OR recipient_user_id IS NOT NULL OR used_at IS NOT NULL) THEN 'inconsistent' ELSE status END";

function getInviteFilters(array $input): array {
    $filters = [];
    foreach (['search_code', 'search_user', 'date_from', 'date_to'] as $field) {
        $filters[$field] = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
    }
    $filters['page_num'] = max(1, (int)($input['page_num'] ?? 1));
    $filters['per_page'] = ADMIN_ITEMS_PER_PAGE;
    $status = $input['status'] ?? '';
    $filters['filter_status'] = is_string($status) && isset(getInviteStatusOptions()[$status]) ? $status : '';
    foreach (['date_from', 'date_to'] as $field) {
        if (!validateDate($filters[$field])) {
            $filters[$field] = '';
        }
    }
    return $filters;
}

function buildInviteWhereClause($filters) {
    $conditions = ['1=1'];
    $params = [];
    $indexed_status_filter = '';

    if ($filters['search_code'] !== '') {
        $conditions[] = 'code LIKE :search_code';
        $params['search_code'] = '%' . $filters['search_code'] . '%';
    }

    if ($filters['search_user'] !== '') {
        $conditions[] = 'used_by LIKE :search_user';
        $params['search_user'] = '%' . $filters['search_user'] . '%';
    }

    if ($filters['filter_status'] !== '') {
        $status_filter = $filters['filter_status'];
        if (
            in_array($status_filter, ['refund_hold', 'revoked'], true)
            && $filters['search_code'] === ''
            && $filters['search_user'] === ''
        ) {
            $conditions[] = 'status = :status';
            $indexed_status_filter = $status_filter;
        } else {
            $conditions[] = ADMIN_INVITE_STATUS . ' = :status';
        }
        $params['status'] = $status_filter;
    }

    if (!empty($filters['date_from'])) {
        $conditions[] = 'DATE(created_at) >= :date_from';
        $params['date_from'] = $filters['date_from'];
    }

    if (!empty($filters['date_to'])) {
        $conditions[] = 'DATE(created_at) <= :date_to';
        $params['date_to'] = $filters['date_to'];
    }

    return [
        'where' => implode(' AND ', $conditions),
        'params' => $params,
        'indexed_status_filter' => $indexed_status_filter,
    ];
}

function getInviteStats($pdo, $where_data = ['where' => '1=1', 'params' => []]) {
    try {
        $indexed_status_filter = $where_data['indexed_status_filter'] ?? '';
        if (in_array($indexed_status_filter, ['refund_hold', 'revoked'], true)) {
            $stmt = $pdo->prepare('SELECT COUNT(*) AS total FROM invite_codes WHERE ' . $where_data['where']);
            $stmt->execute($where_data['params']);
            $total = (int)$stmt->fetchColumn();
            return [
                'total' => $total,
                'unused' => 0,
                'used' => 0,
                'unique_users' => 0,
            ];
        }

        $sql = "SELECT
            COUNT(*) as total,
            COUNT(CASE WHEN status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL THEN 1 END) as unused,
            COUNT(CASE WHEN status = 'used' THEN 1 END) as used,
            COUNT(DISTINCT CASE WHEN status = 'used' THEN recipient_user_id END) as unique_users
            FROM invite_codes
            WHERE " . $where_data['where'];

        $stmt = $pdo->prepare($sql);
        $stmt->execute($where_data['params']);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        writeLog('获取邀请码统计失败', 'error', ['error' => $e->getMessage()]);
        return false;
    }
}

function getInvitesList($pdo, $where_data, $limit, $offset) {
    try {
        $sql = 'SELECT id, code, ' . ADMIN_INVITE_STATUS . ' AS status, used_by, amount, order_id, created_at, used_at
                FROM invite_codes
                WHERE ' . $where_data['where'] . '
                ORDER BY created_at DESC, id DESC
                LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($sql);

        foreach ($where_data['params'] as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        writeLog('获取邀请码列表失败', 'error', ['error' => $e->getMessage()]);
        return false;
    }
}

function validateDate($date) {
    if (empty($date)) {
        return false;
    }

    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

function getInviteStatusOptions() {
    return [
        '' => '全部状态',
        'active' => '未使用',
        'inconsistent' => '待核对',
        'used' => '已使用',
        'refund_hold' => '退款冻结',
        'revoked' => '已作废'
    ];
}
