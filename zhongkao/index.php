<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/home-controller.php';

$current_user = getCurrentUser();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?= safeOutput((loadSiteSettingsCache()['site_title'] ?? '') ?: getSiteConfig('site_name')) ?> - 首页</title>
    <?php if (getSiteConfig('site_keywords')): ?>
        <meta name="keywords" content="<?= safeOutput(getSiteConfig('site_keywords')) ?>">
    <?php endif; ?>
    <link rel="canonical" href="<?= safeOutput(forumCanonicalUrl(forumHomeUrl($tab, $page))) ?>">
    <meta name="description" content="<?php echo safeOutput(getSiteConfig('site_description')); ?>">
    
    <?php require __DIR__ . '/includes/forum-list-styles.php'; ?>
</head>
<body class="forum-home">
    <?php require_once 'includes/forum-header.php'; ?>

    <main class="container forum-view">
        <?php if ($page === 1 && !$homeLoadFailed): ?>
        <section class="home-intro" aria-labelledby="intro-title">
            <div>
                <p class="intro-label"><?= $exercise ? safeOutput($exercise['label']) . ' · 推荐练习' : '浏览与讨论' ?></p>
                <h1 id="intro-title"><?= safeOutput($exercise['headline'] ?? '按版块找话题，查看最新回复') ?></h1>
                <p>公开帖子可免费阅读，无需登录。登录后可按标题搜索、发帖和回复。</p>
            </div>
            <div class="intro-links">
                <?php if ($exercise): ?>
                    <a href="<?= safeOutput(threadUrl($exercise['id'])) ?>">开始练习</a>
                <?php endif; ?>
                <?php if ($indexId): ?>
                    <a href="<?= safeOutput(threadUrl($indexId)) ?>">查看练习目录</a>
                <?php elseif ($all_categories): ?>
                    <a href="#categories">浏览版块</a>
                <?php endif; ?>
                <?php if (!$exercise): ?>
                    <a href="<?= safeOutput(getSubdirPath('/legal/about.html')) ?>">关于本站</a>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
        <?php require __DIR__ . '/includes/forum-directory.php'; ?>
        <section class="board-panel" aria-label="主题列表">
            <div class="board-bar board-filters">
                <ul class="nav nav-tabs home-tabs">
                    <?php foreach (['replies' => '最新回复', 'latest' => '最新主题', 'hot' => '近期热门'] as $key => $label): ?>
                        <li class="nav-item">
                            <a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="<?= safeOutput(forumHomeUrl($key)) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!$homeLoadFailed): ?>
                    <span><?= $tab === 'hot' ? '近 14 天 · ' : '' ?><?= $total_threads ?> 个主题</span>
                <?php endif; ?>
            </div>
            <?php if ($homeLoadFailed): ?>
                <p class="alert alert-warning" role="alert">暂时无法加载帖子。<a href="<?= safeOutput(forumHomeUrl($tab, $page)) ?>">重试</a></p>
            <?php elseif (empty($latest_threads)): ?>
                <p class="board-empty"><?= $tab === 'hot' ? '近 14 天暂无新帖。' : '暂无公开帖子。' ?></p>
            <?php else: ?>
                <?php
                $topics = $latest_threads;
                $listType = 'home';
                require __DIR__ . '/includes/forumdisplay-list.php';
                ?>
            <?php endif; ?>
        </section>
        <?php
        $currentPage = $page;
        $pageCount = $homeLoadFailed ? 0 : $total_pages;
        $pageLink = static fn (int $number): string => forumHomeUrl($tab, $number);
        require __DIR__ . '/includes/forum-pages.php';
        ?>
    </main>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
