<?php

declare(strict_types=1);

namespace ForumBoost;

use Forum\Api;
use Forum\Knowledge;
use Forum\SiteApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Routing\Route;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use PDO;
use Throwable;

#[IsReadOnly]
class ProjectRoutes extends Tool
{
    protected string $description = 'Read the forum project routes from Apache configuration and the Laravel API registrations. This development-only tool does not query the database or execute route handlers.';

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'area' => $schema->string()
                ->enum(['all', 'web', 'api'])
                ->description('Limit the result to web routes, API routes, or both. Defaults to all.'),
            'filter' => $schema->string()
                ->description('Case-insensitive substring matched against a route method, URI, pattern, target, or source.'),
        ];
    }

    public function handle(McpRequest $request): Response
    {
        $area = strtolower(trim((string) $request->get('area', 'all')));
        if (!in_array($area, ['all', 'web', 'api'], true)) {
            return Response::error('area must be all, web, or api.');
        }
        $filter = trim((string) $request->get('filter', ''));

        try {
            $root = dirname(__DIR__, 2);
            $web = $this->webRoutes($root);
            $api = $this->apiRoutes($root);
        } catch (Throwable $error) {
            return Response::error('Unable to read project routes: ' . $error->getMessage());
        }

        $routes = [];
        if ($area !== 'api') {
            $routes['web'] = $this->filterWeb($web, $filter);
        }
        if ($area !== 'web') {
            $routes['api'] = $this->filterApi($api, $filter);
        }

        return Response::json([
            'project_root' => $root,
            'filters' => ['area' => $area, 'filter' => $filter],
            'routes' => $routes,
            'counts' => $this->counts($routes),
        ]);
    }

    /**
     * @return array{rewrite_rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, redirects: list<array<string, mixed>>}
     */
    private function webRoutes(string $root): array
    {
        $rewrite = $this->apacheRoutes("$root/zhongkao/.htaccess", 'zhongkao/.htaccess');
        $dynamic = $this->apacheRoutes("$root/docker/site-pool/web.conf", 'docker/site-pool/web.conf');
        $compose = $this->composeApacheRoutes("$root/compose.yaml", 'compose.yaml');

        return [
            'rewrite_rules' => [...$rewrite['rewrite_rules'], ...$dynamic['rewrite_rules'], ...$compose['rewrite_rules']],
            'aliases' => [...$rewrite['aliases'], ...$dynamic['aliases'], ...$compose['aliases']],
            'redirects' => [...$rewrite['redirects'], ...$dynamic['redirects'], ...$compose['redirects']],
        ];
    }

    /**
     * @return array{rewrite_rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, redirects: list<array<string, mixed>>}
     */
    private function apacheRoutes(string $path, string $source): array
    {
        $routes = ['rewrite_rules' => [], 'aliases' => [], 'redirects' => []];
        $conditions = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
            $trimmed = trim($line);
            if (preg_match('/^RewriteCond\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)(?:\s+(\[[^\]]+\]))?$/', $trimmed, $match)) {
                $conditions[] = [
                    'test' => $this->unquote($match[1]),
                    'pattern' => $this->unquote($match[2]),
                    'flags' => $match[3] ?? '',
                ];
                continue;
            }
            if (preg_match('/^RewriteRule\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)(?:\s+(\[[^\]]+\]))?$/', $trimmed, $match)) {
                $flags = $match[3] ?? '';
                $pattern = $this->unquote($match[1]);
                $target = $this->unquote($match[2]);
                if (preg_match('/\[R=(\d+)/', $flags, $status)) {
                    $routes['redirects'][] = [
                        'source' => $source,
                        'line' => $index + 1,
                        'directive' => 'RewriteRule',
                        'status' => (int) $status[1],
                        'pattern' => $pattern,
                        'target' => $target,
                        'flags' => $flags,
                        'conditions' => $conditions,
                        'guard' => '',
                    ];
                } else {
                    $routes['rewrite_rules'][] = [
                        'source' => $source,
                        'line' => $index + 1,
                        'kind' => str_contains($flags, 'F') && !str_contains($flags, 'E=')
                            ? 'deny'
                            : (str_contains($flags, 'E=') ? 'set_env' : 'rewrite'),
                        'pattern' => $pattern,
                        'target' => $target,
                        'flags' => $flags,
                        'conditions' => $conditions,
                    ];
                }
                $conditions = [];
                continue;
            }
            if (preg_match('/^(AliasMatch|Alias)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)$/', $trimmed, $match)) {
                $routes['aliases'][] = [
                    'source' => $source,
                    'line' => $index + 1,
                    'directive' => $match[1],
                    'pattern' => $this->unquote($match[2]),
                    'target' => $this->unquote($match[3]),
                    'guard' => '',
                ];
            } elseif (preg_match('/^RedirectMatch\s+(\d+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)$/', $trimmed, $match)) {
                $routes['redirects'][] = [
                    'source' => $source,
                    'line' => $index + 1,
                    'directive' => 'RedirectMatch',
                    'status' => (int) $match[1],
                    'pattern' => $this->unquote($match[2]),
                    'target' => $this->unquote($match[3]),
                    'guard' => '',
                ];
            }
            if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                $conditions = [];
            }
        }

        return $routes;
    }

    /**
     * @return array{rewrite_rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, redirects: list<array<string, mixed>>}
     */
    private function composeApacheRoutes(string $path, string $source): array
    {
        $routes = ['rewrite_rules' => [], 'aliases' => [], 'redirects' => []];
        $guards = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
            $trimmed = trim(str_replace('$$', '$', $line));
            if (preg_match('/^<IfDefine\s+(!?\S+)\s*>$/', $trimmed, $match)) {
                $guards[] = $match[1];
                continue;
            }
            if ($trimmed === '</IfDefine>') {
                array_pop($guards);
                continue;
            }
            $guard = implode(' && ', $guards);
            if (preg_match('/^(AliasMatch|Alias)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)$/', $trimmed, $match)) {
                $routes['aliases'][] = [
                    'source' => $source,
                    'line' => $index + 1,
                    'directive' => $match[1],
                    'pattern' => $this->unquote($match[2]),
                    'target' => $this->unquote($match[3]),
                    'guard' => $guard,
                ];
            } elseif (preg_match('/^RedirectMatch\s+(\d+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)\s+("(?:[^"\\\\]|\\\\.)*"|\S+)$/', $trimmed, $match)) {
                $routes['redirects'][] = [
                    'source' => $source,
                    'line' => $index + 1,
                    'directive' => 'RedirectMatch',
                    'status' => (int) $match[1],
                    'pattern' => $this->unquote($match[2]),
                    'target' => $this->unquote($match[3]),
                    'guard' => $guard,
                ];
            }
        }

        return $routes;
    }

    /**
     * @return list<array{method: string, uri: string, source: string}>
     */
    private function apiRoutes(string $root): array
    {
        require_once "$root/laravel/vendor/autoload.php";
        $routes = [];
        $routes = [...$routes, ...$this->registeredRoutes($root, function ($router): void {
            $knowledge = new Knowledge(new PDO('sqlite::memory:'), 'sheying');
            (new SiteApi($knowledge, null))->routes($router);
        }, '/{site}/api/v1/', 'zhongkao/api-v1.php -> Forum\\SiteApi::routes')];
        $routes = [...$routes, ...$this->registeredRoutes($root, function ($router): void {
            $knowledge = new Knowledge(new PDO('sqlite::memory:'), 'sheying');
            $router->get('admin/session', static fn () => ['csrf' => '']);
            Api::management($router, 'admin', static fn () => $knowledge, '');
        }, '/{site}/api/v1/', 'zhongkao/api-v1.php -> Forum\\Api::management')];
        $routes = [...$routes, ...$this->registeredRoutes($root, function ($router): void {
            $knowledge = new Knowledge(new PDO('sqlite::memory:'), 'sheying');
            $router->get('session', static fn () => ['csrf' => '']);
            $router->match(['get', 'post'], 'operations/{operation}', static fn () => []);
            $router->get('sites', static fn () => []);
            $router->post('sites', static fn () => []);
            Api::management($router, 'sites/sheying', static fn () => $knowledge, '');
        }, '/api/v1/', 'docker/platform/includes/api-v1.php')];

        return $routes;
    }

    /**
     * @return list<array{method: string, uri: string, source: string}>
     */
    private function registeredRoutes(string $root, callable $register, string $prefix, string $source): array
    {
        $app = new Application("$root/laravel");
        $app->instance('request', Request::create('/'));
        $router = $app['router'];
        $router->pattern('id', '[1-9][0-9]{0,9}');
        $register($router);
        $routes = [];
        foreach ($router->getRoutes() as $route) {
            if (!$route instanceof Route) {
                continue;
            }
            $uri = $prefix . ltrim($route->uri(), '/');
            $uri = str_replace('/sites/sheying/', '/sites/{site}/', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = ['method' => $method, 'uri' => $uri, 'source' => $source];
            }
        }

        return $routes;
    }

    /**
     * @param array{rewrite_rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, redirects: list<array<string, mixed>>} $web
     * @return array{rewrite_rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, redirects: list<array<string, mixed>>}
     */
    private function filterWeb(array $web, string $filter): array
    {
        if ($filter === '') {
            return $web;
        }
        foreach ($web as $kind => $entries) {
            $web[$kind] = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $this->matches($entry, $filter)
            ));
        }

        return $web;
    }

    /**
     * @param list<array{method: string, uri: string, source: string}> $api
     * @return list<array{method: string, uri: string, source: string}>
     */
    private function filterApi(array $api, string $filter): array
    {
        if ($filter === '') {
            return $api;
        }

        return array_values(array_filter($api, fn (array $route): bool => $this->matches($route, $filter)));
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function matches(array $entry, string $filter): bool
    {
        foreach (['method', 'uri', 'pattern', 'target', 'source'] as $field) {
            if (isset($entry[$field]) && stripos($entry[$field], $filter) !== false) {
                return true;
            }
        }
        foreach ($entry['conditions'] ?? [] as $condition) {
            if ($this->matches($condition, $filter)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $routes
     * @return array<string, mixed>
     */
    private function unquote(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
            return substr($value, 1, -1);
        }

        return $value;
    }

    private function counts(array $routes): array
    {
        $counts = [];
        if (isset($routes['web'])) {
            $counts['web'] = [
                'rewrite_rules' => count($routes['web']['rewrite_rules']),
                'aliases' => count($routes['web']['aliases']),
                'redirects' => count($routes['web']['redirects']),
            ];
        }
        if (isset($routes['api'])) {
            $counts['api'] = count($routes['api']);
        }

        return $counts;
    }
}
