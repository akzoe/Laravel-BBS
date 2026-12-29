<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_admin_category_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['listCategories', 'getCategory', 'createCategory', 'updateCategory', 'deleteCategory'], true)) {
        if ($operation === 'listCategories') {
            $categories = $db->query('SELECT id, slug, name, is_active FROM categories ORDER BY sort_order, id')->fetchAll();
            platform_api_response(200, ['site' => $site, 'categories' => $categories]);
        }

        if ($operation === 'getCategory') {
            $slug = $_GET['slug'] ?? null;
            if (!is_string($slug) || !preg_match('/\A[a-z0-9][a-z0-9-]{0,95}\z/', $slug)) {
                throw new InvalidArgumentException();
            }
            $query = $db->prepare('SELECT id, slug, name, is_active FROM categories WHERE slug = ?');
            $query->execute([$slug]);
            $category = $query->fetch();
            if ($category === false) {
                platform_api_response(404, ['error' => '本站没有这个栏目。']);
            }
            platform_api_response(200, ['site' => $site, 'category' => $category]);
        }

        if ($operation === 'createCategory') {
            ['slug' => $slug, 'name' => $name] = platform_api_input(['slug' => 'string', 'name' => 'string']);
            if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,95}\z/', $slug)) {
                throw new InvalidArgumentException();
            }
            $name = platform_name($name);
            add_platform_category($db, $slug, $name);
            platform_api_response(201, ['site' => $site, 'slug' => $slug, 'name' => $name]);
        }

        if ($operation === 'updateCategory') {
            $input = platform_api_input([
                'id' => 'int',
                'name' => 'string',
                'is_active' => ['type' => 'bool', 'required' => false],
            ]);
            if ($input['id'] < 1) {
                throw new InvalidArgumentException();
            }
            $category = update_platform_category(
                $db,
                $input['id'],
                platform_name($input['name']),
                array_key_exists('is_active', $input) ? $input['is_active'] : null
            );
            platform_api_response(200, ['site' => $site, 'category' => $category]);
        }

        if ($operation === 'deleteCategory') {
            ['id' => $id] = platform_api_input(['id' => 'int']);
            if ($id < 1) {
                throw new InvalidArgumentException();
            }
            delete_platform_category($db, $id);
            platform_api_response(200, ['site' => $site, 'id' => $id, 'deleted' => true]);
        }
    }
}
