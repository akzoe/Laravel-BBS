<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
putenv('FORUM_MARKDOWN_CACHE=false');
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require_once __DIR__ . '/../zhongkao/includes/parsedown.php';

$semanticCases = [
    'strikethrough pairs' => [
        '~~one~~ and ~~two~~',
        '<p><del>one</del> and <del>two</del></p>',
    ],
    'failed strikethrough then valid' => [
        '~~ spaced ~~ then ~~ok~~',
        '<p>~~ spaced ~~ then <del>ok</del></p>',
    ],
    'whitespace skips closing marker' => [
        "~~a \t\v\f~~ then ~~ok~~",
        "<p><del>a     \v\f~~ then ~~ok</del></p>",
    ],
    'overlapping strikethrough markers' => [
        '~~a ~~~b~~ and ~~~c~~~',
        '<p><del>a ~</del>b~~ and <del>~c</del>~</p>',
    ],
    'unclosed strikethrough before newline' => [
        "~~left\nright~~ then ~~ok~~",
        "<p>~~left\nright~~ then <del>ok</del></p>",
    ],
    'strikethrough after paragraph break' => [
        "~~left\n\n~~right~~",
        "<p>~~left</p>\n<p><del>right</del></p>",
    ],
    'unicode strikethrough' => [
        '~~中文🙂~~ / ~~ spaced~~ / ~~ok 中文~~',
        '<p><del>中文🙂</del> / ~~ spaced~~ / <del>ok 中文</del></p>',
    ],
    'bare urls' => [
        'http://example.test/a and https://example.test/b',
        '<p><a href="http://example.test/a">http://example.test/a</a> and <a href="https://example.test/b">https://example.test/b</a></p>',
    ],
    'colon prefixes then url' => [
        ':// :// http then :// http://example.test/a',
        '<p>:// :// http then :// <a href="http://example.test/a">http://example.test/a</a></p>',
    ],
    'multiple urls after colons' => [
        ':// http://a.test/x :// https://b.test/y',
        '<p>:// <a href="http://a.test/x">http://a.test/x</a> :// <a href="https://b.test/y">https://b.test/y</a></p>',
    ],
    'url word boundaries' => [
        'xhttp://a.test :// xhttp://b.test http://c.test',
        '<p>xhttp://a.test :// xhttp://b.test <a href="http://c.test">http://c.test</a></p>',
    ],
    'invalid schemes then url' => [
        ':// http httpfoo then http://ok.test/x',
        '<p>:// http httpfoo then <a href="http://ok.test/x">http://ok.test/x</a></p>',
    ],
    'unicode url boundary' => [
        '中文http://example.test/a and 中 http://example.test/b',
        '<p>中文http://example.test/a and 中 <a href="http://example.test/b">http://example.test/b</a></p>',
    ],
    'url scheme across lines' => [
        ":// :// http\n:// http://example.test/x",
        "<p>:// :// http\n:// <a href=\"http://example.test/x\">http://example.test/x</a></p>",
    ],
    'angle url and email tags' => [
        '<https://example.test/x> <user@example.test> <mailto:second@example.test>',
        '<p><a href="https://example.test/x">https://example.test/x</a> <a href="mailto:user@example.test">user@example.test</a> <a href="mailto:second@example.test">mailto:second@example.test</a></p>',
    ],
    'unmatched angle tags then valid' => [
        '<a:<a:<a: then <https://example.test/x>',
        '<p>&lt;a:&lt;a:&lt;a: then <a href="https://example.test/x">https://example.test/x</a></p>',
    ],
    'angle tags across lines' => [
        "<a:\n<a <https://example.test/x>\n<user@example.test>",
        "<p>&lt;a:\n&lt;a <a href=\"https://example.test/x\">https://example.test/x</a>\n<a href=\"mailto:user@example.test\">user@example.test</a></p>",
    ],
    'combined inline state' => [
        '~~a :// http://x.test/a~~ <https://y.test> ~~b~~',
        '<p><del>a :// <a href="http://x.test/a">http://x.test/a</a></del> <a href="https://y.test">https://y.test</a> <del>b</del></p>',
    ],
];

foreach ($semanticCases as $name => [$source, $expected]) {
    $actual = renderMarkdown($source);

    if ($actual !== $expected) {
        throw new RuntimeException("Markdown inline output differs ($name): " . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function markdownInlineCpuMicros(): int
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

$performanceCases = [
    'unmatched-strikethrough-256KB' => [
        static fn (): string => str_repeat('~~a ', 64000) . 'x',
        '2ed729bfd47aa91359ad984f02a71713301a8dd54d0553b1dff52c257af22ea9',
        1200,
        80 * 1024 * 1024,
    ],
    'unmatched-http-schemes-256KB' => [
        static fn (): string => str_repeat('http:// ', 32000) . 'x',
        '903392b7636979b6ba1cef2803acba85322d3087064821b4141ddb2a90e3d442',
        1000,
        80 * 1024 * 1024,
    ],
];

$summary = [];
foreach ($performanceCases as $name => [$makeInput, $expectedHash, $cpuLimitMs, $peakLimit]) {
    gc_collect_cycles();
    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();
    $input = $makeInput();
    $cpuBefore = markdownInlineCpuMicros();
    $html = renderMarkdown($input);
    $cpuMs = (markdownInlineCpuMicros() - $cpuBefore) / 1000;
    $peakIncrease = memory_get_peak_usage() - $memoryBefore;

    if (hash('sha256', $html) !== $expectedHash) {
        throw new RuntimeException("Markdown inline scale output changed ($name)");
    }
    if ($cpuMs > $cpuLimitMs) {
        throw new RuntimeException(sprintf(
            'Markdown inline scale regressed (%s): %.1f ms CPU > %d ms',
            $name,
            $cpuMs,
            $cpuLimitMs
        ));
    }
    if ($peakIncrease > $peakLimit) {
        throw new RuntimeException(sprintf(
            'Markdown inline scale memory regressed (%s): %d B > %d B',
            $name,
            $peakIncrease,
            $peakLimit
        ));
    }

    $summary[] = sprintf('%s %.1fms', $name, $cpuMs);
    unset($html, $input);
}

echo 'PASS Markdown inline (', count($semanticCases), ' semantic cases, ', implode(', ', $summary), ")\n";
