<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_api_query_string(string $name): ?string
{
    $value = $_GET[$name] ?? null;
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        throw new InvalidArgumentException();
    }
    return $value;
}

function platform_api_query_int(string $name, int $default, int $min, int $max): int
{
    $value = platform_api_query_string($name);
    if ($value === null) {
        return $default;
    }
    if (!preg_match('/\A[0-9]{1,9}\z/', $value)) {
        throw new InvalidArgumentException();
    }
    $number = (int) $value;
    if ($number < $min || $number > $max) {
        throw new InvalidArgumentException();
    }
    return $number;
}

function platform_api_order_id(string $order_id): string
{
    if (!preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $order_id)) {
        throw new InvalidArgumentException();
    }
    return $order_id;
}

function platform_api_query_id(string $name): int
{
    $value = platform_api_query_string($name);
    if ($value === null || !preg_match('/\A[0-9]{1,10}\z/', $value)) {
        throw new InvalidArgumentException();
    }
    $id = (int) $value;
    if ($id < 1) {
        throw new InvalidArgumentException();
    }
    return $id;
}

function platform_api_optional_id(string $name): ?int
{
    return platform_api_query_string($name) === null ? null : platform_api_query_id($name);
}

function platform_api_page(): array
{
    $page = platform_api_query_int('page', 1, 1, 1000000);
    $per_page = platform_api_query_int('per_page', 20, 1, 100);
    return [$page, $per_page, ($page - 1) * $per_page];
}

function platform_api_export_page(): array
{
    $page = platform_api_query_int('page', 1, 1, 1000000);
    $per_page = platform_api_query_int('per_page', 1000, 1, 1000);
    return [$page, $per_page, ($page - 1) * $per_page];
}

function platform_api_search(string $name): ?string
{
    $value = platform_api_query_string($name);
    if ($value === null) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (mb_strlen($value, 'UTF-8') > 100 || preg_match('/\p{C}/u', $value) === 1) {
        throw new InvalidArgumentException();
    }
    return $value;
}

function platform_api_like(string $value): string
{
    return '%' . addcslashes($value, '\\%_') . '%';
}

function platform_api_search_id(string $value): int
{
    return preg_match('/\A[0-9]{1,10}\z/', $value) === 1 ? (int) $value : 0;
}

function platform_api_filter(string $name, array $allowed): ?string
{
    $value = platform_api_query_string($name);
    if ($value === null) {
        return null;
    }
    if (!in_array($value, $allowed, true)) {
        throw new InvalidArgumentException();
    }
    return $value;
}

function platform_api_period(): string
{
    $value = platform_api_query_string('period');
    if ($value === null) {
        return 'total';
    }
    if (!in_array($value, ['total', 'today', 'week', 'month'], true)) {
        throw new InvalidArgumentException();
    }
    return $value;
}

function platform_api_date(string $name): ?string
{
    $value = platform_api_query_string($name);
    if ($value === null) {
        return null;
    }
    if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
        throw new InvalidArgumentException();
    }
    $time = strtotime($value . ' 00:00:00');
    if ($time === false || date('Y-m-d', $time) !== $value) {
        throw new InvalidArgumentException();
    }
    return $value;
}

function platform_api_log_filter(string $name, bool $operation_log = false): ?string
{
    $value = platform_api_query_string($name);
    if ($value === null) {
        return null;
    }
    if ($operation_log && $name === 'action' && in_array($value, ['batchApproveThreads', 'batchDeleteThreads'], true)) {
        return $value;
    }
    if (!preg_match('/\A[a-z_]{1,40}\z/', $value)) {
        throw new InvalidArgumentException();
    }
    return $value;
}
