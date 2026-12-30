# Local Laravel Boost MCP

Install development dependencies from the repository root with
`composer --working-dir=laravel install --no-plugins --no-scripts`. Use PHP 8.3
with PDO SQLite. Configure a local stdio MCP client with the repository root as
its working directory, for example:

```json
{
  "mcpServers": {
    "laravel-bbs-boost": {
      "command": "php",
      "args": ["laravel/artisan", "boost:mcp"]
    }
  }
}
```

For a different working directory, replace `laravel/artisan` with the absolute
path to this checkout's `laravel/artisan`. The command waits for JSON-RPC on
stdin. It is not a Web server. This entry point is not copied into the Web image
and accepts only `boost:mcp` and the internal `boost:execute-tool` command.

`project-routes` reads the real project routing sources without executing route
handlers or opening a database:

- `zhongkao/.htaccess` rewrite, deny, and environment rules
- `docker/site-pool/web.conf` dynamic-site rewrites, aliases, and redirects
- `compose.yaml` Apache `Alias`, `AliasMatch`, and `RedirectMatch` directives,
  including their `<IfDefine>` guards
- public site API routes from `Forum\SiteApi::routes()`
- site administration routes from `Forum\Api::management()`
- platform API routes from `docker/platform/includes/api-v1.php`

Pass `area` as `all`, `web`, or `api`, and an optional case-insensitive `filter`.

Database tools stay disabled until a local connection file exists. By default
Boost loads `~/.config/laravel-bbs/boost/database.php`; set `FORUM_BOOST_DB_CONFIG`
to use another path. The file is outside the repository and should be mode
`0600`. When present, Boost exposes `database-connections`, `database-schema`,
and `database-query` for that `forum` connection. `database-query` allows only
read statements, asks MySQL for a read-only transaction, and rolls the
transaction back.

Refresh the configuration for the healthy local `laravel-bbs-local` stack
only when local MySQL inspection is needed. This is **not** part of setup or CI.
It requires PDO MySQL and network access from the host to the container IP
(typically native Linux). The helper selects containers by local Docker context,
Compose project, checkout directory and service:

```sh
python3 docker/refresh-boost-db-config.py
```

By default the script reads the local app password inside the Web container,
probes connectivity, then replaces the private connection file. The app account
itself is **not** read-only. Prefer `--user` and `--password-file` together with a
dedicated read-only account. Base64 is reversible, not encryption. Keep the file
outside the repository, under a private directory (0700). Re-run
the refresh after recreating the local test database if its IP changes.
Do not copy the site `.env` or production credentials into this configuration.

Verify the offline MCP behavior with `python3 docker/check-boost-mcp.py --require-dev`. It
uses a temporary SQLite database and does not depend on the local MySQL
configuration. Only this disposable fixture tests rejection of a write.
After refreshing the test-stack configuration, optionally run
`FORUM_BOOST_CHECK_LIVE=1 python3 docker/check-boost-mcp.py` to inspect the
schema and read a row count without issuing any write statements. Use
`docker/verify offline` and `docker/verify release` for the rest of the project
checks. CI runs the full MCP test in the `boost` job. In the separate `forum`
job, `composer install --no-dev` is used for the runtime image; the offline
check verifies the MCP entry point is disabled. This negative test is not a
substitute for the full MCP test. `--require-dev` and live checks fail if Boost
is missing.

Browser logs, Tinker, runtime log reading, and absolute URL generation remain
disabled. This Boost process is still not the running forum: it does not load
the site `.env`, PHP sessions, or web request logs.
