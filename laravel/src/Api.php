<?php

declare(strict_types=1);

namespace Forum;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Api
{
    public static function run(string $prefix, callable $register): never
    {
        try {
            $path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
            if (!str_starts_with($path, $prefix . '/') || !preg_match('~^/[a-zA-Z0-9/_-]+$~D', $path)) {
                throw new HttpException(404);
            }
            // Bind routing to the selected virtual site and the actual HTTP verb.
            $request = Request::create(substr($path, strlen($prefix)), $_SERVER['REQUEST_METHOD']);
            $request->query->replace($_GET);
            $app = new Application(dirname(__DIR__));
            $app->instance('request', $request);
            $router = $app['router'];
            $router->pattern('id', '[1-9][0-9]{0,9}');
            $register($router, $request);
            $response = $router->dispatch($request);
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
            $message = match ($status) {
                404 => '没有找到该资源。',
                405 => '请求方法不支持。',
                default => $e->getMessage(),
            };
            $response = new JsonResponse(['error' => $message], $status, $e->getHeaders());
        } catch (\JsonException) {
            $response = new JsonResponse(['error' => '请提交有效的 JSON 对象。'], 400);
        } catch (\InvalidArgumentException $e) {
            $response = new JsonResponse(['error' => $e->getMessage() ?: '请求参数无效。'], 422);
        } catch (\DomainException $e) {
            $response = new JsonResponse(['error' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            error_log('Forum API: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            $response = new JsonResponse(['error' => '服务暂不可用，请稍后重试。'], 503);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->send();
        exit;
    }

    public static function body(string $csrf): array
    {
        if ($csrf === '' || !hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new HttpException(403, '请刷新登录状态后重试。');
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            throw new HttpException(415, '请使用 application/json。');
        }
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if ($raw === false || strlen($raw) > 1048576) {
            throw new HttpException(413, '请求正文不能超过 1 MiB。');
        }
        $data = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (!$data instanceof \stdClass) {
            throw new \InvalidArgumentException('请提交 JSON 对象。');
        }
        return (array) $data;
    }

    public static function management(Router $router, string $prefix, callable $resolve, string $csrf): void
    {
        $router->group(['prefix' => $prefix], function (Router $router) use ($resolve, $csrf) {
            $router->get('settings', fn() => $resolve()->settings());
            $router->get('categories', fn() => ['categories' => $resolve()->categories()]);
            $router->get('threads', fn(Request $r) => $resolve()->threads($r->query->all()));
            foreach (['settings' => 'key', 'categories' => 'id', 'threads' => 'id'] as $resource => $key) {
                $item = $resource . '/{' . $key . '}';
                $router->get($item, fn($id) => $resolve()->detail($resource, $id));
                $router->post($resource, fn() => new JsonResponse(
                    $resolve()->write($resource, 'create', '', self::body($csrf)), 201
                ));
                foreach (['patch' => 'update', 'delete' => 'delete'] as $verb => $action) {
                    $router->$verb($item, fn($id) => $resolve()->write($resource, $action, $id, self::body($csrf)));
                }
            }
            $router->post('threads/{id}/restore', fn($id) => $resolve()->write('threads', 'restore', $id, self::body($csrf)));
        });
    }
}
