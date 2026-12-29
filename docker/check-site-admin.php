<?php
declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
define('ADMIN_INIT', true);
define('ADMIN_ITEMS_PER_PAGE', 20);
define('MVP_INIT', true);
define('SUBDIR', '/pilot');
define('SITE_URL', 'https://forum.example.test/pilot');
define('ADMIN_URL', SITE_URL . '/admin/');
define('ADMIN_TITLE', '管理员后台');
$_SERVER['SCRIPT_NAME'] = '/pilot/admin/index.php';
require __DIR__ . '/../zhongkao/admin/includes/moderation.php';
require __DIR__ . '/../zhongkao/admin/includes/site-settings.php';
require __DIR__ . '/../zhongkao/includes/content_forum.php';

function checkAdmin(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

function logAdminAction(...$args): bool
{
    return true;
}

function getAdminCSRFToken(): string
{
    return 'fixture';
}

final class SiteAdminProbe extends PDO
{
    public array $calls = [];
    public array $settings = [];
    public array $rows = [];
    public string $fail = '';
    private ?array $snapshot = null;

    public function __construct() {}
    public function beginTransaction(): bool { $this->snapshot = $this->settings; return true; }
    public function inTransaction(): bool { return $this->snapshot !== null; }
    public function commit(): bool { $this->snapshot = null; return true; }
    public function rollBack(): bool { $this->settings = $this->snapshot; $this->snapshot = null; return true; }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new SiteAdminStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }
}

final class SiteAdminStatement extends PDOStatement
{
    public function __construct(private SiteAdminProbe $db, private string $sql) {}
    public function execute(?array $params = null): bool
    {
        checkAdmin($this->db->inTransaction(), $this->sql);
        $this->db->calls[] = [$this->sql, $params];
        if ($this->db->fail === 'log' && str_contains($this->sql, 'INSERT INTO moderation_logs')) return false;
        if ($this->db->fail === 'delta' && str_contains($this->sql, 'reply_count = reply_count')) {
            throw new RuntimeException('injected delta failure');
        }
        if (str_starts_with($this->sql, 'INSERT INTO site_settings')) {
            [$key, $value, $type] = $params;
            if ($this->db->fail === $key) return false;
            if ($this->db->fail === 'ignore' && $key === 'site_title') return true;
            $this->db->settings[$key] = ['setting_value' => $value, 'setting_type' => $type];
        }
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return str_contains($this->sql, 'FROM site_settings') ? $this->db->settings : $this->db->rows;
    }
    public function rowCount(): int { return count($this->db->rows); }
}

foreach (['thread' => 'batch_approve_threads', 'reply' => 'batch_approve_replies'] as $type => $action) {
    $db = new SiteAdminProbe();
    $db->rows = [['id' => 2, 'thread_id' => 12, 'status' => 'reviewing']];
    $input = ['ids' => [1, 2, 2, 3, 4]];
    [, , $data] = adminChangeContentStatus($db, $type, $action, 7, $input);
    checkAdmin($data === ['count' => 1, 'requested' => 4], '混选计数');
    checkAdmin(str_contains($db->calls[0][0], "status = 'reviewing'") && str_contains($db->calls[0][0], 'FOR UPDATE'), '仅锁定待审');
    checkAdmin($db->calls[1][1] === ['normal', 2] && str_contains($db->calls[1][0], "status = 'reviewing'"), '仅更新待审');
    checkAdmin($db->calls[2][1] === [$type, 2, 7, 'approved', null, 'normal'], '批量审核记录参数');
    if ($type === 'reply') {
        checkAdmin($db->calls[3][1] === [12, 1, 12]
            && str_contains($db->calls[3][0], 'reply_count = reply_count + CASE id')
            && str_contains($db->calls[3][0], 'WHERE id IN (?)'), '批量回复原子计数');
    }
    $db->calls = $db->rows = [];
    [, , $data] = adminChangeContentStatus($db, $type, $action, 7, $input);
    checkAdmin($data['count'] === 0 && count($db->calls) === 1, '重复请求无写入');
    $db->calls = [];
    $db->rows = [['id' => 9, 'thread_id' => 12, 'status' => 'reviewing']];
    adminChangeContentStatus($db, $type, 'reject_' . $type, 7, ['id' => 9, 'reason' => ' 请补充出处 ']);
    checkAdmin($db->calls[2][1] === [$type, 9, 7, 'rejected', '请补充出处', 'rejected'], '拒绝原因');
    if ($type === 'reply') checkAdmin(count($db->calls) === 3, '拒绝待审回复不改公开计数');
    $db->calls = [];
    $db->rows = [
        ['id' => 1, 'thread_id' => 12, 'status' => 'reviewing'],
        ['id' => 2, 'thread_id' => 12, 'status' => 'reviewing'],
    ];
    adminChangeContentStatus($db, $type, $action, 7, $input);
    checkAdmin($db->calls[2][1][1] === 1 && $db->calls[2][1][7] === 2, '一次写入全部审核记录');
    if ($type === 'reply') {
        checkAdmin($db->calls[3][1] === [12, 2, 12], '同一帖子的回复合并计数增量');
    }
    $db->calls = [];
    $db->rows = [
        ['id' => 1, 'thread_id' => 20, 'status' => 'reviewing'],
        ['id' => 2, 'thread_id' => 12, 'status' => 'reviewing'],
        ['id' => 3, 'thread_id' => 20, 'status' => 'reviewing'],
    ];
    [, , $data] = adminChangeContentStatus($db, $type, $action, 7, ['ids' => [1, 2, 3]]);
    checkAdmin($data === ['count' => 3, 'requested' => 3], '批量目标计数');
    checkAdmin($db->calls[2][1] === [
        $type, 1, 7, 'approved', null, 'normal',
        $type, 2, 7, 'approved', null, 'normal',
        $type, 3, 7, 'approved', null, 'normal',
    ], '一次写入全部审核记录');
    if ($type === 'reply') {
        checkAdmin($db->calls[3][1] === [12, 1, 20, 2, 12, 20]
            && substr_count($db->calls[3][0], '?') === 6, '一次调整并排序多个帖子');
    }
    $db->fail = 'log';
    $failed = false;
    try {
        adminChangeContentStatus($db, $type, $action, 7, $input);
    } catch (RuntimeException $expected) {
        $failed = true;
    }
    checkAdmin($failed && !$db->inTransaction(), '审核日志失败须结束事务');
}

$db = new SiteAdminProbe();
$db->rows = [['id' => 1, 'thread_id' => 12, 'status' => 'normal']];
adminChangeContentStatus($db, 'reply', 'delete_reply', 7, ['id' => 1]);
checkAdmin($db->calls[2][1] === [12, -1, 12]
    && str_contains($db->calls[2][0], 'reply_count = reply_count + CASE id'), '删除公开回复扣减计数');
$db->calls = [];
$db->rows = [['id' => 2, 'thread_id' => 12, 'status' => 'rejected']];
adminChangeContentStatus($db, 'reply', 'delete_reply', 7, ['id' => 2]);
checkAdmin(count($db->calls) === 2, '删除非公开回复不改计数');
$db->calls = [];
$db->rows = [
    ['id' => 10, 'thread_id' => 20, 'status' => 'normal'],
    ['id' => 11, 'thread_id' => 20, 'status' => 'reviewing'],
    ['id' => 12, 'thread_id' => 12, 'status' => 'normal'],
    ['id' => 13, 'thread_id' => 12, 'status' => 'rejected'],
    ['id' => 14, 'thread_id' => 30, 'status' => 'reviewing'],
];
[, , $data] = adminChangeContentStatus($db, 'reply', 'batch_delete_replies', 7, ['ids' => [10, 11, 12, 13, 14, 10]]);
checkAdmin($data === ['count' => 5, 'requested' => 5]
    && $db->calls[2][1] === [12, -1, 20, -1, 12, 20], '混合状态批量删除只扣公开回复');

$db = new SiteAdminProbe();
$db->beginTransaction();
adminAdjustReplyCounts($db, [12 => 0, 20 => 0]);
checkAdmin($db->calls === [], '零增量不更新帖子');
$deltas = [];
for ($id = 1; $id <= 1001; ++$id) {
    $deltas[$id] = $id % 2 ? 1 : -1;
}
adminAdjustReplyCounts($db, $deltas);
checkAdmin(count($db->calls) === 3
    && $db->calls[0][1][0] === 1 && $db->calls[0][1][1] === 1
    && $db->calls[0][1][998] === 500 && $db->calls[0][1][999] === -1
    && $db->calls[0][1][1000] === 1 && $db->calls[0][1][1499] === 500
    && $db->calls[1][1][0] === 501 && $db->calls[1][1][1000] === 501
    && $db->calls[2][1] === [1001, 1, 1001], '计数增量按 500 帖子分块排序');

$db = new SiteAdminProbe();
$db->rows = [['id' => 1, 'thread_id' => 12, 'status' => 'reviewing']];
$db->fail = 'delta';
$failed = false;
try {
    adminChangeContentStatus($db, 'reply', 'approve_reply', 7, ['id' => 1]);
} catch (RuntimeException $expected) {
    $failed = true;
}
checkAdmin($failed && !$db->inTransaction(), '计数更新失败须回滚审核事务');

$db = new SiteAdminProbe();
$db->rows = [['id' => 3], ['id' => 8]];
checkAdmin(adminEmptyTrash($db, 'thread') === 2, '帖子回收站计数');
checkAdmin(str_contains($db->calls[1][0], 'DELETE FROM replies') && $db->calls[1][1] === [3, 8], '先删关联回复');
checkAdmin(str_contains($db->calls[2][0], 'DELETE FROM threads') && $db->calls[2][1] === [3, 8], '只删锁定帖子');

$db = new SiteAdminProbe();
$db->rows = [['id' => 8], ['id' => 5], ['id' => 6]];
checkAdmin(adminEmptyTrash($db, 'reply') === 3, '回复回收站计数');
checkAdmin(str_contains($db->calls[1][0], 'DELETE FROM replies') && $db->calls[1][1] === [8, 5, 6], '删除全部锁定回复');
checkAdmin(count($db->calls) === 2, '清理已删除回复不改公开计数');

$input = [
    'settings_version' => adminSettingsVersion([]), 'site_name' => '论坛', 'site_title' => '首页',
    'site_description' => '', 'site_keywords' => '', 'invite_code_price' => '2.3', 'sales_enabled' => '0',
];
foreach (['', '0', '0.00', '-2', '0.001', '1e2', '100000000'] as $price) {
    try {
        adminSettingsInput(['invite_code_price' => $price] + $input);
        throw new RuntimeException('错误价格通过校验');
    } catch (InvalidArgumentException $expected) {}
}
foreach (['site_name', 'ignore'] as $fail) {
    $db->fail = $fail;
    $failed = false;
    try {
        adminSaveSettings($db, $input);
    } catch (RuntimeException $expected) {
        $failed = true;
    }
    checkAdmin($failed && $db->settings === [] && !$db->inTransaction(), '写入失败或回读不符须整组回滚');
}
$db->fail = '';
$saved = adminSaveSettings($db, $input);
checkAdmin($saved['invite_code_price']['setting_value'] === '2.30' && $saved['sales_enabled']['setting_value'] === '0', '价格和停售');
try {
    adminSaveSettings($db, ['site_title' => '覆盖'] + $input);
    throw new RuntimeException('未拦截旧设置版本');
} catch (DomainException $expected) {
    checkAdmin($db->settings === $saved && !$db->inTransaction(), '冲突须保留原值');
}
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/admin/includes/invites_helpers.php';
$invite = [
    'id' => 17, 'code' => 'LOCAL-ROW', 'status' => 'active', 'order_id' => null,
    'used_by' => null, 'used_at' => null, 'created_at' => '2026-01-01 00:00:00',
];
$document = new DOMDocument();
$document->loadHTML('<table>' . renderInviteTableRow($invite) . '</table>');
$buttons = $document->getElementsByTagName('button');
checkAdmin($buttons->length === 2, '可用赠码应提供复制和单删');
foreach ($buttons as $button) {
    checkAdmin($button->getAttribute('type') === 'button', '行内操作不能提交批量删除表单');
    checkAdmin($button->getAttribute('aria-label') !== '', '图标按钮缺少名称');
}
foreach ([['order_id' => '0'], ['status' => 'inconsistent'], ['status' => 'used']] as $override) {
    $row = renderInviteTableRow($override + $invite);
    checkAdmin(!str_contains($row, 'invite-checkbox') && !str_contains($row, 'deleteInvite('), '不能删除的码不应显示删除控件');
}
$document->loadHTML(renderGenerateModal());
$submit = $document->getElementById('generateSubmit');
checkAdmin($submit?->getAttribute('form') === 'generateForm' && $submit->getAttribute('type') === 'submit', '生成按钮须提交数量校验表单');
$filters = getInviteFilters(['search_code' => '0', 'status' => 'active']);
checkAdmin(buildInviteWhereClause($filters)['params'] === ['search_code' => '%0%', 'status' => 'active'], '搜索数字零不能丢失');
require __DIR__ . '/../zhongkao/admin/common/render.php';
function adminPageDatabase(): PDO { return $GLOBALS['db']; }
function adminCSRFField(): string { return ''; }

$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE categories(id INTEGER PRIMARY KEY, slug, name, description, seo_title, seo_description, sort_order, is_active, thread_count);
    CREATE TABLE threads(category_id, status);
    INSERT INTO categories VALUES (1,'last','末栏',NULL,NULL,NULL,2,1,99),
        (3,'active','启用栏',NULL,NULL,NULL,1,1,99), (2,'off','停用栏',NULL,'SEO-title','SEO-body',1,0,99);
    INSERT INTO threads VALUES (2,'normal'), (2,'reviewing'), (2,'deleted'), (3,'normal')");
$description = str_repeat('完整描述 & ', 100) . '结尾';
$db->prepare('UPDATE categories SET description = ? WHERE id = 2')->execute([$description]);
ob_start();
require __DIR__ . '/../zhongkao/admin/pages/categories.php';
$html = ob_get_clean();
checkAdmin(array_column($categories, 'id') === [2, 3, 1], '含停用栏目，按排序值和 ID 排列');
checkAdmin(array_column($categories, 'thread_count') === [3, 1, 0], '按全部状态的实际帖子数显示');
checkAdmin($categories[0] == [
    'id' => 2, 'slug' => 'off', 'name' => '停用栏', 'description' => $description,
    'sort_order' => 1, 'is_active' => 0, 'thread_count' => 3,
], '仅读取列表和编辑所需字段');
checkAdmin(str_contains($html, $description) && str_contains($html, 'toggleStatus(2)')
    && !str_contains($html, 'SEO-'), '保留完整编辑描述和启用操作，不输出 SEO 字段');
echo "PASS: site admin moderation, trash, settings, invite controls, categories\n";

echo "PASS: site admin moderation, trash, settings, invite controls\n";

require __DIR__ . '/../zhongkao/includes/stats_reporting.php';
require __DIR__ . '/../zhongkao/includes/cache_helpers.php';
require __DIR__ . '/../zhongkao/admin/common/notices.php';
require __DIR__ . '/../zhongkao/admin/includes/stats.php';

function getDatabase(): ?PDO { return $GLOBALS['db']; }

final class PendingDatabase extends PDO
{
    public int $queries = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->queries;
        return parent::prepare($query, $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        ++$this->queries;
        return parent::query($query, $fetchMode, ...$args);
    }
}

$current_user = ['username' => 'admin'];
foreach ([[1, 2], [0, 0], [null, 2], [1, null], [null, 0], [null, null]] as [$threads, $replies]) {
    $db = isset($threads) || isset($replies) ? new PendingDatabase('sqlite::memory:') : null;
    foreach (['threads' => $threads, 'replies' => $replies] as $table => $count) {
        if ($count === null) continue;
        $db->exec("CREATE TABLE $table (status TEXT); INSERT INTO $table VALUES ('normal'), ('rejected')");
        for ($i = 0; $i < $count; ++$i) $db->exec("INSERT INTO $table VALUES ('reviewing')");
    }
    ob_start();
    $pending_tasks = getPendingTasks();
    require __DIR__ . '/../zhongkao/admin/common/sidebar.php';
    $sidebar = ob_get_clean();
    checkAdmin($pending_tasks === ['pending_threads' => $threads, 'pending_replies' => $replies], '待审核数量或缺表降级错误');
    $missing = $threads === null || $replies === null;
    if ($db) checkAdmin($db->queries === ($missing ? 3 : 1), '待审查询次数错误：' . $db->queries);

    // 侧栏之后连接不可用，仪表盘仍应显示同一份待审数据。
    $db = null;
    ob_start();
    require __DIR__ . '/../zhongkao/admin/includes/dashboard-data.php';
    require __DIR__ . '/../zhongkao/admin/pages/dashboard.php';
    $dashboard = ob_get_clean();
    $positive = array_map('strval', array_values(array_filter([$threads, $replies])));
    preg_match_all('/class="nav-badge">(\d+)</', $sidebar, $badges);
    preg_match_all('~<strong>(\d+)</strong> 个待审核~', $dashboard, $tasks);
    checkAdmin($badges[1] === $positive && $tasks[1] === $positive, '侧栏和仪表盘待审数量或顺序错误');
    checkAdmin(str_contains($dashboard, '待审核数量暂时不可用') === $missing, '缺少待审数据提示');
    checkAdmin(str_contains($dashboard, '暂无待处理事项') === ($threads === 0 && $replies === 0), '缺数不能当作无待审');
    checkAdmin(str_contains($dashboard, 'src="/pilot/assets/js/chart.js-3.7.1/chart.min.js"'), '仪表盘图表脚本未本地化');
    checkAdmin(!str_contains($dashboard, 's1.pstatp.com'), '仪表盘仍引用外部 CDN');
}

$_GET = ['page' => 'dashboard'];
$current_user = ['username' => 'admin'];
ob_start();
require __DIR__ . '/../zhongkao/admin/common/header.php';
require __DIR__ . '/../zhongkao/admin/common/footer.php';
$adminChrome = ob_get_clean();
foreach ([
    'href="/pilot/assets/css/bootstrap-5.1.3/bootstrap.min.css"',
    'href="/pilot/assets/font-awesome/6.0.0/css/all.min.css"',
    'src="/pilot/assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js"',
    'href="https://forum.example.test/pilot/admin/assets/css/styles.css?v=2.2"',
    'src="https://forum.example.test/pilot/admin/assets/js/admin.js?v=2.3"',
] as $asset) {
    checkAdmin(str_contains($adminChrome, $asset), '管理后台资源地址错误：' . $asset);
}
checkAdmin(!preg_match('~<(?:link|script)\b[^>]*(?:href|src)="(?:https?:)?//(?:s1\.pstatp\.com|cdnjs\.cloudflare\.com)~', $adminChrome),
    '管理后台仍引用外部 CDN');
echo "PASS: shared pending counts, zero, missing tables, offline, nested admin asset paths\n";
