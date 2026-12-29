<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/trial-site';
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/includes/forum-urls.php';

final class LinkQuery extends PDOStatement
{
    protected function __construct(private LinkDatabase $db) {}

    public function execute(?array $params = null): bool
    {
        $this->db->batches[] = $params;
        if (count($this->db->batches) === $this->db->failAt) {
            if ($this->db->silent) return false;
            throw new PDOException('fixture: interrupted lookup');
        }
        return parent::execute($params);
    }
}

final class LinkDatabase extends PDO
{
    public array $batches = [];
    public bool $silent = false;
    public int $failAt = 0;
    public int $prepares = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->prepares;
        return parent::prepare($query, $options);
    }
}

function getDatabase(): PDO { return $GLOBALS['db']; }

$db = new LinkDatabase('sqlite::memory:');
$db->exec("CREATE TABLE threads(id INTEGER PRIMARY KEY, external_id TEXT UNIQUE, status TEXT)");
$insert = $db->prepare('INSERT INTO threads VALUES (?, ?, ?)');
$raw = $expected = [];
foreach (range(1, 1001) as $n) {
    $insert->execute([$n, "pack:$n", 'normal']);
    $raw[] = '<a href="thread.php?external_id=pack:' . $n . '">第' . $n . '条</a>';
    $expected[] = '<a href="/trial-site/thread-' . $n . '-1-1.html">第' . $n . '条</a>';
}
$insert->execute([1002, 'private', 'reviewing']);
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LinkQuery::class, [$db]]);
$db->prepares = 0;
$checks = [];
$checks['ordinary'] = forumThreadLinks('普通正文') === '普通正文' && !$db->prepares;
$before = implode('', $raw);
$after = forumThreadLinks($before);
$checks['101'] = str_contains($after, $expected[100]);
$checks['1001'] = $after === implode('', $expected);
$checks['bounded'] = count($db->batches) === 11 && max(array_map('count', $db->batches)) <= 100;
$prepares = $db->prepares;
$db->batches = [];
$duplicate = str_replace('pack:', 'pack%3A', $raw[0]);
$checks['dedup'] = forumThreadLinks($before . $duplicate) === implode('', $expected) . $expected[0]
    && count(array_merge(...$db->batches)) === 1001;
$untouched = '<a href="thread.php?external_id=private">私有</a><a href="thread.php?external_id=unknown">缺失</a>'
    . '<a href="/other/thread.php?external_id=pack:1">外站</a>';
$checks['visibility'] = forumThreadLinks($untouched) === $untouched;
$checks['markup'] = forumThreadLinks('<b>' . $raw[1] . '</b>') === '<b>' . $expected[1] . '</b>';
$db->batches = [];
$db->failAt = 2;
$checks['fallback'] = forumThreadLinks($before) === $before && count($db->batches) === 2;
$db->batches = [];
$db->silent = true;
$silent = forumThreadLinks($before) === $before && count($db->batches) === 2;
echo json_encode(['checks' => $checks, 'prepares' => $prepares, 'silent' => $silent], JSON_THROW_ON_ERROR), "\n";
if (in_array(false, $checks, true) || $prepares > 2 || !$silent) exit(1);

$random = new Random\Randomizer(new Random\Engine\Mt19937(196874));
$cases = 0;
foreach ([1, 2, 99, 100, 101, 199, 200, 201, 999, 1000, 1001] as $size) {
    $order = $random->shuffleArray(range(0, $size - 1));
    $input = $output = '';
    foreach ($order as $i) {
        $input .= $raw[$i];
        $output .= $expected[$i];
        if ($random->getInt(0, 2) === 0) {
            $input .= str_replace('pack:', 'pack%3a', $raw[$i]);
            $output .= $expected[$i];
        }
    }
    $batches = (int)ceil($size / 100);
    for ($fail = 0; $fail <= $batches; ++$fail) {
        $db->prepares = 0;
        $db->batches = [];
        $db->failAt = $fail;
        $result = forumThreadLinks($input);
        if ($result !== ($fail ? $input : $output) || count($db->batches) !== ($fail ?: $batches)
            || max(array_map('count', $db->batches)) > 100 || $db->prepares > count(array_unique(array_map('count', $db->batches)))) {
            throw new RuntimeException("Link conversion size=$size failAt=$fail");
        }
        if (!$fail && (count(array_merge(...$db->batches)) !== $size || forumThreadLinks($result) !== $result)) {
            throw new RuntimeException("Link deduplication or idempotence size=$size");
        }
        ++$cases;
    }
}
echo "PASS $cases shuffled link batches and interrupted conversions\n";
