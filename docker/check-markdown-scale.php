<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require_once __DIR__ . '/../zhongkao/includes/parsedown.php';

function markdownScaleCpuMicros(): int
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

$guide = '**步骤：** 先列式 `x + y = z`，再计算 *结果*，参考 [资料](https://example.test/doc/1)；核对 **结论**与 & 片段。 ';
$cases = [
    'rich-guide-1.6MB' => [
        static fn (): string => str_repeat($guide, 12000),
        '12034a4bc58aaca21184edb381340d30ff9f705e89b9772869b9c7b226ed5fd6',
        2500,
        110 * 1024 * 1024,
    ],
    'link-heavy-1MB' => [
        static fn (): string => str_repeat('[a](https://x.test) ', 51200),
        '9f3ae45e88a4be0ddb52be5dbb1802b183da027ddb603299f82932dfb92969f1',
        1500,
        null,
    ],
    'fenced-code-2.6MB' => [
        static fn (): string => "```\n"
            . str_repeat(str_repeat('x', 40) . "\n", 64000)
            . '```',
        '55a5ca004320652e7cd483f0f779405ec0cf90d02dfb3788bf7b1f3a576cf89d',
        800,
        null,
    ],
    'quote-lines-32k' => [
        static fn (): string => str_repeat("> line\n", 32000),
        '960f3711ed11ba5394ce950f1ec8bf1e3d7c813264b554f705ab2a16268c0e84',
        600,
        null,
    ],
    'hard-breaks-512KB' => [
        static fn (): string => str_repeat("a  \n", 128000),
        '36e2a8a62376f6206b81e0820359be06f6473fdab550ad01e1d3842ebd1a91df',
        1300,
        null,
    ],
    'list-items-40k' => [
        static fn (): string => str_repeat("- item\n", 40000),
        'd13efe59df4579ffdde0ddb2d1e78318f2175da6e447d5b6756dcd5dc6ef8c86',
        1600,
        null,
    ],
];

$summary = [];
foreach ($cases as $name => [$makeInput, $expectedHash, $cpuLimitMs, $peakLimit]) {
    gc_collect_cycles();
    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();
    $input = $makeInput();
    $cpuBefore = markdownScaleCpuMicros();
    $html = renderMarkdown($input);
    $cpuMs = (markdownScaleCpuMicros() - $cpuBefore) / 1000;
    $peakIncrease = memory_get_peak_usage() - $memoryBefore;

    if (hash('sha256', $html) !== $expectedHash) {
        throw new RuntimeException("Markdown scale output changed ($name)");
    }
    if ($cpuMs > $cpuLimitMs) {
        throw new RuntimeException(sprintf(
            'Markdown scale regressed (%s): %.1f ms CPU > %d ms',
            $name,
            $cpuMs,
            $cpuLimitMs
        ));
    }
    if ($peakLimit !== null and $peakIncrease > $peakLimit) {
        throw new RuntimeException(sprintf(
            'Markdown scale memory regressed (%s): %d B > %d B',
            $name,
            $peakIncrease,
            $peakLimit
        ));
    }

    $summary[] = sprintf('%s %.1fms', $name, $cpuMs);
    unset($html, $input);
}

final class MarkdownScaleSubclass extends Parsedown
{
    public int $lineElementsCalls = 0;

    protected function lineElements($text, $nonNestables = array())
    {
        ++$this->lineElementsCalls;

        return parent::lineElements($text, $nonNestables);
    }
}

$subclass = new MarkdownScaleSubclass();
$subclass->setSafeMode(true);
$actual = $subclass->text("**bold** and [link](https://example.test)\n\n> quote *line*\n> next line");
$expected = "<p><strong>bold</strong> and <a href=\"https://example.test\">link</a></p>\n"
    . "<blockquote>\n<p>quote <em>line</em>\nnext line</p>\n</blockquote>";
if ($actual !== $expected or $subclass->lineElementsCalls !== 5) {
    throw new RuntimeException('Markdown inline fast path bypassed a subclass override');
}

echo 'PASS Markdown scale (', implode(', ', $summary), ", subclass fallback)\n";
