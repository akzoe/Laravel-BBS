<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_admin_pool_ops(string $operation, array $sites, bool $pool, string $csrf): void
{
    if (in_array($operation, ['listSites', 'createSite', 'getSiteTemplate', 'updateSiteTemplate'], true)) {
        if ($operation === 'listSites') {
            platform_api_response(200, [
                'sites' => array_keys($sites),
                'csrf' => $csrf,
                'site_errors' => $pool ? pool_site_errors() : [],
            ]);
        }

        if ($operation === 'createSite') {
            if (!$pool) {
                platform_api_response(503, ['error' => '本站未启用建站。']);
            }
            ['site' => $site] = platform_api_input(['site' => 'string']);
            if (!platform_site_slug($site)) {
                throw new InvalidArgumentException();
            }
            if (isset($sites[$site])) {
                platform_api_response(409, ['error' => '站点已存在。']);
            }
            pool_create_site($site);
            if (!isset(platform_sites(pool_sites())[$site])) {
                throw new RuntimeException();
            }
            platform_api_response(201, ['site' => $site]);
        }

        if ($operation === 'getSiteTemplate') {
            if (!$pool) {
                platform_api_response(503, ['error' => '本站未启用建站。']);
            }
            platform_api_response(200, ['template' => pool_defaults()]);
        }

        if ($operation === 'updateSiteTemplate') {
            if (!$pool) {
                platform_api_response(503, ['error' => '本站未启用建站。']);
            }
            $input = platform_api_input([
                'site_name' => 'string',
                'invite_code_price' => 'string',
                'categories' => 'categories',
            ]);
            pool_save_defaults(
                platform_name($input['site_name']),
                platform_price($input['invite_code_price']),
                $input['categories']
            );
            platform_api_response(200, ['template' => pool_defaults()]);
        }
    }
}

function platform_admin_site_ops(string $operation, PDO $db, string $site): void
{
    if (in_array($operation, ['getSite', 'updateSiteSettings', 'refreshSiteCache'], true)) {
        if ($operation === 'getSite') {
            platform_api_response(200, ['site' => $site, 'settings' => read_site_settings($db, $site)]);
        }

        if ($operation === 'updateSiteSettings') {
            $input = platform_api_input([
                'name' => 'string',
                'invite_code_price' => 'string',
                'sales_enabled' => 'bool',
                'version' => ['type' => 'string', 'required' => false],
            ]);
            $saved = save_site_settings(
                $db, $input['name'], $input['invite_code_price'], $input['sales_enabled'] ? '1' : '0',
                $site, $input['version'] ?? null
            );
            platform_api_response(200, ['site' => $site, 'settings' => $saved]);
        }

        if ($operation === 'refreshSiteCache') {
            platform_api_input([]);
            $actor = platform_actor_id($db);
            require_once '/opt/forum-cache/cache.php';
            require_once '/opt/forum-cache/cache_helpers.php';
            $cleared = platform_transact($db, function () use ($db, $actor, $site) {
                $database = $db->query('SELECT DATABASE()')->fetchColumn();
                if (!is_writable(CACHE_DIR) || !clearSiteFileCache($database, '/' . $site)) {
                    throw new RuntimeException('无法清除本站统计缓存。');
                }
                $count = $db->exec('DELETE FROM count_cache');
                platform_log_operation($db, $actor, 'refresh_site_cache', 'system', 0, ['cleared' => $count]);
                return $count;
            });
            platform_api_response(200, ['site' => $site, 'cleared' => $cleared]);
        }
    }
}
