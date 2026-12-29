<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

define('MVP_INIT', true);
define('ADMIN_INIT', true);
define('SUBDIR', '/pilot');
$_SERVER['SCRIPT_NAME'] = '/pilot/admin/index.php';
require dirname(__DIR__) . '/zhongkao/includes/stats_reporting.php';
require dirname(__DIR__) . '/zhongkao/includes/cache_helpers.php';
require dirname(__DIR__) . '/zhongkao/api/export_rows.php';

function checkReporting(bool $ok, string $description): void {
    if (!$ok) {
        throw new RuntimeException($description);
    }
}

class ReportingStatement extends PDOStatement {
    public function __construct(private string $sql, private array $row) {}

    public function execute(?array $params = null): bool {
        checkReporting(substr_count($this->sql, '?') === count($params ?? []), '日期参数数量错误');
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed {
        return $this->row;
    }

    public function fetchColumn(int $column = 0): mixed {
        return 101;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        checkReporting((bool)preg_match('/ORDER BY t\.created_at DESC, t\.id DESC LIMIT (\d+) OFFSET (\d+)$/', $this->sql, $matches), '排序或分页错误');
        return array_map(static fn ($id) => ['order_id' => $id], array_slice(range(101, 1), (int)$matches[2], (int)$matches[1]));
    }
}

class ReportingDatabase extends PDO {
    public bool $missingReplies = false;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false {
        checkReporting(!str_contains($query, 'credit_logs'), '不应读取不存在的积分表');
        if ($this->missingReplies && str_contains($query, 'FROM replies')) {
            throw new PDOException('模拟回复表不可用');
        }
        $row = match (true) {
            str_contains($query, 'AS paid_orders') => [
                'paid_orders' => 2, 'gross_revenue' => '19.98', 'refunded_orders' => 1,
                'refund_amount' => '9.99', 'net_revenue' => '9.99',
            ],
            str_contains($query, 'AS used_codes') => ['used_codes' => 2, 'free_codes_used' => 1, 'identified_users' => 1, 'unidentified_codes' => 1],
            str_contains($query, 'AS average') => ['average' => 100],
            str_contains($query, 'AS reviewed') => ['reviewed' => 0, 'approved' => 0],
            str_contains($query, 'AS active_users') => ['active_users' => 0],
            str_contains($query, "threads WHERE status = 'reviewing'") => ['cnt' => 1],
            default => ['cnt' => 0],
        };
        return new ReportingStatement($query, $row);
    }
}

function getDatabase(): PDO {
    static $db;
    return $db ??= new ReportingDatabase();
}

$db = getDatabase();
$result = getBusinessStats('week');
checkReporting(!$result['unavailable'], '正常查询不应标记为失败');
checkReporting($result['operation_efficiency']['pending_threads'] === 1, '待审帖丢失');
checkReporting($result['revenue']['paid_orders'] === 2 && $result['revenue']['net_revenue'] === 9.99, '收款和净额错误');
checkReporting($result['user_value']['paying_users'] === null && $result['user_value']['unidentified_codes'] === 1, '用码人不能代替付款人');
$db->missingReplies = true;
$result = getBusinessStats('today');
checkReporting($result['operation_efficiency']['pending_threads'] === 1 && $result['operation_efficiency']['pending_replies'] === null, '缺表影响了其他指标');
checkReporting(in_array('system.replies', $result['unavailable'], true), '缺少失败提示');
$_GET = ['period' => 'total'];
ob_start();
require dirname(__DIR__) . '/zhongkao/admin/pages/content_stats.php';
$html = ob_get_clean();
checkReporting(str_contains($html, '不可用') && str_contains($html, 'text-danger">1</span>'), '经营统计未展示缺数和待审提示');
checkReporting(str_contains($html, 'src="/pilot/assets/js/chart.js-3.7.1/chart.min.js"'), '经营统计图表脚本未本地化');
checkReporting(!str_contains($html, 's1.pstatp.com') && !str_contains($html, 'cdnjs.cloudflare.com'), '经营统计仍引用外部 CDN');

$input = ['type' => 'orders', 'fields' => ['order_id'], 'limit' => 100];
$first = exportDataPage($db, $input);
$last = exportDataPage($db, $input + ['offset' => $first['next']]);
checkReporting($first['total'] === 101 && $first['next'] === 100 && $last['next'] === null, '导出分页信息错误');
checkReporting(array_column(array_merge($first['rows'], $last['rows']), 'order_id') === range(101, 1), '导出丢失或重复');
foreach ([['userType' => 'paying'], ['fields' => ['email']], ['offset' => -1]] as $bad) {
    try {
        exportDataPage($db, ['type' => 'users'] + $bad);
        throw new RuntimeException('导出应拒绝无效参数');
    } catch (InvalidArgumentException $e) {
    }
}
echo "PASS reporting mock\n";
