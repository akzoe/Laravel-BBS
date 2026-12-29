<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

function validateCallbackUrl($url, $default = '/') {
    if (empty($url)) {
        return $default;
    }

    if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
        return $url;
    }

    $parsed = parse_url($url);
    if ($parsed && isset($parsed['host'])) {
        $current_host = $_SERVER['HTTP_HOST'] ?? '';
        if ($parsed['host'] === $current_host) {
            return $url;
        }
    }

    return $default;
}
