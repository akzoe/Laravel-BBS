<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function adminAssetCheck(bool $valid, string $message): void
{
    if (!$valid) {
        fwrite(STDERR, "FAIL admin assets: $message\n");
        exit(1);
    }
}

$root = dirname(__DIR__) . '/zhongkao';
$pages = [
    'admin/common/header.php' => [
        '/assets/css/bootstrap-5.1.3/bootstrap.min.css',
        '/assets/font-awesome/6.0.0/css/all.min.css',
    ],
    'admin/common/footer.php' => ['/assets/js/bootstrap-5.1.3/bootstrap.bundle.min.js'],
    'admin/pages/dashboard.php' => ['/assets/js/chart.js-3.7.1/chart.min.js'],
    'admin/pages/content_stats.php' => ['/assets/js/chart.js-3.7.1/chart.min.js'],
    'includes/footer.php' => [
        '/assets/js/jquery-3.5.1/jquery.slim.min.js',
        '/assets/js/popper.js-1.16.1/popper.min.js',
        '/assets/js/bootstrap-4.6.1/bootstrap.min.js',
    ],
];

foreach ($pages as $page => $assets) {
    $source = (string) file_get_contents("$root/$page");
    foreach ($assets as $asset) {
        adminAssetCheck(str_contains($source, $asset), "$page 未引用本地资源 $asset");
        adminAssetCheck(is_file($root . $asset) && filesize($root . $asset) > 0, "本地资源缺失 $asset");
        adminAssetCheck(!preg_match('~getSubdirPath\([\'"]' . preg_quote($asset, '~') . '[\'"]~', $source),
            "$page 不能从 SCRIPT_NAME 推导 $asset");
    }
    preg_match_all('~<(?:link|script)\b[^>]*(?:href|src)\s*=\s*["\'](?:https?:)?//~i', $source, $remote);
    adminAssetCheck($remote[0] === [], "$page 仍引用外部样式或脚本");
}

$fontAwesome = (string) file_get_contents("$root/assets/font-awesome/6.0.0/css/all.min.css");
$classes = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/admin", FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    preg_match_all('/\bfa-[a-z0-9-]+/', (string) file_get_contents($file->getPathname()), $matches);
    foreach ($matches[0] as $class) {
        if ($class !== 'fa-arrow-') {
            $classes[$class] = true;
        }
    }
}
foreach ([...array_keys($classes), 'fa-arrow-up', 'fa-arrow-down', 'fa-2x', 'fa-3x', 'fa-spin'] as $class) {
    adminAssetCheck(preg_match('/\.' . preg_quote($class, '/') . '(?=[,{:])/', $fontAwesome) === 1,
        "Font Awesome 6.0.0 缺少后台图标 .$class");
}

$csp = (string) file_get_contents("$root/includes/core_bootstrap.php");
foreach (["default-src 'self'", "script-src 'self'", "style-src 'self'", "font-src 'self'"] as $source) {
    adminAssetCheck(str_contains($csp, $source), "CSP 丢失 $source");
}

echo 'PASS admin assets: local-only admin/legacy dependencies, self CSP and ' . count($classes) . " used icons\n";
