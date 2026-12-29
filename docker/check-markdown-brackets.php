<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';

function checkMarkdownBracket(string $name, string $source, string $expected): void
{
    $actual = renderMarkdown($source);
    if ($actual !== $expected) {
        throw new RuntimeException("Markdown brackets failed ($name): " . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

foreach ([
    'nested label' => ['[[a]](https://example.org)', '<p><a href="https://example.org">[a]</a></p>'],
    'nested label with title' => ['[x [a] y](u "title")', '<p><a href="u" title="title">x [a] y</a></p>'],
    'nested label containing link text' => [
        '[x [a](https://e.org) y](https://example.org)',
        '<p><a href="https://example.org">x [a](https://e.org) y</a></p>',
    ],
    'nested image alt' => ['![[a]](img.png)', '<p><img src="img.png" alt="[a]" /></p>'],
    'multiple links' => ['[a](u) [b](v) [[c]](w)', '<p><a href="u">a</a> <a href="v">b</a> <a href="w">[c]</a></p>'],
    'reference inside brackets' => ["[a]: /a\n\n[x [a]]", '<p>[x <a href="/a">a</a>]</p>'],
    'escaped closing bracket' => ['[a\\](u)', '<p><a href="u">a\\</a></p>'],
    'stray closing bracket' => ['[a]b]', '<p>[a]b]</p>'],
    'code span' => ['`[a](u)` [[a]](u)', '<p><code>[a](u)</code> <a href="u">[a]</a></p>'],
    'deep balanced label' => [
        str_repeat('[', 40) . 'a' . str_repeat(']', 40) . '(u)',
        '<p><a href="u">' . str_repeat('[', 39) . 'a' . str_repeat(']', 39) . '</a></p>',
    ],
] as $name => [$source, $expected]) {
    checkMarkdownBracket($name, $source, $expected);
}

// This accepted post shape used to drive Parsedown's recursive bracket regex
// through exponential backtracking. Bound CPU rather than elapsed time so the
// regression check remains reliable when the test host is busy.
$depth = 2000;
$source = str_repeat('[([', $depth) . 'a' . str_repeat('])', $depth) . '(b)';
$before = getrusage();
$start = hrtime(true);
$html = renderMarkdown($source);
$elapsedMs = (hrtime(true) - $start) / 1e6;
$after = getrusage();
$cpuMs = (($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'])
    + ($after['ru_stime.tv_sec'] - $before['ru_stime.tv_sec'])) * 1000
    + (($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'])
    + ($after['ru_stime.tv_usec'] - $before['ru_stime.tv_usec'])) / 1000;
if ($html !== '<p>' . $source . '</p>') {
    throw new RuntimeException('Markdown brackets changed unmatched nested input');
}
if ($cpuMs > 2000) {
    throw new RuntimeException("Markdown brackets took {$cpuMs} ms CPU");
}

if (($argv[1] ?? '') === '--bench') {
    printf("unmatched nesting %d B: %.3f ms CPU / %.3f ms elapsed\n", strlen($source), $cpuMs, $elapsedMs);
}
echo "PASS Markdown brackets (nested links, references, escaping and pathological nesting)\n";
