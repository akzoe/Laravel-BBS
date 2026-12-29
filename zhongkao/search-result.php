<?php
define('MVP_INIT', true);
require_once 'config.php';
require_once 'includes/functions.php';

require_once __DIR__ . '/includes/search-controller.php';
$searchPageUrl = getSubdirPath('/search.html?q=' . rawurlencode($query) . '&page=');

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>搜索结果 - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>
    
    <?php require __DIR__ . '/includes/forum-list-styles.php'; ?>
</head>
<body class="forum-results">
    <?php
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        ['name' => '搜索结果']
    ];
    require_once 'includes/forum-header.php';
    ?>

    <main class="container forum-view">
        <section class="board-panel" aria-labelledby="search-title">
            <div class="board-summary">
                <div>
                    <h1 id="search-title">搜索结果</h1>
                    <?php if ($query !== '' && empty($error_message)): ?>
                        <p>标题包含「<?= safeOutput($query) ?>」</p>
                    <?php else: ?>
                        <p>在上方输入标题中的关键词，搜索本站公开帖子。</p>
                    <?php endif; ?>
                </div>
                <?php if ($query !== '' && empty($error_message)): ?>
                    <span>找到 <?= $total_results ?> 个结果<?= $total_pages > 1 ? ' · 第 ' . $page . ' / ' . $total_pages . ' 页' : '' ?></span>
                <?php endif; ?>
            </div>
        </section>
            
            <?php if (!empty($error_message)): ?>
                <!-- Error Message -->
                <div class="alert alert-danger alert-dismissible" role="alert">
                    <?php echo safeOutput($error_message); ?>
                    <?php if ($searchFailed): ?>
                        <a class="alert-link" href="<?= safeOutput($searchPageUrl . $page) ?>">重新搜索“<?= safeOutput($query) ?>”</a>
                    <?php endif; ?>
                    <button type="button" class="forum-close" onclick="this.closest('.alert').remove()" aria-label="关闭提示">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
            <?php endif; ?>
            
            <?php if ($query !== '' && empty($error_message)): ?>
                <?php if (empty($search_results)): ?>
                    <div class="board-panel"><p class="board-empty">没有找到相关帖子。试试缩短关键词，或回到版块浏览。</p></div>
                <?php else: ?>
                    <div class="board-panel">
                        <?php
                        $topics = $search_results;
                        $listType = 'search';
                        require __DIR__ . '/includes/forumdisplay-list.php';
                        ?>
                    </div>
                    <?php
                    $currentPage = $page;
                    $pageCount = $total_pages;
                    $pageLink = static fn (int $number): string => $searchPageUrl . $number;
                    require __DIR__ . '/includes/forum-pages.php';
                    ?>
                <?php endif; ?>
            <?php endif; ?>
    </main>
    
    <?php require_once 'includes/forum-footer.php'; ?>
</body>
</html>
