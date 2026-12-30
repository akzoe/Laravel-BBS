"""Exercise the optional, local-only Boost server over its real stdio transport."""

import json
import os
from pathlib import Path
import runpy
import sqlite3
import subprocess
import sys
import tempfile

if not __debug__:
    raise SystemExit("Boost checks require Python assertions; disable -O and PYTHONOPTIMIZE")

if sys.argv[1:] not in ([], ["--require-dev"]):
    raise SystemExit("Usage: python3 docker/check-boost-mcp.py [--require-dev]")

root = Path(__file__).resolve().parents[1]
laravel = root / "laravel"
installed = laravel / "vendor/composer/installed.php"
if not installed.is_file():
    raise SystemExit("Laravel dependencies are missing")

probe = subprocess.run(
    ["php", "-r", "require $argv[1]; exit(Composer\\InstalledVersions::isInstalled('laravel/boost') ? 0 : 1);",
     str(laravel / "vendor/autoload.php")],
    capture_output=True,
)
if probe.returncode == 1:
    if "--require-dev" in sys.argv or os.environ.get("FORUM_BOOST_CHECK_LIVE") == "1":
        raise SystemExit("Laravel Boost development dependencies are required for this check")
    if json.loads((laravel / "vendor/composer/installed.json").read_bytes())["dev"]:
        raise SystemExit("Laravel Boost is missing from the development installation")
    blocked = subprocess.run(["php", str(laravel / "artisan"), "boost:mcp"],
                             stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=10)
    assert blocked.returncode == 1 and "Laravel Boost requires development dependencies" in blocked.stderr
    print("PASS --no-dev: Boost entry point disabled (full MCP test requires --require-dev)")
    raise SystemExit(0)
probe.check_returncode()


def mcp(config_path, calls, *, home=None):
    requests = [
        {"jsonrpc": "2.0", "id": 1, "method": "initialize",
         "params": {"protocolVersion": "2025-03-26", "capabilities": {},
                    "clientInfo": {"name": "forum-check", "version": "1"}}},
        {"jsonrpc": "2.0", "method": "notifications/initialized"},
        *calls,
    ]
    env = os.environ.copy()
    if home is not None:
        env["HOME"] = str(home)
        env.pop("FORUM_BOOST_DB_CONFIG", None)
    else:
        env["FORUM_BOOST_DB_CONFIG"] = str(config_path)
    env.pop("DB_CONNECTION", None)
    env.pop("DB_HOST", None)
    result = subprocess.run(
        ["php", str(laravel / "artisan"), "boost:mcp"],
        cwd=root,
        env=env,
        input="".join(json.dumps(request) + "\n" for request in requests),
        capture_output=True,
        text=True,
        timeout=30,
    )
    if result.returncode:
        raise SystemExit(f"Boost MCP exited {result.returncode}: {result.stderr}")
    return {row["id"]: row for row in map(json.loads, result.stdout.splitlines()) if "id" in row}


def tool_result(response):
    if "error" in response or response.get("result", {}).get("isError"):
        raise AssertionError(json.dumps(response, ensure_ascii=False))
    return json.loads(response["result"]["content"][0]["text"])


def tool_failed(response):
    return "error" in response or response.get("result", {}).get("isError")


def assert_routes(payload):
    web = payload["routes"]["web"]
    patterns = {rule["pattern"] for rule in web["rewrite_rules"]}
    assert "^cert/ -" not in patterns
    assert any(rule["pattern"] == "^cert/" and rule["kind"] == "deny" for rule in web["rewrite_rules"])
    assert any(rule["pattern"].startswith("^forum-([1-9]") for rule in web["rewrite_rules"])
    assert any(rule["source"] == "zhongkao/.htaccess" and rule["kind"] == "set_env"
               and rule["pattern"] == r"^[^/]+\.html$" for rule in web["rewrite_rules"])
    assert any(alias["source"] == "docker/site-pool/web.conf" and alias["directive"] == "AliasMatch"
               for alias in web["aliases"])
    redirects = {(item["source"], item["directive"], item["status"], item["guard"]) for item in web["redirects"]}
    assert ("docker/site-pool/web.conf", "RewriteRule", 404, "") in redirects
    assert ("docker/site-pool/web.conf", "RewriteRule", 308, "") in redirects
    assert ("compose.yaml", "RedirectMatch", 308, "!FORUM_PLATFORM") in redirects
    aliases = {(alias["pattern"], alias["guard"]) for alias in web["aliases"]}
    assert any(pattern.startswith("^/api/v1") and guard == "FORUM_PLATFORM" for pattern, guard in aliases)
    assert any(pattern.startswith("^/[a-z]") and guard == "!FORUM_PLATFORM" for pattern, guard in aliases)
    assert ("/sheying/", "!FORUM_PLATFORM") in aliases
    redirects = {(item["pattern"], item["status"], item["guard"]) for item in web["redirects"]}
    assert ("^/sheying$", 308, "!FORUM_PLATFORM") in redirects
    routes = {(route["method"], route["uri"]) for route in payload["routes"]["api"]}
    assert ("GET", "/{site}/api/v1/site") in routes
    assert ("POST", "/{site}/api/v1/admin/threads/{id}/restore") in routes
    assert ("GET", "/api/v1/sites/{site}/settings") in routes
    assert ("GET", "/api/v1/session") in routes
    assert ("POST", "/api/v1/operations/{operation}") in routes
    assert all("/sites/sheying/" not in route["uri"] for route in payload["routes"]["api"])


with tempfile.TemporaryDirectory(prefix="forum-boost-") as scratch:
    scratch = Path(scratch)
    absent = scratch / "missing-database.php"
    isolated = mcp(absent, [
        {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}},
        {"jsonrpc": "2.0", "id": 3, "method": "resources/read",
         "params": {"uri": "file://instructions/application-info.md"}},
        {"jsonrpc": "2.0", "id": 4, "method": "tools/call",
         "params": {"name": "project-routes", "arguments": {}}},
        {"jsonrpc": "2.0", "id": 5, "method": "tools/call",
         "params": {"name": "project-routes", "arguments": {"area": "api", "filter": "admin/threads"}}},
        {"jsonrpc": "2.0", "id": 6, "method": "tools/call",
         "params": {"name": "database-query", "arguments": {"query": "SELECT 1"}}},
    ])
    filters = [r"^search\.html$", r"Forum\SiteApi", "uri"]
    matches = mcp(absent, [
        {"jsonrpc": "2.0", "id": i, "method": "tools/call",
         "params": {"name": "project-routes", "arguments": {"area": "web" if i == 2 else "api", "filter": value}}}
        for i, value in enumerate(filters, 2)
    ])
    assert tool_result(matches[2])["routes"]["web"]["rewrite_rules"][0]["pattern"] == filters[0]
    assert tool_result(matches[3])["routes"]["api"]
    assert not tool_result(matches[4])["routes"]["api"]
    assert isolated[1]["result"]["serverInfo"]["name"] == "Laravel Boost"
    tools = {tool["name"]: tool for tool in isolated[2]["result"]["tools"]}
    assert set(tools) == {"project-routes", "search-docs"}
    assert tools["project-routes"]["annotations"]["readOnlyHint"] is True
    info = json.loads(isolated[3]["result"]["contents"][0]["text"])
    assert info["database_engine"] == "sqlite"
    assert any(package["package_name"] == "laravel/framework" for package in info["packages"])
    routes = tool_result(isolated[4])
    assert_routes(routes)
    assert routes["counts"]["api"] > 40
    filtered = tool_result(isolated[5])
    assert "web" not in filtered["routes"]
    assert filtered["routes"]["api"]
    assert all("admin/threads" in route["uri"] for route in filtered["routes"]["api"])
    assert tool_failed(isolated[6])

    refresh = runpy.run_path(str(root / "docker/refresh-boost-db-config.py"))
    secret_path = scratch / "synthetic"
    secret_path.write_bytes(b"  test\rvalue \t\r\n")
    read_password = refresh["read_password"]
    assert read_password(secret_path, "unused") == "  test\rvalue \t"
    from unittest.mock import patch
    with patch.dict(read_password.__globals__, docker=lambda *args, **kwargs: subprocess.CompletedProcess(
        args, 0, stdout=secret_path.read_bytes() if kwargs.get("binary") else None
    )):
        assert read_password(None, "mock") == "  test\rvalue \t"
    database_file = scratch / "临时'$path.sqlite"
    connection = sqlite3.connect(database_file)
    connection.execute("CREATE TABLE boost_probe (id INTEGER PRIMARY KEY, label TEXT)")
    connection.execute("INSERT INTO boost_probe (label) VALUES ('kept')")
    connection.commit()
    connection.close()
    config = scratch / "database.php"
    config.write_text(
        "<?php\nreturn ['driver' => 'sqlite', 'database' => "
        + refresh["php_literal"](str(database_file))
        + ", 'prefix' => ''];\n",
        encoding="utf-8",
    )
    default_config = scratch / '.config/laravel-bbs/boost/database.php'
    default_config.parent.mkdir(parents=True)
    default_config.write_text(config.read_text())
    default = mcp(None, [
        {"jsonrpc": "2.0", "id": 2, "method": "tools/call",
         "params": {"name": "database-query", "arguments": {"query": "SELECT label FROM boost_probe"}}},
    ], home=scratch)
    assert tool_result(default[2]) == [{"label": "kept"}]
    configured = mcp(config, [
        {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}},
        {"jsonrpc": "2.0", "id": 3, "method": "tools/call",
         "params": {"name": "database-connections", "arguments": {}}},
        {"jsonrpc": "2.0", "id": 4, "method": "tools/call",
         "params": {"name": "database-schema", "arguments": {"summary": True, "filter": "boost_probe"}}},
        {"jsonrpc": "2.0", "id": 5, "method": "tools/call",
         "params": {"name": "database-query", "arguments": {"query": "SELECT label FROM boost_probe"}}},
        {"jsonrpc": "2.0", "id": 6, "method": "tools/call",
         "params": {"name": "database-query", "arguments": {"query": "DELETE FROM boost_probe"}}},
    ])
    configured_tools = {tool["name"] for tool in configured[2]["result"]["tools"]}
    assert configured_tools == {
        "database-connections", "database-query", "database-schema", "project-routes", "search-docs",
    }
    connections = tool_result(configured[3])
    assert connections["default_connection"] == "forum"
    assert {"forum", "sqlite"} == set(connections["connections"])
    schema = tool_result(configured[4])
    assert schema["engine"] == "sqlite"
    assert "boost_probe" in schema["tables"]
    rows = tool_result(configured[5])
    assert rows == [{"label": "kept"}]
    assert tool_failed(configured[6])
    unchanged = sqlite3.connect(database_file).execute("SELECT label FROM boost_probe").fetchall()
    assert unchanged == [("kept",)]

if os.environ.get("FORUM_BOOST_CHECK_LIVE") == "1":
    live_config = Path(os.environ.get(
        "FORUM_BOOST_DB_CONFIG",
        Path.home() / ".config" / "laravel-bbs" / "boost" / "database.php",
    ))
    if not live_config.is_file():
        raise SystemExit(f"live Boost database config is missing: {live_config}")
    live = mcp(live_config, [
        {"jsonrpc": "2.0", "id": 2, "method": "resources/read",
         "params": {"uri": "file://instructions/application-info.md"}},
        {"jsonrpc": "2.0", "id": 3, "method": "tools/list", "params": {}},
        {"jsonrpc": "2.0", "id": 4, "method": "tools/call",
         "params": {"name": "database-schema", "arguments": {"summary": True, "filter": "threads"}}},
        {"jsonrpc": "2.0", "id": 5, "method": "tools/call",
         "params": {"name": "database-query", "arguments": {"query": "SELECT COUNT(*) AS total FROM threads"}}},
    ])
    live_info = json.loads(live[2]["result"]["contents"][0]["text"])
    assert live_info["database_engine"] == "mysql"
    live_tools = {tool["name"] for tool in live[3]["result"]["tools"]}
    assert {"database-connections", "database-schema", "database-query", "project-routes"} <= live_tools
    live_schema = tool_result(live[4])
    assert "threads" in live_schema["tables"]
    total = tool_result(live[5])
    assert isinstance(total[0]["total"], int)
    # Only the disposable SQLite fixture above exercises rejected writes.

blocked = subprocess.run(["php", str(laravel / "artisan"), "list"], capture_output=True, text=True)
assert blocked.returncode != 0
print("PASS local Boost MCP routes, conditional read-only database and tool restrictions")
