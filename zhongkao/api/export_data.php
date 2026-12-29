<?php
define('MVP_INIT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/export_rows.php';

header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    api_json_response(['error' => '仅支持 POST 请求'], 405);
}
if (!isAdmin()) {
    api_json_response(['error' => '权限不足'], 403);
}

try {
    $input = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        throw new InvalidArgumentException('无效的请求参数');
    }
    $format = $input['format'] ?? 'csv';
    if (!in_array($format, ['csv', 'excel', 'tsv', 'pdf', 'html'], true)) {
        throw new InvalidArgumentException('不支持的导出格式');
    }
    $db = getDatabase();
    if (!$db) {
        throw new RuntimeException();
    }
    $page = exportDataPage($db, $input);
} catch (JsonException $e) {
    api_json_response(['error' => '无效的 JSON 请求'], 400);
} catch (InvalidArgumentException $e) {
    api_json_response(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('导出数据不可用 ' . $e->getCode());
    api_json_response(['error' => '无法读取导出数据，请稍后重试'], 503);
}

header('X-Total-Count: ' . $page['total']);
header('X-Offset: ' . $page['offset']);
header('X-Limit: ' . $page['limit']);
if ($page['next'] !== null) {
    header('X-Next-Offset: ' . $page['next']);
}
$filename = $input['type'] . '-' . date('Y-m-d') . '-' . $page['offset'];
if ($format === 'html' || $format === 'pdf') {
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.html"');
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>' . $filename . '</title><table><thead><tr>';
    foreach ($page['columns'] as $column) {
        echo '<th scope="col">' . htmlspecialchars($column) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($page['rows'] as $row) {
        echo '<tr>';
        foreach ($row as $value) {
            echo '<td>' . htmlspecialchars((string)$value) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></html>';
    exit;
}

$csv = $format === 'csv';
$separator = $csv ? ',' : "\t";
header('Content-Type: ' . ($csv ? 'text/csv' : 'text/tab-separated-values') . '; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . ($csv ? '.csv' : '.tsv') . '"');
$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, $page['columns'], $separator, '"', '');
foreach ($page['rows'] as $row) {
    fputcsv($output, array_map('exportSpreadsheetCell', $row), $separator, '"', '');
}
fclose($output);
