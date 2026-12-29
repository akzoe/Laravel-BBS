"""Read-only admin session-lock release regressions.

Exercises real PHP file sessions, concurrent workers, huge session payloads,
CSRF/form reuse, logout/relogin races and a dropped loopback database.
"""

import argparse
import base64
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import threading
import time

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--source-root', type=Path, default=root)
args = parser.parse_args()

PHP = ['php', '-d', 'display_errors=0', '-d', 'session.save_handler=files']
BASE_ENV = {
    'PATH': os.environ['PATH'],
    'SITE_URL': 'https://forum.example/trial/',
    'SITE_NAME': 'Fixture Site',
    'SITE_TITLE': 'Fixture Title',
    'SITE_KEYWORDS': 'fixture',
    'SITE_DESCRIPTION': 'fixture',
    'INVITE_CODE_PRICE': '2.00',
    'INVITE_CODE_LENGTH': '8',
    'PAYMENT_TIMEOUT': '900',
    'AES_KEY': '0123456789abcdef0123456789abcdef',
    'CACHE_ENABLED': 'false',
}


def check(condition, message):
    if not condition:
        raise SystemExit(message)


def normalize_admin_log_html(html):
    html = re.sub(r'\b\d+(?:\.\d+)?\s*(?:B|KB|MB|GB)\b', '<SIZE>', html)
    return re.sub(r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}', '<TIME>', html)


def php_env(extra=None):
    env = dict(BASE_ENV)
    if extra:
        env.update({key: str(value) for key, value in extra.items()})
    return env


def sid_for(label):
    return hashlib.sha256(f'{label}:{secrets.token_hex(8)}'.encode()).hexdigest()[:32]


def run_php(cwd, script, argv=(), extra_env=None, timeout=30):
    return subprocess.run(
        [*PHP, str(script), *map(str, argv)],
        cwd=cwd,
        env=php_env(extra_env),
        capture_output=True,
        text=True,
        timeout=timeout,
    )


SEED_PHP = r"""<?php
session_save_path(getenv('SESSION_PATH'));
session_name(getenv('SESSION_NAME'));
$seeds = json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
foreach ($seeds as $sid => $data) {
    session_id($sid);
    if (!session_start()) exit(2);
    $_SESSION = $data;
    session_write_close();
}
"""

INSPECT_PHP = r"""<?php
session_save_path(getenv('SESSION_PATH'));
session_name(getenv('SESSION_NAME'));
session_id($argv[1]);
if (!session_start()) exit(2);
$data = $_SESSION;
session_write_close();
echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
"""

ACTION_PHP = r"""<?php
session_save_path(getenv('SESSION_PATH'));
session_name(getenv('SESSION_NAME'));
session_id($argv[2]);
if (!session_start()) exit(2);
if ($argv[1] === 'destroy') {
    session_destroy();
} elseif ($argv[1] === 'update') {
    $updates = json_decode(file_get_contents($argv[3]), true, 32, JSON_THROW_ON_ERROR);
    $_SESSION = array_replace($_SESSION, $updates);
    session_write_close();
} else {
    exit(3);
}
echo json_encode(['ok' => true]);
"""

SYNC_PHP = r"""
function fixture_sync(): void {
    $dir = getenv('SYNC_DIR');
    $index = (int)getenv('WORKER_INDEX');
    if (!$dir) return;
    touch($dir . '/ready-' . $index);
    while (!is_file($dir . '/go')) usleep(500);
    $GLOBALS['goMs'] = (float)file_get_contents($dir . '/go.ms');
    $GLOBALS['startMs'] = microtime(true) * 1000.0;
}
function fixture_wait(string $label): void {
    $dir = getenv('SYNC_DIR');
    if (!$dir || getenv('BARRIER_AT') !== $label) return;
    $index = (int)getenv('WORKER_INDEX');
    $count = (int)getenv('BARRIER_COUNT');
    touch($dir . '/arrived-' . $index);
    $deadline = microtime(true) + 5;
    while (count(glob($dir . '/arrived-*')) < $count) {
        if (microtime(true) >= $deadline) {
            $GLOBALS['barrierTimeout'] = true;
            return;
        }
        usleep(1000);
    }
    $GLOBALS['barrierReached'] = true;
}
function fixture_pause(string $label): void {
    $dir = getenv('SYNC_DIR');
    if (!$dir || getenv('PAUSE_AT') !== $label) return;
    touch($dir . '/paused');
    $deadline = microtime(true) + 10;
    while (!is_file($dir . '/resume') && microtime(true) < $deadline) usleep(1000);
}
"""

RESULT_HELPER_PHP = r"""
function fixture_finish(int $index): array {
    $end = microtime(true) * 1000.0;
    $html = '';
    while (ob_get_level() > 0) $html = (string)ob_get_clean();
    $go = $GLOBALS['goMs'] ?? (microtime(true) * 1000.0 - ($GLOBALS['startMs'] ?? 0));
    return [
        'index' => $index,
        'status' => http_response_code() ?: 200,
        'elapsed_ms' => $end - ($GLOBALS['startMs'] ?? $end),
        'finish_offset_ms' => $end - $go,
        'html' => base64_encode($html),
        'length' => strlen($html),
        'end_session_state' => session_status(),
        'db_calls' => $GLOBALS['dbCalls'] ?? [],
        'platform_calls' => $GLOBALS['platformCalls'] ?? [],
        'barrier_timeout' => !empty($GLOBALS['barrierTimeout']),
        'barrier_reached' => !empty($GLOBALS['barrierReached']),
        'display_total_pages' => $GLOBALS['display_total_pages'] ?? null,
        'fatal' => error_get_last(),
    ];
}
"""


def write_common(scratch):
    (scratch / 'seed.php').write_text(SEED_PHP)
    (scratch / 'inspect.php').write_text(INSPECT_PHP)
    (scratch / 'action.php').write_text(ACTION_PHP)
    (scratch / 'sync.php').write_text('<?php' + SYNC_PHP + RESULT_HELPER_PHP)


def seed(scratch, session_name, session_id, data, extra_env=None):
    sessions = scratch / 'sessions'
    sessions.mkdir(exist_ok=True)
    seed_file = scratch / f'seed-{secrets.token_hex(4)}.json'
    seed_file.write_text(json.dumps({session_id: data}))
    result = run_php(
        scratch,
        scratch / 'seed.php',
        (seed_file,),
        {'SESSION_PATH': sessions, 'SESSION_NAME': session_name, **(extra_env or {})},
    )
    check(result.returncode == 0, f'seed failed: {result.stderr}')
    seed_file.unlink()


def inspect(scratch, session_name, session_id):
    result = run_php(
        scratch,
        scratch / 'inspect.php',
        (session_id,),
        {'SESSION_PATH': scratch / 'sessions', 'SESSION_NAME': session_name},
    )
    check(result.returncode == 0, f'inspect failed: {result.stderr}')
    return json.loads(result.stdout)


def session_action(scratch, session_name, action, session_id, updates=None, extra_env=None):
    argv = [action, session_id]
    payload = None
    if updates is not None:
        payload = scratch / f'update-{secrets.token_hex(4)}.json'
        payload.write_text(json.dumps(updates))
        argv.append(str(payload))
    result = run_php(
        scratch,
        scratch / 'action.php',
        argv,
        {
            'SESSION_PATH': scratch / 'sessions',
            'SESSION_NAME': session_name,
            **(extra_env or {}),
        },
    )
    if payload is not None:
        payload.unlink()
    check(result.returncode == 0, f'session {action} failed: {result.stderr} {result.stdout}')
    return json.loads(result.stdout)


def run_single(scratch, script, argv, session_name, session_id, extra_env=None, timeout=30):
    result = run_php(
        scratch,
        script,
        (session_id, *argv),
        {
            'SESSION_PATH': scratch / 'sessions',
            'SESSION_NAME': session_name,
            'WORKER_INDEX': 0,
            **(extra_env or {}),
        },
        timeout=timeout,
    )
    check(result.returncode == 0, f'{script.name}: rc={result.returncode} err={result.stderr[-2000:]}')
    row = json.loads(result.stdout)
    row['html'] = base64.b64decode(row['html']).decode()
    return row


def run_burst(scratch, script, argv, session_name, sids, extra_env=None, timeout=45):
    sync_dir = scratch / f'sync-{secrets.token_hex(5)}'
    sync_dir.mkdir()
    workers = []
    outputs = []
    env_base = php_env({
        'SESSION_PATH': scratch / 'sessions',
        'SESSION_NAME': session_name,
        'SYNC_DIR': sync_dir,
        **(extra_env or {}),
    })
    try:
        for index, sid in enumerate(sids):
            env = dict(env_base)
            env['WORKER_INDEX'] = str(index)
            stdout_path = sync_dir / f'stdout-{index}'
            stderr_path = sync_dir / f'stderr-{index}'
            stdout_file = stdout_path.open('w+')
            stderr_file = stderr_path.open('w+')
            outputs.append((stdout_file, stderr_file))
            workers.append(subprocess.Popen(
                [*PHP, str(script), sid, *map(str, argv)],
                cwd=scratch,
                env=env,
                stdout=stdout_file,
                stderr=stderr_file,
                text=True,
            ))
        deadline = time.monotonic() + 15
        while len(list(sync_dir.glob('ready-*'))) < len(sids):
            errors = [
                (i, worker.returncode, outputs[i][1].read())
                for i, worker in enumerate(workers) if worker.poll() is not None
            ]
            if errors:
                raise SystemExit(f'worker failed before start: {errors}')
            if time.monotonic() >= deadline:
                raise SystemExit('timed out waiting for synchronized workers')
            time.sleep(0.001)
        go_ms = time.time() * 1000.0
        (sync_dir / 'go.ms').write_text(f'{go_ms:.6f}')
        (sync_dir / 'go').touch()
        rows = []
        stop_at = time.monotonic() + timeout
        for worker in workers:
            worker.wait(timeout=max(0.1, stop_at - time.monotonic()))
        for worker, (stdout_file, stderr_file) in zip(workers, outputs):
            stdout_file.seek(0)
            stderr_file.seek(0)
            stdout = stdout_file.read()
            stderr = stderr_file.read()
            check(worker.returncode == 0,
                  f'{script.name}: rc={worker.returncode} err={stderr[-2000:]} out={stdout[-500:]}')
            row = json.loads(stdout)
            row['html'] = base64.b64decode(row['html']).decode()
            rows.append(row)
        return {
            'wall_ms': max(row['finish_offset_ms'] for row in rows),
            'rows': rows,
            'sync_dir': sync_dir,
        }
    finally:
        for worker in workers:
            if worker.poll() is None:
                worker.kill()
                worker.wait()
        for stdout_file, stderr_file in outputs:
            stdout_file.close()
            stderr_file.close()


class DropServer:
    def __init__(self, delay=0.05):
        self.delay = delay
        self.accepts = 0
        self._stop = False
        self._lock = threading.Lock()
        self._threads = []
        self.sock = socket.socket()
        self.sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        self.sock.bind(('127.0.0.1', 0))
        self.port = self.sock.getsockname()[1]
        self.sock.listen(256)
        self.sock.settimeout(0.05)
        self.thread = threading.Thread(target=self._loop, daemon=True)

    def _drop(self, connection):
        time.sleep(self.delay)
        try:
            connection.close()
        except OSError:
            pass

    def _loop(self):
        while not self._stop:
            try:
                connection, _ = self.sock.accept()
            except socket.timeout:
                continue
            except OSError:
                break
            with self._lock:
                self.accepts += 1
            thread = threading.Thread(target=self._drop, args=(connection,), daemon=True)
            self._threads.append(thread)
            thread.start()

    def __enter__(self):
        self.thread.start()
        return self

    def __exit__(self, *_):
        self._stop = True
        self.sock.close()
        self.thread.join(timeout=2)
        for thread in self._threads:
            thread.join(timeout=2)


ADMIN_STUB = r"""<?php
class AdminFixturePdo extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
        if (getenv('BENCH_QUERY_DELAY_MS')) usleep((int)getenv('BENCH_QUERY_DELAY_MS') * 1000);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (getenv('BENCH_QUERY_DELAY_MS')) usleep((int)getenv('BENCH_QUERY_DELAY_MS') * 1000);
        return parent::prepare($query, $options);
    }
}
function getDatabase(): ?PDO {
    global $adminPdo;
    $GLOBALS['dbCallCount'] = ($GLOBALS['dbCallCount'] ?? 0) + 1;
    $GLOBALS['dbCalls'][] = ['session' => session_status(), 'call' => $GLOBALS['dbCallCount']];
    if ($GLOBALS['dbCallCount'] === 1) {
        fixture_wait('admin');
        fixture_pause('admin');
    }
    if (getenv('ADMIN_OFFLINE')) {
        usleep((int)getenv('BENCH_CONNECT_DELAY_MS') * 1000);
        return null;
    }
    if ($adminPdo ?? null) return $adminPdo;
    $delay = (int)getenv('BENCH_CONNECT_DELAY_MS');
    if ($delay > 0) usleep($delay * 1000);
    $adminPdo = new AdminFixturePdo('sqlite:' . getenv('ADMIN_DB_PATH'), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $adminPdo->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, user_id INTEGER, username TEXT,
        password TEXT, role TEXT, created_at TEXT, status TEXT, last_login_at TEXT,
        credit_score INTEGER, avatar_url TEXT, login_attempts INTEGER, locked_until TEXT);
        CREATE TABLE IF NOT EXISTS threads(id INTEGER PRIMARY KEY, status TEXT);
        CREATE TABLE IF NOT EXISTS replies(id INTEGER PRIMARY KEY, status TEXT)");
    $adminPdo->exec("INSERT OR IGNORE INTO users VALUES
        (1,1,'admin','','admin','2020-01-01','active',NULL,0,'',0,NULL),
        (2,2,'banned','','admin','2020-01-01','banned',NULL,0,'',0,NULL),
        (3,3,'member','','user','2020-01-01','active',NULL,0,'',0,NULL)");
    return $adminPdo;
}
"""

ADMIN_REQUEST = r"""<?php
require __DIR__ . '/sync.php';
$sid = $argv[1];
$method = $argv[2] ?? 'GET';
$mode = $argv[3] ?? 'normal';
$token = $argv[4] ?? '';
session_save_path(getenv('SESSION_PATH'));
session_name(getenv('SESSION_NAME'));
session_id($sid);
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['SCRIPT_NAME'] = '/trial/admin/index.php';
$_SERVER['REQUEST_URI'] = '/trial/admin/?page=logs';
$_SERVER['HTTP_HOST'] = 'forum.example';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET = ['page' => 'logs'];
$_POST = [];
if ($mode === 'bad_csrf') $_POST = ['action' => 'invalid', 'csrf_token' => 'bad'];
if ($mode === 'valid_csrf') $_POST = ['action' => 'invalid', 'csrf_token' => $token];
fixture_sync();
ob_start();
register_shutdown_function(function () {
    echo json_encode(fixture_finish(0), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
});
require __DIR__ . '/zhongkao/admin/index.php';
"""


def prepare_admin(scratch, source, stub=True):
    shutil.copytree(source / 'zhongkao', scratch / 'zhongkao', dirs_exist_ok=True,
                    ignore=shutil.ignore_patterns('.env', '.env.*'))
    write_common(scratch)
    db_path = scratch / 'admin.sqlite'
    db_path.unlink(missing_ok=True)
    if stub:
        (scratch / 'zhongkao' / 'includes' / 'core_bootstrap.php').write_text(ADMIN_STUB)
    request = scratch / 'admin_request.php'
    request.write_text(ADMIN_REQUEST)
    return request, db_path


def admin_session(user_id=1, huge=False):
    data = {
        'user_id': user_id,
        'username': 'admin',
        'marker': 'saved',
        'csrf_token': 'seed',
        'csrf_token_time': int(time.time()),
    }
    if huge:
        data['preferences'] = {f'pref-{i}': 'x' * 48 for i in range(3000)}
    return data


def run_admin_regression(source):
    with tempfile.TemporaryDirectory() as td:
        scratch = Path(td)
        request, db_path = prepare_admin(scratch, source)
        sid = sid_for('admin-regression')
        seed(scratch, 'PHPSESSID', sid, admin_session(huge=True), {'ADMIN_DB_PATH': db_path})
        session_file = scratch / 'sessions' / f'sess_{sid}'
        old = int(time.time()) - 120
        os.utime(session_file, (old, old))
        row = run_single(
            scratch, request, ('GET', 'normal'), 'PHPSESSID', sid, {'ADMIN_DB_PATH': db_path},
        )
        check(row['status'] == 200 and '日志管理' in row['html'], 'admin GET lost page output')
        check(row['end_session_state'] == 1 and row['db_calls']
              and all(call['session'] == 1 for call in row['db_calls']),
              f'admin GET kept the session lock: {row["db_calls"]}')
        check(session_file.stat().st_mtime > old + 60, 'admin GET did not refresh session lifetime')
        match = re.search(r"ADMIN_CSRF_TOKEN = '([0-9a-f]{64})'", row['html'])
        check(match is not None, 'admin GET did not render a CSRF token')
        saved = inspect(scratch, 'PHPSESSID', sid)
        check(saved.get('admin_csrf_token') == match.group(1)
              and saved.get('admin_csrf_token_time', 0) > 0,
              'admin GET token was not persisted before lock release')
        check(saved.get('preferences', {}).get('pref-2999') == 'x' * 48,
              'admin GET lost huge session data')
        second = run_single(
            scratch, request, ('GET', 'normal'), 'PHPSESSID', sid, {'ADMIN_DB_PATH': db_path},
        )
        check(re.search(r"ADMIN_CSRF_TOKEN = '([0-9a-f]{64})'", second['html']).group(1) == match.group(1),
              'repeated admin GET rotated the persisted CSRF token')

        bad = run_single(
            scratch, request, ('POST', 'bad_csrf'), 'PHPSESSID', sid, {'ADMIN_DB_PATH': db_path},
        )
        check(bad['status'] == 403 and json.loads(bad['html']).get('error') == 'CSRF Token 无效',
              'admin POST invalid CSRF did not return 403')
        check(bad['db_calls'] and bad['db_calls'][0]['session'] == 2
              and bad['end_session_state'] == 2,
              'admin POST released the session lock')
        valid = run_single(
            scratch, request, ('POST', 'valid_csrf', match.group(1)),
            'PHPSESSID', sid, {'ADMIN_DB_PATH': db_path},
        )
        check(valid['db_calls'] and valid['db_calls'][0]['session'] == 2
              and valid['end_session_state'] == 2,
              'admin POST valid CSRF did not keep the session lock')
        check(json.loads(valid['html']).get('message') == '无效的操作',
              'admin POST did not accept the GET-rendered CSRF token')

        head = run_single(
            scratch, request, ('HEAD', 'normal'), 'PHPSESSID', sid, {'ADMIN_DB_PATH': db_path},
        )
        check(head['end_session_state'] == 1
              and head['db_calls'] and all(call['session'] == 1 for call in head['db_calls']),
              'admin HEAD kept the session lock')

        for user_id, label in ((999, 'missing'), (2, 'disabled'), (3, 'non-admin')):
            test_sid = sid_for(f'admin-{label}')
            seed(scratch, 'PHPSESSID', test_sid, admin_session(user_id), {'ADMIN_DB_PATH': db_path})
            file = scratch / 'sessions' / f'sess_{test_sid}'
            result = run_single(
                scratch, request, ('GET', 'normal'), 'PHPSESSID', test_sid,
                {'ADMIN_DB_PATH': db_path},
            )
            if label == 'non-admin':
                check(result['status'] == 403 and '访问被拒绝' in result['html'] and file.exists(),
                      'non-admin GET response or session changed')
            else:
                check(not file.exists() and result['db_calls'][0]['session'] == 1,
                      f'{label} admin GET did not destroy the unlocked session')

        barrier_sid = sid_for('admin-barrier')
        seed(scratch, 'PHPSESSID', barrier_sid, admin_session(huge=True), {'ADMIN_DB_PATH': db_path})
        burst = run_burst(
            scratch, request, ('GET', 'normal'), 'PHPSESSID', [barrier_sid] * 4,
            {'ADMIN_DB_PATH': db_path, 'BARRIER_AT': 'admin', 'BARRIER_COUNT': 4},
        )
        check(all(not row['barrier_timeout'] and row['barrier_reached'] for row in burst['rows']),
              'shared admin GETs still serialized at the database lookup')
        tokens = [
            re.search(r"ADMIN_CSRF_TOKEN = '([0-9a-f]{64})'", row['html']).group(1)
            for row in burst['rows']
        ]
        check(all(row['status'] == 200 for row in burst['rows'])
              and len(set(tokens)) == 1
              and len({normalize_admin_log_html(row['html']) for row in burst['rows']}) == 1,
              'concurrent admin GET responses changed')

        race_sid = sid_for('admin-logout-race')
        seed(scratch, 'PHPSESSID', race_sid, admin_session(), {'ADMIN_DB_PATH': db_path})
        race_file = scratch / 'sessions' / f'sess_{race_sid}'
        sync_dir = scratch / 'sync-admin-race'
        sync_dir.mkdir()
        proc = subprocess.Popen(
            [*PHP, str(request), race_sid, 'GET', 'normal'],
            cwd=scratch,
            env=php_env({
                'SESSION_PATH': scratch / 'sessions',
                'SESSION_NAME': 'PHPSESSID',
                'SYNC_DIR': sync_dir,
                'PAUSE_AT': 'admin',
                'ADMIN_DB_PATH': db_path,
                'WORKER_INDEX': 0,
            }),
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        (sync_dir / 'go.ms').write_text(str(time.time() * 1000))
        (sync_dir / 'go').touch()
        try:
            deadline = time.monotonic() + 8
            while not (sync_dir / 'paused').exists():
                check(proc.poll() is None and time.monotonic() < deadline, 'admin reader did not reach DB')
                time.sleep(0.002)
            started = time.monotonic()
            session_action(scratch, 'PHPSESSID', 'destroy', race_sid)
            logout_ms = (time.monotonic() - started) * 1000
            check(logout_ms < 1000 and not race_file.exists(), 'logout blocked behind admin DB lookup')
            (sync_dir / 'resume').touch()
            stdout, stderr = proc.communicate(timeout=15)
            check(proc.returncode == 0, f'admin race reader failed: {stderr}')
            raced = json.loads(stdout)
            check(raced['status'] == 302 and raced['length'] == 0 and not race_file.exists(),
                  'in-flight admin read served stale content or recreated the logged-out session')
        finally:
            (sync_dir / 'resume').touch()
            if proc.poll() is None:
                proc.kill()
                proc.wait()

        replacement_sid = sid_for('admin-login-replacement-race')
        seed(scratch, 'PHPSESSID', replacement_sid, admin_session(), {'ADMIN_DB_PATH': db_path})
        replacement_file = scratch / 'sessions' / f'sess_{replacement_sid}'
        replacement_sync = scratch / 'sync-admin-replacement'
        replacement_sync.mkdir()
        replacement_proc = subprocess.Popen(
            [*PHP, str(request), replacement_sid, 'GET', 'normal'],
            cwd=scratch,
            env=php_env({
                'SESSION_PATH': scratch / 'sessions',
                'SESSION_NAME': 'PHPSESSID',
                'SYNC_DIR': replacement_sync,
                'PAUSE_AT': 'admin',
                'ADMIN_DB_PATH': db_path,
                'WORKER_INDEX': 0,
            }),
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        (replacement_sync / 'go.ms').write_text(str(time.time() * 1000))
        (replacement_sync / 'go').touch()
        try:
            deadline = time.monotonic() + 8
            while not (replacement_sync / 'paused').exists():
                check(replacement_proc.poll() is None and time.monotonic() < deadline,
                      'admin replacement reader did not reach DB')
                time.sleep(0.002)
            session_action(scratch, 'PHPSESSID', 'update', replacement_sid, {'user_id': 3})
            (replacement_sync / 'resume').touch()
            stdout, stderr = replacement_proc.communicate(timeout=15)
            check(replacement_proc.returncode == 0, f'admin replacement reader failed: {stderr}')
            replaced = json.loads(stdout)
            check(replaced['status'] == 302 and replaced['length'] == 0,
                  'in-flight admin read served content after the session switched users')
            check(replacement_file.exists() and inspect(scratch, 'PHPSESSID', replacement_sid).get('user_id') == 3,
                  'in-flight admin read destroyed the replacement login session')
        finally:
            (replacement_sync / 'resume').touch()
            if replacement_proc.poll() is None:
                replacement_proc.kill()
                replacement_proc.wait()

        banned_sid = sid_for('admin-ban-next')
        seed(scratch, 'PHPSESSID', banned_sid, admin_session(), {'ADMIN_DB_PATH': db_path})
        with sqlite3.connect(db_path) as db:
            db.execute("UPDATE users SET status = 'banned' WHERE id = 1")
        banned_file = scratch / 'sessions' / f'sess_{banned_sid}'
        banned = run_single(
            scratch, request, ('GET', 'normal'), 'PHPSESSID', banned_sid,
            {'ADMIN_DB_PATH': db_path},
        )
        check(not banned_file.exists() and banned['end_session_state'] == 1,
              'banned admin retained the next-request session')

        drop_scratch = scratch / 'admin-drop'
        drop_scratch.mkdir()
        drop_request, _ = prepare_admin(drop_scratch, source, stub=False)
        drop_sid = sid_for('admin-drop')
        seed(drop_scratch, 'PHPSESSID', drop_sid, admin_session())
        with DropServer(0.1) as server:
            env = {
                'DB_HOST': f'127.0.0.1;port={server.port}',
                'DB_NAME': 'fixture',
                'DB_USER': 'nobody',
                'DB_PASS': 'fixture',
            }
            dropped = run_burst(
                drop_scratch, drop_request, ('GET', 'normal'), 'PHPSESSID', [drop_sid] * 16, env,
            )
            accepts = server.accepts
        check(accepts == 16 and dropped['wall_ms'] < 1000,
              f'admin dropped DB still serialized: accepts={accepts} wall={dropped["wall_ms"]:.1f}ms')
        check(all('数据库连接失败' in row['html'] for row in dropped['rows']),
              'admin dropped DB response changed')
    print('PASS admin session release: GET/HEAD, CSRF, POST, huge session, barrier, logout/relogin/ban, dropped DB')


if __name__ == '__main__':
    source = args.source_root.resolve()
    run_admin_regression(source)
