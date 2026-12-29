"""Exercise the legacy JSON entry point with disposable SQLite databases."""
import json
from itertools import product
from pathlib import Path
import shutil
import subprocess
import tempfile


def responses(site, inputs):
    # Each request exits from api_json_response. Fork before loading any application
    # code so the next child starts with its own session and SQLite database.
    runner = r"""
        foreach (['pcntl_fork', 'pcntl_waitpid', 'pcntl_wifexited', 'pcntl_wexitstatus'] as $fn) {
            if (!function_exists($fn)) exit(77);
        }
        foreach (json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR) as [$state, $id]) {
            $pid = pcntl_fork();
            if ($pid === -1) exit(1);
            if ($pid === 0) {
                $argv = ['api.php', $state, (string)$id];
                require 'api.php';
                exit;
            }
            if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status)
                    || pcntl_wexitstatus($status) !== 0) {
                fwrite(STDERR, "legacy API failed: $state $id\n");
                exit(1);
            }
            fwrite(STDOUT, "\0");
        }
    """
    batch = subprocess.run(['php', '-r', runner, json.dumps(inputs)], cwd=site, capture_output=True, text=True)
    if batch.returncode == 77:
        for state, tid in inputs:
            result = subprocess.run(['php', 'api.php', state, str(tid)], cwd=site, capture_output=True, text=True)
            if result.returncode:
                raise SystemExit(f'legacy API {state=} {tid=} exited {result.returncode}: {result.stderr}')
            yield result.stdout
        return
    if batch.returncode:
        raise SystemExit(f'legacy API exited {batch.returncode}: {batch.stderr}')
    # NUL cannot occur unescaped in JSON, including pretty-printed responses.
    rows = batch.stdout.split('\0')
    if rows.pop() != '':
        raise SystemExit('legacy API returned an unterminated response')
    if len(rows) != len(inputs):
        raise SystemExit(f'legacy API returned {len(rows)} of {len(inputs)} responses')
    yield from rows


root = Path(__file__).resolve().parents[1]
(root / 'tmp').mkdir(exist_ok=True)
with tempfile.TemporaryDirectory(dir=root / 'tmp') as scratch:
    site = Path(scratch)
    (site / 'includes').mkdir()
    for name in ('api.php', 'includes/api_helpers.php'):
        shutil.copyfile(root / 'zhongkao' / name, site / name)
    (site / 'config.php').write_text("""<?php
const MVP_INIT = true;
[, $state, $id] = $argv;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'get_thread_details', 'thread_id' => $id];
session_save_path(__DIR__);
session_start();
$_SESSION['user_id'] = 1;
session_write_close();
""")
    (site / 'includes/functions.php').write_text("""<?php
require __DIR__ . '/api_helpers.php';
function getDatabase(): ?PDO {
    global $state;
    if ($state === 'offline') return null;
    $db = new PDO('sqlite::memory:');
    if ($state === 'no-schema') return $db;
    $db->exec("CREATE TABLE users(id INTEGER, role, username);
        INSERT INTO users VALUES (1, 'admin', 'tester')");
    if ($state === 'no-threads') return $db;
    $db->exec("CREATE TABLE threads(id INTEGER, title, content, hidden_content, user_id, category_id,
        view_count, reply_count, status, is_sticky, is_essence, is_locked, created_at, updated_at);
        INSERT INTO threads(id, title, user_id) VALUES (1, '示例', 1)");
    return $db;
}
""")
    cases = list(product(('offline', 'no-schema', 'no-threads', 'ready'), (-1, 0, 1, 2, 2147483647)))
    for (state, tid), response in zip(cases, responses(site, cases)):
        try:
            data = json.loads(response)
        except json.JSONDecodeError as error:
            raise SystemExit(f'legacy API {state=} {tid=} invalid JSON: {error}') from error
        if tid <= 0:
            error = '无效的帖子ID'
        elif state != 'ready':
            error = '服务器错误'
        elif tid != 1:
            error = '帖子不存在'
        else:
            error = None
        if error:
            valid = data == {'success': False, 'message': error}
        else:
            valid = data['success'] is True and data['thread']['id'] == tid
        if not valid:
            raise SystemExit(f'legacy API {state=} {tid=} {data=}')
    print(f'PASS legacy API {len(cases)} input and database states')
