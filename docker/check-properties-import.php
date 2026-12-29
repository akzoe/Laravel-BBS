<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/platform/includes/platform.php';
require __DIR__ . '/seed-launch-posts.php';

final class ImportStatement extends PDOStatement
{
    protected function __construct(private ImportDatabase $db) {}

    public function execute(?array $params = null): bool
    {
        ++$this->db->executions;
        return parent::execute($params);
    }
}

final class ImportDatabase extends PDO
{
    public int $executions = 0;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ImportStatement::class, [$this]]);
        $this->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT);
            INSERT INTO users VALUES (17, 'site_editor');
            CREATE TABLE user_stats(user_id INTEGER PRIMARY KEY, thread_count INTEGER, reply_count, total_views, total_likes, updated_at);
            CREATE TABLE categories(id INTEGER PRIMARY KEY, slug TEXT UNIQUE, name, sort_order,
                is_active INTEGER DEFAULT 1, thread_count INTEGER DEFAULT 0);
            CREATE TABLE threads(id INTEGER PRIMARY KEY, external_id TEXT COLLATE NOCASE UNIQUE, user_id INTEGER, category_id INTEGER,
                title, content, status, is_anonymous, is_sticky INTEGER, is_essence INTEGER, created_at);
            CREATE TABLE count_cache(cache_key TEXT PRIMARY KEY);
            INSERT INTO count_cache VALUES ('threads:all'), ('users:all');
            CREATE TABLE site_settings(setting_key TEXT PRIMARY KEY, setting_value, setting_type);
            INSERT INTO site_settings VALUES ('site_name', '人工站名', 'string')");
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'information_schema.columns')) {
            $query = "SELECT COUNT(*) FROM pragma_table_info('threads') WHERE name = 'external_id'";
        }
        return parent::prepare(strtr($query, [
            ' FOR UPDATE' => '',
            'ON DUPLICATE KEY UPDATE' => 'ON CONFLICT DO UPDATE SET',
        ]), $options);
    }

    public function snapshot(): array
    {
        $result = [];
        foreach (['site_settings', 'users', 'categories', 'threads', 'user_stats', 'count_cache'] as $table) {
            $result[$table] = $this->query("SELECT * FROM $table ORDER BY rowid")->fetchAll();
        }
        return $result;
    }
}

$groups = launch_post_groups(dirname(__DIR__) . '/Docs/100-site-posts.jsonl', '');
foreach (array_values($groups) as $seed => $group) {
    $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
    $posts = $random->shuffleArray($group);
    $cut = 1 + $seed % (count($posts) - 1);
    $site = $posts[0]['site'];
    $expect = static function (bool $ok, string $label) use ($site, $seed): void {
        if (!$ok) throw new RuntimeException("import site=$site seed=$seed: $label");
    };
    $db = new ImportDatabase();
    $before = $db->snapshot();
    $db->exec("CREATE TRIGGER corrupt AFTER INSERT ON threads WHEN NEW.id = $cut
        BEGIN UPDATE threads SET title = '读回不符' WHERE id = NEW.id; END");
    try {
        import_launch_posts($db, $posts, true);
        throw new LogicException("$site: missing read-back check");
    } catch (RuntimeException $error) {
        $expect(str_contains($error->getMessage(), $posts[$cut - 1]['external_id']), 'wrong failed record');
        $expect(!$db->inTransaction() && $db->snapshot() === $before, 'partial publish after failure');
    }
    $db->exec('DROP TRIGGER corrupt');
    import_launch_posts($db, array_slice($posts, 0, $cut), true);
    $db->exec("UPDATE categories SET name = '人工栏目', sort_order = 777 WHERE id = 1;
        UPDATE threads SET title = '人工标题', content = '人工正文', status = 'reviewing' WHERE id = 1;
        INSERT INTO count_cache VALUES ('threads:page')");
    $edited = $db->snapshot();
    $result = import_launch_posts($db, $random->shuffleArray($posts), false);
    $after = $db->snapshot();
    $expect($result === ['inserted' => count($posts) - $cut, 'skipped' => $cut], 'missing-only import');
    $expect(array_slice($after['threads'], 0, $cut) === $edited['threads']
        && $after['site_settings'] === $before['site_settings']
        && $after['categories'][0]['name'] === '人工栏目' && $after['categories'][0]['sort_order'] === 777,
        'overwrote existing content or settings');
    $expect($after['count_cache'] === [['cache_key' => 'users:all']], 'cache scope');
    $expect(count($after['threads']) === count($posts) && count($after['categories']) === 10
        && $after['user_stats'][0]['thread_count'] === count($posts)
        && !$db->query('SELECT 1 FROM categories c WHERE thread_count !=
            (SELECT COUNT(*) FROM threads WHERE category_id = c.id)')->fetchColumn(), 'counter drift');

    $db->exec("UPDATE categories SET is_active = 0 WHERE id = 1;
        INSERT INTO count_cache VALUES ('threads:all')");
    $frozen = $db->snapshot();
    $db->executions = 0;
    $again = import_launch_posts($db, array_reverse($posts), false);
    $expect($db->executions === 2, "complete replay: expected schema + batch, got $db->executions executions");
    $expect($again === ['inserted' => 0, 'skipped' => count($posts)] && $db->snapshot() === $frozen,
        'reordered replay changed stored data');

    $extra = ['external_id' => 'new'] + $posts[0];
    try {
        import_launch_posts($db, [$extra], false);
        throw new LogicException("$site: published to inactive category");
    } catch (RuntimeException $error) {
        $expect(str_contains($error->getMessage(), $extra['category']['slug'])
            && !$db->inTransaction() && $db->snapshot() === $frozen, 'inactive category rollback');
    }

    foreach (['external_id = upper(external_id)', 'user_id = 0', 'category_id = 0'] as $damage) {
        $original = $frozen['threads'][0];
        $db->exec("UPDATE threads SET $damage WHERE id = 1");
        $broken = $db->snapshot();
        try {
            import_launch_posts($db, $posts, false);
            throw new LogicException("$site: accepted $damage");
        } catch (RuntimeException $error) {
            $expect(str_contains($error->getMessage(), $posts[0]['external_id'])
                && !$db->inTransaction() && $db->snapshot() === $broken, "read-back failure: $damage");
        }
        $db->prepare('UPDATE threads SET external_id = ?, user_id = ?, category_id = ? WHERE id = 1')
            ->execute([$original['external_id'], $original['user_id'], $original['category_id']]);
    }
}
echo 'PASS import properties: ' . count($groups) . " shuffled packs, partial imports, rollback, edits, batched replay, exact IDs and joins\n";
