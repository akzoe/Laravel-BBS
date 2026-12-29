<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

function designCheck(bool $valid, string $message): void
{
    if (!$valid) {
        fwrite(STDERR, "FAIL design: $message\n");
        exit(1);
    }
}

$site = dirname(__DIR__) . '/zhongkao';
$css = static function (string $path) use ($site): string {
    return preg_replace('~/\*.*?\*/~s', '', file_get_contents("$site/$path"));
};
$theme = $css('assets/css/forum-theme.css');
designCheck(preg_match('/:root\s*\{([^{}]+)\}/', $theme, $root) === 1, 'forum-theme.css 缺少 :root');
preg_match_all('/(--forum-[\w-]+)\s*:\s*([^;]+)(?:;|$)/', $root[1], $tokens);
$values = array_combine($tokens[1], array_map('trim', $tokens[2]));
foreach ([
    'ink' => '#444444', 'muted' => '#666666', 'panel' => '#ffffff',
    'border' => '#c2d5e3', 'heading' => '#e5edf2', 'soft' => '#e8f0f7',
    'menu' => '#2b7acd',
] as $name => $expected) {
    $color = strtolower($values["--forum-$name"] ?? '');
    $color = preg_replace('/^#(.)(.)(.)$/', '#$1$1$2$2$3$3', $color);
    designCheck($color === $expected, "--forum-$name 应为 $expected");
}

$font = static fn(string $value): string => strtolower(preg_replace('/[\s"\']/', '', $value));
designCheck($font("Tahoma, Helvetica, 'Microsoft Yahei', sans-serif") === $font($values['--forum-font'] ?? ''),
    '--forum-font 字体顺序不一致');

foreach (['assets/css/forum.css', 'assets/css/trust.css', 'assets/css/forum-views.css',
          'assets/css/member-views.css', 'user/common/styles.css'] as $path) {
    $source = $css($path);
    if (in_array($path, ['assets/css/forum.css', 'assets/css/trust.css'], true)) {
        designCheck(preg_match('~^\s*@import\s+(?:url\(\s*)?["\']?(?:\./)?forum-theme\.css["\']?\s*\)?\s*;~', $source) === 1,
            "$path 未导入 forum-theme.css");
    }
    preg_match_all('/var\(\s*(--forum-[\w-]+)/', $source, $refs);
    $missing = array_diff(array_unique($refs[1]), array_keys($values));
    designCheck(!$missing, "$path 引用了未定义的主题变量 " . implode(', ', $missing));
}

$forum = $css('assets/css/forum.css');
foreach ([
    '当前导航' => '/\.forum-nav\s+a\[aria-current\]\s*\{[^}]*\b(?:box-shadow|text-decoration)\s*:/',
    '键盘焦点' => '/\.forum-nav\s+a:focus-visible\s*\{[^}]*outline\s*:\s*[1-9]/',
    '长弹窗滚动' => '/\.dialog-body\s*\{[^}]*overflow(?:-y)?\s*:\s*(?:auto|scroll)/',
    '触屏操作高度' => '/@media[^{]+pointer:\s*coarse[^{}]*\{(?:[^{}]*\{[^{}]*\})*?\s*\.forum-button[^{]*\{[^}]*\/42px\b/',
] as $label => $pattern) {
    designCheck(preg_match($pattern, $forum) === 1, $label);
}
designCheck(preg_match('/@media\s*\(max-width:[^)]+\)\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s*;/',
    $css('assets/css/member-views.css')) === 1, '窄屏会员表单单列');

$controls = $dialogs = 0;
foreach (['login.php', 'register.php', 'post.php', 'thread.php', 'support.php',
          'includes/forum-header.php', 'includes/viewthread-fastpost.php', 'user/profile.php'] as $path) {
    $html = '';
    foreach (token_get_all(file_get_contents("$site/$path")) as $token) {
        if (!is_array($token)) continue;
        if ($token[0] === T_INLINE_HTML) $html .= $token[1];
        if ($token[0] === T_STRING && $token[1] === 'getCSRFTokenField') {
            $html .= '<input type="hidden" name="csrf_token">';
        }
    }
    $doc = new DOMDocument();
    $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $xpath = new DOMXPath($doc);
    if (in_array($path, ['login.php', 'register.php', 'post.php'], true)) {
        $forms = $xpath->query('//form[translate(@method,"POST","post")="post"]');
        designCheck($forms->length > 0, "$path 缺少提交表单");
        foreach ($forms as $form) {
            designCheck($xpath->query('.//input[@name="csrf_token"]', $form)->length === 1, "$path 表单令牌归属错误");
            designCheck($xpath->query('.//button[@type="submit"]', $form)->length === 1, "$path 提交按钮归属错误");
        }
    }
    if ($path === 'register.php') {
        designCheck($xpath->query('//button[@id="openPurchaseModal" and @type="button" and @aria-haspopup="dialog"]')->length === 1
            && $xpath->query('//dialog[@id="purchaseModal" and not(ancestor::form)]')->length === 1,
            '购买按钮不能提交注册表单，购买对话框须独立');
    }
    $fields = $xpath->query('//input[not(@type="hidden")] | //select | //textarea | //dialog');
    designCheck($fields->length > 0, "$path 没有可检查的控件");
    foreach ($fields as $field) {
        $id = $field->getAttribute('id');
        $label = $field->getAttribute('aria-labelledby');
        $named = trim($field->getAttribute('aria-label')) !== ''
            || ($label !== '' && trim($doc->getElementById($label)?->textContent ?? '') !== '');
        if ($field->tagName === 'dialog') {
            ++$dialogs;
            designCheck($named, "$path 弹窗 #$id 缺少可访问名称");
        } else {
            ++$controls;
            $linked = $xpath->evaluate('boolean(ancestor::label or @id = //label/@for)', $field);
            designCheck($named || $linked, "$path 控件 #$id 缺少标签");
        }
    }
    foreach ($xpath->query('//button[@form or (@type="submit" and not(ancestor::form))]') as $button) {
        $form = $button->getAttribute('form');
        designCheck($doc->getElementById($form)?->tagName === 'form', "$path 按钮未关联到表单 #$form");
    }
}
echo "PASS design: 共享色板、主题变量、$controls 个控件和 $dialogs 个弹窗的静态标记\n";
