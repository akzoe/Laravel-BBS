<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit;
}

$forumBase = safeOutput(SUBDIR);
$forumName = safeOutput(getSiteConfig('site_name'));
$forumViewer = $current_user ?? getCurrentUser();
$forumRoute = substr($_SERVER['SCRIPT_NAME'] ?? '', strlen(SUBDIR));
$forumReturn = match ($forumRoute) {
    '/login.php' => $redirect_url ?? SUBDIR . '/',
    '/register.php' => $callback_url ?? SUBDIR . '/',
    '/payment_return.php', '/local-checkout.php', '/redirect.php' => SUBDIR . '/',
    default => $_SERVER['REQUEST_URI'] ?? SUBDIR . '/',
};
$forumCallback = rawurlencode($forumReturn);
$forumLinks = [
    SUBDIR . '/' => '论坛首页',
    SUBDIR . '/#categories' => '版块导航',
    memberUrl() => '个人中心',
    memberUrl('threads') => '创作中心',
    SUBDIR . '/support.html' => '帮助与售后',
];
$forumSection = match ($forumRoute) {
    '/', '/index.php' => SUBDIR . '/',
    '/category.php', '/thread.php' => SUBDIR . '/#categories',
    '/user.php', '/user/index.php' => in_array($page, ['threads', 'replies'], true) ? memberUrl('threads') : memberUrl(),
    '/support.php' => SUBDIR . '/support.html',
    '/post.php' => memberUrl('threads'),
    default => null,
};
?>
<header id="forum-top" class="forum-shell">
    <div id="toptb">
        <div class="wp">
            <nav class="forum-shortcuts" aria-label="站点信息">
                <a href="<?= $forumBase ?>/legal/about.html">关于本站</a>
                <a href="<?= $forumBase ?>/legal/contact.html">联系我们</a>
                <a href="<?= $forumBase ?>/legal/creator_rules.html">发帖规则</a>
            </nav>
        </div>
    </div>
    <div id="hd" class="wp">
        <div class="hdc">
            <a class="forum-brand" href="<?= $forumBase ?>/">
                <span class="forum-mark" aria-hidden="true"></span>
                <span><?= $forumName ?></span>
            </a>
            <?php require __DIR__ . '/forum-userstatus.php'; ?>
        </div>
        <nav id="nv" class="forum-nav" aria-label="论坛主导航">
            <ul>
                <?php foreach ($forumLinks as $forumPath => $forumLabel): ?>
                    <li><a href="<?= safeOutput($forumPath) ?>"<?= $forumPath === $forumSection ? ' aria-current="page"' : '' ?>><?= $forumLabel ?></a></li>
                <?php endforeach; ?>
            </ul>
            <a class="forum-compose" href="<?= safeOutput($forumComposeUrl ?? SUBDIR . '/post.html') ?>">发新帖</a>
        </nav>
        <div id="scbar">
            <form role="search" id="scbar_form" class="forum-search" action="<?= $forumBase ?>/search.html" method="get">
                <input id="scbar_txt" type="search" name="q" placeholder="<?= $forumViewer ? '搜索帖子标题' : '登录后可按标题搜索' ?>"
                       aria-label="搜索帖子标题" required maxlength="100"
                       value="<?= is_string($_GET['q'] ?? null) ? safeOutput($_GET['q']) : '' ?>">
                <button id="scbar_btn" type="submit">搜索</button>
            </form>
            <nav class="forum-shortcuts" aria-label="主题快捷入口">
                <a href="<?= safeOutput(forumHomeUrl('latest')) ?>">最新主题</a>
                <a href="<?= safeOutput(forumHomeUrl('hot')) ?>">近期热门</a>
            </nav>
        </div>
    </div>
    <?php if (!empty($breadcrumbs)): ?>
        <nav id="pt" class="wp" aria-label="当前位置">
            <ol class="forum-trail">
                <?php foreach ($breadcrumbs as $forumCrumb): ?>
                    <?php if (isset($forumCrumb['href']) || isset($forumCrumb['url'])): ?>
                        <li><a href="<?= safeOutput($forumCrumb['href'] ?? SUBDIR . $forumCrumb['url']) ?>"><?= safeOutput($forumCrumb['name']) ?></a></li>
                    <?php else: ?>
                        <li aria-current="page"><?= safeOutput($forumCrumb['name']) ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>
</header>
