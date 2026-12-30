"""Refresh the local, repository-external Boost database configuration.

The generated file stays outside the repository. Database passwords are read
from a file or Docker secret and written only as base64_decode() PHP.
"""

import argparse
import base64
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def docker(*args, binary=False):
    context = {"darwin": "desktop-linux", "linux": "default"}.get(sys.platform)
    if not context:
        raise SystemExit("expected a local Linux or macOS Docker host")
    result = subprocess.run(
        ["docker", "--context", context, *args],
        env={k: v for k, v in os.environ.items() if k not in {"DOCKER_HOST", "DOCKER_CONTEXT"}},
        capture_output=True,
        text=not binary,
    )
    if result.returncode:
        detail = result.stderr
        if binary:
            detail = detail.decode("utf-8", errors="replace")
        raise SystemExit(f"docker {args[0]} failed: {detail.strip()}")
    return result


def container_id(project, service):
    result = docker(
        "ps", "-q",
        "--filter", f"label=com.docker.compose.project={project}",
        "--filter", f"label=com.docker.compose.project.working_dir={ROOT}",
        "--filter", f"label=com.docker.compose.service={service}",
    )
    ids = [line for line in result.stdout.splitlines() if line]
    if len(ids) != 1:
        raise SystemExit(f"expected one running {project}/{service} container, found {len(ids)}")
    return ids[0]


def inspect(container):
    return json.loads(docker("inspect", container).stdout)[0]


def env_value(inspection, name, fallback):
    prefix = f"{name}="
    for item in inspection["Config"].get("Env") or []:
        if item.startswith(prefix):
            return item[len(prefix):]
    return fallback


def shared_address(web, database):
    web_networks = web["NetworkSettings"]["Networks"]
    database_networks = database["NetworkSettings"]["Networks"]
    shared = sorted(set(web_networks) & set(database_networks))
    if not shared:
        raise SystemExit("web and database containers do not share a Docker network")
    address = database_networks[shared[0]].get("IPAddress")
    if not address:
        raise SystemExit(f"database container has no address on {shared[0]}")
    return address


def php_literal(value):
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def probe(config):
    script = r"""<?php
$config = json_decode(getenv('BOOST_DB_PROBE'), true, 8, JSON_THROW_ON_ERROR);
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    $config['host'], $config['port'], $config['database']);
$pdo = new PDO($dsn, $config['username'], $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_TIMEOUT => 5,
]);
$database = $pdo->query('SELECT DATABASE()')->fetchColumn();
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
if ($database !== $config['database'] || !in_array('threads', $tables, true)) {
    fwrite(STDERR, "database probe did not find the expected schema\n");
    exit(1);
}
echo count($tables), "\n";
"""
    payload = json.dumps({
        "host": config["host"],
        "port": config["port"],
        "database": config["database"],
        "username": config["username"],
        "password": config["password"],
    })
    env = os.environ.copy()
    env["BOOST_DB_PROBE"] = payload
    result = subprocess.run(["php"], input=script, capture_output=True, text=True, env=env)
    if result.returncode:
        raise SystemExit(f"database connection probe failed: {result.stderr.strip()}")
    return int(result.stdout.strip())


def write_config(path, config):
    encoded = base64.b64encode(config["password"].encode()).decode("ascii")
    body = "\n".join([
        "<?php",
        "declare(strict_types=1);",
        "",
        "return [",
        "    'driver' => 'mysql',",
        f"    'host' => {php_literal(config['host'])},",
        f"    'port' => {php_literal(config['port'])},",
        f"    'database' => {php_literal(config['database'])},",
        f"    'username' => {php_literal(config['username'])},",
        f"    'password' => base64_decode({php_literal(encoded)}),",
        "    'charset' => 'utf8mb4',",
        "    'collation' => 'utf8mb4_unicode_ci',",
        "    'prefix' => '',",
        "    'prefix_indexes' => true,",
        "    'strict' => true,",
        "    'engine' => null,",
        "];",
        "",
    ])
    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    parent = path.parent.stat()
    if parent.st_uid != os.getuid() or parent.st_mode & 0o077:
        raise SystemExit("Boost database config requires a private directory owned by the current user (0700)")
    descriptor, temporary = tempfile.mkstemp(prefix=".database-", dir=path.parent)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
            handle.write(body)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, path)
    except BaseException:
        os.unlink(temporary)
        raise
    os.chmod(path, 0o600)


def read_password(path, web_id):
    raw = path.read_bytes() if path else docker("exec", web_id, "cat", "/keys/db-pass", binary=True).stdout
    password = raw.rstrip(b"\r\n").decode("utf-8")
    if not password:
        raise SystemExit("database password is empty")
    return password


def main():
    default_output = Path.home() / ".config" / "laravel-bbs" / "boost" / "database.php"
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--project", default="laravel-bbs-local")
    parser.add_argument("--web-service", default="web")
    parser.add_argument("--db-service", default="db")
    parser.add_argument("--host")
    parser.add_argument("--port", default="3306")
    parser.add_argument("--database")
    parser.add_argument("--user")
    parser.add_argument("--password-file", type=Path)
    parser.add_argument("--output", type=Path, default=default_output)
    args = parser.parse_args()
    args.output = args.output.expanduser()
    if args.output.is_symlink() or args.output.resolve().is_relative_to(ROOT):
        parser.error("use a non-symlink output outside the repository")

    web = inspect(container_id(args.project, args.web_service))
    database = inspect(container_id(args.project, args.db_service))
    password = read_password(args.password_file, web["Id"])

    config = {
        "host": args.host or shared_address(web, database),
        "port": args.port,
        "database": args.database or env_value(web, "DB_NAME", "forum_test"),
        "username": args.user or env_value(web, "DB_USER", "forum_app"),
        "password": password,
    }
    tables = probe(config)
    write_config(args.output, config)
    mode = oct(args.output.stat().st_mode & 0o777)
    print(f"PASS refreshed Boost database config for {config['database']} at {args.output} ({mode}, {tables} tables)")


if __name__ == "__main__":
    try:
        main()
    except BrokenPipeError:
        sys.exit(0)
