<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

// 获取版块ID和页码
$category_id = intval($_GET['id'] ?? 0);
$page = max(1, intval($_GET['page'] ?? 1));

$all_categories = getAllActiveCategories(withSlug: true, withMetadata: false);
if ($all_categories === null) {
    showError('暂时无法读取栏目，请稍后重试。', 503);
}
$category_info = array_column($all_categories, null, 'id')[$category_id] ?? null;
if (!$category_info) {
    header('Location: ' . getSubdirPath('/'));
    exit;
}
$category_metadata = getCategoryMetadata($category_id);
if ($category_metadata === null) {
    showError('暂时无法读取栏目，请稍后重试。', 503);
}
$category_info += $category_metadata;
redirectLegacyForumUrl('/category.php', forumUrl($category_id, $page), ['id', 'page']);

$total_threads = (int)$category_info['thread_count'];
$total_pages = (int)ceil($total_threads / POSTS_PER_PAGE);
$display_total_pages = isAdmin() ? $total_pages : min($total_pages, max(1, (int)env('MAX_PAGES_FOR_USERS', 76)));
$page = max(1, min($page, $display_total_pages));
$practice = [];
if ($page === 1 && $total_threads) {
    try {
        $practice = boardPractice(getDatabase(), trim(SUBDIR, '/'), $category_info);
    } catch (PDOException $e) {
        error_log('读取版块练习失败: ' . $e->getMessage());
    }
}
$threads = getThreadListByCategory($category_id, $page, POSTS_PER_PAGE);
if ($threads === null) {
    showError('暂时无法读取帖子，请稍后重试。', 503);
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?php echo safeOutput($category_info['seo_title'] ?: $category_info['name']); ?> - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    <link rel="canonical" href="<?= safeOutput(forumCanonicalUrl(forumUrl($category_id, $page))) ?>">
    <meta name="description" content="<?php echo safeOutput($category_info['seo_description'] ?: $category_info['description'] ?: $category_info['name'] . '版块的公开帖子与讨论。登录后可按标题搜索、发帖和回复。'); ?>">
    
    <?php require __DIR__ . '/includes/forum-list-styles.php'; ?>
</head>
<body class="forum-category">
    <?php
    $forumComposeUrl = SUBDIR . '/post.html?category_id=' . $category_id;
    $parent = boardParent(trim(SUBDIR, '/'), $category_info['slug']);
    $breadcrumbs = [['name' => '首页', 'url' => '/']];
    if ($parent) $breadcrumbs[] = $parent;
    $breadcrumbs[] = ['name' => $category_info['name']];
    require_once 'includes/forum-header.php';
    ?>

    <main class="container forum-view">
        <section class="board-panel" aria-label="版块信息">
            <div class="board-summary">
                <div>
                    <h1><?= safeOutput($category_info['name']) ?></h1>
                    <?php if ($category_info['description']): ?>
                        <p><?= safeOutput($category_info['description']) ?></p>
                    <?php endif; ?>
                </div>
                <span>主题：<?= $total_threads ?></span>
            </div>
            <?php if ($practice): ?>
                <nav class="board-practice" aria-label="版块练习">
                    <?php foreach ($practice as $label => $item): ?>
                        <a href="<?= safeOutput(threadUrl($item['id'])) ?>">
                            <strong><?= safeOutput($label) ?></strong>
                            <?= safeOutput(explode('｜', $item['title'], 2)[1] ?? $item['title']) ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <nav class="board-links" aria-label="<?= safeOutput($parent['name'] ?? '全部分类') ?>">
                <?php if ($parent): ?><a href="<?= safeOutput(SUBDIR . '/#categories') ?>">全部版块</a><?php endif; ?>
                <?php foreach ($all_categories as $category): ?>
                    <?php if ($parent && boardParent(trim(SUBDIR, '/'), $category['slug']) !== $parent) continue; ?>
                    <a href="<?= safeOutput(forumUrl($category['id'])) ?>" <?= $category['id'] == $category_id ? 'aria-current="page"' : '' ?>>
                        <?= safeOutput($category['name']) ?> <small>(<?= (int)$category['thread_count'] ?>)</small>
                    </a>
                <?php endforeach; ?>
            </nav>
        </section>
        <section class="board-panel" aria-labelledby="board-title">
            <div class="board-bar">
                <h2 id="board-title">帖子列表</h2>
                <a href="<?= safeOutput($forumComposeUrl) ?>">发新帖</a>
            </div>
            <?php if (empty($threads)): ?>
                <p class="board-empty">这个版块暂无公开帖子。可以先浏览其他版块，或点击“发新帖”参与讨论。</p>
            <?php else: ?>
                <?php
                $topics = $threads;
                $listType = 'category';
                require __DIR__ . '/includes/forumdisplay-list.php';
                ?>
            <?php endif; ?>
        </section>
        <?php
        $currentPage = $page;
        $pageCount = $display_total_pages;
        $pageLink = static fn (int $number): string => forumUrl($category_id, $number);
        require __DIR__ . '/includes/forum-pages.php';
        ?>
    </main>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
