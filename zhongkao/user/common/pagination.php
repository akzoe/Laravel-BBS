<?php
defined('MVP_INIT') || exit;
$currentPage = $data['current'];
$pageCount = $data['pages'];
$paginationLabel = $page_titles[$page] . '翻页';
$pageLink = static fn (int $number): string => memberUrl($page, $number);
require __DIR__ . '/../../includes/forum-pages.php';
