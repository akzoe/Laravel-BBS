<?php
declare(strict_types=1);

use Forum\Knowledge;
use Forum\SiteApi;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
const SUBDIR = '/coffee';
const FORUM_INCLUDES = __DIR__ . '/../zhongkao/includes';
require __DIR__ . '/../laravel/vendor/autoload.php';
require FORUM_INCLUDES . '/output_helpers.php';
require FORUM_INCLUDES . '/forum-urls.php';

function getDatabase(): PDO { return $GLOBALS['db']; }
function isLoggedIn(): bool { return true; }
function getCurrentUser(): array { return ['id' => 9, 'role' => 'user']; }
function env($key, $default = null) { return $key === 'USER_REPLIES_PER_PAGE' ? 4 : $default; }
function writeLog(...$args): void {}
function checkHistory(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE threads(id INTEGER PRIMARY KEY, title TEXT, status TEXT);
    CREATE TABLE replies(id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, content TEXT, status TEXT, created_at TEXT);
    INSERT INTO threads VALUES(1, 'Public', 'normal'), (2, 'Private', 'hidden')");
$insert = $db->prepare("INSERT INTO replies VALUES(?, ?, ?, ?, ?, '2025-01-01')");
$prefix = '<&>' . str_repeat('字', 96) . '🌿';
$long = $prefix . '尾' . str_repeat('文', 19000);
$insert->execute([1, 1, 9, '', 'normal']);
$insert->execute([2, 1, 9, '0', 'hidden']);
$insert->execute([3, 2, 9, $prefix, 'rejected']);
$insert->execute([4, 1, 9, $prefix . '尾', 'reviewing']);
$insert->execute([5, 1, 9, $long, 'normal']);
$insert->execute([6, 1, 9, 'deleted', 'deleted']);
$insert->execute([7, 1, 8, 'other', 'normal']);

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['page' => 'replies'];
require FORUM_INCLUDES . '/user-center-controller.php';
checkHistory($data['total'] === 5 && $data['pages'] === 2 && array_column($data['items'], 'id') === [5, 4, 3, 2]
    && array_column($data['items'], 'status') === ['normal', 'reviewing', 'rejected', 'hidden']
    && array_keys($data['items'][0]) === ['id', 'content', 'status', 'thread_id', 'created_at', 'thread_title'],
    'Reply ownership, status or pagination changed');
checkHistory(array_column($data['items'], 'content') === [$prefix . '尾', $prefix . '尾', $prefix, '0'],
    'HTML history should fetch only 100 characters and one lookahead');
ob_start();
require __DIR__ . '/../zhongkao/user/replies.php';
$html = ob_get_clean();
preg_match_all('~<tr>\s*<td>\s*(.*?)\s*</td>~s', $html, $cells);
$escaped = htmlspecialchars($prefix, ENT_QUOTES, 'UTF-8');
checkHistory($cells[1] === [$escaped . '...', $escaped . '...', $escaped, '']
    && str_contains($html, '?reply_id=5#reply-5') && !str_contains($html, 'Private')
    && str_contains($html, '原帖暂不可见'), 'Reply preview, escaping or thread visibility changed');

foreach ([getCurrentUser(), null] as $member) {
    $app = new Application(__DIR__ . '/../laravel');
    $router = $app['router'];
    (new SiteApi(new Knowledge($db, 'coffee', $member), $member))->routes($router);
    $request = Request::create('/me/replies', 'GET');
    $app->instance('request', $request);
    try {
        $response = $router->dispatch($request);
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $expected = $data;
        $expected['items'][0]['content'] = $long;
        checkHistory($member && $response->getStatusCode() === 200 && $body === $expected,
            'GET me/replies must preserve full raw content and page metadata');
    } catch (HttpException $error) {
        checkHistory(!$member && $error->getStatusCode() === 401, 'GET me/replies authentication changed');
    }
}
$_GET['p'] = 99;
require FORUM_INCLUDES . '/user-center-controller.php';
checkHistory($data['current'] === 2 && array_column($data['items'], 'content') === [''], 'Last page or empty reply changed');
$withNull = "语文\0后续文字";
$db->prepare('UPDATE replies SET content = ? WHERE id = 1')->execute([$withNull]);
require FORUM_INCLUDES . '/user-center-controller.php';
checkHistory($data['items'][0]['content'] === $withNull, 'Embedded NUL cut the preview short');
$db->exec('ALTER TABLE replies RENAME COLUMN content TO missing_content');
require FORUM_INCLUDES . '/user-center-controller.php';
checkHistory($loadFailed, 'A failed preview query must trigger the member page retry state');
echo "PASS member reply previews and full Laravel reply history\n";
