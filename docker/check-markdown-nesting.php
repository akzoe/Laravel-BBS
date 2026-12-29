<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require_once __DIR__ . '/../zhongkao/includes/parsedown.php';

function markdownNestingCpuMicros(): int
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

$mixed = '';
$mixedTokens = ['> ', '- ', '1. ', '* ', '2) ', '>'];
for ($index = 0; $index < 80; ++$index) {
    $mixed .= $mixedTokens[$index % count($mixedTokens)];
}

$indentedList = static function (int $levels): string {
    $lines = [];

    for ($index = 0; $index < $levels; ++$index) {
        $lines[] = str_repeat('  ', $index) . '- x';
    }

    return implode("\n", $lines);
};

$cases = [
    'quotes-64' => [
        str_repeat('> ', 64) . 'x',
        'f33a7655e7d170c7a6486ea74c124df84c0bb81caaaf6da0ff1fd897a1970ea9',
    ],
    'bullets-64' => [
        str_repeat('- ', 64) . 'x',
        '4fa363a4fc403afe7414b9fee62516026e4c8b3715a9ba12986ef34911fc1421',
    ],
    'ordered-64' => [
        str_repeat('2) ', 64) . 'x',
        '6ad9e96420e4008cb3a7b0bc935bc02e9089c762ed99d6fce859980ad351bd18',
    ],
    'mixed-80' => [
        $mixed . '**x** [l](javascript:alert(1))',
        '7c755857137712462cbfba3f276a2b97c42b53a07a87a1a4ff956eb59f9fff45',
    ],
    'common-quote-80' => [
        str_repeat('> ', 80) . "x\n" . str_repeat('> ', 80) . 'y',
        '5cfab1b3f0f54089f2718d00a530d08b58541716e18318229ea7ef968e8104b0',
    ],
    'lazy-quote-80' => [
        str_repeat('> ', 80) . "x\nplain",
        'e3fa041a765085b62eac8d99162983741171c38790db361f4c1b00c211ceb3e6',
    ],
    'indented-list-100' => [
        $indentedList(100),
        'bed0f41a09bd4e7f532b05d5fae570ef5c6b041726cab4127801d9c75d8df18c',
    ],
    'invalid-utf8-80' => [
        str_repeat('> ', 80) . "\xffbad",
        '13c7f52ed07b536b931bc66eede67fd1c32e0a5e338b7d3213836fa310d4918e',
    ],
    'tab-leaf-80' => [
        str_repeat('> ', 80) . "\tcode",
        'c663a1da167fca4cee67fc8bacbf9fe4864727349d7940754d600f4797222e1a',
    ],
    'rule-tail-80' => [
        str_repeat('> ', 80) . '- - -',
        'faf8c5f08afb1d89acfc951f8719ac036bbe1a8ee418964b374840deb6ed90e7',
    ],
    'all-rule-80' => [
        str_repeat('- ', 80) . '- -',
        '8d951300a4f85ad615a1fb82ea82c7aabf98dbe8d2a53325b5ff239840535d06',
    ],
];

foreach ($cases as $name => [$source, $expectedHash]) {
    $actualHash = hash('sha256', renderMarkdown($source));

    if ($actualHash !== $expectedHash) {
        throw new RuntimeException("Markdown nesting output changed ($name): $actualHash");
    }
}

final class MarkdownNestingSubclass extends Parsedown
{
    public int $blockQuoteCalls = 0;
    public int $blockListCalls = 0;

    protected function blockQuote($Line)
    {
        ++$this->blockQuoteCalls;

        return parent::blockQuote($Line);
    }

    protected function blockList($Line, ?array $CurrentBlock = null)
    {
        ++$this->blockListCalls;

        return parent::blockList($Line, $CurrentBlock);
    }
}

$quoteSubclass = new MarkdownNestingSubclass();
$quoteSubclass->setSafeMode(true);
$quoteSource = str_repeat('> ', 70) . 'x';
if (
    $quoteSubclass->text($quoteSource) !== renderMarkdown($quoteSource)
    or $quoteSubclass->blockQuoteCalls !== 70
) {
    throw new RuntimeException('Markdown nesting fast path bypassed a blockQuote override');
}

$listSubclass = new MarkdownNestingSubclass();
$listSubclass->setSafeMode(true);
$listSource = str_repeat('- ', 70) . 'x';
if (
    $listSubclass->text($listSource) !== renderMarkdown($listSource)
    or $listSubclass->blockListCalls !== 70
) {
    throw new RuntimeException('Markdown nesting fast path bypassed a blockList override');
}

$performance = [
    'single-line bullets 4000' => [
        static fn (): string => str_repeat('- ', 4000) . 'x',
        'd394f6f8fd0791140e1e418365abe228747c4a63650b3bf7f3c5b3b165a06a67',
        20,
        16 * 1024 * 1024,
    ],
    'multi-line quotes 4000' => [
        static fn (): string => str_repeat('> ', 4000) . "x\n" . str_repeat('> ', 4000) . 'y',
        '2a9088bfc422106c62952e588cac46a0a43c6c7f6d1397546b36dc500fb22508',
        20,
        16 * 1024 * 1024,
    ],
    'indented list 400' => [
        static fn (): string => $indentedList(400),
        '88a231eee319811b67d1a212b4a7f04780b4d751e22743dd208e35bc74626516',
        12,
        8 * 1024 * 1024,
    ],
];

$summary = [];

foreach ($performance as $name => [$makeInput, $expectedHash, $cpuLimitMs, $peakLimit]) {
    gc_collect_cycles();
    $input = $makeInput();
    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();
    $cpuBefore = markdownNestingCpuMicros();
    $html = renderMarkdown($input);
    $cpuMs = (markdownNestingCpuMicros() - $cpuBefore) / 1000;
    $peakIncrease = memory_get_peak_usage() - $memoryBefore;

    if (hash('sha256', $html) !== $expectedHash) {
        throw new RuntimeException("Markdown nesting performance output changed ($name)");
    }

    if ($cpuMs > $cpuLimitMs) {
        throw new RuntimeException(sprintf(
            'Markdown nesting regressed (%s): %.1f ms CPU > %d ms',
            $name,
            $cpuMs,
            $cpuLimitMs
        ));
    }

    if ($peakIncrease > $peakLimit) {
        throw new RuntimeException(sprintf(
            'Markdown nesting memory regressed (%s): %d B > %d B',
            $name,
            $peakIncrease,
            $peakLimit
        ));
    }

    $summary[] = sprintf('%s %.1fms/%dKB', $name, $cpuMs, (int) round($peakIncrease / 1024));
    unset($html, $input);
}

echo 'PASS Markdown nesting (', implode(', ', $summary), ", subclass fallback)\n";
