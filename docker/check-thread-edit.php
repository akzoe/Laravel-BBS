<?php

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
const ADMIN_INIT = true;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require __DIR__ . '/../zhongkao/includes/forum-urls.php';

function checkEdit(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

final class EditDatabase extends PDO
{
    public int $locks = 0;
    public array $logs = [];
    public bool $failAudit = false;

    public function prepare(string $query, array $options = []): PDOStatement
    {
        // SQLite executes the real queries except for MySQL's row lock.
        if (str_ends_with($query, ' FOR UPDATE')) {
            checkEdit($this->inTransaction(), '锁帖读取必须在事务中');
            ++$this->locks;
            $query = substr($query, 0, -strlen(' FOR UPDATE'));
        }
        return parent::prepare($query, $options);
    }
}

function getDatabase(): EditDatabase
{
    static $db;
    return $db ??= new EditDatabase('sqlite::memory:');
}

function logAdminAction(string $action, string $type, int $id, array $details): bool
{
    $db = getDatabase();
    if ($db->failAudit) return false;
    $db->logs[] = [$action, $type, $id, $details, $db->inTransaction()];
    return true;
}

function writeLog(...$args): void {}

final class EditResponse extends Error
{
    public function __construct(public bool $success, string $message, public ?array $data)
    {
        parent::__construct($message);
    }
}

function jsonResponse(bool $success, string $message, ?array $data = null): never
{
    throw new EditResponse($success, $message, $data);
}

function editRequest(array $input, bool $expected): ?array
{
    $_POST = $input + ['id' => '1', 'action' => 'get_thread_data'];
    try {
        require __DIR__ . '/../zhongkao/admin/actions/thread_actions.php';
    } catch (EditResponse $response) {
        checkEdit(!getDatabase()->inTransaction(), '返回结果前必须结束事务');
        checkEdit($response->success === $expected && $response->getMessage() !== '',
            $_POST['action'] . ' 返回意外结果 ' . $response->getMessage());
        return $response->data;
    }
    throw new RuntimeException('未返回编辑结果');
}

$db = getDatabase();
$db->exec('CREATE TABLE threads (id INTEGER PRIMARY KEY, title TEXT, category_id INTEGER, content TEXT,
    hidden_content TEXT, status TEXT, updated_at TEXT)');
$db->exec("INSERT INTO threads VALUES (1, '标题', 2, '正文', NULL, 'normal', '2025-01-01 00:00:00')");
$draft = ['action' => 'update_thread', 'title' => '修改', 'category_id' => '3', 'content' => '修改后的正文', 'hidden_content' => '0'];
$original = editRequest([], true);
checkEdit(($original['title'] ?? null) === '标题' && (int)$original['category_id'] === 2 && $original['content'] === '正文'
    && $original['hidden_content'] === '' && is_string($original['version']) && $original['version'] !== '', '编辑字段和版本必须一起读取');
$save = $draft + ['version' => $original['version']];
$read = fn() => $db->query('SELECT * FROM threads WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$before = $read();
editRequest($draft, false);
editRequest($draft + ['version' => ''], false);
editRequest($draft + ['version' => []], false);
$db->exec('INSERT INTO threads SELECT 2, title, category_id, content, hidden_content, status, updated_at FROM threads');
editRequest(['id' => '2'] + $save, false);
$db->exec('DELETE FROM threads WHERE id = 2');
checkEdit($read() === $before && !$db->logs, '缺少、无效或其他帖子的版本不得写入');

// Keep updated_at constant to simulate edits within the same second.
foreach (['title' => '新标题', 'category_id' => 4, 'content' => '新正文', 'hidden_content' => '0', 'status' => 'reviewing'] as $field => $value) {
    $change = $db->prepare("UPDATE threads SET $field = ? WHERE id = 1");
    $change->execute([$value]);
    $latest = $read();
    $locks = $db->locks;
    editRequest($save, false);
    checkEdit($db->locks > $locks && $read() === $latest && !$db->logs, "并发修改 $field 后拒绝覆盖");
    $change->execute([$before[$field]]);
}
$db->failAudit = true;
editRequest($save, false);
checkEdit($read() === $before, '日志失败必须回滚帖子');
$db->failAudit = false;
$locks = $db->locks;
editRequest($save, true);
$latest = editRequest([], true);
checkEdit($db->locks > $locks && $latest['version'] !== $original['version'] && $latest['title'] === '修改'
    && (int)$latest['category_id'] === 3 && $latest['content'] === '修改后的正文' && $latest['hidden_content'] === '0', '保存后重新打开帖子');
checkEdit($db->logs === [['update_thread', 'thread', 1, ['title' => '修改', 'has_hidden' => true], true]], '隐藏内容 0 与审计记录必须一起提交');
editRequest($save, false);
editRequest(['hidden_content' => '  ', 'version' => $latest['version']] + $draft, true);
checkEdit($read()['hidden_content'] === null && $db->logs[1][3]['has_hidden'] === false, '明确清空隐藏内容');
$version = editRequest([], true)['version'];
$db->exec("UPDATE threads SET status = 'deleted'");
editRequest([], false);
editRequest($draft + ['version' => $version], false);
$db->exec('DELETE FROM threads');
editRequest($draft + ['version' => $version], false);
checkEdit(count($db->logs) === 2, '已删除或不存在的帖子不得记录更新');

$page = file_get_contents(__DIR__ . '/../zhongkao/admin/pages/threads.php');
foreach (['name="version"', '.value = thread.version', '.value = thread.title', '.value = thread.category_id',
          '.value = thread.content', '.value = thread.hidden_content'] as $binding) {
    checkEdit(str_contains($page, $binding), "编辑表单未绑定 $binding");
}

checkEdit(preg_match("~adminAjax\\('update_thread'.*?if \\(!result\\.success\\) \\{([^}]+)\\}~s", $page, $failure) === 1
    && str_contains($failure[1], 'result.message') && str_contains($failure[1], 'return false;')
    && !preg_match('/closeThreadModal|reload|reset\\(|\\.value\\s*=/', $failure[1]), '保存失败时显示错误并保留草稿');

$page = file_get_contents(__DIR__ . '/../zhongkao/thread.php');
checkEdit(preg_match('~<!-- Hidden Content:.*?-->(.*?)</article>~s', $page, $fragment) === 1, '找不到隐藏内容模板');
$tmp = __DIR__ . '/../tmp';
if (!is_dir($tmp)) mkdir($tmp);
$template = tempnam($tmp, 'hidden-');
try {
    file_put_contents($template, $fragment[1]);
    $is_logged_in = true;
    $thread = ['is_locked' => 0, 'status' => 'normal'];
    foreach ([[true, '0', '<p>0</p>'], [false, '0', '发表回复'], [true, null, ''], [true, '', '']] as [$has_replied, $hidden, $expected]) {
        $thread['hidden_content'] = $hidden;
        ob_start();
        require $template;
        $html = ob_get_clean();
        checkEdit(str_contains($html, $expected) && str_contains($html, '<p>0</p>') === ($has_replied && $hidden === '0')
            && str_contains($html, 'role="alert"') === ($hidden === '0'), '隐藏内容 0 仅向已回复用户显示');
    }
} finally {
    unlink($template);
}
echo "PASS admin thread edit snapshot, stale writes, audit rollback and hidden content visibility\n";
