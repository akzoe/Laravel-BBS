<?php
require_once __DIR__ . '/../includes/action-bootstrap.php';
$action = $_POST['action'] ?? ''; $pdo = getDatabase(); if (!$pdo) jsonResponse(false, '数据库连接失败');
switch ($action) {
    case 'create_category': $name = trim($_POST['name'] ?? ''); $slug = trim($_POST['slug'] ?? ''); if (empty($name) || empty($slug)) { header('Location: ?page=categories&error=' . urlencode('名称和Slug不能为空')); exit; }
        try { $stmt = $pdo->prepare("SELECT COUNT(*) FROM categories WHERE slug = ?"); $stmt->execute([$slug]); if ($stmt->fetchColumn() > 0) { header('Location: ?page=categories&error=' . urlencode('Slug已存在')); exit; }
            $stmt = $pdo->prepare("INSERT INTO categories (name, slug, description, sort_order, is_active) VALUES (?, ?, ?, ?, 1)"); $stmt->execute([$name, $slug, $_POST['description'] ?? '', $_POST['sort_order'] ?? 0]);
            logAdminAction('create_category', 'category', $pdo->lastInsertId()); header('Location: ?page=categories&message=' . urlencode('创建成功'));
        } catch (PDOException $e) { header('Location: ?page=categories&error=' . urlencode('创建失败')); } exit; break;
    case 'update_category': $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT); if (!$id) { header('Location: ?page=categories&error=' . urlencode('无效ID')); exit; }
        $name = trim($_POST['name'] ?? ''); $slug = trim($_POST['slug'] ?? ''); if (empty($name) || empty($slug)) { header('Location: ?page=categories&error=' . urlencode('名称和Slug不能为空')); exit; }
        try { $stmt = $pdo->prepare("UPDATE categories SET name = ?, slug = ?, description = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$name, $slug, $_POST['description'] ?? '', $_POST['sort_order'] ?? 0, $id]); logAdminAction('update_category', 'category', $id); header('Location: ?page=categories&message=' . urlencode('更新成功'));
        } catch (PDOException $e) { header('Location: ?page=categories&error=' . urlencode('更新失败')); } exit; break;
    case 'delete_category': $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT); if (!$id) jsonResponse(false, '无效ID');
        try { $stmt = $pdo->prepare("SELECT COUNT(*) FROM threads WHERE category_id = ?"); $stmt->execute([$id]); if ($stmt->fetchColumn() > 0) jsonResponse(false, '该栏目下有帖子，无法删除');
            $stmt = $pdo->prepare("DELETE FROM categories WHERE id = ?"); $stmt->execute([$id]); logAdminAction('delete_category', 'category', $id); jsonResponse(true, '删除成功');
        } catch (PDOException $e) { jsonResponse(false, '删除失败'); } break;
    case 'toggle_category_status': $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT); if (!$id) jsonResponse(false, '无效ID');
        try { $stmt = $pdo->prepare("UPDATE categories SET is_active = 1 - is_active WHERE id = ?"); $stmt->execute([$id]); logAdminAction('toggle_category_status', 'category', $id); jsonResponse(true, '状态已更新');
        } catch (PDOException $e) { jsonResponse(false, '操作失败'); } break;
    default: jsonResponse(false, '未知操作');
}
