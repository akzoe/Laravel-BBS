<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 环境变量加载器
 * 用于安全地加载 .env 文件中的配置信息
 */

class EnvLoader {
    private static $loaded = false;
    private static $env = [];
    
    /**
     * 加载环境变量文件
     * @param string $filePath .env 文件路径
     * @return bool 是否加载成功
     */
    public static function load($filePath = null) {
        if (self::$loaded) {
            return true;
        }
        
        if ($filePath === null) {
            $baseDir = dirname(__DIR__);
            // 只加载生产环境配置文件
            $filePath = $baseDir . '/.env';
        }
        
        if (!file_exists($filePath)) {
            // 如果 .env 文件不存在，尝试从环境变量中读取
            self::$loaded = true;
            return false;
        }
        
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        
        foreach ($lines as $line) {
            // 跳过注释行
            if (strpos(trim($line), '#') === 0) {
                continue;
            }
            
            // 解析键值对
            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);
                
                // 🔧 修复：去除行内注释（#号及之后的内容）
                // 但要避免去除引号内的#号
                if (strpos($value, '#') !== false) {
                    // 检查#号是否在引号内
                    $firstChar = substr($value, 0, 1);
                    if ($firstChar !== '"' && $firstChar !== "'") {
                        // #号不在引号内，去除注释
                        $value = trim(explode('#', $value)[0]);
                    }
                }
                
                // 移除引号
                if ((substr($value, 0, 1) === '"' && substr($value, -1) === '"') ||
                    (substr($value, 0, 1) === "'" && substr($value, -1) === "'")) {
                    $value = substr($value, 1, -1);
                }
                
                // 处理多行值（如私钥）
                $value = str_replace('\n', "\n", $value);
                
                self::$env[$key] = $value;
                
                $_ENV[$key] = $value;
                if (function_exists('putenv')) {
                    putenv("$key=$value");
                }
            }
        }
        
        self::$loaded = true;
        return true;
    }
    
    /**
     * 获取环境变量值
     * @param string $key 变量名
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function get($key, $default = null) {
        // 优先从系统环境变量获取
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }
        
        // 从 $_ENV 获取
        if (isset($_ENV[$key])) {
            return $_ENV[$key];
        }
        
        // 从内部缓存获取
        if (isset(self::$env[$key])) {
            return self::$env[$key];
        }
        
        return $default;
    }
    
    /**
     * 检查环境变量是否存在
     * @param string $key 变量名
     * @return bool
     */
    public static function has($key) {
        return getenv($key) !== false || 
               isset($_ENV[$key]) || 
               isset(self::$env[$key]);
    }
    
    /**
     * 获取所有已加载的环境变量
     * @return array
     */
    public static function all() {
        return array_merge(self::$env, $_ENV);
    }
    
    /**
     * 清除已加载的环境变量缓存
     */
    public static function clear() {
        self::$loaded = false;
        self::$env = [];
    }
}

// 自动加载环境变量
EnvLoader::load();

/**
 * 辅助函数：获取环境变量
 * @param string $key 变量名
 * @param mixed $default 默认值
 * @return mixed
 */
function env($key, $default = null) {
    return EnvLoader::get($key, $default);
}