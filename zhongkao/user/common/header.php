<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo safeOutput($page_titles[$page] ?? '个人中心'); ?> - <?php echo safeOutput(getSiteConfig('site_name')); ?></title>

    <?php if ($page === 'settings'): ?>
        <link href="<?= safeOutput(SUBDIR) ?>/assets/font-awesome/6.0.0/css/all.min.css" type="text/css" rel="stylesheet" />
    <?php endif; ?>

    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/green.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/forum.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/assets/css/member-views.css">
    <link rel="stylesheet" href="<?= safeOutput(SUBDIR) ?>/user/common/styles.css?v=2">
</head>
<body>
    <?php
    $creatorPage = in_array($page, ['threads', 'replies'], true);
    $breadcrumbs = [
        ['name' => '首页', 'url' => '/'],
        $creatorPage ? ['name' => '创作中心', 'href' => memberUrl('threads')] : ['name' => '个人中心', 'href' => memberUrl()],
        ['name' => $page_titles[$page]]
    ];
    require __DIR__ . '/../../includes/forum-header.php';
    ?>
    <div id="ct" class="ct2_a container user-layout">
