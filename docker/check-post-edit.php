<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const MVP_INIT = true;

function postEditCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function isAdmin(): bool
{
    return true;
}

function redirect(string $url): never
{
    throw new RuntimeException($url, 302);
}

function getDatabase(): ?PDO
{
    return $GLOBALS['pdo'];
}

final class PostEditStatement extends PDOStatement
{
    public function __construct(private PostEditFixture $fixture, private string $sql, private array $rows) {}

    public function execute(?array $params = null): bool
    {
        $this->fixture->calls[] = [$this->sql, $params];
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

final class PostEditFixture extends PDO
{
    public array $calls = [];

    public function __construct(private array $rows) {}

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $stmt = new PostEditStatement($this, $query, $this->rows);
        $stmt->execute();
        return $stmt;
    }
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$rows = [
    ['id' => 3, 'name' => '栏目 A'],
    ['id' => 1, 'name' => '栏目 <B>'],
];
$pdo = new PostEditFixture($rows);

require __DIR__ . '/../zhongkao/includes/post-edit-controller.php';

postEditCheck(count($pdo->calls) === 1, '编辑帖子应只查询一次分类列表');
postEditCheck($pdo->calls[0][0] === 'SELECT id, name FROM categories ORDER BY name',
    '编辑帖子分类列表应只读取 id 和 name，并按名称排序');
postEditCheck(!preg_match('/description|seo_title|seo_description|\*/i', $pdo->calls[0][0]),
    '编辑帖子分类列表不应读取未使用的元数据字段');
postEditCheck($categories === $rows, '编辑帖子分类列表应完整保留查询结果');
