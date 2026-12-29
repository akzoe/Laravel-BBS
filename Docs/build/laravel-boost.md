# Local Laravel Boost MCP

Install development dependencies with `composer --working-dir=laravel install`.
The stdio command is `php laravel/artisan boost:mcp`; run it from any working
directory. This entry point is for local development and is not copied into the
web image. It accepts only `boost:mcp` and the internal `boost:execute-tool`
command.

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
Boost loads `~/.config/forum-boost/database.php`; set `FORUM_BOOST_DB_CONFIG`
to use another path. The file is outside the repository and should be mode
`0600`. When present, Boost exposes `database-connections`, `database-schema`,
and `database-query` for that `forum` connection. `database-query` allows only
read statements, asks MySQL for a read-only transaction, and rolls the
transaction back.

Refresh the configuration for the healthy local `forum-php8-test` stack with:

```sh
python3 docker/refresh-boost-db-config.py
```

The script locates the current web and database containers, reads the database
secret inside the container, probes connectivity, and writes the password to
the private connection file. Base64 is reversible, not encryption. Keep the
file outside the repository and use a dedicated read-only account. Re-run
the refresh after recreating the local test database if its IP changes.
Do not copy the site `.env` or production credentials into this configuration.

Verify the offline MCP behavior with `python3 docker/check-boost-mcp.py`. It
uses a temporary SQLite database and does not depend on the local MySQL
configuration. Only this disposable fixture tests rejection of a write.
After refreshing the test-stack configuration, optionally run
`FORUM_BOOST_CHECK_LIVE=1 python3 docker/check-boost-mcp.py` to inspect the
schema and read a row count without issuing any write statements. Use
`docker/verify offline` and `docker/verify release` for the rest of the project
checks. The check skips when Boost's development dependencies are absent, as in
production and CI's `composer install --no-dev` installation.

Browser logs, Tinker, runtime log reading, and absolute URL generation remain
disabled. This Boost process is still not the running forum: it does not load
the site `.env`, PHP sessions, or web request logs.
