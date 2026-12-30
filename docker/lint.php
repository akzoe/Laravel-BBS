<?php

declare(strict_types=1);

/*
 * 项目统一 lint 入口。每条规则对应一个修过的真实缺陷或项目硬性约束。
 * 用法：php docker/lint.php
 * 输出：rule: file:line: 说明；任一规则失败时退出码为 1。
 */

define('MVP_INIT', true);

$root = dirname(__DIR__);
$violations = [];

function report(array &$violations, string $rule, string $file, int $line, string $message): void
{
    $violations[] = sprintf('%s: %s:%d: %s', $rule, $file, $line, $message);
}

function read_file_or(string $path, array &$violations, string $rule): string
{
    $content = @file_get_contents($path);
    if ($content === false) {
        report($violations, $rule, $path, 1, '无法读取该文件');
        return '';
    }
    return $content;
}

function line_of(string $haystack, string $needle): int
{
    $pos = strpos($haystack, $needle);
    if ($pos === false) {
        return 1;
    }
    return substr_count(substr($haystack, 0, $pos), "\n") + 1;
}

/* 规则 1：注册时必须用 UPDATE ... WHERE status='active' 原子领取邀请码，且行数恰为 1。
 * 来源缺陷：两个注册同时使用同一邀请码可能都成功。 */
function lint_invite_claim_atomic(string $root, array &$violations): void
{
    $source = read_file_or($root . '/zhongkao/includes/user_registration.php', $violations, 'invite-claim-atomic');
    if ($source === '') {
        return;
    }
    if (!preg_match('/UPDATE\s+invite_codes\s+SET\s+status\s*=\s*\'used\'[^;]*WHERE\s+code\s*=\s*\?\s+AND\s+status\s*=\s*\'active\'/i', $source)) {
        report($violations, 'invite-claim-atomic', 'zhongkao/includes/user_registration.php', 1, '缺少按 active 状态原子领取邀请码的 UPDATE');
    }
    if (!preg_match('/rowCount\(\)\s*!==\s*1/', $source)) {
        report($violations, 'invite-claim-atomic', 'zhongkao/includes/user_registration.php', 1, '领取邀请码后必须要求影响行数恰为 1');
    }
}

/* 规则 2：界面标注为可选的隐藏内容，校验必须允许空值。
 * 来源缺陷：不设隐藏内容的帖子被误判“输入不能为空”，普通发帖全部失败。 */
function lint_optional_hidden_content(string $root, array &$violations): void
{
    foreach (array_merge(glob($root . '/zhongkao/*.php') ?: [], glob($root . '/zhongkao/includes/*.php') ?: [], glob($root . '/zhongkao/user/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        if (preg_match_all("/validateAndFilterInput\(\\\$_(?:POST|GET|REQUEST)\['hidden_content'\][^;]*;/", $source, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$call, $offset]) {
                if (!str_contains($call, "'allow_empty' => true")) {
                    report($violations, 'optional-hidden-content', str_replace($root . '/', '', $path), substr_count(substr($source, 0, $offset), "\n") + 1, 'hidden_content 在界面标注为可选，校验必须允许空值');
                }
            }
        }
    }
}

/* 规则 3：浏览量不得限制为仅管理员可见。
 * 来源缺陷：index.php 把浏览量徽标包在 isAdmin() 内，普通用户列表页看不到浏览量。 */
function lint_view_count_public(string $root, array &$violations): void
{
    $source = read_file_or($root . '/zhongkao/index.php', $violations, 'view-count-public');
    if ($source === '') {
        return;
    }
    if (preg_match_all('/if \(isAdmin\(\)\):(.+?)endif;/s', $source, $blocks, PREG_OFFSET_CAPTURE)) {
        foreach ($blocks[1] as [$block, $offset]) {
            if (str_contains($block, 'view_count')) {
                report($violations, 'view-count-public', 'zhongkao/index.php', substr_count(substr($source, 0, $offset), "\n") + 1, '浏览量不得放在 isAdmin() 区块内');
            }
        }
    }
}

/* 规则 4：发帖人必须视同已回复，能看到自己帖子的隐藏内容。
 * 来源缺陷：作者不解锁自己写的隐藏内容。 */
function lint_author_unlocks_hidden(string $root, array &$violations): void
{
    $source = read_file_or($root . '/zhongkao/includes/thread-controller.php', $violations, 'author-unlocks-hidden');
    if ($source === '') {
        return;
    }
    if (!str_contains($source, '$is_thread_author') || !preg_match('/\$has_replied\s*=\s*\$is_thread_author\s*\|\|\s*hasUserReplied/', $source)) {
        report($violations, 'author-unlocks-hidden', 'zhongkao/includes/thread-controller.php', 1, '发帖人必须视同已回复，解锁自己帖子的隐藏内容');
    }
}

function lint_migration_layout(string $root, array &$violations): void
{
    $relative_dir = 'docker/migrations';
    $apply = $root . '/' . $relative_dir . '/apply.php';
    if (!is_dir($root . '/' . $relative_dir) || !is_file($apply) || !is_file($root . '/' . $relative_dir . '/migrate.php')) {
        report($violations, 'migration-layout', $relative_dir, 1, '需要迁移目录、apply.php 和 CLI 入口 migrate.php');
        return;
    }
    require_once $apply;
    try {
        migration_files();
    } catch (RuntimeException $error) {
        report($violations, 'migration-layout', $relative_dir, 1, $error->getMessage());
    }
}

function lint_pool_migration_grant(string $root, array &$violations): void
{
    $file = 'docker/site-pool/grants.sql';
    $grants = read_file_or($root . '/' . $file, $violations, 'pool-migration-grant');
    if (!preg_match("/^GRANT\\s+([^;]+?)\\s+ON\\s+`site%`\\.\\*\\s+TO\\s+'pool_admin'@'%';/mi", $grants, $match)
        || !in_array('ALTER', array_map('trim', explode(',', strtoupper($match[1]))), true)) {
        report($violations, 'pool-migration-grant', $file, 1, '动态站迁移账号必须有 ALTER 权限');
    }
}

function lint_fixture_schema(string $root, array &$violations): void
{
    $file = 'docker/local-auth.sql';
    $fixture = read_file_or($root . '/' . $file, $violations, 'fixture-schema');
    if (preg_match('/\bCREATE\s+(?:TEMPORARY\s+)?TABLE\b/i', $fixture, $match, PREG_OFFSET_CAPTURE)) {
        report($violations, 'fixture-schema', $file, 1 + substr_count(substr($fixture, 0, $match[0][1]), "\n"), '建表语句必须放在迁移目录');
    }

    check_fixed_site_startup($root, $violations);
}

function check_fixed_site_startup(string $root, array &$violations): void
{
    $script = 'docker/forum-local';
    $probe = <<<'SH'
PATH=/dev/null
fail_target=$1
set -- up
uname() { echo Linux; }
dirname() { printf '%s\n' "${1%/*}"; }
docker() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            config|up) return 0 ;;
            pull) [ "$*" = 'pull --policy missing db' ]; return ;;
            build) [ "$*" = 'build web' ]; return ;;
            exec) break ;;
        esac
        shift
    done
    case "$*" in
        'exec -T web sh '*' /opt/migrations/migrate.php')
            case "$*" in
                *'DB_HOST=photography-db '*) target=photography-db ;;
                *'DB_HOST='*) exit 42 ;;
                *) target=db ;;
            esac
            echo "migrate $target"
            if [ "$target" = "$fail_target" ]; then return 41; fi
            ;;
        'exec -T db sh '*|'exec -T photography-db sh '*)
            IFS= read -r first_line || exit 43
            echo "fixture $3"
            ;;
        *) exit 44 ;;
    esac
}
. "$0"
SH;
    $command = 'sh -c ' . escapeshellarg($probe) . ' ' . escapeshellarg($root . '/' . $script);
    foreach (['', 'db', 'photography-db'] as $failure) {
        $trace = [];
        exec($command . ' ' . escapeshellarg($failure) . ' < /dev/null', $trace, $status);
        if ($failure !== '') {
            if ($status !== 41 || end($trace) !== "migrate $failure" || preg_grep('/^fixture /', $trace)) {
                report($violations, 'fixture-schema', $script, 1, "{$failure} 迁移失败后 up 必须停止，不得导入演示数据");
            }
            continue;
        }
        $migrations = array_slice($trace, 0, 2);
        $imports = array_slice($trace, 2);
        sort($migrations);
        sort($imports);
        if ($status !== 0 || $migrations !== ['migrate db', 'migrate photography-db'] || $imports !== ['fixture db', 'fixture photography-db']) {
            report($violations, 'fixture-schema', $script, 1, 'up 必须先迁移两个固定站，再分别导入演示数据');
            return;
        }
    }
}

/* 规则 5：代码 SQL 中引用的列必须存在于本地建表脚本。
 * 来源缺陷：user_stats.updated_at 被代码引用但 DDL 缺失，发帖直接报错。 */
function lint_schema_columns(string $root, array &$violations): void
{
    $schema = [];
    foreach (glob($root . '/docker/migrations/*.sql') ?: [] as $ddl_file) {
        $ddl = read_file_or($ddl_file, $violations, 'schema-columns');
        if (preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)\s*\((.+?)\) ENGINE/s', $ddl, $tables, PREG_SET_ORDER)) {
            foreach ($tables as $table) {
                $columns = [];
                foreach (preg_split('/,\s*\n/', $table[2]) as $line) {
                    if (preg_match('/^\s*(\w+)\s+(?:INT|VARCHAR|CHAR|TEXT|MEDIUMTEXT|DATETIME|DECIMAL|ENUM|TINYINT|BINARY|BIGINT)/i', $line, $col)) {
                        $columns[] = strtolower($col[1]);
                    }
                }
                $schema[strtolower($table[1])] = $columns;
            }
        }
        if (preg_match_all('/ALTER\s+TABLE\s+(\w+)\s+ADD\s+COLUMN\s+(\w+)\s+(?:INT|VARCHAR|TEXT|MEDIUMTEXT|DATETIME|DECIMAL|ENUM|TINYINT|BINARY|BIGINT)/i', $ddl, $alters, PREG_SET_ORDER)) {
            foreach ($alters as $alter) {
                $table = strtolower($alter[1]);
                if (isset($schema[$table]) && !in_array(strtolower($alter[2]), $schema[$table], true)) {
                    $schema[$table][] = strtolower($alter[2]);
                }
            }
        }
    }
    if ($schema === []) {
        report($violations, 'schema-columns', 'docker/migrations', 1, '未能从迁移文件解析任何表');
        return;
    }
    $builtin = ['id'];
    foreach (array_merge(glob($root . '/zhongkao/*.php') ?: [], glob($root . '/zhongkao/includes/*.php') ?: [], glob($root . '/zhongkao/user/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        if (!preg_match_all('/INSERT\s+INTO\s+(\w+)\s*\(([^)]+)\)/i', $source, $inserts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($inserts as $insert) {
            $table = strtolower($insert[1][0]);
            if (!isset($schema[$table])) {
                continue;
            }
            foreach (preg_split('/\s*,\s*/', trim($insert[2][0])) as $column) {
                $column = strtolower(trim($column, " \t\n`"));
                if ($column !== '' && !in_array($column, $schema[$table], true) && !in_array($column, $builtin, true)) {
                    report($violations, 'schema-columns', str_replace($root . '/', '', $path), substr_count(substr($source, 0, $insert[0][1]), "\n") + 1, "INSERT 引用的列 {$table}.{$column} 不在建表脚本中");
                }
            }
        }
    }
    $thread_file = 'zhongkao/includes/thread-controller.php';
    $thread = read_file_or($root . '/' . $thread_file, $violations, 'schema-columns');
    preg_match_all('/\bUPDATE\s+replies\s+SET\s+([^"\r\n]+?)\s+WHERE\b/i', $thread, $updates, PREG_OFFSET_CAPTURE);
    foreach ($updates[1] as [$assignments, $offset]) {
        preg_match_all('/(?:\A|,)\s*(\w+)\s*=/', $assignments, $columns);
        foreach ($columns[1] as $column) {
            if (!in_array(strtolower($column), $schema['replies'] ?? [], true)) {
                $line = substr_count(substr($thread, 0, $offset), "\n") + 1;
                report($violations, 'schema-columns', $thread_file, $line, "UPDATE 引用的列 replies.{$column} 不在建表脚本中");
            }
        }
    }
    foreach (glob($root . '/zhongkao/includes/*.php') ?: [] as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        if (!preg_match_all('/(?:INSERT\s+INTO|UPDATE|JOIN|FROM)\s+(\w+)[^;]*;/is', $source, $statements, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($statements as $statement) {
            $table = strtolower($statement[1][0]);
            if (!isset($schema[$table])) {
                continue;
            }
            if (preg_match_all('/\b(\w+)\s*=/', $statement[0][0], $assignments)) {
                foreach ($assignments[1] as $column) {
                    $column = strtolower($column);
                    if (in_array($column, ['set', 'where', 'on', 'and', 'or'], true)) {
                        continue;
                    }
                    if (!in_array($column, $schema[$table], true) && !in_array($column, $builtin, true)
                        && preg_match('/\b' . preg_quote($column, '/') . '\b/i', $statement[0][0])) {
                        $known_elsewhere = false;
                        foreach ($schema as $cols) {
                            if (in_array($column, $cols, true)) {
                                $known_elsewhere = true;
                                break;
                            }
                        }
                        if (!$known_elsewhere) {
                            report($violations, 'schema-columns', str_replace($root . '/', '', $path), substr_count(substr($source, 0, $statement[0][1]), "\n") + 1, "SQL 引用的列 {$column} 不存在于任何建表脚本");
                        }
                    }
                }
            }
        }
    }
}

/* 规则 6：构建不得带入 .env、证书、支付 SDK、日志，且必须有构建期断言。
 * 来源缺陷：首版镜像误带原站 .env 并尝试连接原库。 */
function lint_build_hygiene(string $root, array &$violations): void
{
    $compose = read_file_or($root . '/compose.yaml', $violations, 'build-hygiene');
    $dockerignore = read_file_or($root . '/.dockerignore', $violations, 'build-hygiene');
    foreach (['.env', 'cert', 'logs'] as $secret) {
        if (!str_contains($dockerignore, $secret)) {
            report($violations, 'build-hygiene', '.dockerignore', 1, "构建排除清单缺少 {$secret}");
        }
    }
    foreach (['zhongkao/github', 'zhongkao/cert'] as $sdk) {
        if (preg_match('/^COPY\s+' . preg_quote($sdk, '/') . '/m', $compose)) {
            report($violations, 'build-hygiene', 'compose.yaml', line_of($compose, $sdk), "不得把 {$sdk} 复制进镜像");
        }
    }
    if (!str_contains($compose, 'test ! -e') && !str_contains($compose, 'find')) {
        report($violations, 'build-hygiene', 'compose.yaml', 1, '镜像构建缺少机密文件不存在的断言');
    }
}

/* 规则 7：项目脚本中的 docker compose 命令必须显式使用本机 context。
 * 来源缺陷：默认 context 指向局域网机器，差点在错误主机上操作。 */
function lint_docker_context(string $root, array &$violations): void
{
    foreach (glob($root . '/docker/*') ?: [] as $path) {
        if (!is_file($path) || preg_match('/\.(?:sql|conf)$/', $path) || basename($path) === 'lint.php') {
            continue;
        }
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        foreach (preg_split('/\n/', $source) as $index => $line) {
            if (preg_match('/\bdocker\s+compose\b/', $line) && !str_contains($line, 'desktop-linux')) {
                report($violations, 'docker-context', 'docker/' . basename($path), $index + 1, 'docker compose 命令必须显式指定本机 --context（Linux: default，Docker Desktop: desktop-linux）');
            }
        }
    }
}

/* 规则 8：未发布的动态站点必须被拒绝，不得回落到固定站。
 * 来源缺陷：接入初期 /sheying/ 404 与未知路径行为不明。 */
function lint_no_site_fallback(string $root, array &$violations): void
{
    $web = read_file_or($root . '/docker/site-pool/web.php', $violations, 'no-site-fallback');
    if (!str_contains($web, 'http_response_code(404)')) {
        report($violations, 'no-site-fallback', 'docker/site-pool/web.php', 1, '动态站解析缺少对未发布站点的 404 拒绝');
    }
    $conf = read_file_or($root . '/docker/site-pool/web.conf', $violations, 'no-site-fallback');
    if (!str_contains($conf, 'R=404')) {
        report($violations, 'no-site-fallback', 'docker/site-pool/web.conf', 1, 'Apache 配置缺少对未发布站点路径的 404 拒绝');
    }
}

/* 规则 9：includes/ 下的敏感文件必须有入口守卫（前台 MVP_INIT，后台 ADMIN_INIT）。 */
function lint_include_guard(string $root, array &$violations): void
{
    foreach (array_merge(glob($root . '/zhongkao/includes/*.php') ?: [], glob($root . '/docker/platform/includes/*.php') ?: [], glob($root . '/docker/platform/includes/admin-api/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        if (!str_contains($source, 'MVP_INIT')) {
            report($violations, 'include-guard', str_replace($root . '/', '', $path), 1, 'includes/ 文件必须检查 MVP_INIT，禁止直接访问');
        }
    }
    foreach (array_merge(glob($root . '/zhongkao/admin/includes/*.php') ?: [], glob($root . '/zhongkao/admin/common/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        if (!str_contains($source, 'ADMIN_INIT') && !str_contains($source, 'MVP_INIT')) {
            report($violations, 'include-guard', str_replace($root . '/', '', $path), 1, '后台 includes/ 文件必须检查 ADMIN_INIT，禁止直接访问');
        }
    }
}

/* 规则 10：cert 目录必须用按 URL 路径的拦截保护，禁止只用 FilesMatch 假保护。
 * 来源缺陷：FilesMatch 只匹配文件名，永远不含 cert/ 前缀，规则是死代码。 */
function lint_cert_protection(string $root, array &$violations): void
{
    $htaccess = read_file_or($root . '/zhongkao/.htaccess', $violations, 'cert-protection');
    if (preg_match('/FilesMatch\s+"cert\//', $htaccess)) {
        report($violations, 'cert-protection', 'zhongkao/.htaccess', line_of($htaccess, 'FilesMatch'), 'FilesMatch 无法匹配目录路径，cert 保护必须改用 RewriteRule');
    }
    if (!str_contains($htaccess, 'RewriteRule ^cert/')) {
        report($violations, 'cert-protection', 'zhongkao/.htaccess', 1, '缺少对 cert/ 目录 URL 路径的 RewriteRule 拦截');
    }
    $gitignore = read_file_or($root . '/.gitignore', $violations, 'cert-protection');
    foreach (['*.pem', 'cert/'] as $pattern) {
        if (!str_contains($gitignore, $pattern)) {
            report($violations, 'cert-protection', '.gitignore', 1, ".gitignore 缺少 {$pattern}，证书不得入库");
        }
    }
}

function lint_safe_markdown(string $root, array &$violations): void
{
    $file = 'zhongkao/includes/output_helpers.php';
    $source = read_file_or($root . '/' . $file, $violations, 'safe-markdown');
    preg_match('/^function renderMarkdown\([^\n]*\{\n(.*?)^\}/ms', $source, $renderer);
    $body = $renderer[1] ?? '';
    // 允许内容寻址的渲染缓存（命中时返回经校验的缓存），但真正的渲染必须仍走安全的 Parsedown，
    // 且 return 只能是空串、缓存值或 Parsedown 的输出。
    $safeParser = preg_match('/\$Parsedown\s*=\s*\(new Parsedown\(\)\)->setSafeMode\(true\);/', $body) === 1;
    $rendered = preg_match('/\$html\s*=\s*\$Parsedown->text\(\$markdown\);|return \$Parsedown->text\(\$markdown\);/', $body) === 1;
    preg_match_all('/\breturn\b\s+([^;]+);/', $body, $returns);
    $allowed = ["''", '$cached', '$html', '$Parsedown->text($markdown)'];
    $unexpected = array_diff(array_map('trim', $returns[1]), $allowed);
    if (!$safeParser || !$rendered || $unexpected !== []) {
        report($violations, 'safe-markdown', $file, line_of($source, 'function renderMarkdown'), 'renderMarkdown 必须用开启安全模式的 Parsedown 渲染');
    }
    if (str_contains($body, 'return $cached;')
        && (!str_contains($body, '$cached = readMarkdownRenderCache(')
            || !preg_match('/^function readMarkdownRenderCache\([^\n]*\{\n(.*?)^\}/ms', $source, $reader)
            || !str_contains($reader[1] ?? '', 'hash_equals('))) {
        report($violations, 'safe-markdown', $file, line_of($source, 'function readMarkdownRenderCache'), '缓存命中必须来自带校验的 readMarkdownRenderCache');
    }
    $file = 'zhongkao/thread.php';
    $source = read_file_or($root . '/' . $file, $violations, 'safe-markdown');
    foreach (['content', 'hidden_content'] as $column) {
        if (!str_contains($source, "echo forumThreadLinks(renderMarkdown(\$thread['{$column}'] ?? ''));")) {
            report($violations, 'safe-markdown', $file, 1, '公开和隐藏正文都必须使用安全 Markdown 渲染器');
        }
    }
    foreach (["\$thread['title']", "\$thread['content']", "\$thread['hidden_content']", '$replies'] as $value) {
        $pattern = '/<\?php echo json_encode\(' . preg_quote($value, '/') . '(?: \?\? \'\')?, JSON_HEX_TAG\b[^;]*\); \?>/';
        if (!preg_match($pattern, $source)) {
            report($violations, 'safe-markdown', $file, line_of($source, 'function editThread'), '编辑弹窗内嵌数据必须用 JSON_HEX_TAG 编码');
        }
    }
}

function lint_admin_thread_output(string $root, array &$violations): void
{
    $file = 'zhongkao/admin/pages/threads.php';
    $source = read_file_or($root . '/' . $file, $violations, 'admin-thread-output');
    if (preg_match('/\bon\w+\s*=\s*["\'][^\r\n]*\$thread\[\'title\'\]/i', $source, $event)) {
        report($violations, 'admin-thread-output', $file, line_of($source, $event[0]), '不得把帖子标题写入内联事件属性');
    }
    if (!str_contains($source, 'data-thread-title="<?php echo safeOutput($thread[\'title\']); ?>"')) {
        report($violations, 'admin-thread-output', $file, line_of($source, 'data-thread-id='), '编辑按钮的数据属性必须对标题做 HTML 转义');
    }
    if (preg_match('/\b(?:innerHTML|outerHTML|insertAdjacentHTML|setHTMLUnsafe)\b/', $source, $sink)) {
        report($violations, 'admin-thread-output', $file, line_of($source, $sink[0]), '帖子页面不得使用接受 HTML 字符串的 DOM 写入接口');
    }
    $preview_file = 'zhongkao/admin/preview-markdown.php';
    $preview = @file_get_contents($root . '/' . $preview_file);
    if ($preview === false
        || !str_contains($preview, "require_once __DIR__ . '/common/auth.php';")
        || !str_contains($preview, "'html' => renderMarkdown(\$markdown)")
        || !str_contains($source, "fetch(ADMIN_URL + 'preview-markdown.php'")) {
        report($violations, 'admin-thread-output', $preview_file, 1, '预览端点必须通过后台权限验证并使用安全 Markdown 渲染器');
    }
    if (!str_contains($source, 'const thread = result.data;')) {
        report($violations, 'admin-thread-output', $file, line_of($source, "'get_thread_data'"), '编辑弹窗必须从响应的 data 字段读取帖子内容');
    }
}

function lint_reply_thread_scope(string $root, array &$violations): void
{
    $file = 'zhongkao/includes/thread-controller.php';
    $source = read_file_or($root . '/' . $file, $violations, 'reply-thread-scope');
    foreach (['delete_reply', 'edit_reply'] as $action) {
        $case = "case '{$action}':";
        preg_match('/' . preg_quote($case, '/') . '(.+?)\bbreak;/s', $source, $block);
        $body = $block[1] ?? '';
        if (!preg_match('/\bUPDATE replies SET [^"\n]+ WHERE id = \? AND thread_id = \? AND status <> \'deleted\'/i', $body)
            || !preg_match('/\$stmt->execute\(\[[^\n]*\$reply_id, \$thread_id\]\);/', $body)
            || !str_contains($body, '$stmt->rowCount() === 1')) {
            report($violations, 'reply-thread-scope', $file, line_of($source, $case), '编辑或删除回复时，必须用当前帖 ID 限定写入并检查受影响的行数');
        }
    }
}

function lint_forum_form_csrf(string $root, array &$violations): void
{
    $post_edit_page = 'zhongkao/post_edit.php';
    $post_edit_logic = 'zhongkao/includes/post-edit-controller.php';
    $register_page = 'zhongkao/register.php';
    $register_logic = 'zhongkao/includes/register-controller.php';
    $post_edit_pattern = <<<'REGEX'
~if \(\$_SERVER\['REQUEST_METHOD'\] === 'POST' && \$thread\) \{\s*if \(!is_string\(\$_POST\['csrf_token'\] \?\? null\) \|\| !validateCSRFToken\(\)\) \{\s*showError\([^\n]+, 403\);~
REGEX;
    $register_pattern = <<<'REGEX'
~if \(\$is_registration_post\) \{\s*\$form_data = array_filter\(\$_POST, 'is_string'\);\s*if \(!is_string\(\$_POST\['csrf_token'\] \?\? null\) \|\| !validateCSRFToken\(\)\) \{\s*http_response_code\(403\);[^}]+\} else \{\s*\$result = registerUser\(\$form_data\);~
REGEX;
    $post_edit_logic_source = read_file_or($root . '/' . $post_edit_logic, $violations, 'forum-form-csrf');
    if (!preg_match($post_edit_pattern, $post_edit_logic_source)) {
        report($violations, 'forum-form-csrf', $post_edit_logic, line_of($post_edit_logic_source, 'validateCSRFToken'), '编辑帖子写入前必须校验 CSRF token');
    }
    $post_edit_page_source = read_file_or($root . '/' . $post_edit_page, $violations, 'forum-form-csrf');
    if (!str_contains($post_edit_page_source, 'echo getCSRFTokenField();')) {
        report($violations, 'forum-form-csrf', $post_edit_page, 1, '编辑帖子表单必须发送 CSRF token');
    }
    $register_logic_source = read_file_or($root . '/' . $register_logic, $violations, 'forum-form-csrf');
    if (!preg_match($register_pattern, $register_logic_source)) {
        report($violations, 'forum-form-csrf', $register_logic, line_of($register_logic_source, 'validateCSRFToken'), '注册写入前必须校验 CSRF token');
    }
    $register_page_source = read_file_or($root . '/' . $register_page, $violations, 'forum-form-csrf');
    if (!str_contains($register_page_source, 'echo getCSRFTokenField();')) {
        report($violations, 'forum-form-csrf', $register_page, 1, '注册表单必须发送 CSRF token');
    }
}

function lint_payment_proof(string $root, array &$violations): void
{
    $test = 'docker/check-payment-proof.php';
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/' . $test), $output, $status);
    if ($status !== 0) {
        report($violations, 'payment-proof', $test, 1, '支付通知验签或字段校验未通过');
    }
}


/* 规则：支付渠道入口不得按买家提交的金额或订单号建单。
 * 来源缺陷：买家可用 ?amount=0.01 或自选订单号控制支付与订单，等于自定价自开单。 */
function lint_live_order_lock(string $root, array &$violations): void
{
    foreach (glob($root . '/zhongkao/github/dedemao/*/*.php') ?: [] as $path) {
        $relative = str_replace($root . '/', '', $path);
        $source = file_get_contents($path);
        if ($source === false || str_contains($source, "exit('该支付方式暂未开放。');") || str_contains($source, "exit('接口不可用。');")) {
            continue;
        }
        if (str_contains($source, 'live_checkout_load')) {
            continue;
        }
        if (preg_match("/isset\\(\\\$_GET\\['amount'\\]\\)\\s*\\?\\s*floatval/", $source)
            || preg_match('/createPaymentOrder\s*\(/', $source)) {
            report($violations, 'live-order-lock', $relative, line_of($source, 'createPaymentOrder'), '渠道入口不得按网址金额或自生成订单号建单，金额与订单号只能来自 live_checkout_load');
        }
    }
}

/* 规则：本站 PHP 代码不得关闭 TLS 证书校验。
 * 来源缺陷：微信与支付宝 SDK 关闭 CURLOPT_SSL_VERIFYPEER，支付 API 响应可被中间人伪造。 */
function lint_tls_verify(string $root, array &$violations): void
{
    foreach (array_merge(glob($root . '/zhongkao/*.php') ?: [], glob($root . '/zhongkao/includes/*.php') ?: [], glob($root . '/zhongkao/github/**/*.php') ?: [], glob($root . '/zhongkao/github/*/*.php') ?: [], glob($root . '/zhongkao/github/*/*/*.php') ?: [], glob($root . '/zhongkao/github/*/*/*/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false || str_contains($source, "exit('该支付方式暂未开放。');") || str_contains($source, "exit('接口不可用。');")) {
            continue;
        }
        if (preg_match('/CURLOPT_SSL_VERIFY(?:PEER|HOST)\s*,\s*(?:false|0)\b/', $source)) {
            report($violations, 'tls-verify', str_replace($root . '/', '', $path), line_of($source, 'CURLOPT_SSL_VERIFYPEER'), '不得关闭 TLS 证书校验，伪造支付响应将直接构成资金风险');
        }
    }
}

/* 规则：引用 LOCAL_CHECKOUT_ENABLED 的文件必须加载它的定义文件。
 * 来源缺陷：payment_notify.php 引用未定义常量，真实支付回调上线即致命错误。 */
function lint_local_checkout_constant(string $root, array &$violations): void
{
    foreach (array_merge(glob($root . '/zhongkao/*.php') ?: [], glob($root . '/zhongkao/github/*/*/*.php') ?: []) as $path) {
        $source = file_get_contents($path);
        if ($source === false || !str_contains($source, 'LOCAL_CHECKOUT_ENABLED')) {
            continue;
        }
        if (!str_contains($source, 'local_checkout.php')) {
            report($violations, 'local-checkout-constant', str_replace($root . '/', '', $path), line_of($source, 'LOCAL_CHECKOUT_ENABLED'), '引用 LOCAL_CHECKOUT_ENABLED 必须同时加载 includes/local_checkout.php');
        }
    }
}

/* 规则：日志脱敏清单必须包含邀请码字段。
 * 来源缺陷：日志记录邀请码明文，日志泄露等于邀请码泄露。 */
function lint_log_redaction(string $root, array &$violations): void
{
    $source = read_file_or($root . '/zhongkao/includes/logging.php', $violations, 'log-redaction');
    if ($source === '') {
        return;
    }
    if (!str_contains($source, "'invite'") && !str_contains($source, "'invite_code'")) {
        report($violations, 'log-redaction', 'zhongkao/includes/logging.php', line_of($source, 'sensitive_keys'), '日志脱敏清单必须覆盖邀请码字段');
    }
}

function lint_optional_putenv(string $root, array &$violations): void
{
    $file = 'zhongkao/includes/env_loader.php';
    $source = read_file_or($root . '/' . $file, $violations, 'optional-putenv');
    $unguarded = preg_replace("~if\\s*\\(function_exists\\('putenv'\\)\\)\\s*\\{\\s*putenv\\([^;]+;\\s*\\}~", '', $source);
    if (preg_match('/\bputenv\s*\(/i', $unguarded)) {
        report($violations, 'optional-putenv', $file, line_of($source, 'putenv('), '调用 putenv 前须确认 PHP 已启用该函数');
    }
}

function lint_purchase_dialog(string $root, array &$violations): void
{
    $file = 'zhongkao/register.php';
    $source = read_file_or($root . '/' . $file, $violations, 'purchase-dialog');
    if (!str_contains($source, '<dialog id="purchaseModal"') || !str_contains($source, "getElementById('openPurchaseModal')?.addEventListener('click', () => purchaseDialog.showModal())")) {
        report($violations, 'purchase-dialog', $file, line_of($source, 'openPurchaseModal'), '购买按钮须能打开付款方式选择框');
    }
}

function lint_category_fallback(string $root, array &$violations): void
{
    $file = 'zhongkao/post.php';
    $source = read_file_or($root . '/' . $file, $violations, 'category-fallback');
    if (preg_match('~<option\s+value=["\']1["\']>默认栏目</option>~', $source)) {
        report($violations, 'category-fallback', $file, line_of($source, '默认栏目'), '没有栏目时不得提供不存在的默认栏目');
    }
}

function lint_thread_post_form_submit(string $root, array &$violations): void
{
    $file = 'zhongkao/post.php';
    $rule = 'thread-post-form-submit';
    $source = read_file_or($root . '/' . $file, $violations, $rule);
    $has_post_form = preg_match('~<form\b[^>]*\sid=["\']thread-post-form["\'][^>]*>~i', $source);
    $has_scoped_listener = preg_match('~\bconst\s+(\w+)\s*=\s*document\.getElementById\(["\']thread-post-form["\']\);\s*if\s*\(\1\)\s*\{\s*\1\.addEventListener\(["\']submit["\']\s*,~', $source);
    if (!$has_post_form || !$has_scoped_listener) {
        report($violations, $rule, $file, line_of($source, '<form'), '发帖提交回调须通过表单 ID 绑定到发帖表单，不能绑定到页首搜索表单');
    }
}

function lint_launch_seeder_user(string $root, array &$violations): void
{
    $file = 'docker/forum-local';
    $rule = 'launch-seeder-user';
    $source = read_file_or($root . '/' . $file, $violations, $rule);
    if ($source === '') {
        return;
    }
    foreach (explode("\n", $source) as $index => $line) {
        if (str_contains($line, 'seed-launch-posts.php') && str_contains($line, 'platform php') && !str_contains($line, '--user www-data')) {
            report($violations, $rule, $file, $index + 1, '首发帖导入必须以 www-data 运行，避免建站记录属主为 root');
        }
    }
}

function lint_order_review_argument_order(string $root, array &$violations): void
{
    $rule = 'order-review-argument-order';
    foreach (['docker/platform/index.php', 'docker/platform/includes/admin-api.php', 'docker/platform/includes/admin-api/orders.php', 'docker/platform/includes/page-controller.php'] as $file) {
        $source = read_file_or($root . '/' . $file, $violations, $rule);
        if ($source === '') {
            continue;
        }
        if (!preg_match_all('/platform_order_review\s*\((.*?)\)\s*;/s', $source, $matches, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($matches[0] as $index => [$call, $offset]) {
            $parts = array_map('trim', explode(',', $matches[1][$index][0]));
            if (count($parts) < 4) {
                report($violations, $rule, $file, substr_count(substr($source, 0, $offset), "\n") + 1, 'platform_order_review 调用参数不足');
                continue;
            }
            $reference = $parts[2];
            $action = $parts[3];
            $reference_is_action = str_contains($reference, 'action');
            $action_is_reference = str_contains($action, 'ref') || str_contains($action, 'reference');
            if ($reference_is_action && $action_is_reference) {
                report($violations, $rule, $file, substr_count(substr($source, 0, $offset), "\n") + 1, 'platform_order_review 的审核编号必须在动作之前');
            }
        }
    }
}

/* 规则：站内后台邀请码必须按 active 状态写入、删除和统计，且不得引用基线表没有的列。
 * 来源缺陷：站内生成 unused 码并写入 created_by/note，注册只领取 active，导致后台码无法注册。 */
function lint_invite_admin_active(string $root, array &$violations): void
{
    $actions = 'zhongkao/admin/actions/invite_actions.php';
    $source = read_file_or($root . '/' . $actions, $violations, 'invite-admin-active');
    if ($source === '') {
        return;
    }
    if (!preg_match("/INSERT\\s+INTO\\s+invite_codes\\s*\\(\\s*code\\s*,\\s*amount\\s*,\\s*status\\s*,\\s*created_at\\s*\\)\\s*VALUES\\s*\\(\\s*\\?\\s*,\\s*0\\s*,\\s*'active'\\s*,\\s*NOW\\(\\)\\s*\\)/i", $source)) {
        report($violations, 'invite-admin-active', $actions, line_of($source, 'INSERT INTO invite_codes'), '站内生成邀请码必须写入 active，并只使用基线表已有列');
    }
    if (preg_match('/\\bcreated_by\\b/', $source)
        || preg_match("/INSERT\\s+INTO\\s+invite_codes\\s*\\([^)]*\\bnote\\b/i", $source)
        || preg_match('/SELECT[^;]*\\bnote\\b[^;]*FROM\\s+invite_codes/i', $source)) {
        report($violations, 'invite-admin-active', $actions, 1, '站内邀请码 SQL 不得引用基线表没有的 created_by 或 note 列');
    }
    if (!str_contains($source, "!== 'active'")
        || !str_contains($source, "DELETE FROM invite_codes WHERE id = ? AND status = 'active' AND order_id IS NULL")) {
        report($violations, 'invite-admin-active', $actions, line_of($source, 'delete_invite_code'), '站内删除邀请码必须以 active 判定可删状态');
    }

    $data = 'zhongkao/admin/includes/invites_data.php';
    $data_source = read_file_or($root . '/' . $data, $violations, 'invite-admin-active');
    if ($data_source !== '' && (str_contains($data_source, 'created_by') || preg_match("/status\\s*=\\s*'unused'/", $data_source))) {
        report($violations, 'invite-admin-active', $data, 1, '邀请码列表和统计必须按 active 计未使用，且不得连接 created_by');
    }

    $stats = 'zhongkao/admin/includes/stats.php';
    $stats_source = read_file_or($root . '/' . $stats, $violations, 'invite-admin-active');
    if ($stats_source !== '' && preg_match("/invite_codes\\s+WHERE\\s+status\\s*=\\s*'unused'/", $stats_source)) {
        report($violations, 'invite-admin-active', $stats, line_of($stats_source, 'invites_unused'), '仪表盘未使用邀请码必须统计 active');
    }

    $migration = 'docker/migrations/005_invite_status_active.sql';
    $sql = read_file_or($root . '/' . $migration, $violations, 'invite-admin-active');
    if ($sql !== '' && !preg_match("/UPDATE\\s+invite_codes\\s+SET\\s+status\\s*=\\s*'active'\\s+WHERE\\s+status\\s*=\\s*'unused'\\s*;/i", $sql)) {
        report($violations, 'invite-admin-active', $migration, 1, '迁移必须把旧 unused 邀请码改为 active');
    }
}

$rules = [
    'thread-post-form-submit' => 'lint_thread_post_form_submit',
    'category-fallback' => 'lint_category_fallback',
    'purchase-dialog' => 'lint_purchase_dialog',
    'optional-putenv' => 'lint_optional_putenv',
    'payment-proof' => 'lint_payment_proof',
    'live-order-lock' => 'lint_live_order_lock',
    'tls-verify' => 'lint_tls_verify',
    'local-checkout-constant' => 'lint_local_checkout_constant',
    'log-redaction' => 'lint_log_redaction',
    'invite-claim-atomic' => 'lint_invite_claim_atomic',
    'invite-admin-active' => 'lint_invite_admin_active',
    'optional-hidden-content' => 'lint_optional_hidden_content',
    'view-count-public' => 'lint_view_count_public',
    'author-unlocks-hidden' => 'lint_author_unlocks_hidden',
    'migration-layout' => 'lint_migration_layout',
    'pool-migration-grant' => 'lint_pool_migration_grant',
    'fixture-schema' => 'lint_fixture_schema',
    'schema-columns' => 'lint_schema_columns',
    'build-hygiene' => 'lint_build_hygiene',
    'docker-context' => 'lint_docker_context',
    'launch-seeder-user' => 'lint_launch_seeder_user',
    'order-review-argument-order' => 'lint_order_review_argument_order',
    'no-site-fallback' => 'lint_no_site_fallback',
    'include-guard' => 'lint_include_guard',
    'cert-protection' => 'lint_cert_protection',
    'safe-markdown' => 'lint_safe_markdown',
    'admin-thread-output' => 'lint_admin_thread_output',
    'reply-thread-scope' => 'lint_reply_thread_scope',
    'forum-form-csrf' => 'lint_forum_form_csrf',
];

$only = $argv[1] ?? null;
if ($argc > 2 || ($only !== null && !isset($rules[$only]))) {
    if ($only !== null && !isset($rules[$only])) {
        fwrite(STDERR, "未知规则：{$only}\n");
    }
    fwrite(STDERR, "用法：php docker/lint.php [规则名]\n");
    exit(2);
}
$selected = $only === null ? $rules : [$rules[$only]];
foreach ($selected as $fn) {
    $fn($root, $violations);
}

if ($violations !== []) {
    foreach ($violations as $violation) {
        fwrite(STDERR, $violation . "\n");
    }
    fwrite(STDERR, count($violations) . " 处违规\n");
    exit(1);
}

echo $only === null ? 'lint: 全部 ' . count($selected) . " 条规则通过\n" : "lint: {$only} 通过\n";
exit(0);
