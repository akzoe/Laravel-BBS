<?php

declare(strict_types=1);

if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

function api_json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload);
    exit;
}
