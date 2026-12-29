<?php
/**
 * 管理后台侧边栏导航
 */

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$current_page = $_GET['page'] ?? 'dashboard';

// 导航菜单配置
$nav_items = [
    [
        'page' => 'dashboard',
        'icon' => 'fas fa-tachometer-alt',
        'label' => '仪表盘',
        'badge' => null
    ],
    [
        'divider' => true,
        'label' => '内容管理'
    ],
    [
        'page' => 'knowledge',
        'icon' => 'fas fa-book',
        'label' => '知识库管理',
        'badge' => null
    ],
    [
        'page' => 'users',
        'icon' => 'fas fa-users',
        'label' => '用户管理',
        'badge' => null
    ],
    [
        'page' => 'threads',
        'icon' => 'fas fa-comments',
        'label' => '帖子管理',
        'badge' => $pending_tasks['pending_threads']
    ],
    [
        'page' => 'replies',
        'icon' => 'fas fa-comment-dots',
        'label' => '回复管理',
        'badge' => $pending_tasks['pending_replies']
    ],
    [
        'page' => 'categories',
        'icon' => 'fas fa-folder',
        'label' => '栏目管理',
        'badge' => null
    ],
    [
        'divider' => true,
        'label' => '运营管理'
    ],
    [
        'page' => 'invites',
        'icon' => 'fas fa-ticket-alt',
        'label' => '邀请码管理',
        'badge' => null
    ],
    [
        'page' => 'payments',
        'icon' => 'fas fa-money-bill-wave',
        'label' => '支付管理',
        'badge' => null
    ],
    [
        'page' => 'content_stats',
        'icon' => 'fas fa-chart-line',
        'label' => '经营统计',
        'badge' => null
    ],
    [
        'divider' => true,
        'label' => '系统管理'
    ],
    [
        'page' => 'logs',
        'icon' => 'fas fa-file-alt',
        'label' => '日志管理',
        'badge' => null
    ],
    [
        'page' => 'site_settings',
        'icon' => 'fas fa-cog',
        'label' => '站点设置',
        'badge' => null
    ]
];
?>

<!-- 侧边栏 -->
<aside class="admin-sidebar">
    <nav class="sidebar-nav" aria-label="后台功能">
        <?php foreach ($nav_items as $item): ?>
            <?php if (isset($item['divider']) && $item['divider']): ?>
                <div class="nav-divider"><?php echo safeOutput($item['label']); ?></div>
            <?php else: ?>
                <?php 
                $active = ($current_page === $item['page']) ? 'active' : '';
                ?>
                <a href="?page=<?php echo $item['page']; ?>" class="nav-item <?php echo $active; ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                    <i class="<?php echo $item['icon']; ?>"></i>
                    <span><?php echo $item['label']; ?></span>
                    <?php if ($item['badge'] > 0): ?>
                        <span class="nav-badge"><?php echo $item['badge']; ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
</aside>


