<?php

declare(strict_types=1);

require __DIR__ . '/release/checks.php';

function deployment_expect(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$probe = <<<'SH'
PATH=/dev/null
export DOCKER_CONTEXT=other DOCKER_HOST=tcp://unavailable COMPOSE_PROJECT_NAME=other COMPOSE_ENV_FILES=other.env
os=$1
shift
action=$1
uname() { echo "$os"; }
dirname() { echo "${1%/*}"; }
docker() {
    [ -z "${DOCKER_HOST-}${DOCKER_CONTEXT-}${COMPOSE_PROJECT_NAME-}${COMPOSE_ENV_FILES-}" ] && [ "${COMPOSE_DISABLE_ENV_FILE-}" = 1 ] || exit 41
    printf '%s\n' "$*"
    if [ "$action" = up ]; then return 42; fi
}
. "$0"
SH;
$shell = 'sh -c ' . escapeshellarg($probe) . ' ';
foreach (['Darwin' => 'desktop-linux', 'Linux' => 'default'] as $os => $context) {
    $localShell = $shell . escapeshellarg(__DIR__ . '/forum-local');
    foreach (['config' => 'config --quiet', 'status' => 'ps', 'up' => 'config --quiet', 'down' => 'down'] as $args => $operation) {
        $trace = [];
        exec("$localShell $os $args < /dev/null", $trace, $status);
        $prefix = "--context $context compose -p laravel-bbs-local -f compose.yaml -f compose.platform.yaml -f compose.sites.yaml";
        deployment_expect($status === ($args === 'up' ? 42 : 0) && $trace === ["$prefix $operation"], "本地命令异常 $os $args");
    }
    $candidateShell = $shell . escapeshellarg(__DIR__ . '/forum-candidate');
    foreach (['config' => 'config --quiet', 'up' => 'config --quiet', 'down' => 'down', 'check trial-site' =>
        'exec -T --user www-data -e FORUM_LOCAL_SITE=trial-site web php /opt/release/fixed-sites.php verify'] as $args => $operation) {
        $trace = [];
        exec("$candidateShell $os $args < /dev/null", $trace, $status);
        $prefix = "--context $context compose -p laravel-bbs-candidate -f compose.yaml -f compose.platform.yaml -f compose.sites.yaml -f compose.candidate.yaml";
        deployment_expect($status === ($args === 'up' ? 42 : 0) && $trace === ["$prefix $operation"], "候选命令异常 $os $args");
    }
}
$local = 'http://127.0.0.1:18480';
deployment_expect(release_origin_valid($local, ''), '本机候选地址应可用');
deployment_expect(!release_origin_valid($local, 'wechat_pc'), '本机 HTTP 不能启用真实渠道');
deployment_expect(release_origin_valid('https://forum.example.org:8443', 'alipay_pc'), '候选 HTTPS 地址被拒绝');
foreach (['', 'http://forum.example.org', 'https://forum.example.org/', 'https://forum.example.org/sub', 'https://forum.example.org?x=1'] as $origin) {
    deployment_expect(!release_origin_valid($origin, ''), "候选地址未拦住 $origin");
}

$conf = file_get_contents(__DIR__ . '/site-pool/web.conf');
deployment_expect(preg_match_all('/^AliasMatch "([^"]+)" "([^"]+)"$/m', $conf, $aliases, PREG_SET_ORDER) > 0, '缺少动态站路由');
function deployment_route(string $path, array $aliases): ?string
{
    foreach ($aliases as [, $pattern, $target]) {
        $mapped = preg_replace("~$pattern~", $target, $path, 1, $count);
        if ($count) return $mapped;
    }
    return null;
}
$virtualRoutes = [
    'forum-23-2.html', 'forum-latest-1.html', 'forum-hot-3.html', 'forum-replies-2.html', 'thread-123-2-4.html',
    'space-profile-1.html', 'space-threads-1.html', 'space-threads-2.html', 'space-replies-3.html', 'space-notices-1.html', 'space-settings-1.html',
    'login.html', 'register.html', 'logout.html', 'search.html', 'post.html', 'support.html', 'local-checkout.html',
    'redirect.html', 'payment-return.html',
];
$bootstrap = 'assets/css/bootstrap-4.6.1';
foreach ([
    'bootstrap.min.css' => '0c5ed985fdbddc027124d4e6879ce1a1860832cda85e2b517c18d8fbd2fffc06',
    'LICENSE' => '5b30317c9c35bb6f05101c501de866cc6852ab9b655dcf5941733f6644c3ebd0',
] as $file => $digest) {
    deployment_expect(hash_file('sha256', "$root/zhongkao/$bootstrap/$file") === $digest, "Bootstrap 4.6.1 文件不一致 $file");
}
$fontAwesome = 'assets/font-awesome/6.0.0';
foreach ([
    'css/all.min.css' => '8d321d88cb97fdedc3189506c25de9292c6e73a60ebaab496243346c6404480e',
    'LICENSE.txt' => 'de784a808496d49f5f80dd9d1d6e9a51cff712cfbc339e7c25155631ae3cdb5d',
    'webfonts/fa-brands-400.ttf' => '9e122861bc5f7d6190d580b22acc5b1c3f8cdba9f495593cccd3b47d2cbfa2fd',
    'webfonts/fa-brands-400.woff2' => '29bc44694c394921d1f00271128a2e4cd8293516216e24eac07a73fa821fc1f5',
    'webfonts/fa-regular-400.ttf' => '709034805d10429d24862ad685d561808328329debdbca4f70487b508320a3ff',
    'webfonts/fa-regular-400.woff2' => 'fa79fc4f2559112ff3dd27cf5be216d9b5f88066ceef728264f5a3a1a195fc1e',
    'webfonts/fa-solid-900.ttf' => '1782156bfa2054db429277b42f143298a1ce03437c05e2779ca7875112b19d3c',
    'webfonts/fa-solid-900.woff2' => '1b099f88c06ed0869872561c157f0ec9cbe133a0939d9ece4ee1e1f54bd4683d',
    'webfonts/fa-v4compatibility.ttf' => 'fde941c0964fab984f6af0697b3fec92e7df384eec9941babfd3e4cbbd6211c2',
    'webfonts/fa-v4compatibility.woff2' => 'b3abfccce275536beaaeba990e900a0c08ed2fefbabf4a8bcbb2e2ffe3f2431f',
] as $file => $digest) {
    deployment_expect(hash_file('sha256', "$root/zhongkao/$fontAwesome/$file") === $digest, "Font Awesome 6.0.0 文件不一致 $file");
}
$pureCss = 'assets/css/pure-2.0.6';
foreach ([
    'pure-min.css' => 'f3ba93363f5b01d538463a10ed930335f6295e30b3837c302e88f941694d271f',
    'grids-responsive-min.css' => 'ccab634f1e642d77f1c316ba7f3ed95f03e9eb3f705113ac225a3904b95a4b40',
    'LICENSE' => '66fe80191874ef13229c0f0f87d28ac25f0942b32c002a1fe49d9cd331e6b3dc',
] as $file => $digest) {
    deployment_expect(hash_file('sha256', "$root/zhongkao/$pureCss/$file") === $digest, "PureCSS 2.0.6 文件不一致 $file");
}
foreach (['dedemao/alipay-master/pc.php', 'dedemao/alipay-master/wap.php', 'dedemao/weixinPay-master/native-v3.php'] as $page) {
    $source = file_get_contents("$root/zhongkao/github/$page");
    deployment_expect(str_contains($source, '/assets/css/pure-2.0.6/pure-min.css')
        && str_contains($source, '/assets/css/pure-2.0.6/grids-responsive-min.css')
        && str_contains($source, '/assets/font-awesome/6.0.0/css/all.min.css'),
        "支付页面未使用本地资源 $page");
    deployment_expect(!preg_match('~<(?:link|script)\b[^>]*(?:href|src)\s*=\s*["\'](?:https?:)?//~i', $source),
        "支付页面仍使用外部资源 $page");
}
$adminAssets = [
    'assets/css/bootstrap-5.1.3' => [
        'bootstrap.min.css' => '62f74b1cf824a89f03554c638e719594c309b4d8a627a758928c0516fa7890ab',
        'LICENSE' => '5b30317c9c35bb6f05101c501de866cc6852ab9b655dcf5941733f6644c3ebd0',
    ],
    'assets/js/bootstrap-5.1.3' => [
        'bootstrap.bundle.min.js' => 'f5210fa3e7f0245a4c51eb7f280092c0ef99fdd28c45e17dab8cc5854fdf4fd3',
        'LICENSE' => '5b30317c9c35bb6f05101c501de866cc6852ab9b655dcf5941733f6644c3ebd0',
    ],
    'assets/js/chart.js-3.7.1' => [
        'chart.min.js' => '12b674f4a9199f38e9a9c6a77b8482cb21ec2805ccbc80fdff1c1b97f02ad697',
        'LICENSE.txt' => 'a75be6ce1994f0a3ae4a8d55645c8f2c5493c1862d2b4994ece9beac0f0cfe33',
    ],
    'assets/js/jquery-3.5.1' => [
        'jquery.slim.min.js' => 'e3e5f35d586c0e6a9a9d7187687be087580c40a5f8d0e52f0c4053bbc25c98db',
        'LICENSE.txt' => '1ff603118efdb313799567cb4a408594954384f40843ca6f29c596f5b1f8907d',
    ],
    'assets/js/popper.js-1.16.1' => [
        'popper.min.js' => 'fe28dc38bc057f6eb11180235bbe458b3295a39b674d889075d3d9a0b5071d9f',
        'LICENSE.txt' => '2961310ed05cd9373a08b8191c071425a7fede0ca5d807ca38fa5f5f61c5b834',
    ],
    'assets/js/bootstrap-4.6.1' => [
        'bootstrap.min.js' => '4b24eee82c2b7ce85ace76193e8a25570dabc6863b94a60a42fa9bb6a37ddc72',
        'LICENSE' => '5b30317c9c35bb6f05101c501de866cc6852ab9b655dcf5941733f6644c3ebd0',
    ],
];
foreach ($adminAssets as $directory => $files) {
    foreach ($files as $file => $digest) {
        deployment_expect(hash_file('sha256', "$root/zhongkao/$directory/$file") === $digest, "管理后台本地资源不一致 $directory/$file");
    }
}
$bootstrapStylesheet = "/$bootstrap/bootstrap.min.css";
$fontAwesomeStylesheet = "/$fontAwesome/css/all.min.css";
$publicStyles = [
    'thread.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'post.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'post_edit.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'login.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'register.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'error.php' => [$bootstrapStylesheet, $fontAwesomeStylesheet],
    'includes/error.php' => [$fontAwesomeStylesheet],
    'user/common/header.php' => [$fontAwesomeStylesheet],
];
foreach ($publicStyles as $page => $styles) {
    $source = file_get_contents("$root/zhongkao/$page");
    foreach ($styles as $style) {
        deployment_expect(str_contains($source, $style), "$page 未使用本地样式 $style");
    }
}
$publicFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/zhongkao", FilesystemIterator::SKIP_DOTS));
foreach ($publicFiles as $file) {
    $relative = substr($file->getPathname(), strlen("$root/zhongkao/"));
    if ($file->getExtension() !== 'php' || str_starts_with($relative, 'admin/') || str_starts_with($relative, 'github/')) continue;
    preg_match_all('~<link\b[^>]*>~i', (string)file_get_contents($file->getPathname()), $links);
    foreach ($links[0] as $link) {
        deployment_expect(!preg_match('~rel\s*=\s*["\'][^"\']*stylesheet~i', $link)
            || !preg_match('~href\s*=\s*["\'](?:https?:)?//~i', $link), "公共页面仍使用外部样式 $relative");
    }
}
$routes = [
    'index.php', 'login.php', 'register.php', 'local-checkout.php', 'redirect.php', 'payment_return.php', 'payment_notify.php', 'support.php',
    'thread.php', 'category.php', 'post.php', 'logout.php', 'search-result.php', 'user.php',
    'user/index.php', 'user/common/styles.css', 'assets/css/green.css', 'assets/css/forum.css', 'assets/css/forum-views.css',
    'assets/css/member-views.css', 'assets/css/trust.css', 'assets/img/locked.gif', "$bootstrap/bootstrap.min.css",
    "$pureCss/pure-min.css", "$pureCss/grids-responsive-min.css",
    "$fontAwesome/css/all.min.css",
    "$fontAwesome/webfonts/fa-brands-400.ttf", "$fontAwesome/webfonts/fa-brands-400.woff2",
    "$fontAwesome/webfonts/fa-regular-400.ttf", "$fontAwesome/webfonts/fa-regular-400.woff2",
    "$fontAwesome/webfonts/fa-solid-900.ttf", "$fontAwesome/webfonts/fa-solid-900.woff2",
    "$fontAwesome/webfonts/fa-v4compatibility.ttf", "$fontAwesome/webfonts/fa-v4compatibility.woff2",
    'assets/css/bootstrap-5.1.3/bootstrap.min.css',
    'assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js',
    'assets/js/chart.js-3.7.1/chart.min.js',
    'assets/js/jquery-3.5.1/jquery.slim.min.js',
    'assets/js/popper.js-1.16.1/popper.min.js',
    'assets/js/bootstrap-4.6.1/bootstrap.min.js',
];
$legal = glob($root . '/zhongkao/legal/*.html');
deployment_expect($legal !== [], '找不到法律页面');
$trust = ['privacy_policy', 'terms_of_service', 'cookie_policy', 'copyright', 'contact', 'about'];
$nav = file_get_contents($root . '/zhongkao/includes/trust-nav.php');
foreach ($trust as $name) {
    deployment_expect(is_file("$root/zhongkao/legal/$name.html") && str_contains($nav, "/legal/$name.html"), "缺少信任页或入口 $name");
}
foreach ($legal as $file) {
    $routes[] = 'legal/' . basename($file);
    $html = file_get_contents($file);
    foreach ($trust as $name) {
        deployment_expect(str_contains($html, "href=\"$name.html\""), "缺少站内链接 $file → $name");
    }
    preg_match_all('/href="([^"]+)"/', $html, $links);
    foreach ($links[1] as $link) {
        $path = explode('?', explode('#', $link)[0])[0];
        deployment_expect(($path === '../' || (str_starts_with($path, '../') && in_array(substr($path, 3), array_merge($virtualRoutes, $routes), true)))
            || in_array(dirname($file) . '/' . $link, $legal, true), "无效链接 $file → $link");
    }
}
$candidate = file_get_contents($root . '/compose.candidate.yaml');
foreach (['dedemao/alipay-master/pc.php', 'dedemao/alipay-master/wap.php', 'dedemao/weixinPay-master/native-v3.php',
    'dedemao/weixinPay-master/jsapi-v3.php', 'dedemao/weixinPay-master/orderquery_pure.php', 'davidshimjs/qrcodejs/qrcode.min.js'] as $sdk) {
    $routes[] = "github/$sdk";
    deployment_expect(str_contains($candidate, "./zhongkao/github/$sdk:/var/www/html/zhongkao/github/$sdk:ro"), "缺少原路径只读挂载 $sdk");
}
foreach ($routes as $route) {
    deployment_expect(is_file("$root/zhongkao/$route"), "站点文件缺失 $route");
}
$routes = array_merge($routes, $virtualRoutes);
foreach ($routes as $route) {
    $mapped = deployment_route("/trial-site/$route", $aliases);
    deployment_expect($mapped === "/var/www/html/zhongkao/$route", "动态站路由不匹配 $route");
}
foreach (['zhongkao', 'sheying'] as $fixed) {
    foreach ($routes as $route) {
        deployment_expect(deployment_route("/$fixed/$route", $aliases) === null, "固定站误用动态路由 $fixed/$route");
    }
}
foreach (['admin.html', 'post_edit.html', 'payment_notify.html', 'forum-1-0.html', 'thread-2-1.html', 'space-admin-1.html'] as $route) {
    deployment_expect(deployment_route("/trial-site/$route", $aliases) === null, "动态站错误开放 $route");
}
$ignore = file($root . '/.dockerignore', FILE_IGNORE_NEW_LINES);
foreach (['!zhongkao/legal/*.html', '!zhongkao/user/common/styles.css', '!zhongkao/assets/**/*.gif',
    '!zhongkao/assets/**/*.css', '!zhongkao/assets/**/*.woff2', '!zhongkao/assets/**/*.ttf',
    "!zhongkao/$bootstrap/LICENSE", "!zhongkao/$fontAwesome/LICENSE.txt",
    "!zhongkao/$pureCss/LICENSE",
    '!zhongkao/assets/css/bootstrap-5.1.3/LICENSE', '!zhongkao/assets/js/bootstrap-5.1.3/LICENSE',
    '!zhongkao/assets/js/bootstrap-4.6.1/LICENSE', '!zhongkao/assets/js/chart.js-3.7.1/LICENSE.txt',
    '!zhongkao/assets/js/jquery-3.5.1/LICENSE.txt', '!zhongkao/assets/js/popper.js-1.16.1/LICENSE.txt'] as $rule) {
    deployment_expect(in_array($rule, $ignore, true), "缺少打包规则 $rule");
}
deployment_expect(is_file(__DIR__ . '/platform/support.php'), '平台客服入口缺失');
deployment_expect(str_contains($candidate, 'FORUM_LIVE_METHODS: ${FORUM_LIVE_METHODS:-}') && str_contains($candidate, "FORUM_LOCAL_CHECKOUT: '0'"), '候选支付默认值异常');
$startup = $candidate . file_get_contents(__DIR__ . '/forum-candidate') . file_get_contents(__DIR__ . '/release/fixed-sites.php');
foreach (['local-auth.sql', 'seed-launch-posts', '100-site-posts'] as $fixture) {
    deployment_expect(!str_contains($startup, $fixture), "候选配置意外引用 $fixture");
}
printf("PASS · 候选地址、打包清单和 %d 条动态站路由\n", count($routes));

const MVP_INIT = true;
require_once "$root/zhongkao/includes/logging.php";
foreach (['invite_code', 'INVITE', 'Api_Token', 'password', 'App_Secret', 'signature'] as $field) {
    foreach (['value', 0, null, ['text' => 'value']] as $value) {
        $source = [$field => $value, 'site' => 'coffee'];
        $clean = [$field => '***', 'site' => 'coffee'];
        for ($level = 0; $level <= 4; ++$level) {
            deployment_expect(filterSensitiveData($source) === $clean && filterSensitiveData($clean) === $clean,
                "日志脱敏 $field level=$level");
            $source = ['rows' => [$source]];
            $clean = ['rows' => [$clean]];
        }
    }
}

$rules = file_get_contents("$root/zhongkao/.htaccess");
preg_match_all('~^\h*RewriteRule\h+(\S+)\h+-\h+\[F,L\]~m', $rules, $deny);
foreach (['cert', 'admin/common', 'admin/includes'] as $directory) {
    foreach (['example.php', 'sample.txt', 'folder/nested.php'] as $name) {
        $path = "$directory/$name";
        deployment_expect(array_filter($deny[1], fn($rule) => preg_match("~$rule~", $path)) !== [],
            "目录规则未覆盖 $path");
    }
}
foreach (['a', 'site-2', str_repeat('s', 63)] as $slug) {
    foreach ($virtualRoutes as $route) {
        deployment_expect(deployment_route("/$slug/$route", $aliases) === "/var/www/html/zhongkao/$route",
            "站名边界 $slug/$route");
    }
}
echo "PASS log redaction, protected paths and site name boundaries\n";
