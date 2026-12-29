<?php defined('MVP_INIT') || exit; ?>
<details id="categories" class="fl bm board-panel" open>
    <summary class="bm_h board-bar">
        <strong>版块导航</strong>
        <?php if ($all_categories !== null): ?>
            <span><?= count($all_categories) ?> 个版块</span>
        <?php endif; ?>
    </summary>
    <?php if ($all_categories === null): ?>
        <p class="board-empty" role="alert">版块列表加载失败，请刷新页面重试。</p>
    <?php elseif (!$all_categories): ?>
        <p class="board-empty">暂无公开版块</p>
    <?php else: ?>
        <?php $groups = boardGroups(trim(SUBDIR, '/'), $all_categories); ?>
        <?php if (count($groups) > 1): ?>
            <nav class="board-links" aria-label="版块分组">
                <?php foreach ($groups as $key => $group): ?>
                    <a href="#board-<?= safeOutput($key) ?>"><?= safeOutput($group['name']) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php foreach ($groups as $key => $group): ?>
            <div class="bm_c<?= $group['name'] !== '' ? ' board-group' : '' ?>">
                <?php if ($group['name'] !== ''): ?>
                    <h2 id="board-<?= safeOutput($key) ?>" tabindex="-1"><?= safeOutput($group['name']) ?></h2>
                <?php endif; ?>
                <div class="board-directory">
                    <?php foreach ($group['children'] as $category): ?>
                        <a href="<?= safeOutput(forumUrl($category['id'])) ?>">
                            <span class="board-icon" aria-hidden="true"></span>
                            <span>
                                <strong><?= safeOutput($category['name']) ?></strong>
                                <?php $question = BOARD_QUESTIONS[trim(SUBDIR, '/')][$category['slug']] ?? null; ?>
                                <?php if ($question && $category['thread_count']): ?>
                                    <small><?= safeOutput($question) ?></small>
                                <?php endif; ?>
                                <small><?= (int)$category['thread_count'] ?> 个主题</small>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</details>
