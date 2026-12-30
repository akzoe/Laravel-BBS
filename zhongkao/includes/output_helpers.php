<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}

/**
 * 安全输出函数
 */
function safeOutput($str) {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

/**
 * Markdown 渲染结果缓存（按内容寻址）。
 *
 * 同一份 Markdown 在每次请求里都会重新经过 Parsedown 解析；正文越长代价越大
 * （1 MB 正文约 45 ms CPU / 32 MB 峰值内存）。缓存键只取决于正文与解析器版本，
 * 因此不会读到过期内容：正文或 parsedown.php 变化都会得到新的键。
 * 缓存目录不可写、文件损坏或磁盘已满时静默回退为实时渲染。
 */
const MARKDOWN_RENDER_CACHE_MAGIC = 'MDC1';
const MARKDOWN_RENDER_CACHE_FORMAT = 'v1';
const MARKDOWN_RENDER_CACHE_MAX_HTML_BYTES = 8388608;
const MARKDOWN_RENDER_CACHE_MAX_FILES = 5000;
const MARKDOWN_RENDER_CACHE_MAX_BYTES = 268435456;

/**
 * 返回 Markdown 渲染缓存目录；显式关闭时返回 null。
 */
function markdownRenderCacheDirectory(): ?string {
    $enabled = getenv('FORUM_MARKDOWN_CACHE');
    if ($enabled !== false && filter_var($enabled, FILTER_VALIDATE_BOOLEAN) === false) {
        return null;
    }
    $directory = getenv('FORUM_MARKDOWN_CACHE_DIR');
    if (is_string($directory) && trim($directory) !== '') {
        return rtrim(trim($directory), '/');
    }
    if (defined('CACHE_DIR') && is_string(CACHE_DIR) && CACHE_DIR !== '') {
        return rtrim(CACHE_DIR, '/') . '/markdown-render';
    }
    $cacheRoot = getenv('FORUM_CACHE_DIR');
    if (is_string($cacheRoot) && trim($cacheRoot) !== '') {
        return rtrim(trim($cacheRoot), '/') . '/markdown-render';
    }
    return rtrim(sys_get_temp_dir(), '/') . '/forum-markdown-' . substr(hash('sha256', __DIR__), 0, 16);
}

/**
 * 解析器指纹：parsedown.php 被替换后 mtime/size 变化，旧缓存键即失效。
 */
function markdownRenderParserFingerprint(): string {
    static $fingerprint = null;
    if ($fingerprint === null) {
        $stat = @stat(__DIR__ . '/parsedown.php');
        $fingerprint = MARKDOWN_RENDER_CACHE_FORMAT
            . ':' . (int)($stat['mtime'] ?? 0)
            . ':' . (int)($stat['size'] ?? 0);
    }
    return $fingerprint;
}

function markdownRenderParserTag(): string {
    static $tag = null;
    if ($tag === null) {
        $tag = substr(hash('xxh128', markdownRenderParserFingerprint(), true), 0, 8);
    }
    return $tag;
}

function markdownRenderCachePath(string $directory, string $markdown): string {
    return $directory . '/md-' . hash('xxh128', $markdown) . '.cache';
}

function readMarkdownRenderCache(string $path, string $parserTag): ?string {
    $raw = @file_get_contents($path);
    if (!is_string($raw) || strlen($raw) < 24 || substr($raw, 0, 4) !== MARKDOWN_RENDER_CACHE_MAGIC) {
        return null;
    }
    $length = unpack('Nlen', substr($raw, 4, 4));
    $html = substr($raw, 24);
    if ($length === false || strlen($html) !== $length['len']) {
        return null;
    }
    if (!hash_equals(substr($raw, 8, 8), substr(hash('xxh3', $html, true), 0, 8))
        || !hash_equals(substr($raw, 16, 8), $parserTag)) {
        return null;
    }
    return $html;
}

function pruneMarkdownRenderCache(string $directory): void {
    $entries = @scandir($directory);
    if (!is_array($entries)) {
        return;
    }
    $limit = MARKDOWN_RENDER_CACHE_MAX_FILES;
    $override = getenv('FORUM_MARKDOWN_CACHE_MAX_FILES');
    if (is_string($override) && ctype_digit($override) && (int)$override > 0) {
        $limit = (int)$override;
    }
    $maxBytes = MARKDOWN_RENDER_CACHE_MAX_BYTES;
    $overrideBytes = getenv('FORUM_MARKDOWN_CACHE_MAX_BYTES');
    if (is_string($overrideBytes) && ctype_digit($overrideBytes) && (int)$overrideBytes > 0) {
        $maxBytes = (int)$overrideBytes;
    }
    $now = time();
    $files = [];
    $totalBytes = 0;
    foreach ($entries as $entry) {
        $full = $directory . '/' . $entry;
        if (str_starts_with($entry, 'md-') && str_ends_with($entry, '.cache')) {
            $mtime = @filemtime($full);
            $size = @filesize($full);
            if ($mtime !== false && $size !== false) {
                $files[$full] = [$mtime, $size];
                $totalBytes += $size;
            }
        } elseif (str_contains($entry, '.cache.tmp.')) {
            $mtime = @filemtime($full);
            if ($mtime !== false && $now - $mtime > 3600) {
                @unlink($full);
            }
        }
    }
    $count = count($files);
    if ($count <= $limit && $totalBytes <= $maxBytes) {
        return;
    }
    uasort($files, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
    foreach ($files as $full => [$mtime, $size]) {
        if ($count <= $limit && $totalBytes <= $maxBytes) {
            break;
        }
        if (@unlink($full)) {
            $count--;
            $totalBytes -= $size;
        }
    }
}

function writeMarkdownRenderCache(string $directory, string $markdown, string $html, string $parserTag): void {
    if (strlen($html) > MARKDOWN_RENDER_CACHE_MAX_HTML_BYTES) {
        return;
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        return;
    }
    $path = markdownRenderCachePath($directory, $markdown);
    $payload = MARKDOWN_RENDER_CACHE_MAGIC
        . pack('N', strlen($html))
        . substr(hash('xxh3', $html, true), 0, 8)
        . $parserTag
        . $html;
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
    if (@file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload)) {
        @unlink($temporary);
        return;
    }
    @chmod($temporary, 0600);
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        return;
    }
    if (random_int(1, 100) === 1) {
        pruneMarkdownRenderCache($directory);
    }
}

/**
 * 渲染Markdown内容为HTML
 * 
 * @param string $markdown Markdown源码
 * @return string 渲染后的HTML
 */
function renderMarkdown($markdown) {
    $markdown = trim($markdown);
    
    // 如果MD为空，返回空字符串
    if ($markdown === '') {
        return '';
    }

    $directory = markdownRenderCacheDirectory();
    if ($directory !== null) {
        $parserTag = markdownRenderParserTag();
        $cached = readMarkdownRenderCache(markdownRenderCachePath($directory, $markdown), $parserTag);
        if ($cached !== null) {
            return $cached;
        }
    }

    // 渲染Markdown
    require_once __DIR__ . '/parsedown.php';
    static $Parsedown = null;
    if ($Parsedown === null) {
        $Parsedown = (new Parsedown())->setSafeMode(true);
    }

    $html = $Parsedown->text($markdown);
    if ($directory !== null) {
        writeMarkdownRenderCache($directory, $markdown, $html, $parserTag);
    }

    return $html;
}

function forumAuthorName(?string $username): string {
    return $username === '__platform_admin_actor__' ? '平台编辑' : ($username ?: '匿名用户');
}

/** 列表查询只取正文前 200 字，末尾可能截断在 Markdown 链接中。 */
function forumTopicPreview(string $markdown): string {
    $text = str_replace(["\r\n", "\r"], "\n", trim($markdown));
    $text = preg_replace('/^#{1,6}[ \t]+[^\n]+\n+\s*/', '', $text, 1);
    // 只预览开头一段，避免把自测答案或文末的延伸阅读带进列表。
    $text = preg_split('/\R[ \t]*\R/u', $text, 2)[0];
    $text = preg_replace('/!?\[([^\]\n]*)\]\([^\n)]*(?:\)|$)/m', '$1', $text);
    $text = preg_replace('/^(?:#{1,6}|>|[-*+]|\d+\.)[ \t]+/m', '', $text);
    $text = str_replace(['**', '`', '~~'], '', $text);
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    return mb_strimwidth($text, 0, 128, '…', 'UTF-8');
}

/**
 * 获取表单值并进行安全输出
 * @param array $data 表单数据
 * @param string $key 键名
 * @return string 安全的输出值
 */
function getFormValue($data, $key) {
    return isset($data[$key]) ? safeOutput($data[$key]) : '';
}

/**
 * 格式化时间显示
 * @param string $datetime 时间字符串
 * @return string 格式化后的时间
 */
function formatTime($datetime) {
    $time = strtotime($datetime . ' UTC');
    $now = time();
    $diff = $now - $time;
    
    if ($diff < 60) {
        return '刚刚';
    } elseif ($diff < 3600) {
        return floor($diff / 60) . '分钟前';
    } elseif ($diff < 86400) {
        return floor($diff / 3600) . '小时前';
    } elseif ($diff < 2592000) {
        return floor($diff / 86400) . '天前';
    } else {
        return date('Y-m-d', $time);
    }
}

function hasForumText(string $text): bool {
    return preg_match('/[^\s\p{Cf}]/u', $text) === 1;
}

// 尖括号自动链接不是 HTML 标签或事件属性，在过滤完 HTML 后原样还原。
function maskForumMarkdownLinks(string $input): array {
    if (!str_contains($input, '<')) return [$input, []];

    $prefix = bin2hex(random_bytes(16)) . ':';
    $links = [];
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    $email = '[a-z0-9.!#$%&\'*+/=?^_`{|}\~-]++@' . $label . '(?:\.' . $label . ')*';
    $pattern = '~<(?:(?:https?|ftps?)://[^\s<>"]++|(?:mailto:)?' . $email . ')>~i';
    $masked = preg_replace_callback($pattern, static function ($match) use (&$links, $prefix) {
        $key = $prefix . count($links) . ':';
        $links[$key] = $match[0];
        return $key;
    }, $input);
    return [$masked ?? $input, $links];
}

/**
 * 增强的输入验证和过滤函数
 * @param mixed $input 输入数据
 * @param string $type 验证类型 (text, html, email, url, int, float, phone, username)
 * @param int $max_length 最大长度限制
 * @param array $options 额外选项
 * @return array 验证结果 ['valid' => bool, 'data' => mixed, 'error' => string]
 */
function validateAndFilterInput($input, $type = 'text', $max_length = null, $options = []) {
    $result = [
        'valid' => false,
        'data' => '',
        'error' => ''
    ];
    
    // 基本检查
    if (!is_string($input) && !is_numeric($input)) {
        $result['error'] = '输入必须是字符串或数字';
        return $result;
    }
    
    $input = trim((string)$input);
    
    // 文本在去除标签后判空，保留有效的单字回复“0”。
    if ($type !== 'text' && empty($input) && !isset($options['allow_empty'])) {
        $result['error'] = '输入不能为空';
        return $result;
    }
    
    // 长度检查
    if ($max_length && mb_strlen($input, 'UTF-8') > $max_length) {
        $result['error'] = "输入长度不能超过{$max_length}个字符";
        return $result;
    }
    
    // 最小长度检查
    if (isset($options['min_length']) && mb_strlen($input, 'UTF-8') < $options['min_length']) {
        $result['error'] = "输入长度不能少于{$options['min_length']}个字符";
        return $result;
    }
    
    if ($type === 'html') {
        [$input, $links] = maskForumMarkdownLinks($input);
    }

    // XSS防护 - 检测常见的XSS攻击模式
    $xss_patterns = [
        '/<script[^>]*>.*?<\/script>/is',
        '/javascript:/i',
        '/on\w+\s*=/i',
        '/<iframe[^>]*>.*?<\/iframe>/is',
        '/<object[^>]*>.*?<\/object>/is',
        '/<embed[^>]*>/i',
        '/expression\s*\(/i',
        '/vbscript:/i',
        '/data:text\/html/i'
    ];
    
    foreach ($xss_patterns as $pattern) {
        if (preg_match($pattern, $input)) {
            $result['error'] = '输入包含不安全内容，请重新输入';
            return $result;
        }
    }
    
    switch ($type) {
        case 'text':
            // 移除危险的HTML标签，保留基本格式
            $input = strip_tags($input);
            if (!isset($options['allow_empty']) && !hasForumText($input)) {
                $result['error'] = '输入不能为空';
                return $result;
            }
            // 不在这里进行htmlspecialchars，让safeOutput函数处理
            break;
            
        case 'html':
            // 允许安全的HTML标签
            $allowed_tags = '<p><br><strong><em><u><ol><ul><li><blockquote><code><pre><h1><h2><h3><h4><h5><h6><a><img>';
            $input = strip_tags($input, $allowed_tags);
            
            // 清理属性，只保留安全的属性
            $input = preg_replace('/(<a[^>]*?)(?:on\w+|javascript:|vbscript:)[^>]*?>/i', '$1>', $input);
            $input = preg_replace('/(<img[^>]*?)(?:on\w+|javascript:|vbscript:)[^>]*?>/i', '$1>', $input);
            $input = strtr($input, $links);
            break;
            
        case 'email':
            $input = filter_var($input, FILTER_VALIDATE_EMAIL);
            if ($input === false) {
                $result['error'] = '邮箱格式不正确';
                return $result;
            }
            break;
            
        case 'url':
            $input = filter_var($input, FILTER_VALIDATE_URL);
            if ($input === false) {
                $result['error'] = 'URL格式不正确';
                return $result;
            }
            break;
            
        case 'int':
            $input = filter_var($input, FILTER_VALIDATE_INT);
            if ($input === false) {
                $result['error'] = '必须是整数';
                return $result;
            }
            break;
            
        case 'float':
            $input = filter_var($input, FILTER_VALIDATE_FLOAT);
            if ($input === false) {
                $result['error'] = '必须是数字';
                return $result;
            }
            break;
            
        case 'phone':
            // 简单的手机号验证（中国大陆）
            if (!preg_match('/^1[3-9]\d{9}$/', $input)) {
                $result['error'] = '手机号格式不正确';
                return $result;
            }
            break;
            
        case 'username':
            // 用户名验证：只允许字母、数字、下划线、中文
            if (!preg_match('/^[\w\x{4e00}-\x{9fa5}]+$/u', $input)) {
                $result['error'] = '用户名只能包含字母、数字、下划线和中文';
                return $result;
            }
            break;
            
        default:
            $result['error'] = '未知的验证类型';
            return $result;
    }
    
    $result['valid'] = true;
    $result['data'] = $input;
    return $result;
}

/**
 * 获取当前部署的子目录
 * @return string 子目录路径，如 '/zhongkao' 或 ''
 */
function getSubdirectory() {
    $script_name = $_SERVER['SCRIPT_NAME'] ?? '';
    
    // 优先从脚本名称中提取子目录，这是最可靠的方法
    $script_parts = explode('/', trim($script_name, '/'));
    if (count($script_parts) > 1) {
        // 移除最后一个文件名，保留目录部分
        array_pop($script_parts);
        $subdirectory = '/' . implode('/', $script_parts);
        return $subdirectory;
    }
    
    // 如果SCRIPT_NAME没有子目录信息，返回空字符串（根目录部署）
    return '';
}

/**
 * 获取带子目录前缀的路径
 * 确保所有路径在子目录部署时正确工作
 * @param string $path 原始路径
 * @return string 带子目录前缀的完整路径
 */
function getSubdirPath($path) {
    $subdir = getSubdirectory();
    
    // 如果路径以 / 开头，直接拼接
    if (strpos($path, '/') === 0) {
        return $subdir . $path;
    }
    
    // 如果路径不以 / 开头，添加 / 后拼接
    return $subdir . '/' . $path;
}

/**
 * 获取客户端IP地址
 * @return string 客户端IP地址
 */
function getClientIP() {
    $ip_keys = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'];
    
    foreach ($ip_keys as $key) {
        if (!empty($_SERVER[$key])) {
            $ips = explode(',', $_SERVER[$key]);
            $ip = trim($ips[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }
    }
    
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * 格式化文件大小
 * @param int $bytes
 * @return string
 */
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' B';
    }
}
