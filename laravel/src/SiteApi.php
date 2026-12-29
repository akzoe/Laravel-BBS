<?php

declare(strict_types=1);

namespace Forum;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SiteApi
{
    public function __construct(private Knowledge $knowledge, private ?array $user) {}

    public function routes(Router $router): void
    {
        $router->get('site', function () {
            $info = [];
            foreach (['site_name', 'site_title', 'site_description', 'site_keywords'] as $key) {
                $info[$key] = getSiteConfig($key);
            }
            return $info;
        });
        $this->accountRoutes($router);
        $router->get('checkout', fn() => $this->checkout());
        $router->post('support', function () {
            $input = $this->input(['topic', 'order_id', 'contact', 'description'], false);
            return new JsonResponse(['receipt' => support_submit(getDatabase(), $input)], 201);
        });
        $router->post('support/lookup', function () {
            $input = $this->input(['receipt'], false);
            return ['events' => support_progress(getDatabase(), trim($input['receipt'] ?? ''))];
        });
        $router->get('categories', function () {
            $categories = getAllActiveCategories();
            if ($categories === null) {
                throw new HttpException(503, '暂时无法读取栏目。');
            }
            return ['categories' => $categories];
        });
        $router->get('threads', fn(Request $r) => $this->knowledge->threads($r->query->all(), true));
        $router->get('threads/{id}', function ($id) {
            $thread = $this->visible($id);
            $row = array_intersect_key($thread, array_flip([
                'id', 'title', 'content', 'category_id', 'category_name', 'created_at', 'updated_at',
                'status', 'reply_count', 'view_count', 'is_locked', 'is_sticky', 'is_essence', 'tags',
            ]));
            $row['username'] = $thread['is_anonymous'] ? '匿名' : forumAuthorName($thread['username']);
            $row['has_hidden_content'] = trim((string) $thread['hidden_content']) !== '';
            if ($this->user && ($this->user['id'] == $thread['user_id'] || hasUserReplied($this->user['id'], $id))) {
                $row['hidden_content'] = $thread['hidden_content'];
            }
            return $row;
        });
        $router->get('threads/{id}/replies', function (Request $r, $id) {
            $this->visible($id, false);
            $rows = getThreadReplies($id, Knowledge::integer($r->query('page', 1), 1, 1000000), 20);
            if (!empty($rows['failed'])) {
                throw new HttpException(503, '暂时无法读取回复。');
            }
            return $rows;
        });
        $router->post('threads', function () {
            $input = $this->input(['title', 'content', 'hidden_content', 'category_id']);
            $result = createThread(
                $this->filter($input, 'title', 'text'), $this->filter($input, 'content', 'html'),
                $this->filter($input, 'hidden_content', 'html'), $this->user['id'],
                Knowledge::integer($input['category_id'] ?? null, 1, 4294967295)
            );
            return $this->created($result);
        });
        $router->post('threads/{id}/replies', function ($id) {
            $input = $this->input(['content']);
            $text = $this->filter($input, 'content', 'text');
            if (strlen($text) > 65535) {
                throw new InvalidArgumentException('回复过长。');
            }
            return $this->created(addReply($id, $this->user['id'], $text));
        });
    }

    private function accountRoutes(Router $router): void
    {
        $router->get('session', function () {
            if (!verifyCSRFToken($_SESSION['csrf_token'] ?? '')) {
                unset($_SESSION['csrf_token']);
            }
            $user = $this->user ? array_intersect_key($this->user, array_flip(['id', 'username', 'role', 'avatar_url'])) : null;
            return ['user' => $user, 'csrf' => generateCSRFToken()];
        });
        $router->post('register', function () {
            if (isLoggedIn()) {
                throw new \DomainException('请先退出当前账号。');
            }
            return $this->created(registerUser($this->input(['username', 'password', 'confirm_password', 'invite_code'], false)));
        });
        $router->post('login', function () {
            if (isLoggedIn()) {
                throw new \DomainException('请先退出当前账号。');
            }
            $input = $this->input(['username', 'password'], false);
            if (empty($input['username']) || !isset($input['password']) || $input['password'] === '') {
                throw new InvalidArgumentException('请填写用户名和密码。');
            }
            $result = loginUser(trim($input['username']), $input['password']);
            if (!$result['success']) {
                throw new HttpException(401, $result['error']);
            }
            if (!session_regenerate_id(true)) {
                session_destroy();
                throw new HttpException(503, '暂时无法建立登录会话。');
            }
            unset($_SESSION['csrf_token'], $_SESSION['admin_csrf_token']);
            return ['authenticated' => true, 'csrf' => generateCSRFToken()];
        });
        $router->post('logout', function () {
            $this->input([], false);
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION = [];
                session_destroy();
            }
            return ['authenticated' => false];
        });
        foreach (['threads', 'replies', 'notices'] as $kind) {
            $router->get('me/' . $kind, function () use ($kind) {
                $current_user = $this->member();
                $pdo = getDatabase();
                require FORUM_INCLUDES . '/user-' . $kind . '-data.php';
                return $data;
            });
        }
    }

    private function checkout(): array
    {
        require_once FORUM_INCLUDES . '/local_checkout.php';
        $db = getDatabase();
        $rows = [];
        if (LOCAL_CHECKOUT_ENABLED) {
            $price = local_checkout_price($db);
            $offer = ['price' => $price, 'methods' => $price === null ? [] : ['local_checkout']];
            if ($digest = local_checkout_receipt_digest()) {
                foreach (local_checkout_buyer_orders($db, $digest) as $id => $row) {
                    $rows[] = ['order_id' => $id] + $row;
                }
            }
        } else {
            require_once FORUM_INCLUDES . '/live_checkout.php';
            $offer = live_checkout_offer($db);
            if ($digest = live_checkout_receipt_digest()) {
                $rows = live_checkout_buyer_orders($db, $digest);
            }
        }
        $fields = array_flip(['order_id', 'amount', 'status', 'invite_status', 'verified']);
        return ['offer' => $offer, 'orders' => array_map(fn($row) => array_intersect_key($row, $fields), $rows)];
    }

    private function member(): array
    {
        return $this->user ?? throw new HttpException(401, '请先登录本站。');
    }

    private function visible(string $id, bool $countView = true): array
    {
        $thread = getThreadDetail($id, $this->user, $countView);
        if ($thread === null) {
            throw new HttpException(503, '暂时无法读取帖子，请稍后重试。');
        }
        if (!$thread || !in_array($thread['status'], ['normal', 'reviewing', 'rejected'], true)) {
            throw new HttpException(404);
        }
        return $thread;
    }

    private function input(array $fields, bool $member = true): array
    {
        if ($member) {
            $this->member();
        }
        $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!verifyCSRFToken($csrf)) {
            throw new HttpException(403, '请刷新登录状态后重试。');
        }
        $input = Api::body($csrf);
        Knowledge::fields($input, $fields);
        if (!$member && count(array_filter($input, 'is_string')) !== count($input)) {
            throw new InvalidArgumentException('请使用文本字段。');
        }
        return $input;
    }

    private function filter(array $data, string $key, string $type): string
    {
        $value = Knowledge::text($data[$key] ?? '', 1048576);
        $result = validateAndFilterInput($value, $type, $key === 'title' ? THREAD_TITLE_MAX_LENGTH : null,
            $key === 'hidden_content' ? ['allow_empty' => true] : []);
        if (!$result['valid'] || ($key !== 'hidden_content' && trim($result['data']) === '')) {
            throw new InvalidArgumentException($result['error'] ?: '内容不能为空。');
        }
        return $result['data'];
    }

    private function created(array $result): JsonResponse
    {
        if (!$result['success']) {
            throw new \DomainException($result['error']);
        }
        return new JsonResponse($result, 201);
    }
}
