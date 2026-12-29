<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$pdo = adminPageDatabase();
$stmt = $pdo->query("SELECT c.id, c.slug, c.name, c.description, c.sort_order, c.is_active,
        (SELECT COUNT(*) FROM threads WHERE category_id = c.id) AS thread_count
    FROM categories c
    ORDER BY c.sort_order, c.id");
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
