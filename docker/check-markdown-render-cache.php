<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

// 子进程模式：验证缓存命中时不加载 Parsedown，以及并发冷启动。
$mode = $argv[1] ?? '';
if ($mode === '--render-worker') {
    define('MVP_INIT', true);
    require $argv[2] . '/output_helpers.php';
    $source = file_get_contents($argv[3]);
    $started = hrtime(true);
    $html = renderMarkdown($source);
    $elapsedMs = (hrtime(true) - $started) / 1e6;
    echo hash('sha256', $html), ' ', sprintf('%.2f', $elapsedMs), ' ', class_exists('Parsedown', false) ? 'loaded' : 'clean';
    exit(0);
}

const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $child = $path . '/' . $entry;
        is_dir($child) && !is_link($child) ? removeTree($child) : @unlink($child);
    }
    @rmdir($path);
}

function childEnvironment(array $overrides): array
{
    $env = getenv();
    return array_merge(is_array($env) ? $env : [], $overrides);
}

function spawnWorker(string $root, string $documentFile, array $overrides): array
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--render-worker', $root, $documentFile],
        $descriptors,
        $pipes,
        null,
        childEnvironment($overrides)
    );
    check(is_resource($process), 'worker spawn failed');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return [$code, trim((string)$stdout), trim((string)$stderr)];
}

function directMarkdown(string $markdown): string
{
    $markdown = trim($markdown);
    if ($markdown === '') {
        return '';
    }
    require_once __DIR__ . '/../zhongkao/includes/parsedown.php';
    static $parser = null;
    if ($parser === null) {
        $parser = (new Parsedown())->setSafeMode(true);
    }
    return $parser->text($markdown);
}

function cacheFiles(string $directory): array
{
    $files = [];
    foreach (glob($directory . '/md-*.cache') ?: [] as $file) {
        $files[] = $file;
    }
    return $files;
}

function tempFiles(string $directory): array
{
    return glob($directory . '/*.tmp.*') ?: [];
}

$scratch = sys_get_temp_dir() . '/markdown-render-cache-check-' . getmypid() . '-' . bin2hex(random_bytes(4));
$cache = $scratch . '/cache';
check(mkdir($scratch, 0700, true), 'cannot create scratch directory');
$root = __DIR__ . '/../zhongkao/includes';
putenv('FORUM_MARKDOWN_CACHE=1');
putenv('FORUM_MARKDOWN_CACHE_DIR=' . $cache);
putenv('FORUM_MARKDOWN_CACHE_MAX_FILES');

try {
    // 1. 构造差异语料（包含历史 PR 的边界输入与真实发帖正文）。
    $docs = [
        'basic' => "# 标题\n\n**粗体** 与 [链接](https://example.org) 以及 `code`。\n\n- 列表一\n- 列表二\n\n> 引用\n",
        'xss' => "<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>\n\n[bad](javascript:alert(1))",
        'brackets' => str_repeat('[', 40) . 'a' . str_repeat(']', 40) . '(u)',
        'links' => '[[a]](https://example.org) [x [a](https://e.org) y](https://example.org)',
        'tabs' => "上\n\t \t\n下\n\n正文\n\n\t代码\tA\n  \t🙂\t\tB",
        'quote-nesting' => str_repeat('> ', 64) . 'x',
        'bullets-nesting' => str_repeat('- ', 64) . 'x',
        'ordered-nesting' => str_repeat('2) ', 64) . 'x',
        'indented-list' => implode("\n", array_map(static fn (int $i): string => str_repeat('  ', $i) . '- x', range(0, 39))),
        'crlf' => "line1\r\nline2\r\n\r\n- a\r\n- b\r\n",
        'table' => "| a | b |\n|---|---|\n| 1 | 2 |\n",
        'fence' => "```php\necho 1;\n```\n\n~~~\r\n\tA\tB\t\r\n~~~",
        'reference' => "[a]: /a\n\n[x [a]]",
        'empty-output' => '[//]: # (x)',
        'unicode' => "中文🙂👩‍💻e\u{0301} mixed\r\n",
    ];
    $posts = @fopen(__DIR__ . '/../Docs/100-site-posts.jsonl', 'rb');
    if ($posts !== false) {
        $loaded = 0;
        while (!feof($posts) && $loaded < 30) {
            $line = fgets($posts);
            $row = is_string($line) ? json_decode($line, true) : null;
            if (is_array($row) && is_string($row['body'] ?? null) && strlen($row['body']) > 500) {
                $docs['post-' . $loaded++] = $row['body'];
            }
        }
        fclose($posts);
    }

    // 2. 首次渲染（未命中）与再次渲染（命中）都必须与实时解析逐字节一致。
    foreach ($docs as $name => $source) {
        $expected = directMarkdown($source);
        $first = renderMarkdown($source);
        check($first === $expected, "first render mismatch ($name)");
        $second = renderMarkdown($source);
        check($second === $expected, "cached render mismatch ($name)");
        check(is_file(markdownRenderCachePath($cache, trim($source))), "cache entry missing ($name)");
        check(renderMarkdown("  \n" . $source . "  \n") === $expected, "untrimmed input mismatch ($name)");
    }
    check(str_contains($docs['xss'], '<script') && !str_contains(renderMarkdown($docs['xss']), '<script'), 'safe mode not preserved');
    check(!str_contains(renderMarkdown($docs['xss']), 'href="javascript:'), 'javascript URL not neutralised');

    // 3. 空白输入不落盘。
    $filesBefore = count(cacheFiles($cache));
    check(renderMarkdown(" \n\t ") === '', 'whitespace input should render empty');
    check(count(cacheFiles($cache)) === $filesBefore, 'whitespace input wrote a cache entry');

    // 4. 命中路径不加载 parsedown.php（子进程确认 class_exists 为 false）。
    $documentFile = $scratch . '/document.md';
    $document = str_repeat("# 第 N 节\n\n段落 **普通** [链接](https://example.org)\n\n", 600);
    file_put_contents($documentFile, $document);
    $expectedHash = hash('sha256', renderMarkdown($document));
    [$code, $stdout, $stderr] = spawnWorker($root, $documentFile, ['FORUM_MARKDOWN_CACHE_DIR' => $cache]);
    check($code === 0 && $stderr === '', "hit worker failed: $stderr");
    check(str_starts_with($stdout, $expectedHash . ' '), "hit worker output mismatch: $stdout");
    check(str_ends_with($stdout, ' clean'), "cache hit still loaded Parsedown: $stdout");

    // 5. 损坏条目自愈：截断、长度字段错误、正文篡改、魔数错误、目录占位。
    $cachePath = markdownRenderCachePath($cache, trim($document));
    $seeded = file_get_contents($cachePath);
    check(is_string($seeded) && strlen($seeded) > 24, 'seeded entry unreadable');
    $corruptions = [
        'truncated' => substr($seeded, 0, 100),
        'half' => substr($seeded, 0, intdiv(strlen($seeded), 2)),
        'bad-length' => substr($seeded, 0, 4) . pack('N', strlen($seeded)) . substr($seeded, 8),
        'bad-magic' => 'XXXX' . substr($seeded, 4),
        'tampered-body' => substr($seeded, 0, -10) . str_repeat('Z', 10),
        'tampered-tag' => substr($seeded, 0, 16) . str_repeat("\0", 8) . substr($seeded, 24),
        'empty-file' => '',
    ];
    foreach ($corruptions as $name => $payload) {
        file_put_contents($cachePath, $payload);
        $html = renderMarkdown($document);
        check(hash('sha256', $html) === $expectedHash, "corruption not healed ($name)");
        check(file_get_contents($cachePath) === $seeded, "entry not rewritten after corruption ($name)");
    }
    unlink($cachePath);
    mkdir($cachePath);
    check(hash('sha256', renderMarkdown($document)) === $expectedHash, 'directory-at-cache-path broke rendering');
    rmdir($cachePath);
    check(tempFiles($cache) === [], 'temporary files leaked after directory-at-cache-path');
    check(hash('sha256', renderMarkdown($document)) === $expectedHash, 'render failed after healing');
    check(file_get_contents($cachePath) === $seeded, 'cache did not recover after directory-at-cache-path');

    // 6. 文件系统故障必须静默回退为实时渲染。
    $blocked = $scratch . '/blocked';
    file_put_contents($blocked, 'not a directory');
    putenv('FORUM_MARKDOWN_CACHE_DIR=' . $blocked . '/nested');
    check(renderMarkdown($docs['basic']) === directMarkdown($docs['basic']), 'blocked cache path changed output');
    putenv('FORUM_MARKDOWN_CACHE_DIR=' . $cache);

    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $readOnly = $scratch . '/readonly';
        mkdir($readOnly, 0500);
        putenv('FORUM_MARKDOWN_CACHE_DIR=' . $readOnly);
        check(renderMarkdown($docs['table']) === directMarkdown($docs['table']), 'read-only cache changed output');
        check(cacheFiles($readOnly) === [], 'read-only directory unexpectedly cached');
        chmod($readOnly, 0700);
        putenv('FORUM_MARKDOWN_CACHE_DIR=' . $cache);
    }

    putenv('FORUM_MARKDOWN_CACHE=0');
    $disabled = renderMarkdown($docs['reference']);
    check($disabled === directMarkdown($docs['reference']), 'disabled cache changed output');
    putenv('FORUM_MARKDOWN_CACHE=1');
    check(hash('sha256', $disabled) === hash('sha256', renderMarkdown($docs['reference'])), 'disabled/cached output differ');

    // 7. 解析器指纹变化（parsedown.php 被替换）后不复用旧缓存。
    $copy = $scratch . '/copy';
    mkdir($copy, 0700);
    copy($root . '/output_helpers.php', $copy . '/output_helpers.php');
    copy($root . '/parsedown.php', $copy . '/parsedown.php');
    $fingerprintCache = $scratch . '/fingerprint-cache';
    touch($copy . '/parsedown.php', time() - 100);
    [$code, $stdout, $stderr] = spawnWorker($copy, $documentFile, ['FORUM_MARKDOWN_CACHE_DIR' => $fingerprintCache]);
    check($code === 0 && str_ends_with($stdout, ' loaded'), "first copy render unexpected: $stdout $stderr");
    [$code, $stdout, $stderr] = spawnWorker($copy, $documentFile, ['FORUM_MARKDOWN_CACHE_DIR' => $fingerprintCache]);
    check($code === 0 && str_ends_with($stdout, ' clean'), "second copy render not cached: $stdout $stderr");
    $copyCachePath = $fingerprintCache . '/md-' . hash('xxh128', trim($document)) . '.cache';
    $oldTag = substr((string)file_get_contents($copyCachePath), 16, 8);
    touch($copy . '/parsedown.php', time() - 50);
    [$code, $stdout, $stderr] = spawnWorker($copy, $documentFile, ['FORUM_MARKDOWN_CACHE_DIR' => $fingerprintCache]);
    check($code === 0 && str_ends_with($stdout, ' loaded'), "parser change reused stale cache: $stdout $stderr");
    $newTag = substr((string)file_get_contents($copyCachePath), 16, 8);
    check($oldTag !== $newTag, 'parser fingerprint did not change with parsedown.php mtime');
    check(str_starts_with($stdout, $expectedHash . ' '), 'parser change output mismatch');

    // 8. 并发冷启动：16 个进程同时渲染同一份大正文，输出一致且无临时文件残留。
    $concurrentCache = $scratch . '/concurrent';
    $largeDoc = str_repeat("## 章节\n\n" . str_repeat('长文本段落 🙂 **加粗** [链接](https://example.org) `code`。', 8) . "\n\n", 500);
    $largeFile = $scratch . '/large.md';
    file_put_contents($largeFile, $largeDoc);
    $largeExpected = hash('sha256', directMarkdown($largeDoc));
    $workers = [];
    for ($i = 0; $i < 16; $i++) {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, __FILE__, '--render-worker', $root, $largeFile],
            $descriptors,
            $pipes,
            null,
            childEnvironment(['FORUM_MARKDOWN_CACHE_DIR' => $concurrentCache])
        );
        check(is_resource($process), 'concurrent worker spawn failed');
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $hashSeen = [];
    foreach ($workers as [$process, $pipes]) {
        $out = trim((string)stream_get_contents($pipes[1]));
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0 && $err === '', "concurrent worker failed: $err");
        [$hash] = explode(' ', $out, 2);
        $hashSeen[$hash] = true;
    }
    check($hashSeen === [$largeExpected => true], 'concurrent outputs diverged');
    check(count(cacheFiles($concurrentCache)) === 1, 'concurrent cold start wrote duplicate entries');
    check(tempFiles($concurrentCache) === [], 'concurrent cold start leaked temp files');

    // 9. 条目数量上限：超过上限时淘汰最旧条目。
    $prune = $scratch . '/prune';
    putenv('FORUM_MARKDOWN_CACHE_DIR=' . $prune);
    $written = [];
    for ($i = 0; $i < 9; $i++) {
        $source = "prune-$i **内容**";
        renderMarkdown($source);
        $path = markdownRenderCachePath($prune, $source);
        touch($path, time() - 1000 + $i);
        $written[] = $path;
    }
    check(count(cacheFiles($prune)) === 9, 'prune fixture did not write 9 entries');
    // 上限在写入之后才设置：写入时的 1/100 随机清理不会提前删掉夹具条目。
    putenv('FORUM_MARKDOWN_CACHE_MAX_FILES=4');
    pruneMarkdownRenderCache($prune);
    clearstatcache();
    $survivors = cacheFiles($prune);
    sort($survivors);
    $expectedSurvivors = array_slice($written, 5);
    sort($expectedSurvivors);
    check($survivors === $expectedSurvivors, 'prune kept the wrong entries: ' . count($survivors));
    check(renderMarkdown('prune-8 **内容**') === directMarkdown('prune-8 **内容**'), 'prune survivor broken');
    putenv('FORUM_MARKDOWN_CACHE_MAX_FILES');
    putenv('FORUM_MARKDOWN_CACHE_MAX_BYTES=200');
    pruneMarkdownRenderCache($prune);
    clearstatcache();
    $byteSurvivors = cacheFiles($prune);
    $survivorBytes = array_sum(array_map('filesize', $byteSurvivors));
    check($survivorBytes <= 200 && count($byteSurvivors) < count($survivors), 'byte prune did not trim entries');
    check(is_file($written[8]), 'byte prune dropped the newest entry');
    putenv('FORUM_MARKDOWN_CACHE_MAX_BYTES');
    putenv('FORUM_MARKDOWN_CACHE_DIR=' . $cache);

    echo 'PASS Markdown render cache (', count($docs), " differential documents, no Parsedown load on hit, corruption self-heal, failure fallback, parser invalidation, 16-way cold concurrency, bounded pruning)\n";
} finally {
    putenv('FORUM_MARKDOWN_CACHE');
    putenv('FORUM_MARKDOWN_CACHE_DIR');
    putenv('FORUM_MARKDOWN_CACHE_MAX_FILES');
    putenv('FORUM_MARKDOWN_CACHE_MAX_BYTES');
    removeTree($scratch);
}
