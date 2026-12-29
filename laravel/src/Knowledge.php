<?php

declare(strict_types=1);

namespace Forum;

use DomainException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use PDO;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Knowledge
{
    public const SETTINGS = [
        'site_name' => '站点名称', 'site_title' => '网页标题', 'site_description' => '站点描述',
        'site_keywords' => '关键词', 'invite_code_price' => '邀请码价格（元）', 'sales_enabled' => '售码状态',
    ];
    public const REQUIRED = ['site_name', 'invite_code_price', 'sales_enabled'];
    public const STATUSES = ['normal' => '已公开', 'reviewing' => '待审核', 'rejected' => '未通过', 'deleted' => '回收站'];
    public const FLAGS = ['is_sticky' => '置顶', 'is_essence' => '精华', 'is_locked' => '锁定回复'];
    private const CATEGORY = ['slug', 'name', 'description', 'seo_title', 'seo_description', 'sort_order', 'is_active'];
    private const THREAD = ['category_id', 'title', 'content', 'hidden_content', 'tags'];
    private MySqlConnection $db;

    // A null user is only supplied by the authenticated multi-site platform.
    public function __construct(private PDO $pdo, private string $site, private ?array $user = null)
    {
        $this->db = new MySqlConnection($pdo);
    }

    private function version(string $resource, array $row): string
    {
        unset($row['view_count'], $row['reply_count'], $row['thread_count']);
        return hash('sha256', serialize([$this->site, $resource, $row]));
    }

    public function settings(): array
    {
        $settings = [];
        foreach ($this->db->table('site_settings')->whereIn('setting_key', array_keys(self::SETTINGS))->get() as $row) {
            $settings[$row->setting_key] = $this->setting((array) $row);
        }
        return ['site' => $this->site, 'settings' => (object) $settings, 'available' => self::SETTINGS, 'required' => self::REQUIRED];
    }

    private function setting(array $row): array
    {
        $key = $row['setting_key'];
        $value = $row['setting_value'];
        return ['key' => $key, 'value' => $key === 'sales_enabled' ? $value === '1' : $value,
            'version' => $this->version('settings', $row)];
    }

    public function categories(): array
    {
        return $this->db->table('categories as c')->select('c.*')
            ->selectSub($this->db->table('threads')->selectRaw('COUNT(*)')->whereColumn('category_id', 'c.id'), 'total')
            ->orderBy('sort_order')->orderBy('id')->get()->map(fn($c) => (array) $c)->all();
    }

    public function threads(array $params, bool $public = false): array
    {
        $page = self::integer($params['page'] ?? 1, 1, 1000000);
        $size = self::integer($params['per_page'] ?? 20, 1, 100);
        $query = $this->db->table('threads as t')->join('categories as c', 't.category_id', '=', 'c.id');
        $status = $params['status'] ?? '';
        if ($public) {
            $query->where('t.status', 'normal')->where('c.is_active', 1);
        } elseif ($status === '') {
            $query->where('t.status', '!=', 'deleted');
        } elseif (is_string($status) && isset(self::STATUSES[$status])) {
            $query->where('t.status', $status);
        } else {
            throw new InvalidArgumentException('请选择有效的内容状态。');
        }
        if (($params['category_id'] ?? '') !== '') {
            $query->where('t.category_id', self::integer($params['category_id'], 1, 4294967295));
        }
        $search = self::text($params['search'] ?? '', 100);
        if ($search !== '') {
            if ($public && !$this->user) {
                throw new HttpException(401, '请登录后搜索。');
            }
            $query->where('t.title', 'like', '%' . addcslashes($search, '\\%_') . '%');
        }
        $total = $query->count();
        $rows = ($page - 1) * $size >= $total ? collect() : $query
            ->select('t.id', 't.title', 't.category_id', 'c.name as category_name', 't.status',
                't.is_locked', 't.is_sticky', 't.is_essence', 't.reply_count', 't.created_at', 't.updated_at')
            ->orderByDesc('t.created_at')->orderByDesc('t.id')->forPage($page, $size)->get();
        return ['threads' => $rows, 'page' => $page, 'per_page' => $size, 'total' => $total, 'pages' => max(1, (int) ceil($total / $size))];
    }

    public function detail(string $resource, string $id, bool $lock = false): array
    {
        if ($resource === 'settings') {
            if (!isset(self::SETTINGS[$id])) {
                throw new HttpException(404);
            }
            $query = $this->db->table('site_settings')->where('setting_key', $id);
        } else {
            if (!in_array($resource, ['categories', 'threads'], true)) {
                throw new HttpException(404);
            }
            $query = $this->db->table($resource)->where('id', self::integer($id, 1, 4294967295));
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$row) {
            throw new HttpException(404);
        }
        $row = (array) $row;
        return $resource === 'settings' ? $this->setting($row) : $row + ['version' => $this->version($resource, $row)];
    }

    public function write(string $resource, string $action, string $id, array $data): array
    {
        if (!in_array($resource, ['settings', 'categories', 'threads'], true)
            || !in_array($action, ['create', 'update', 'delete', 'restore'], true)
            || ($action === 'restore' && $resource !== 'threads')) {
            throw new InvalidArgumentException('操作无效。');
        }
        try {
            $result = $this->db->transaction(function () use ($resource, $action, $id, $data) {
                $old = null;
                if ($action !== 'create') {
                    $old = $this->detail($resource, $id, true);
                    if (!is_string($data['version'] ?? null) || !hash_equals($old['version'], $data['version'])) {
                        throw new DomainException('记录已变更或缺少版本，请刷新后核对。');
                    }
                    unset($data['version']);
                }
                if (in_array($action, ['delete', 'restore'], true) ? $data !== [] : $data === []) {
                    throw new InvalidArgumentException('提交字段不正确。');
                }
                $actor = $this->user['id'] ?? platform_actor_id($this->pdo);
                $id = match ($resource) {
                    'settings' => $this->saveSetting($action, $id, $data),
                    'categories' => $this->saveCategory($action, $old, $data),
                    'threads' => $this->saveThread($action, $old, $data, $actor),
                };
                $this->db->table('operation_logs')->insert([
                    'user_id' => $actor, 'username' => $this->user['username'] ?? PLATFORM_ACTOR_USERNAME,
                    'action' => $action . '_knowledge_' . $resource, 'target_type' => $resource,
                    'target_id' => $resource === 'settings' ? 0 : (int) $id,
                    'details' => json_encode(['via' => $this->user ? 'site' : 'platform', 'key' => $id, 'fields' => array_keys($data)]),
                    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '',
                ]);
                if ($action === 'delete' && $resource !== 'threads') {
                    return ['deleted' => true];
                }
                return $this->detail($resource, (string) $id);
            });
            if ($resource === 'threads' && \function_exists('clearPendingTasksCache')) {
                try {
                    $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
                } catch (\Throwable) {
                    $database = null;
                }
                if (is_string($database) && $database !== '') {
                    \clearPendingTasksCache($database, '/' . $this->site);
                }
            }
            return $result;
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('该设置或栏目标识已存在。');
        }
    }

    private function saveSetting(string $action, string $key, array $data): string
    {
        if ($action === 'create') {
            $key = self::text($data['key'] ?? null, 96);
            unset($data['key']);
        }
        if (!isset(self::SETTINGS[$key])) {
            throw new InvalidArgumentException('设置项无效。');
        }
        $table = $this->db->table('site_settings');
        if ($action === 'delete') {
            if (in_array($key, self::REQUIRED, true)) {
                throw new DomainException('站点名称、邀请码价格和售码状态为运行必需项，只能修改。');
            }
            $table->where('setting_key', $key)->delete();
            return $key;
        }
        self::fields($data, ['value']);
        $value = $data['value'] ?? null;
        [$type, $value] = match ($key) {
            'sales_enabled' => ['boolean', (string) self::flag($value)],
            'invite_code_price' => ['number', platform_price(self::text($value, 11))],
            'site_name' => ['string', platform_name(self::text($value, 128))],
            default => ['string', self::text($value, 65535)],
        };
        $values = ['setting_value' => $value, 'setting_type' => $type];
        if ($action === 'create') {
            $table->insert(['setting_key' => $key] + $values);
        } else {
            $table->where('setting_key', $key)->update($values);
        }
        return $key;
    }

    private function saveCategory(string $action, ?array $old, array $data): int
    {
        $table = $this->db->table('categories');
        if ($action === 'delete') {
            if ($this->db->table('threads')->where('category_id', $old['id'])->exists()) {
                throw new DomainException('栏目仍有内容，包括回收站中的帖子，无法删除。');
            }
            $table->where('id', $old['id'])->delete();
            return $old['id'];
        }
        self::fields($data, self::CATEGORY);
        foreach ($data as $key => $value) {
            $data[$key] = match ($key) {
                'name' => platform_name(self::text($value, 128)),
                'slug' => platform_category_slug(self::text($value, 96)),
                'is_active' => self::flag($value),
                'sort_order' => self::integer($value, -2147483648, 2147483647),
                default => self::text($value, $key === 'seo_title' ? 255 : 65535),
            };
        }
        if (!$old) {
            if (!isset($data['name'], $data['slug'])) {
                throw new InvalidArgumentException('请填写栏目名称和标识。');
            }
            return $table->insertGetId($data);
        }
        $table->where('id', $old['id'])->update($data);
        return $old['id'];
    }

    private function saveThread(string $action, ?array $old, array $data, int $actor): int
    {
        if ($old && ($old['status'] === 'deleted') !== ($action === 'restore')) {
            throw new DomainException('请先核对回收站状态。');
        }
        if ($action === 'delete' || $action === 'restore') {
            $data = ['status' => $action === 'delete' ? 'deleted' : 'normal'];
        } else {
            self::fields($data, array_merge(self::THREAD, array_keys(self::FLAGS)));
            foreach ($data as $key => $value) {
                $data[$key] = match ($key) {
                    'title' => self::text($value, 200),
                    'category_id' => self::integer($value, 1, 4294967295),
                    'content', 'hidden_content', 'tags' => self::text($value, $key === 'tags' ? 500 : 1048576),
                    default => self::flag($value),
                };
            }
            if (!$old && !isset($data['category_id'], $data['title'], $data['content'])) {
                throw new InvalidArgumentException('请填写标题、栏目和正文。');
            }
            if (isset($data['title']) && !preg_match('/[^\p{Z}\p{C}]/u', $data['title'])) {
                throw new InvalidArgumentException('标题不能为空。');
            }
            if (isset($data['content']) && mb_strlen(trim(strip_tags($data['content']))) < 10) {
                throw new InvalidArgumentException('正文至少需要 10 个字符。');
            }
            foreach (['hidden_content', 'tags'] as $key) {
                if (($data[$key] ?? null) === '') {
                    $data[$key] = null;
                }
            }
        }
        $category = $data['category_id'] ?? $old['category_id'];
        if ($action !== 'delete' && !$this->db->table('categories')->where('id', $category)->lockForUpdate()->value('is_active')) {
            throw new DomainException('请选择已启用的栏目。');
        }
        $table = $this->db->table('threads');
        if ($old) {
            $id = $old['id'];
            $table->where('id', $id)->update($data);
        } else {
            $id = $table->insertGetId($data + ['user_id' => $actor, 'status' => 'normal']);
        }
        if (!$old || $action !== 'update' || $category !== $old['category_id']) {
            foreach (array_unique([$category, $old['category_id'] ?? $category]) as $cat) {
                $this->pdo->prepare("UPDATE categories SET thread_count = (SELECT COUNT(*) FROM threads
                    WHERE category_id = ? AND status = 'normal') WHERE id = ?")->execute([$cat, $cat]);
            }
            $author = $old['user_id'] ?? $actor;
            $this->pdo->prepare("INSERT INTO user_stats (user_id, thread_count)
                SELECT ?, COUNT(*) FROM threads WHERE user_id = ? AND status = 'normal'
                ON DUPLICATE KEY UPDATE thread_count = VALUES(thread_count)")->execute([$author, $author]);
        }
        return $id;
    }

    public static function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed)) {
            throw new InvalidArgumentException('包含不支持的字段。');
        }
    }

    public static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen($value) > $limit || strlen($value) > max(65535, $limit) || str_contains($value, "\0")) {
            throw new InvalidArgumentException('请检查文字格式和长度。');
        }
        return trim($value);
    }

    private static function flag(mixed $value): int
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException('请选择开启或关闭。');
        }
        return (int) $value;
    }

    public static function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
            throw new InvalidArgumentException('请输入范围内的整数。');
        }
        return (int) $value;
    }
}
