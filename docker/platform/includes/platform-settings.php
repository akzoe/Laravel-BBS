<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;

function platform_setting_rows(PDO $db, bool $lock): array
{
    return $db->query(
        "SELECT setting_key, setting_value, setting_type FROM site_settings
         WHERE setting_key IN ('site_name', 'invite_code_price', 'sales_enabled')
         ORDER BY setting_key" . ($lock ? ' FOR UPDATE' : '')
    )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function platform_settings_view(array $rows, string $slug): array
{
    $name = $rows['site_name']['setting_value'] ?? '';
    return [
        'site_name' => $name === '' ? $slug : $name,
        'invite_code_price' => $rows['invite_code_price']['setting_value'] ?? '2.00',
        'sales_enabled' => ($rows['sales_enabled']['setting_value'] ?? '') === '1',
        'version' => hash('sha256', serialize([$slug, $rows])),
    ];
}

function read_site_settings(PDO $db, string $slug, bool $lock = false): array
{
    return platform_settings_view(platform_setting_rows($db, $lock), $slug);
}

function save_site_settings(PDO $db, string $name, string $price, string $sales, string $slug = '', ?string $version = null): array
{
    $name = platform_name($name);
    $price = platform_price($price);
    if (!in_array($sales, ['0', '1'], true)) {
        throw new InvalidArgumentException('请选择售码状态。');
    }
    $own_transaction = !$db->inTransaction();
    if ($own_transaction) {
        $db->beginTransaction();
    }
    try {
        if ($version !== null && !hash_equals(read_site_settings($db, $slug, true)['version'], $version)) {
            throw new DomainException('本站设置已变更。请核对最新值后再提交。');
        }
        $write = $db->prepare(
            "INSERT INTO site_settings (setting_key, setting_value, setting_type)
             VALUES ('site_name', ?, 'string'), ('invite_code_price', ?, 'number'), ('sales_enabled', ?, 'boolean')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_type = VALUES(setting_type)"
        );
        if (!$write->execute([$name, $price, $sales])) {
            throw new RuntimeException('本站设置写入失败。');
        }
        $saved = platform_setting_rows($db, true);
        $expected = [
            'invite_code_price' => ['setting_value' => $price, 'setting_type' => 'number'],
            'sales_enabled' => ['setting_value' => $sales, 'setting_type' => 'boolean'],
            'site_name' => ['setting_value' => $name, 'setting_type' => 'string'],
        ];
        if ($saved !== $expected) {
            throw new RuntimeException('本站设置回读不一致。');
        }
        if ($own_transaction) {
            $db->commit();
        }
        return platform_settings_view($saved, $slug);
    } catch (Throwable $e) {
        if ($own_transaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function platform_name(string $value): string
{
    $name = trim($value);
    if (!preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{1,128}\z/u', $name) || preg_match('/\A\p{Z}+\z/u', $name)) {
        throw new InvalidArgumentException('请输入 1 到 128 个字符的名称。');
    }
    return $name;
}

function platform_price(string $value): string
{
    if (!preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', $value, $parts)) {
        throw new InvalidArgumentException('请输入有效的注册价，最多两位小数。');
    }
    $cents = str_pad($parts[2] ?? '', 2, '0');
    if ($parts[1] === '0' && $cents === '00') {
        throw new InvalidArgumentException('注册价必须大于 0 元。');
    }
    return $parts[1] . '.' . $cents;
}
