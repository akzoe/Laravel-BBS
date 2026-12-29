<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const RECOVERY_ROOT = '/recovery';

function recovery_key(): string
{
    static $key;
    if (!isset($key)) {
        $bytes = @file_get_contents('/recovery-key/key');
        if ($bytes === false || strlen($bytes) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('备份密钥缺失或长度不符。');
        }
        $key = $bytes;
    }
    return $key;
}

function recovery_encrypt(string $plain, string $context, string $key): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $key);
}

function recovery_decrypt(string $bytes, string $context, string $key): string
{
    $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if (strlen($bytes) >= $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($bytes, $length), $context, substr($bytes, 0, $length), $key
        );
        if ($plain !== false) {
            return $plain;
        }
    }
    throw new RuntimeException('备份认证失败，请核对密钥、站点、标签和文件。');
}

function recovery_store(string $path, array $data): void
{
    $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $encoded = recovery_encrypt($bytes, $path, recovery_key());
    $temp = $path . '.' . bin2hex(random_bytes(8));
    try {
        if (file_put_contents($temp, $encoded) !== strlen($encoded) || !rename($temp, $path)) {
            throw new RuntimeException('备份记录写入失败。');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function recovery_record(string $path): array
{
    if (!str_starts_with($path, RECOVERY_ROOT . '/') && !str_ends_with($path, '.enc')) {
        return pool_record($path);
    }
    $bytes = @file_get_contents($path);
    if ($bytes === false) {
        throw new RuntimeException('备份记录缺失。');
    }
    return json_decode(recovery_decrypt($bytes, $path, recovery_key()), true, 16, JSON_THROW_ON_ERROR);
}

function recovery_rows(string $path, string $table): Generator
{
    $name = "$path/$table.rows";
    $encrypted = str_starts_with($path, RECOVERY_ROOT . '/');
    $stream = is_link($name) ? false : @fopen($name, 'rb');
    if (!$stream) {
        throw new RuntimeException("备份表 {$table} 无法读取。");
    }
    try {
        $index = 0;
        while (($line = fgets($stream)) !== false) {
            if ($encrypted) {
                $bytes = base64_decode($line, true);
                if ($bytes === false || base64_encode($bytes) . "\n" !== $line) {
                    throw new RuntimeException('备份行不完整。');
                }
                $line = recovery_decrypt($bytes, "$name:$index", recovery_key());
            }
            yield $line;
            $index++;
        }
        if (!feof($stream)) {
            throw new RuntimeException('读取备份中断。');
        }
    } finally {
        fclose($stream);
    }
}
