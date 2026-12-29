<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 载入站点设置缓存
 * @param bool $forceReload 是否强制刷新
 * @return array
 */
function loadSiteSettingsCache($forceReload = false) {
    static $settingsCache = null;
    static $isLoaded = false;
    
    if ($forceReload) {
        $settingsCache = null;
        $isLoaded = false;
    }
    
    if ($isLoaded) {
        return $settingsCache ?? [];
    }
    
    $settingsCache = [];
    $pdo = getDatabase();
    if (!$pdo) {
        $isLoaded = true;
        return $settingsCache;
    }
    
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value, setting_type FROM site_settings");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $settingsCache[$row['setting_key']] = castSiteSettingValue($row['setting_value'], $row['setting_type']);
        }
    } catch (PDOException $e) {
        error_log('加载站点设置失败: ' . $e->getMessage());
    }
    
    $isLoaded = true;
    return $settingsCache;
}

/**
 * 将数据库中的站点设置按类型转换
 * @param string|null $value
 * @param string $type
 * @return mixed
 */
function castSiteSettingValue($value, $type = 'string') {
    switch ($type) {
        case 'number':
            return is_numeric($value) ? 0 + $value : 0;
        case 'boolean':
            if (is_null($value)) {
                return false;
            }
            if (is_bool($value)) {
                return $value;
            }
            $normalized = strtolower((string)$value);
            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        case 'json':
            $decoded = json_decode((string)$value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : [];
        case 'string':
        default:
            return (string)$value;
    }
}

/**
 * 清空站点设置缓存
 */
function clearSiteConfigCache() {
    loadSiteSettingsCache(true);
}

/**
 * 获取站点配置
 * @param string $key 配置键名
 * @param mixed $default 默认值
 * @return mixed 配置值
 */
function getSiteConfig($key, $default = '') {
    $settings = loadSiteSettingsCache();
    if (array_key_exists($key, $settings)) {
        return $settings[$key];
    }

    switch ($key) {
        case 'site_name':
            return defined('SITE_NAME') ? SITE_NAME : $default;
        case 'site_title':
            return defined('SITE_TITLE') ? SITE_TITLE : $default;
        case 'site_keywords':
            return defined('SITE_KEYWORDS') ? SITE_KEYWORDS : $default;
        case 'site_description':
            return defined('SITE_DESCRIPTION') ? SITE_DESCRIPTION : $default;
        case 'invite_code_price':
            return defined('INVITE_CODE_PRICE') ? INVITE_CODE_PRICE : $default;
        default:
            return $default;
    }
}
