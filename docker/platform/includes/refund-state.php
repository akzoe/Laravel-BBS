<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

enum RefundState: string
{
    case Pending = 'refund_pending';
    case Succeeded = 'refunded';
    case Failed = 'paid';

    public function inviteStatus(): string
    {
        return match ($this) {
            self::Pending => 'refund_hold',
            self::Succeeded => 'revoked',
            self::Failed => 'active',
        };
    }
}

function change_platform_refund_state(PDO $db, string $order_id, int $code_id, RefundState $state): void
{
    $db->prepare('UPDATE payment_orders SET status = ? WHERE order_id = ?')->execute([$state->value, $order_id]);
    $db->prepare('UPDATE invite_codes SET status = ? WHERE id = ?')->execute([$state->inviteStatus(), $code_id]);
}
