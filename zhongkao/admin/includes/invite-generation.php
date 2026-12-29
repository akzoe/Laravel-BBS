<?php

if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * Generate unique-via-retry invite codes in memory.
 *
 * @return list<string>
 */
function generateUniqueInviteCodes(int $count, callable $generateCode): array
{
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
            throw new RuntimeException('无法生成不重复的邀请码');
        }
    }
    return $codes;
}

/**
 * Insert a batch of free invite codes in one round trip, falling back to the
 * original per-row collision handling if a generated code already exists.
 *
 * @return list<string>
 */
function generateInviteCodeBatch(
    PDO $pdo,
    int $count,
    ?callable $generateCode = null,
    ?string $fallbackInsertSql = null
): array {
    if ($count < 1) {
        throw new InvalidArgumentException('Invite code count must be positive.');
    }
    $generateCode ??= static fn (): string => strtoupper(bin2hex(random_bytes(5)));

    $codes = generateUniqueInviteCodes($count, $generateCode);

    $values = [];
    $canQuote = true;
    foreach ($codes as $code) {
        try {
            $quoted = $pdo->quote($code);
        } catch (PDOException $e) {
            $quoted = false;
        }
        if (!is_string($quoted)) {
            $canQuote = false;
            break;
        }
        $values[] = '(' . $quoted . ", 0, 'active', NOW())";
    }

    $ownsTransaction = !$pdo->inTransaction();
    try {
        try {
            $insertSql = $canQuote
                ? 'INSERT INTO invite_codes (code, amount, status, created_at) VALUES ' . implode(',', $values)
                : null;
            $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($ownsTransaction && $canQuote && $isMysql) {
                try {
                    // Keep COMMIT as a separate command so a dropped connection before
                    // commit still leaves the transaction to roll back on the server.
                    $pdo->exec('START TRANSACTION; ' . $insertSql);
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) === 1064 && !$pdo->inTransaction()) {
                        // PDO MySQL can be configured to reject multi-statements.
                        $pdo->beginTransaction();
                        $pdo->exec($insertSql);
                    } else {
                        throw $e;
                    }
                }
            } else {
                if ($ownsTransaction) {
                    $pdo->beginTransaction();
                }
                if ($canQuote) {
                    $pdo->exec($insertSql);
                } else {
                    $placeholders = implode(',', array_fill(0, $count, "(?, 0, 'active', NOW())"));
                    $pdo->prepare('INSERT INTO invite_codes (code, amount, status, created_at) VALUES ' . $placeholders)
                        ->execute($codes);
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $codes;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
        }

        // Rare collision with an existing code: retain the old retry contract.
        if ($ownsTransaction && !$pdo->inTransaction()) {
            $pdo->beginTransaction();
        }
        $insert = $pdo->prepare($fallbackInsertSql
            ?? "INSERT INTO invite_codes (code, amount, status, created_at) VALUES (?, 0, 'active', NOW())");
        $generated = [];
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
                    $generated[] = $code;
                    $placed = true;
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) !== 1062) {
                        throw $e;
                    }
                }
            }
            if (!$placed) {
                throw new RuntimeException('无法生成不重复的邀请码');
            }
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $generated;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
