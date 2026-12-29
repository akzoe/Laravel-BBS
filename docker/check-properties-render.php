<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const MVP_INIT = true;
require __DIR__ . '/../zhongkao/includes/output_helpers.php';
require_once __DIR__ . '/../zhongkao/includes/parsedown.php';

function renderProperty(bool $ok, string $name, string $input): void
{
    if (!$ok) throw new RuntimeException($name . ' ' . json_encode($input, JSON_UNESCAPED_UNICODE));
}

function checkEditor(string $template, string $text): string
{
    $can_edit = $is_admin = $reply_error = true;
    $thread = ['title' => $text, 'content' => "**$text**\n正文", 'hidden_content' => "答案\n$text"];
    $replies = [['id' => 5, 'content' => "回复$text"]];
    $editDraft = ['content' => "未保存$text"];
    ob_start();
    require $template;
    [$button, $output] = explode('</button>', ob_get_clean(), 2);
    foreach ($thread + ['draft' => $editDraft, 'replies' => $replies] as $key => $value) {
        $target = isset($thread[$key]) ? "document.getElementById('edit_thread_$key').value" : "const $key";
        $pattern = '~' . preg_quote($target, '~') . '\s*=\s*(.*);\h*$~m';
        renderProperty(preg_match($pattern, $output, $match) === 1
            && !strpbrk($match[1], '<>') && json_decode($match[1], true) === $value, "编辑器 $key", $text);
    }
    return $button . '</button>';
}

$page = file_get_contents(__DIR__ . '/../zhongkao/thread.php');
preg_match_all('~<script>(.*?)</script>~s', $page, $scripts);
$blocks = array_filter($scripts[1], fn($script) => str_contains($script, 'function editThread('));
if (count($blocks) !== 1) throw new RuntimeException('找不到独立的帖子编辑脚本');
$admin = file_get_contents(__DIR__ . '/../zhongkao/admin/pages/threads.php');
if (!preg_match('/^\h*(data-thread-title=.*)$/m', $admin, $attribute)) {
    throw new RuntimeException('缺少后台编辑标题');
}
$tmp = __DIR__ . '/../tmp';
if (!is_dir($tmp)) mkdir($tmp);
$template = tempnam($tmp, 'editor-');
try {
    file_put_contents($template, '<button ' . $attribute[1] . '></button>' . reset($blocks));
    $pieces = ['0', '茶', '🙂', "e\u{0301}", '"', "'", '&', '<i>例</i>', '\\', "\n", '&lt;', '〔〕'];
    foreach ($pieces as $left) {
        foreach ($pieces as $right) {
            $text = $left . '题' . $right;
            $markup = checkEditor($template, $text);
            $doc = new DOMDocument();
            $doc->loadHTML('<meta charset="utf-8">' . $markup
                . renderMarkdown("**示例** \x60$text\x60 <i>说明</i>"));
            $button = $doc->getElementsByTagName('button')->item(0);
            renderProperty($button->attributes->length === 1 && $button->getAttribute('data-thread-title') === $text,
                '后台编辑标题', $text);
            $p = $doc->getElementsByTagName('p')->item(0);
            renderProperty($p?->textContent === '示例 ' . str_replace("\n", ' ', $text) . ' <i>说明</i>'
                && $p->getElementsByTagName('strong')->length === 1
                && $p->getElementsByTagName('code')->length === 1
                && $p->getElementsByTagName('i')->length === 0, 'Markdown 预览', $text);
        }
    }
} finally {
    unlink($template);
}

foreach (["\n", "\r\n", "\r"] as $nl) {
    foreach (range(1, 6) as $depth) {
        $header = str_repeat('#', $depth) . " 标题$nl$nl";
        $target = 'thread.php?external_id=pack:example)';
        foreach (range(0, strlen($target)) as $cut) {
            $md = $header . '1. **练习** [茶杯](' . substr($target, 0, $cut) . "$nl{$nl}答案";
            renderProperty(forumTopicPreview($md) === '练习 茶杯', '摘要链接截断', $md);
        }
    }
}
echo "PASS Markdown, editor and preview properties\n";

// A 30 KB dialogue used to allocate over 2 MB of inline elements for literal punctuation.
$turn = 'A: Hi! My name is Emily. B: Welcome to our school! ';
$dialogue = str_repeat($turn, 588);
memory_reset_peak_usage();
$start = memory_get_usage();
$html = renderMarkdown($dialogue);
$peak = memory_get_peak_usage() - $start;
renderProperty($html === '<p>' . trim($dialogue) . '</p>', '对话正文', $turn);
echo "Markdown dialogue peak increase $peak bytes\n";

foreach ([
    '标点、换行与转义' => ["8:00!  \nB: *Hi!* & <i>hi!</i> \\! \\:",
        "<p>8:00!<br />\nB: <em>Hi!</em> &amp; &lt;i&gt;hi!&lt;/i&gt; ! \\:</p>"],
    '裸链接上下文' => ['http!HTTP://example.org', '<p>http!HTTP://example.org</p>'],
    '裸链接' => ['A: https://example.org/test!', '<p>A: <a href="https://example.org/test">https://example.org/test</a>!</p>'],
    '引用图片与链接' => ["[!x:y](bad:link) ![a:b!][r]\n\n[r]: a:b",
        '<p><a href="bad%3Alink">!x:y</a> <img src="a%3Ab" alt="a:b!" /></p>'],
    '未闭合的多字节引用' => ["[中:foo!bar[a]\n\n[a]: target",
        '<p><a href="target">a</a>foo!bar<a href="target">a</a></p>'],
    '无效 UTF-8' => ["x:\xff!z", '<p>x:z</p>'],
] as $case => [$source, $expected]) {
    renderProperty(renderMarkdown($source) === $expected, $case, $source);
}

$custom = new class extends Parsedown {
    protected function inlineUrl($Excerpt) {
        return ['extent' => 1, 'element' => ['text' => '(colon)']];
    }
};
renderProperty($custom->line('A: Hi!') === 'A(colon) Hi!', '自定义行内标记', 'A: Hi!');
echo "PASS Markdown punctuation, URL context, references, escaping and custom markers\n";
renderProperty($peak < 600_000, '对话渲染峰值过高', "$peak bytes");
echo "PASS Markdown dialogue memory bound\n";
