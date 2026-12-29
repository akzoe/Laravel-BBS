#!/usr/bin/env python3
"""Guest auth reads must not create empty PHP session files."""

import http.client
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time


ROOT = Path(__file__).resolve().parents[1]
PHP = [
    'php',
    '-d', 'display_errors=0',
    '-d', 'session.save_handler=files',
]

PROBE = r"""<?php
define('MVP_INIT', true);
$source = getenv('GUEST_SESSION_SOURCE');
require $source . '/zhongkao/includes/auth_session.php';

function getDatabase() {
    static $database = null;
    if ($database instanceof PDO) {
        return $database;
    }
    $database = new PDO('sqlite::memory:');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $database->exec('CREATE TABLE users (
        id INTEGER PRIMARY KEY, user_id TEXT, username TEXT, password TEXT,
        role TEXT, created_at TEXT, status TEXT, last_login_at TEXT,
        credit_score INTEGER, avatar_url TEXT
    )');
    $statement = $database->prepare('INSERT INTO users VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([1, 'fixture-user', 'fixture-member', 'unused', 'user',
        '2026-01-01 00:00:00', 'active', null, 100, '']);
    return $database;
}

$mode = $_GET['mode'] ?? 'auth';
if ($mode === 'register') {
    define('LOCAL_CHECKOUT_ENABLED', true);
    function getSubdirPath(string $path): string { return '/zhongkao' . $path; }
    function local_checkout_receipt_digest(): ?string { return null; }
    function safeOutput(?string $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function getFormValue(array $values, string $key): string { return (string) ($values[$key] ?? ''); }
    require $source . '/zhongkao/includes/register-controller.php';
    echo json_encode([
        'status' => session_status(),
        'callback' => $_SESSION['register_callback_url'] ?? null,
    ]);
    exit;
}

if ($mode === 'form') {
    session_start();
    $_SESSION['csrf_token'] = str_repeat('c', 64);
    echo json_encode(['status' => session_status()]);
    exit;
}

if ($mode === 'cache_override') {
    isLoggedIn();
    header('Cache-Control: public, max-age=60');
    isLoggedIn();
    echo json_encode(['status' => session_status()]);
    exit;
}

if ($mode === 'closed_auth_session') {
    isLoggedIn();
    session_start();
    $_SESSION['user_id'] = 1;
    $_SESSION['username'] = 'fixture-member';
    session_write_close();
    $loggedIn = isLoggedIn();
    $user = getCurrentUser();
    echo json_encode([
        'logged_in' => $loggedIn,
        'user' => $user['username'] ?? null,
        'status' => session_status(),
    ]);
    exit;
}

$loggedIn = isLoggedIn();
$user = getCurrentUser();
echo json_encode([
    'logged_in' => $loggedIn,
    'user' => $user['username'] ?? null,
    'status' => session_status(),
]);
"""


def check(condition, message):
    if not condition:
        raise SystemExit(message)


def php_env(extra=None):
    env = dict(os.environ)
    env['GUEST_SESSION_SOURCE'] = str(ROOT)
    if extra:
        env.update({key: str(value) for key, value in extra.items()})
    return env


def free_port():
    with socket.socket() as server:
        server.bind(('127.0.0.1', 0))
        return server.getsockname()[1]


class PhpServer:
    def __init__(self, docroot, sessions, extra=None):
        self.port = free_port()
        self.log = tempfile.NamedTemporaryFile(prefix='guest-session-php-', suffix='.log', delete=False)
        options = [
            '-d', f'session.save_path={sessions}',
            '-d', 'session.name=PHPSESSID',
            '-d', 'session.use_cookies=1',
            '-d', 'session.use_only_cookies=1',
            '-d', 'session.use_trans_sid=0',
            '-d', 'session.use_strict_mode=1',
            '-d', 'session.gc_probability=1',
            '-d', 'session.gc_divisor=1',
            '-d', 'session.gc_maxlifetime=1440',
        ]
        if extra:
            options.extend(extra)
        self.process = subprocess.Popen(
            [*PHP, *options, '-S', f'127.0.0.1:{self.port}', '-t', str(docroot)],
            env=php_env(),
            stdout=self.log,
            stderr=subprocess.STDOUT,
        )
        deadline = time.time() + 5
        while time.time() < deadline:
            if self.process.poll() is not None:
                raise SystemExit(f"PHP server exited: {Path(self.log.name).read_text()}")
            try:
                with socket.create_connection(('127.0.0.1', self.port), timeout=0.1):
                    return
            except OSError:
                time.sleep(0.02)
        raise SystemExit('PHP server did not start')

    def close(self):
        self.process.terminate()
        try:
            self.process.wait(timeout=3)
        except subprocess.TimeoutExpired:
            self.process.kill()
            self.process.wait()
        self.log.close()
        Path(self.log.name).unlink(missing_ok=True)


def request(server, path, cookie=None):
    connection = http.client.HTTPConnection('127.0.0.1', server.port, timeout=10)
    headers = {'Cookie': cookie} if cookie else {}
    connection.request('GET', path, headers=headers)
    response = connection.getresponse()
    body = response.read()
    headers_out = dict((key.lower(), value) for key, value in response.getheaders())
    connection.close()
    return response.status, headers_out, body


def session_cookie(headers):
    match = re.search(r'(?:^|\n)?PHPSESSID=([^;]+)', headers.get('set-cookie', ''))
    return match.group(1) if match else None


def make_stale_sessions(directory, count):
    stamps = time.time() - 7200
    expected = {}
    for index in range(count):
        path = directory / f'sess_{index:032x}'
        path.write_bytes(b'')
        os.utime(path, (stamps, stamps))
        expected[path.name] = path.stat().st_mtime_ns
    return expected


def seed_user_session(sessions, session_id):
    script = (
        'session_id($argv[1]); session_start();'
        '$_SESSION["user_id"]=1; $_SESSION["username"]="fixture-member";'
        'session_write_close();'
    )
    result = subprocess.run(
        [*PHP, '-d', 'session.use_strict_mode=0', '-d', f'session.save_path={sessions}', '-r', script, session_id],
        env=php_env(),
        capture_output=True,
        text=True,
        timeout=10,
    )
    check(result.returncode == 0, f'could not seed user session: {result.stderr}')
    check((sessions / f'sess_{session_id}').is_file(), 'seeded session file missing')


def main():
    scratch = Path(tempfile.mkdtemp(prefix='10wh-guest-session-'))
    server = None
    fallback_server = None
    try:
        docroot = scratch / 'docroot'
        sessions = scratch / 'sessions'
        docroot.mkdir()
        sessions.mkdir()
        (docroot / 'probe.php').write_text(PROBE)
        server = PhpServer(docroot, sessions)

        # A cookieless auth read skips session_start, so deterministic GC never
        # scans the stale session directory and no Set-Cookie is emitted.
        stale = make_stale_sessions(sessions, 250)
        status, headers, body = request(server, '/probe.php?mode=auth')
        check(status == 200, f'auth read returned {status}')
        check(json.loads(body) == {'logged_in': False, 'user': None, 'status': 1}, f'unexpected guest body: {body!r}')
        check('set-cookie' not in headers, 'guest auth read emitted Set-Cookie')
        check(headers.get('expires') == 'Thu, 19 Nov 1981 08:52:00 GMT', 'Expires header changed')
        check(headers.get('cache-control') == 'no-store, no-cache, must-revalidate', 'Cache-Control changed')
        check(headers.get('pragma') == 'no-cache', 'Pragma changed')
        actual = {path.name: path.stat().st_mtime_ns for path in sessions.iterdir()}
        check(actual == stale, 'guest auth read scanned, deleted, or created session files')

        # Repeated auth reads must not overwrite a route's later cache decision.
        status, headers, body = request(server, '/probe.php?mode=cache_override')
        check(status == 200 and json.loads(body)['status'] == 1, 'cache override read changed')
        check(headers.get('cache-control') == 'public, max-age=60', 'repeated auth read reset route Cache-Control')
        check({path.name: path.stat().st_mtime_ns for path in sessions.iterdir()} == stale, 'cache override created sessions')

        # An explicit session closed earlier in the same request stays resumable.
        for path in sessions.iterdir():
            path.unlink()
        status, headers, body = request(server, '/probe.php?mode=closed_auth_session')
        check(status == 200, f'closed auth session read returned {status}')
        check(json.loads(body) == {'logged_in': True, 'user': 'fixture-member', 'status': 2},
            f'closed auth session was not resumed: {body!r}')
        check(session_cookie(headers) and len(list(sessions.iterdir())) == 1,
            'explicit closed session was not persisted')

        # A real session cookie still loads the authenticated user.
        for path in sessions.iterdir():
            path.unlink()
        member_id = 'b' * 32
        seed_user_session(sessions, member_id)
        status, headers, body = request(server, '/probe.php?mode=auth', f'PHPSESSID={member_id}')
        check(status == 200, f'member read returned {status}')
        check(json.loads(body) == {'logged_in': True, 'user': 'fixture-member', 'status': 2}, f'unexpected member body: {body!r}')
        check('set-cookie' not in headers, 'valid member session reissued a cookie')
        check((sessions / f'sess_{member_id}').is_file(), 'member session file was removed')

        # Cookie-bearing requests still enter the normal PHP session lifecycle.
        for path in sessions.iterdir():
            path.unlink()
        status, headers, body = request(server, '/probe.php?mode=auth', f"PHPSESSID={'c' * 32}")
        check(status == 200 and json.loads(body)['logged_in'] is False, 'unknown cookie response changed')
        replacement = session_cookie(headers)
        check(replacement and replacement != 'c' * 32, 'strict-mode unknown cookie did not start a session')
        check(len(list(sessions.iterdir())) == 1, 'cookie-bearing request did not create a session file')

        # Forms and guest registration still explicitly start and persist a session.
        for path in sessions.iterdir():
            path.unlink()
        status, headers, body = request(server, '/probe.php?mode=form')
        check(status == 200 and json.loads(body)['status'] == 2, 'form session did not start')
        check(session_cookie(headers), 'form GET did not issue a session cookie')
        check(b'csrf_token' in next(sessions.iterdir()).read_bytes(), 'form session was not persisted')

        for path in sessions.iterdir():
            path.unlink()
        callback = '/zhongkao/thread-3-1-1.html'
        status, headers, body = request(
            server,
            '/probe.php?mode=register&callback=%2Fzhongkao%2Fthread-3-1-1.html',
        )
        result = json.loads(body)
        check(status == 200 and result['status'] == 2 and result['callback'] == callback, f'register callback changed: {result!r}')
        check(session_cookie(headers), 'register GET did not issue a session cookie')
        check(b'register_callback_url' in next(sessions.iterdir()).read_bytes(), 'register callback was not persisted')

        # Unusual transports/cache limiters keep PHP's original session start.
        fallback_sessions = scratch / 'fallback-sessions'
        fallback_sessions.mkdir()
        fallback_server = PhpServer(docroot, fallback_sessions, ['-d', 'session.use_only_cookies=0'])
        status, headers, body = request(fallback_server, '/probe.php?mode=auth')
        check(status == 200 and not json.loads(body)['logged_in'], 'non-cookie-only fallback response changed')
        check(session_cookie(headers), 'non-cookie-only transport stopped starting sessions')
        check(len(list(fallback_sessions.iterdir())) == 1, 'non-cookie-only transport created no session file')

        limiter_sessions = scratch / 'limiter-sessions'
        limiter_sessions.mkdir()
        fallback_server.close()
        fallback_server = PhpServer(docroot, limiter_sessions, ['-d', 'session.cache_limiter=public'])
        status, headers, body = request(fallback_server, '/probe.php?mode=auth')
        check(status == 200 and not json.loads(body)['logged_in'], 'custom cache-limiter fallback response changed')
        check(session_cookie(headers), 'custom cache limiter stopped starting sessions')
        check(len(list(limiter_sessions.iterdir())) == 1, 'custom cache limiter created no session file')

        # Guarded destroys are part of the contract for cookieless guest traffic.
        logout_source = (ROOT / 'zhongkao/logout.php').read_text()
        api_source = (ROOT / 'laravel/src/SiteApi.php').read_text()
        check('if (session_status() === PHP_SESSION_ACTIVE)' in logout_source, 'guest logout still destroys unconditionally')
        check('if (session_status() === PHP_SESSION_ACTIVE)' in api_source, 'guest API logout still destroys unconditionally')
        print('guest session checks passed: 250 stale files untouched; auth, forms, register and fallbacks match')
    finally:
        if server:
            server.close()
        if fallback_server:
            fallback_server.close()
        shutil.rmtree(scratch, ignore_errors=True)


if __name__ == '__main__':
    main()
