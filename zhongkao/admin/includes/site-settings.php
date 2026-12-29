<?php
defined('ADMIN_INIT') || exit;

require_once __DIR__ . '/../../includes/live_payment_proof.php';

const ADMIN_SETTING_TYPES = [
    'invite_code_price' => 'number',
    'sales_enabled' => 'boolean',
    'site_description' => 'string',
    'site_keywords' => 'string',
    'site_name' => 'string',
    'site_title' => 'string',
];

function adminReadSettings(PDO $pdo, bool $lock = false): array
{
    $keys = array_keys(ADMIN_SETTING_TYPES);
    $marks = implode(',', array_fill(0, count($keys), '?'));
    $query = $pdo->prepare("SELECT setting_key, setting_value, setting_type FROM site_settings
        WHERE setting_key IN ($marks) ORDER BY setting_key" . ($lock ? ' FOR UPDATE' : ''));
    if (!$query->execute($keys)) {
        throw new RuntimeException('读取站点设置失败。');
    }
    $values = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    ksort($values);
    return $values;
}

function adminSettingsVersion(array $values): string
{
    return hash('sha256', serialize($values));
}

function adminSettingsInput(array $input): array
{
    $values = [];
    foreach (ADMIN_SETTING_TYPES as $key => $type) {
        if (!is_string($input[$key] ?? null) || strlen($input[$key]) > 65535) {
            throw new InvalidArgumentException('设置缺失或过长，请核对后再提交。');
        }
        $values[$key] = ['setting_value' => $input[$key], 'setting_type' => $type];
    }
    $name = trim($input['site_name']);
    if (!preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{1,128}\z/u', $name) || preg_match('/\A\p{Z}+\z/u', $name)) {
        throw new InvalidArgumentException('请输入 1 到 128 个字符的站点名称。');
    }
    if (!in_array($input['sales_enabled'], ['0', '1'], true)) {
        throw new InvalidArgumentException('请选择售码状态。');
    }
    try {
        $cents = live_payment_cents($input['invite_code_price']);
    } catch (RuntimeException $error) {
        throw new InvalidArgumentException('邀请码价格须大于 0 元，最多八位整数和两位小数。');
    }
    $values['site_name']['setting_value'] = $name;
    $values['invite_code_price']['setting_value'] = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    return $values;
}

function adminSaveSettings(PDO $pdo, array $input): array
{
    $values = adminSettingsInput($input);
    $pdo->beginTransaction();
    try {
        $current = adminReadSettings($pdo, true);
        if (!is_string($input['settings_version'] ?? null)
            || !hash_equals(adminSettingsVersion($current), $input['settings_version'])) {
            throw new DomainException('站点设置已变更，请核对最新值后再提交。');
        }
        $save = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value, setting_type) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_type = VALUES(setting_type)'
        );
        foreach ($values as $key => $setting) {
            if (!$save->execute([$key, $setting['setting_value'], $setting['setting_type']])) {
                throw new RuntimeException('写入站点设置失败。');
            }
        }
        $saved = adminReadSettings($pdo, true);
        if ($saved !== $values) {
            throw new RuntimeException('站点设置回读不一致。');
        }
        $pdo->commit();
        return $saved;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
