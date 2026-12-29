<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';

$cases = [
    'blank' => ["上\n\t \t\n下", "<p>上</p>\n<p>下</p>"],
    'UTF-8 stops' => ["A\t语文\t🙂\t👩‍💻\te\u{0301}\t1234\t\t完", "<p>A   语文  🙂   👩‍💻 e\u{0301}  1234        完</p>"],
    'indented code' => ["正文\n\n\t代码\tA\n  \t🙂\t\tB", "<p>正文</p>\n<pre><code>代码  A\n🙂       B</code></pre>"],
    'fenced code' => ["~~~\r\n\tA\tB\t\r\n\t\t\r\nC\t\t\r\n~~~", "<pre><code>    A   B   \n\nC       </code></pre>"],
    'quote' => [">\t引文\t甲\n>\t续行", "<blockquote>\n<p>引文  甲\n续行</p>\n</blockquote>"],
    'nested list' => ["-\t列表\t甲\n\t-\t子项\t乙", "<ul>\n<li>列表  甲<ul>\n<li>子项  乙</li>\n</ul>\n</li>\n</ul>"],
    'safe mode' => ["x\t<b>词</b>", '<p>x   &lt;b&gt;词&lt;/b&gt;</p>'],
    'no tabs' => ["# 标题\n\n**重点**", "<h1>标题</h1>\n<p><strong>重点</strong></p>"],
    'wide paste' => [str_repeat("语文\t", 4095) . '语文', '<p>' . str_repeat('语文  ', 4095) . '语文</p>'],
];
foreach ($cases as $name => [$source, $html]) {
    if (renderMarkdown($source) !== $html) {
        throw new RuntimeException("Markdown tabs failed ($name)");
    }
}
echo 'PASS Markdown tabs (', implode(', ', array_keys($cases)), ")\n";

// From the repository root, compare rows x columns, median per-render CPU and
// elapsed time, maximum PHP peak increase (7 warm samples), and HTML SHA-256.
// mkdir -p tmp && base=$(mktemp -d tmp/tabs.XXXXXX)
// git archive b5117bb zhongkao/includes | tar -x -C "$base"
// mkdir "$base/docker" && cp docker/check-markdown-tabs.php "$base/docker/"
// php "$base/docker/check-markdown-tabs.php" --bench
// php docker/check-markdown-tabs.php --bench
if (($argv[1] ?? '') !== '--bench') exit;
require __DIR__ . '/../zhongkao/includes/forum-urls.php';

function cpuMicros(): int
{
    $r = getrusage();
    return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1_000_000
        + $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
}

function benchTabs(string $name, string $input, int $repeats = 1): void
{
    $hash = hash('sha256', forumThreadLinks(renderMarkdown($input)));
    $cpu = $wall = $peak = [];
    for ($i = 0; $i < 7; ++$i) {
        memory_reset_peak_usage();
        $bytes = memory_get_usage();
        $start = hrtime(true);
        $time = cpuMicros();
        for ($j = 0; $j < $repeats; ++$j) {
            forumThreadLinks(renderMarkdown($input));
        }
        $cpu[] = (cpuMicros() - $time) / 1000 / $repeats;
        $wall[] = (hrtime(true) - $start) / 1e6 / $repeats;
        $peak[] = memory_get_peak_usage() - $bytes;
    }
    sort($cpu);
    sort($wall);
    printf("%-12s %6d B  %8.3f ms CPU  %8.3f ms elapsed  %7d B peak increase  %s\n",
        $name, strlen($input), $cpu[3], $wall[3], max($peak), $hash);
}

benchTabs('no-tabs', str_repeat("## 语文\n\n**重点** 和 [示例](/example)\n\n", 32), 50);
foreach ([[16, 16, 100], [16, 64, 20], [16, 256, 1], [16, 1024, 1], [1024, 16, 1], [1, 4096, 1]] as [$rows, $cols, $n]) {
    $row = str_repeat("语文\t", $cols - 1) . '语文';
    benchTabs("{$rows}x$cols", implode("\n", array_fill(0, $rows, $row)), $n);
}
