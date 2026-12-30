<?php

declare(strict_types=1);

define('MVP_INIT', true);
require_once __DIR__ . '/../zhongkao/includes/live_checkout.php';

$paid = [
    'order_id' => str_repeat('1', 32), 'amount' => '2.01', 'status' => 'paid',
    'payment_type' => 'wechat_pc', 'provider' => 'wechat', 'trade_id' => 'test-receipt',
    'paid_at' => '2026-12-17 12:04:00', 'receipt_paid_at' => '2026-12-17 12:06:00',
    'expires_at' => '2026-12-17 12:05:00', 'now_utc' => '2026-12-17 12:06:00',
    'invite_status' => 'active', 'code' => 'test-code',
];
$cases = [
    [[], 'paid', true, 'test-code', '邀请码可用'],
    [['invite_status' => null, 'code' => null], 'paid', true, null, '找回邀请码'],
    [['invite_status' => 'used'], 'paid', true, 'used', '已使用'],
    [['used_by' => 'member'], 'paid', true, null, '暂不可用'],
    [['recipient_user_id' => 7], 'paid', true, null, '暂不可用'],
    [['used_at' => '2026-12-17 12:05:00'], 'paid', true, null, '暂不可用'],
    [['invite_status' => 'refund_hold'], 'paid', true, null, '暂不可用'],
    [['status' => 'refund_pending'], 'refund_pending', false, null, '退款处理中'],
    [['status' => 'refunded'], 'refunded', false, null, '已退款'],
    [['provider' => 'alipay'], 'paid', false, null, '付款记录待核对'],
    [['trade_id' => null], 'paid', false, null, '付款记录待核对'],
    [['receipt_paid_at' => null], 'paid', false, null, '付款记录待核对'],
    [['status' => 'pending', 'now_utc' => '2026-12-17 12:04:59'], 'pending', false, null, '等待支付'],
    [['status' => 'pending', 'now_utc' => $paid['expires_at']], 'checking', false, null, '待核对'],
    [['status' => 'cancelled'], 'cancelled', false, null, '已取消'],
];
foreach ($cases as $index => [$changes, $status, $verified, $code, $label]) {
    $state = live_checkout_buyer_state($changes + $paid);
    if ($state['status'] !== $status || $state['verified'] !== $verified || $state['code'] !== $code
        || !str_contains(live_checkout_buyer_label($state), $label)) {
        throw new RuntimeException('订单显示不符合预期，样本 ' . ($index + 1));
    }
}
echo 'PASS buyer order states (' . count($cases) . ")\n";
