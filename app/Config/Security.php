<?php

namespace App\Config;

/**
 * 安全配置类
 * 集中管理所有安全相关的配置
 */
class Security
{
    private static ?array $siteConfigCache = null;
    // ==================== 文件上传安全 ====================
    
    /**
     * 允许的图片MIME类型
     */
    const ALLOWED_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp'
    ];
    
    /**
     * 允许的文件扩展名
     */
    const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'zip'];
    
    /**
     * 最大文件大小 (字节)
     */
    const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB
    
    /**
     * 最大批量上传数量
     */
    const MAX_BATCH_UPLOAD = 50;
    
    // ==================== 路径安全 ====================
    
    /**
     * 禁止访问的路径模式
     */
    const FORBIDDEN_PATH_PATTERNS = [
        '/\.\./i',           // 目录遍历
        '/\0/i',             // NULL字节
        '/[<>]/i',           // HTML标签
        '/\bphp\b/i',        // PHP文件
        '/\bexe\b/i',        // 可执行文件
        '/\bsh\b$/i',        // Shell脚本
        '/\bbat\b$/i',       // 批处理文件
        '/\bcmd\b$/i',       // 命令文件
    ];
    
    /**
     * 允许的上传目录（相对于public/）
     */
    const ALLOWED_UPLOAD_DIRS = [
        'uploads',
        'temp'
    ];
    
    // ==================== 速率限制 ====================
    
    /**
     * API速率限制（请求/分钟）
     */
    const RATE_LIMIT_PER_MINUTE = 60;
    
    /**
     * 上传速率限制（请求/分钟）
     */
    const UPLOAD_RATE_LIMIT = 20;
    
    /**
     * 登录尝试限制（次数/小时）
     */
    const LOGIN_ATTEMPTS_LIMIT = 5;
    
    // ==================== 会话安全 ====================
    
    /**
     * 会话超时时间（秒）
     */
    const SESSION_TIMEOUT = 3600; // 1小时
    
    /**
     * 安全令牌有效期（秒）
     */
    const SECURITY_TOKEN_LIFETIME = 300; // 5分钟
    
    /**
     * CSRF令牌有效期（秒）
     */
    const CSRF_TOKEN_LIFETIME = 7200; // 2小时
    
    // ==================== 密码策略 ====================
    
    /**
     * 最小密码长度
     */
    const MIN_PASSWORD_LENGTH = 8;
    
    /**
     * 密码必须包含数字
     */
    const PASSWORD_REQUIRE_NUMBER = true;
    
    /**
     * 密码必须包含特殊字符
     */
    const PASSWORD_REQUIRE_SPECIAL = true;
    
    // ==================== 内容安全策略 ====================
    
    /**
     * CSP头部配置
     */
    const CSP_HEADER = [
        "default-src 'self'",
        "script-src 'self' 'unsafe-inline'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob:",
        "font-src 'self' data:",
        "connect-src 'self'",
        "frame-ancestors 'none'",
        "base-uri 'self'",
        "form-action 'self'"
    ];
    
    // ==================== 安全头部 ====================
    
    /**
     * 获取所有安全头部
     * @param string|null $nonce CSP Nonce
     */
    public static function getSecurityHeaders(?string $nonce = null): array
    {
        $csp = self::CSP_HEADER;
        
        if ($nonce) {
            // Inject nonce into script-src and style-src
            foreach ($csp as &$policy) {
                if (strpos($policy, "script-src") === 0) {
                    $policy = str_replace("'unsafe-inline'", "'nonce-$nonce'", $policy);
                    // Also ensure we don't have duplicate 'unsafe-inline' if it was there
                }
                if (strpos($policy, "style-src") === 0) {
                    // Don't inject nonce into style-src: per CSP spec, nonce causes
                    // 'unsafe-inline' to be ignored, breaking all inline style="" attributes
                }
            }
            unset($policy); // Break reference
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-XSS-Protection' => '1; mode=block',
            'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
            'Content-Security-Policy' => implode('; ', $csp)
        ];
        
        return $headers;
    }
    
    // ==================== 验证方法 ====================
    
    /**
     * 验证文件路径安全性
     */
    public static function validatePath(string $path): bool
    {
        $realPath = realpath($path);
        if ($realPath === false) {
            return false;
        }

        $publicDir = realpath(__DIR__ . '/../../public');
        if ($publicDir === false) {
            return false;
        }

        $publicDir = rtrim($publicDir, DIRECTORY_SEPARATOR);
        $realPath = rtrim($realPath, DIRECTORY_SEPARATOR);

        if (strpos($realPath, $publicDir . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }

        $relative = ltrim(substr($realPath, strlen($publicDir)), DIRECTORY_SEPARATOR);
        if ($relative === '') {
            return false;
        }

        $segments = explode(DIRECTORY_SEPARATOR, $relative);
        $topDir = $segments[0] ?? '';
        if (!in_array($topDir, self::ALLOWED_UPLOAD_DIRS, true)) {
            return false;
        }
        
        return true;
    }

    private static function loadSiteConfig(): array
    {
        if (self::$siteConfigCache !== null) {
            return self::$siteConfigCache;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        if (file_exists($configFile)) {
            $config = require $configFile;
            if (is_array($config)) {
                self::$siteConfigCache = $config;
                return $config;
            }
        }

        self::$siteConfigCache = [];
        return [];
    }

    public static function getMemoryLimit(?string $context = null): ?string
    {
        $config = self::loadSiteConfig();
        $key = ($context === 'admin') ? 'admin_memory_limit' : 'memory_limit';
        $limit = $config[$key] ?? null;
        if (!is_string($limit) || $limit === '') {
            return null;
        }
        return $limit;
    }
    
    /**
     * 验证文件MIME类型
     */
    public static function validateMimeType(string $mime): bool
    {
        return in_array($mime, self::ALLOWED_IMAGE_MIMES, true);
    }
    
    /**
     * 验证文件扩展名
     */
    public static function validateExtension(string $ext): bool
    {
        return in_array(strtolower($ext), self::ALLOWED_EXTENSIONS, true);
    }
    
    /**
     * 验证文件大小
     */
    public static function validateFileSize(int $size): bool
    {
        return $size > 0 && $size <= self::MAX_FILE_SIZE;
    }
    
    /**
     * 危险的服务器配置文件名
     */
    const DANGEROUS_CONFIG_FILES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config', '.env'];

    /**
     * 危险的文件扩展名
     */
    const DANGEROUS_EXTENSIONS = ['php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'sh', 'bat', 'cmd', 'com', 'jsp', 'asp', 'aspx', 'cgi', 'pl'];

    /**
     * 清理文件名
     */
    public static function sanitizeFilename(string $filename): string
    {
        // Remove NULL bytes first (prevent truncation attacks)
        $filename = str_replace("\x00", '', $filename);
        
        // Normalize path separators and extract basename
        $filename = str_replace('\\', '/', $filename);
        $filename = basename($filename);
        
        // Remove path traversal sequences
        $filename = str_replace('..', '', $filename);
        
        // Keep only safe characters (alphanumeric, dot, hyphen, underscore)
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        
        // Block dangerous server config files
        $lowerName = strtolower($filename);
        foreach (self::DANGEROUS_CONFIG_FILES as $configFile) {
            if ($lowerName === strtolower($configFile)) {
                $filename = 'blocked_' . str_replace('.', '_', $filename);
                break;
            }
        }
        
        // Replace dangerous extensions in multi-extension filenames (e.g. shell.php.jpg)
        foreach (self::DANGEROUS_EXTENSIONS as $ext) {
            $filename = preg_replace('/\.' . preg_quote($ext, '/') . '(?=\.|_|$)/i', '_' . $ext, $filename);
        }
        
        // Check final extension safety
        $finalExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($finalExt, self::DANGEROUS_EXTENSIONS, true)) {
            $filename = pathinfo($filename, PATHINFO_FILENAME) . '.blocked';
        }
        
        // Limit filename length
        $maxLen = 255;
        if (strlen($filename) > $maxLen) {
            $ext = pathinfo($filename, PATHINFO_EXTENSION);
            $name = substr($filename, 0, $maxLen - strlen($ext) - 1);
            $filename = $name . '.' . $ext;
        }
        
        return $filename;
    }
    
    /**
     * 生成安全的随机令牌
     */
    public static function generateToken(int $length = 32): string
    {
        return bin2hex(random_bytes($length));
    }
    
    /**
     * 验证密码强度
     * @param string $password 密码
     * @param bool $allowEmpty 是否允许空密码（用于图片分类）
     */
    public static function validatePassword(string $password, bool $allowEmpty = false): array
    {
        $errors = [];
        
        // 如果允许空密码且密码为空，直接通过
        if ($allowEmpty && empty($password)) {
            return [
                'valid' => true,
                'errors' => []
            ];
        }
        
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $errors[] = "密码长度至少为 " . self::MIN_PASSWORD_LENGTH . " 个字符";
        }
        
        if (self::PASSWORD_REQUIRE_NUMBER && !preg_match('/\d/', $password)) {
            $errors[] = "密码必须包含数字";
        }
        
        if (self::PASSWORD_REQUIRE_SPECIAL && !preg_match('/[!@#$%^&*(),.?":{}|<>]/', $password)) {
            $errors[] = "密码必须包含特殊字符";
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }
    
    /**
     * 生成随机密码
     * @param int $length 密码长度
     * @return string 随机密码
     */
    public static function generateRandomPassword(int $length = 12): string
    {
        $lower = 'abcdefghijklmnopqrstuvwxyz';
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $digits = '0123456789';
        $special = '!@#$%^&*()';
        $all = $lower . $upper . $digits . $special;
        
        // 确保至少包含每种字符各一个
        $password = '';
        $password .= $lower[random_int(0, strlen($lower) - 1)];
        $password .= $upper[random_int(0, strlen($upper) - 1)];
        $password .= $digits[random_int(0, strlen($digits) - 1)];
        $password .= $special[random_int(0, strlen($special) - 1)];
        
        $remaining = $length - 4;
        $max = strlen($all) - 1;
        for ($i = 0; $i < $remaining; $i++) {
            $password .= $all[random_int(0, $max)];
        }
        
        return str_shuffle($password);
    }
}
