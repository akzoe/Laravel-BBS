<?php
declare(strict_types=1);

define('ADMIN_INIT', true);
define('ADMIN_ITEMS_PER_PAGE', 3);

function checkInviteAdmin(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function writeLog(...$args): void {}

require __DIR__ . '/../zhongkao/admin/includes/invites_data.php';

function inviteReferenceWhere(array $filters): array
{
    $conditions = ['1=1'];
    $params = [];
    if ($filters['search_code'] !== '') {
        $conditions[] = 'code LIKE :search_code';
        $params['search_code'] = '%' . $filters['search_code'] . '%';
    }
    if ($filters['search_user'] !== '') {
        $conditions[] = 'used_by LIKE :search_user';
        $params['search_user'] = '%' . $filters['search_user'] . '%';
    }
    if ($filters['filter_status'] !== '') {
        $conditions[] = ADMIN_INVITE_STATUS . ' = :status';
        $params['status'] = $filters['filter_status'];
    }
    if (!empty($filters['date_from'])) {
        $conditions[] = 'DATE(created_at) >= :date_from';
        $params['date_from'] = $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $conditions[] = 'DATE(created_at) <= :date_to';
        $params['date_to'] = $filters['date_to'];
    }
    return ['where' => implode(' AND ', $conditions), 'params' => $params];
}

final class InviteQueryProbe extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements[] = $query;
        return parent::prepare($query, $options);
    }
}

final class InviteStatementFailureProbe
{
    public function __construct(private string $stage)
    {
    }

    public function bindValue(string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if ($this->stage === 'bind') {
            throw new PDOException('Lost connection to MySQL server during query');
        }
        return true;
    }

    public function execute(?array $params = null): bool
    {
        if ($this->stage === 'execute') {
            throw new PDOException('MySQL server has gone away');
        }
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->stage === 'fetch') {
            throw new PDOException('Lost connection to MySQL server during query');
        }
        return 0;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT): mixed
    {
        if ($this->stage === 'fetch') {
            throw new PDOException('Lost connection to MySQL server during query');
        }
        return [];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT): array
    {
        if ($this->stage === 'fetch') {
            throw new PDOException('Lost connection to MySQL server during query');
        }
        return [];
    }
}

final class InviteConnectionFailureProbe
{
    public function __construct(private string $stage)
    {
    }

    public function prepare(string $query, array $options = []): mixed
    {
        if ($this->stage === 'prepare') {
            throw new PDOException('MySQL server has gone away');
        }
        return new InviteStatementFailureProbe($this->stage);
    }
}

function inviteFixture(): InviteQueryProbe
{
    $db = new InviteQueryProbe('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('CREATE TABLE invite_codes (
        id INTEGER PRIMARY KEY,
        code TEXT NOT NULL UNIQUE,
        order_id TEXT UNIQUE,
        amount DECIMAL(10, 2) NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT "active",
        used_by TEXT,
        recipient_user_id INTEGER,
        used_at DATETIME,
        created_at DATETIME NOT NULL
    )');
    $rows = [
        [1, 'CODE01', null, '1.00', 'active', null, null, '2026-01-01 00:00:00'],
        [2, 'CODE02', null, '2.00', 'active', 'u1', null, '2026-01-01 23:59:59'],
        [3, 'CODE03', null, '3.00', 'active', null, '2026-01-02 00:00:00', '2026-01-02 00:00:00'],
        [4, 'CODE04', null, '4.00', 'active', 'u2', '2026-01-02 00:00:00', '2026-01-02 12:00:00'],
        [5, 'CODE05', null, '5.00', 'used', 'u1', null, '2026-01-03 00:00:00'],
        [6, 'CODE06', 'ORD06', '6.00', 'used', 'u1', '2026-01-03 00:00:00', '2026-01-01 23:59:59'],
        [7, 'CODE07', null, '7.00', 'used', null, null, '2026-01-02 00:00:00'],
        [8, 'CODE08', null, '8.00', 'used', 'u3', '2026-01-04 00:00:00', '2026-01-04 00:00:00'],
        [9, 'CODE09', null, '9.00', 'inconsistent', 'u1', null, '2026-01-05 00:00:00'],
        [10, 'CODE10', null, '10.00', 'inconsistent', null, null, '2026-01-05 00:00:00'],
        [11, 'CODE11', null, '11.00', 'refund_hold', 'u1', '2026-01-02 00:00:00', '2026-01-06 00:00:00'],
        [12, 'CODE12', null, '12.00', 'refund_hold', null, null, '2026-01-06 00:00:00'],
        [13, 'CODE13', null, '13.00', 'revoked', 'u4', '2026-01-02 00:00:00', '2026-01-07 00:00:00'],
        [14, 'CODE14', null, '14.00', 'archived', null, null, '2026-01-07 00:00:00'],
        [15, 'CODE15', null, '15.00', 'active', 'u5', '2026-01-08 00:00:00', '2026-01-08 00:00:00'],
        [16, 'CODE16', null, '16.00', 'used', '', null, '2026-01-02 00:00:00'],
        [17, 'CODE17', null, '17.00', 'active', '', null, '2026-01-02 00:00:00'],
    ];
    $insert = $db->prepare(
        'INSERT INTO invite_codes (id, code, order_id, amount, status, used_by, used_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($rows as $row) {
        $insert->execute($row);
    }
    $db->exec('UPDATE invite_codes SET recipient_user_id = 1 WHERE id IN (5,6)');
    return $db;
}

$db = inviteFixture();
$cases = [];
foreach (['', 'active', 'inconsistent', 'used', 'refund_hold', 'revoked', 'not-a-status'] as $status) {
    $cases[] = ['status' => $status];
    foreach ([
        ['search_code' => 'CODE'],
        ['search_code' => '0'],
        ['search_code' => 'NOPE'],
        ['search_user' => 'u1'],
        ['search_user' => 'user'],
        ['date_from' => '2026-01-02'],
        ['date_to' => '2026-01-02'],
        ['date_from' => '2026-01-01', 'date_to' => '2026-01-02'],
        ['search_user' => 'u1', 'date_from' => '2026-01-01', 'date_to' => '2026-01-02'],
        ['page_num' => '4'],
    ] as $extra) {
        $cases[] = ['status' => $status] + $extra;
    }
}

foreach ($cases as $input) {
    $filters = getInviteFilters($input);
    $candidateWhere = buildInviteWhereClause($filters);
    $referenceWhere = inviteReferenceWhere($filters);

    $candidateStats = getInviteStats($db, $candidateWhere);
    $referenceStatsStatement = $db->prepare(
        "SELECT COUNT(*) AS total,
            COUNT(CASE WHEN status = 'active' AND used_by IS NULL AND recipient_user_id IS NULL AND used_at IS NULL THEN 1 END) AS unused,
            COUNT(CASE WHEN status = 'used' THEN 1 END) AS used,
            COUNT(DISTINCT CASE WHEN status = 'used' THEN recipient_user_id END) AS unique_users
         FROM invite_codes WHERE " . $referenceWhere['where']
    );
    $referenceStatsStatement->execute($referenceWhere['params']);
    $referenceStats = array_map('intval', $referenceStatsStatement->fetch(PDO::FETCH_ASSOC));
    checkInviteAdmin($candidateStats === $referenceStats, '邀请码统计与原派生状态不一致：' . json_encode($input));

    $offset = ($filters['page_num'] - 1) * $filters['per_page'];
    $candidateRows = getInvitesList($db, $candidateWhere, $filters['per_page'], $offset);
    $referenceRowsStatement = $db->prepare(
        'SELECT id, code, ' . ADMIN_INVITE_STATUS . ' AS status, used_by, amount, order_id, created_at, used_at
         FROM invite_codes WHERE ' . $referenceWhere['where'] . '
         ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($referenceWhere['params'] as $key => $value) {
        $referenceRowsStatement->bindValue(':' . $key, $value);
    }
    $referenceRowsStatement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
    $referenceRowsStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $referenceRowsStatement->execute();
    checkInviteAdmin($candidateRows === $referenceRowsStatement->fetchAll(), '邀请码列表与原派生状态不一致：' . json_encode($input));

    $candidateExportRows = $db->prepare(
        'SELECT id, code, ' . ADMIN_INVITE_STATUS . ' AS status, used_by, amount, order_id, created_at, used_at
         FROM invite_codes WHERE ' . $candidateWhere['where'] . '
         ORDER BY created_at DESC, id DESC'
    );
    $candidateExportRows->execute($candidateWhere['params']);
    $referenceExportRows = $db->prepare(
        'SELECT id, code, ' . ADMIN_INVITE_STATUS . ' AS status, used_by, amount, order_id, created_at, used_at
         FROM invite_codes WHERE ' . $referenceWhere['where'] . '
         ORDER BY created_at DESC, id DESC'
    );
    $referenceExportRows->execute($referenceWhere['params']);
    checkInviteAdmin(
        $candidateExportRows->fetchAll() === $referenceExportRows->fetchAll(),
        '邀请码导出与原派生状态不一致：' . json_encode($input)
    );
}

foreach (['refund_hold', 'revoked'] as $status) {
    $filters = getInviteFilters(['status' => $status]);
    $where = buildInviteWhereClause($filters);
    checkInviteAdmin(
        $where['where'] === '1=1 AND status = :status'
        && $where['params'] === ['status' => $status]
        && $where['indexed_status_filter'] === $status,
        "{$status} 筛选必须直接使用 status 索引"
    );
    $db->statements = [];
    $stats = getInviteStats($db, $where);
    checkInviteAdmin(count($db->statements) === 1, "{$status} 统计必须只执行一次查询");
    checkInviteAdmin(
        str_contains($db->statements[0], 'status = :status')
        && !str_contains($db->statements[0], 'CASE WHEN status'),
        "{$status} 统计仍绑定派生状态表达式"
    );
    $expected = $status === 'refund_hold' ? 2 : 1;
    checkInviteAdmin(
        $stats === ['total' => $expected, 'unused' => 0, 'used' => 0, 'unique_users' => 0],
        "{$status} 的其余三项统计应为零"
    );
}

foreach ([
    ['status' => 'refund_hold', 'search_user' => 'u1'],
    ['status' => 'refund_hold', 'search_code' => 'CODE'],
    ['status' => 'revoked', 'search_user' => 'u1', 'date_from' => '2026-01-01'],
] as $input) {
    $where = buildInviteWhereClause(getInviteFilters($input));
    checkInviteAdmin(
        $where['indexed_status_filter'] === ''
        && str_contains($where['where'], ADMIN_INVITE_STATUS . ' = :status'),
        '搜索组合必须保留原有派生状态查询路径：' . json_encode($input)
    );
    $db->statements = [];
    getInviteStats($db, $where);
    checkInviteAdmin(
        count($db->statements) === 1
        && str_contains($db->statements[0], 'COUNT(DISTINCT CASE WHEN status = \'used\'')
        && str_contains($db->statements[0], ADMIN_INVITE_STATUS . ' = :status'),
        '搜索组合必须保留原统计查询：' . json_encode($input)
    );
}

$where = buildInviteWhereClause(getInviteFilters([
    'status' => 'revoked',
    'date_from' => '2026-01-01',
    'date_to' => '2026-01-31',
]));
checkInviteAdmin(
    $where['where'] === '1=1 AND status = :status AND DATE(created_at) >= :date_from AND DATE(created_at) <= :date_to'
    && $where['params'] === ['status' => 'revoked', 'date_from' => '2026-01-01', 'date_to' => '2026-01-31']
    && $where['indexed_status_filter'] === 'revoked',
    '终态筛选与日期范围组合必须继续使用 status 索引'
);
$db->statements = [];
$stats = getInviteStats($db, $where);
checkInviteAdmin(
    count($db->statements) === 1
    && str_contains($db->statements[0], 'status = :status')
    && !str_contains($db->statements[0], 'CASE WHEN status')
    && $stats === ['total' => 1, 'unused' => 0, 'used' => 0, 'unique_users' => 0],
    '终态筛选与日期范围组合统计错误'
);

foreach (['active', 'used', 'inconsistent'] as $status) {
    $where = buildInviteWhereClause(getInviteFilters(['status' => $status]));
    $db->statements = [];
    getInviteStats($db, $where);
    checkInviteAdmin(
        count($db->statements) === 1
        && str_contains($db->statements[0], ADMIN_INVITE_STATUS . ' = :status'),
        "{$status} 非终态筛选不应改变原有查询路径"
    );
}

$empty = new PDO('sqlite::memory:');
$empty->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$where = buildInviteWhereClause(getInviteFilters(['status' => 'revoked']));
checkInviteAdmin(getInviteStats($empty, $where) === false, '缺少邀请码表时统计应保持降级');
checkInviteAdmin(getInvitesList($empty, $where, 20, 0) === false, '缺少邀请码表时列表应保持降级');

foreach (['prepare', 'execute', 'fetch'] as $stage) {
    $probe = new InviteConnectionFailureProbe($stage);
    foreach (['revoked', 'refund_hold', 'active'] as $status) {
        $where = buildInviteWhereClause(getInviteFilters(['status' => $status]));
        checkInviteAdmin(
            getInviteStats($probe, $where) === false,
            "统计遇到 {$stage} 阶段断连必须返回 false：{$status}"
        );
        checkInviteAdmin(
            getInvitesList($probe, $where, 20, 0) === false,
            "列表遇到 {$stage} 阶段断连必须返回 false：{$status}"
        );
    }
}

$bindProbe = new InviteConnectionFailureProbe('bind');
foreach (['revoked', 'refund_hold', 'active'] as $status) {
    $where = buildInviteWhereClause(getInviteFilters(['status' => $status]));
    checkInviteAdmin(
        getInvitesList($bindProbe, $where, 20, 0) === false,
        "列表遇到参数绑定阶段断连必须返回 false：{$status}"
    );
}

echo "PASS admin invite status filters, search fallbacks, aggregate parity, pagination and failures\n";
