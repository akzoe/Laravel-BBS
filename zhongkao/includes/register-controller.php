<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$is_logged_in = isLoggedIn();
$error = '';
$success = '';
$form_data = [];
$site_root = getSubdirPath('/');
$callback_url = $_GET['callback'] ?? $_SESSION['register_callback_url'] ?? $site_root;
$callback_path = is_string($callback_url) ? substr($callback_url, 0, strcspn($callback_url, '?#')) : '';
if (!str_starts_with($callback_path, $site_root) || str_starts_with($callback_path, '//')
    || preg_match('/[\x00-\x1f\x7f]/', $callback_url)
    || preg_match('~[\\\\%]|(?:^|/)\.{1,2}(?:/|$)~', $callback_path)
    || preg_match('~/(?:login|register)\.(?:php|html)(?:/|$)~i', $callback_path)) {
    $callback_url = $site_root;
}
if ($is_logged_in) {
    unset($_SESSION['register_callback_url']);
    redirect($callback_url);
}
$_SESSION['register_callback_url'] = $callback_url;
$login_url = getSubdirPath('/login.html?callback=' . rawurlencode($callback_url));
$is_registration_post = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register']);

// 处理注册表单提交
if ($is_registration_post) {
    $form_data = array_filter($_POST, 'is_string');
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken()) {
        http_response_code(403);
        $result = ['success' => false, 'error' => '表单验证失败，请重新提交。'];
    } else {
        $result = registerUser($form_data);
    }
    
    if ($result['success']) {
        $success = $result['message'];
        $form_data = [];
        unset($_SESSION['register_callback_url']);
    } else {
        $error = $result['error'];
    }
}

$local_codes = [];
$buyer_orders = [];
$checkout_notice = '';
$offer = ['price' => null, 'methods' => []];
$can_purchase = false;
if (!$success) {
    $receipt_digest = LOCAL_CHECKOUT_ENABLED ? local_checkout_receipt_digest() : live_checkout_receipt_digest();
    if ($receipt_digest !== null) {
        try {
            $db = local_checkout_database();
            if (LOCAL_CHECKOUT_ENABLED) {
                $local_codes = local_checkout_available_codes($db, $receipt_digest);
            } else {
                $buyer_orders = live_checkout_buyer_orders($db, $receipt_digest);
                foreach ($buyer_orders as $order) {
                    if ($order['verified'] && $order['invite_status'] === 'active') {
                        $local_codes[] = $order['code'];
                    } elseif (!in_array($order['status'], ['cancelled', 'refunded'], true)
                        && !($order['verified'] && $order['invite_status'] === 'used')) {
                        $checkout_notice = '有订单待处理，请先查看原订单，不要重复付款。';
                    }
                }
            }
        } catch (Throwable $exception) {
            $checkout_notice = '订单待核对，请稍后再查，不要重复付款。也可以手动填写本站邀请码。';
        }
    }
    if (!LOCAL_CHECKOUT_ENABLED && !$local_codes && $checkout_notice === '') {
        try {
            $offer = live_checkout_offer(local_checkout_database());
            $can_purchase = $offer['price'] !== null && $offer['methods'] !== [];
        } catch (Throwable $exception) {
            $checkout_notice = '暂时无法读取本站报价。已有邀请码仍可注册。';
        }
    }
}

$invite_code_value = $is_registration_post ? getFormValue($form_data, 'invite_code') : safeOutput($local_codes[0] ?? '');
