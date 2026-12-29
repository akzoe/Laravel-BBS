<?php
defined('MVP_INIT') || exit;
if ($pageCount < 2) {
    return;
}
$first = max(1, $currentPage - 2);
$last = min($pageCount, $currentPage + 2);
?>
<nav class="pg" aria-label="<?= safeOutput($paginationLabel ?? '翻页') ?>">
    <?php if ($currentPage > 1): ?>
        <a rel="prev" href="<?= safeOutput($pageLink($currentPage - 1)) ?>">上一页</a>
    <?php endif; ?>
    <?php if ($first > 1): ?>
        <a href="<?= safeOutput($pageLink(1)) ?>">1</a>
        <?php if ($first > 2): ?><span>…</span><?php endif; ?>
    <?php endif; ?>
    <?php for ($number = $first; $number <= $last; $number++): ?>
        <?php if ($number === $currentPage): ?>
            <strong aria-current="page"><?= $number ?></strong>
        <?php else: ?>
            <a href="<?= safeOutput($pageLink($number)) ?>"><?= $number ?></a>
        <?php endif; ?>
    <?php endfor; ?>
    <?php if ($last < $pageCount): ?>
        <?php if ($last + 1 < $pageCount): ?><span>…</span><?php endif; ?>
        <a href="<?= safeOutput($pageLink($pageCount)) ?>"><?= $pageCount ?></a>
    <?php endif; ?>
    <?php if ($currentPage < $pageCount): ?>
        <a rel="next" href="<?= safeOutput($pageLink($currentPage + 1)) ?>">下一页</a>
    <?php endif; ?>
</nav>
