<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['prepare', 'check', 'verify'], true)) {
    exit(2);
}

define('MVP_INIT', true);
require __DIR__ . '/../migrations/apply.php';
require __DIR__ . '/checks.php';

$action = $argv[1];
$candidate = getenv('FORUM_LOCAL_CHECKOUT') === '0';
$origin = (string) getenv('FORUM_PUBLIC_ORIGIN');
if ((!$candidate && $action !== 'check') || ($candidate && !release_origin_valid($origin, (string) getenv('FORUM_LIVE_METHODS')))) {
    fwrite(STDERR, "请核对候选环境和 FORUM_PUBLIC_ORIGIN。开启渠道时必须使用 HTTPS 域名。\n");
    exit(1);
}

$sites = [
    'zhongkao' => ['db', 'forum_test', 'forum_app', '/keys/db-pass', getenv('SITE_NAME')],
    'sheying' => ['photography-db', 'forum_photography', 'photography_app', '/photography-keys/db-pass', getenv('PHOTOGRAPHY_SITE_NAME')],
];
if ($action === 'verify' && ($slug = getenv('FORUM_LOCAL_SITE'))) {
    require '/opt/forum-site-pool/web.php';
    $sites = [$slug => [getenv('DB_HOST'), getenv('DB_NAME'), getenv('DB_USER'), null, getenv('SITE_NAME')]];
}

foreach ($sites as $slug => [$host, $database, $user, $passwordFile, $name]) {
    try {
        $password = $passwordFile === null ? getenv('DB_PASS') : trim(file_get_contents($passwordFile));
        $db = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $user, $password, [PDO::ATTR_TIMEOUT => 2]);
        if ($action === 'prepare') {
            apply_schema_migrations($db);
            $db->prepare("INSERT INTO site_settings (setting_key, setting_value, setting_type) VALUES
                ('site_name', ?, 'string'), ('invite_code_price', '2.00', 'number'), ('sales_enabled', '0', 'boolean')
                ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key)")->execute([$name]);
        }
        if ($candidate) {
            $settings = release_check_database($db);
        } else {
            $db->query('SELECT 1');
        }
        if ($action === 'prepare') {
            continue;
        }
        $bootstrap = 'assets/css/bootstrap-4.6.1/bootstrap.min.css';
        release_check_page($slug, $bootstrap, 'Bootstrap v4.6.1');
        release_check_page($slug, 'assets/css/green.css', '{');
        if ($action === 'verify') {
            if ($db->query("SELECT 1 FROM payment_orders WHERE payment_type = 'fixture' LIMIT 1")->fetchColumn()
                || $db->query("SELECT 1 FROM invite_codes WHERE code LIKE 'LOCALDEMO%' OR code LIKE 'PHOTODEMO%' LIMIT 1")->fetchColumn()) {
                throw new RuntimeException('发现演示数据');
            }
            $label = htmlspecialchars($settings['site_name'], ENT_QUOTES, 'UTF-8');
            $home = release_check_page($slug, '', $label);
            foreach (['forum.css' => '.forum-nav', 'forum-views.css' => '.board-panel', 'member-views.css' => '.member'] as $css => $selector) {
                release_check_page($slug, 'assets/css/' . $css, $selector);
            }
            if (!str_contains($home, "/$slug/$bootstrap") || !str_contains($home, "/$slug/assets/css/forum.css")
                || !str_contains($home, "/$slug/assets/css/forum-views.css")) {
                throw new RuntimeException('首页缺少本站主题样式');
            }
            release_check_page($slug, 'assets/css/trust.css', '.site-trust');
            foreach (['about', 'contact', 'privacy_policy', 'terms_of_service', 'cookie_policy', 'copyright'] as $page) {
                $path = "legal/$page.html";
                if (!str_contains($home, "href=\"/$slug/$path\"")) {
                    throw new RuntimeException("首页缺少本站链接 /$slug/$path");
                }
                release_check_page($slug, $path, "href=\"$page.html\" aria-current=\"page\"");
            }
            $register = release_check_page($slug, 'register.html', "/$slug/assets/css/green.css");
            release_check_page($slug, 'assets/font-awesome/6.0.0/css/all.min.css', 'Font Awesome Free 6.0.0');
            release_check_page($slug, 'assets/font-awesome/6.0.0/webfonts/fa-solid-900.woff2', 'wOF2');
            release_check_page($slug, 'assets/css/bootstrap-5.1.3/bootstrap.min.css', 'Bootstrap v5.1.3');
            release_check_page($slug, 'assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js', 'Bootstrap v5.1.3');
            release_check_page($slug, 'assets/js/chart.js-3.7.1/chart.min.js', 'Chart.js v3.7.1');
            release_check_page($slug, 'assets/js/jquery-3.5.1/jquery.slim.min.js', 'jQuery v3.5.1');
            release_check_page($slug, 'assets/js/popper.js-1.16.1/popper.min.js', 'Federico Zivolo 2020');
            release_check_page($slug, 'assets/js/bootstrap-4.6.1/bootstrap.min.js', 'Bootstrap v4.6.1');
            $closed = $settings['sales_enabled'] === '0' || trim((string) getenv('FORUM_LIVE_METHODS')) === '';
            if (preg_match('~/local-checkout\.(?:html|php)~', $register)
                || ($closed && preg_match('~/redirect\.(?:html|php)\?type=~', $register))) {
                throw new RuntimeException('注册页出现未开放的购买入口');
            }
            release_check_page($slug, 'support.html', $label);
            release_check_page($slug, 'user/common/styles.css', '{');
            release_check_page($slug, 'legal/payment_refund_rules.html', '../support.html');
            printf("%s/%s  %s  %s 元  sales_enabled=%s\n", $origin, $slug, $label, $settings['invite_code_price'], $settings['sales_enabled']);
        }
    } catch (Throwable $error) {
        $message = $error instanceof PDOException ? '数据库未就绪' : $error->getMessage();
        fwrite(STDERR, "$slug $message\n");
        exit(1);
    }
}
