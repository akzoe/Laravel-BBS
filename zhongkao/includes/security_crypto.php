<?php
defined('MVP_INIT') || exit;

function forumPasswordHash(string $password): string
{
    return password_hash($password, PASSWORD_ARGON2ID);
}

function forumPasswordVerify(string $password, string $stored, ?string $legacyKey = null): bool
{
    if ($password === '' || $stored === '') {
        return false;
    }
    if (str_starts_with($stored, '$')) {
        return password_verify($password, $stored);
    }
    $legacyKey ??= defined('AES_KEY') ? AES_KEY : null;
    $raw = base64_decode($stored, true);
    if (!$legacyKey || $raw === false || strlen($raw) <= 16) {
        return false;
    }
    $plain = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $legacyKey, 0, substr($raw, 0, 16));
    return is_string($plain) && hash_equals($plain, $password);
}
