<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

/**
 * Insert a batch of free invite codes in one round trip, falling back to the
 * original per-row collision handling if a generated code already exists.
 */
function platform_generate_invite_code_batch(PDO $db, int $count, ?callable $generateCode = null): array
{
    if ($count < 1) {
        throw new InvalidArgumentException();
    }
    $generateCode ??= static fn (): string => strtoupper(bin2hex(random_bytes(5)));

    $codes = [];
    $seen = [];
    for ($i = 0; $i < $count; $i++) {
        $placed = false;
        for ($attempt = 0; $attempt < 5 && !$placed; $attempt++) {
            $code = $generateCode();
            if (!isset($seen[$code])) {
                $seen[$code] = true;
                $codes[] = $code;
                $placed = true;
            }
        }
        if (!$placed) {
            throw new RuntimeException('无法生成不重复的邀请码。');
        }
    }

    $placeholders = implode(',', array_fill(0, $count, "(?, 0, 'active', NOW())"));
    $insert = $db->prepare(
        'INSERT INTO invite_codes (code, amount, status, created_at) VALUES ' . $placeholders
    );
    try {
        $insert->execute($codes);
        return $codes;
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            throw $e;
        }
    }

    // Rare collision with an existing code: retain the old retry contract.
    $insert = $db->prepare(
        "INSERT INTO invite_codes (code, amount, status, created_at) VALUES (?, 0, 'active', NOW())"
    );
    $codes = [];
    $seen = [];
    for ($i = 0; $i < $count; $i++) {
        $placed = false;
        for ($attempt = 0; $attempt < 5 && !$placed; $attempt++) {
            $code = $generateCode();
            if (isset($seen[$code])) {
                continue;
            }
            try {
                $insert->execute([$code]);
                $seen[$code] = true;
                $codes[] = $code;
                $placed = true;
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
            }
        }
        if (!$placed) {
            throw new RuntimeException('无法生成不重复的邀请码。');
        }
    }
    return $codes;
}
