<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

const PLATFORM_ACTOR_USERNAME = '__platform_admin_actor__';

function platform_api_response(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function platform_api_categories(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
        throw new InvalidArgumentException();
    }
    $items = [];
    foreach ($value as $item) {
        if (!$item instanceof stdClass && !is_array($item)) {
            throw new InvalidArgumentException();
        }
        $row = (array) $item;
        if (count($row) !== 2 || !is_string($row['slug'] ?? null) || !is_string($row['name'] ?? null)) {
            throw new InvalidArgumentException();
        }
        $items[] = ['slug' => $row['slug'], 'name' => $row['name']];
    }
    return $items;
}

function platform_api_input(array $spec): array
{
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
        platform_api_response(415, ['error' => '需要 application/json。']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        platform_api_response(413, ['error' => '请求正文过大或无法读取。']);
    }
    $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    if (!$body instanceof stdClass) {
        throw new InvalidArgumentException();
    }
    $data = (array) $body;
    foreach ($data as $key => $value) {
        if (!array_key_exists($key, $spec)) {
            throw new InvalidArgumentException();
        }
        $rule = $spec[$key];
        $type = is_array($rule) ? $rule['type'] : $rule;
        if ($type === 'categories' || $type === 'ids') {
            if (!is_array($value)) {
                throw new InvalidArgumentException();
            }
            continue;
        }
        if (is_array($value) || is_object($value)) {
            throw new InvalidArgumentException();
        }
    }
    $result = [];
    foreach ($spec as $key => $rule) {
        $type = is_array($rule) ? $rule['type'] : $rule;
        $required = is_array($rule) ? ($rule['required'] ?? true) : true;
        if (!array_key_exists($key, $data)) {
            if ($required) {
                throw new InvalidArgumentException();
            }
            continue;
        }
        $value = $data[$key];
        $valid = match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'bool' => is_bool($value),
            'categories' => is_array($value),
            'ids' => is_array($value),
            default => false,
        };
        if (!$valid) {
            throw new InvalidArgumentException();
        }
        $result[$key] = match ($type) {
            'categories' => platform_api_categories($value),
            'ids' => platform_api_ids($value),
            default => $value,
        };
    }
    return $result;
}

function platform_api_ids(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > 100) {
        throw new InvalidArgumentException();
    }
    $ids = [];
    foreach ($value as $item) {
        if (!is_int($item) || $item < 1 || $item > 4294967295) {
            throw new InvalidArgumentException();
        }
        $ids[$item] = $item;
    }
    return array_values($ids);
}
