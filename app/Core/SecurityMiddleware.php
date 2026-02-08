<?php

namespace App\Core;

use App\Config\Security;
use App\Services\FirewallCleanupService;

/**
 * 安全中间件
 * 在请求处理前应用安全策略
 */
class SecurityMiddleware
{
    private static bool $cleanupChecked = false;
    
    /**
     * 应用安全头部
     */
    public static function applySecurityHeaders(): void
    {
        foreach (Security::getSecurityHeaders() as $header => $value) {
            header("$header: $value");
        }
        
        // 检查并执行防火墙自动清理（每个请求只检查一次）
        self::checkFirewallCleanup();
    }
    
    /**
     * 验证CSRF令牌
     */
    public static function validateCsrfToken(): bool
    {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            return true; // GET请求不需要CSRF验证
        }
        
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        
        if (empty($token) || empty($sessionToken)) {
            return false;
        }
        
        return hash_equals($sessionToken, $token);
    }
    
    /**
     * 生成CSRF令牌
     */
    public static function generateCsrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = Security::generateToken();
            $_SESSION['csrf_token_time'] = time();
        }
        
        // 检查令牌是否过期
        if (time() - ($_SESSION['csrf_token_time'] ?? 0) > Security::CSRF_TOKEN_LIFETIME) {
            $_SESSION['csrf_token'] = Security::generateToken();
            $_SESSION['csrf_token_time'] = time();
        }
        
        return $_SESSION['csrf_token'];
    }
    
    /**
     * 检查速率限制
     * 
     * @param string $key 限制键
     * @param int $limit 限制次数
     * @param int $window 时间窗口（秒）
     * @return bool 是否通过限制
     */
    public static function checkRateLimit(string $key, int $limit, int $window = 60): bool
    {
        $cacheFile = sys_get_temp_dir() . '/picapi_rate_' . md5($key) . '.json';
        
        $data = [];
        if (file_exists($cacheFile)) {
            $content = @file_get_contents($cacheFile);
            if ($content === false) {
                Logger::warning("Failed to read rate limit file: $cacheFile");
            } else {
                $decoded = @json_decode($content, true);
                $data = is_array($decoded) ? $decoded : [];
            }
        }
        
        $now = time();
        $windowStart = $now - $window;
        
        // 清理过期记录
        $data = array_filter($data, fn($timestamp) => $timestamp > $windowStart);
        
        // 检查是否超限
        if (count($data) >= $limit) {
            return false;
        }
        
        // 记录本次请求
        $data[] = $now;
        $result = @file_put_contents($cacheFile, json_encode($data));
        if ($result === false) {
            Logger::error("Failed to write rate limit file: $cacheFile");
        }
        
        return true;
    }
    
    /**
     * 获取客户端IP
     */
    public static function getClientIp(): string
    {
        $headers = [
            'HTTP_CF_CONNECTING_IP',  // Cloudflare
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR'
        ];
        
        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];
                // 如果是多个IP，取第一个
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        
        return '0.0.0.0';
    }
    
    /**
     * 清理输入数据
     */
    public static function sanitizeInput($data)
    {
        if (is_array($data)) {
            return array_map([self::class, 'sanitizeInput'], $data);
        }
        
        if (is_string($data)) {
            // 移除NULL字节
            $data = str_replace("\0", '', $data);
            // 转义HTML特殊字符
            $data = htmlspecialchars($data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        
        return $data;
    }
    
    /**
     * 验证会话
     */
    public static function validateSession(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // 检查会话是否存在
        if (!isset($_SESSION['user_id'])) {
            return false;
        }
        
        // 检查会话是否过期
        if (isset($_SESSION['last_activity'])) {
            if (time() - $_SESSION['last_activity'] > Security::SESSION_TIMEOUT) {
                session_destroy();
                return false;
            }
        }
        
        // 更新最后活动时间
        $_SESSION['last_activity'] = time();
        
        // 会话固定攻击防护
        if (!isset($_SESSION['created'])) {
            $_SESSION['created'] = time();
        } else if (time() - $_SESSION['created'] > 1800) {
            // 每30分钟重新生成会话ID
            session_regenerate_id(true);
            $_SESSION['created'] = time();
        }
        
        return true;
    }
    
    /**
     * 检查并执行防火墙自动清理
     */
    private static function checkFirewallCleanup(): void
    {
        // 避免重复检查
        if (self::$cleanupChecked) {
            return;
        }
        self::$cleanupChecked = true;
        
        try {
            $cleanupService = FirewallCleanupService::getInstance();
            
            // 检查是否需要清理（不强制）
            $stats = $cleanupService->checkAndCleanup(false);
            
            // 如果执行了清理，记录日志
            if ($stats !== null && ($stats['rate_files_deleted'] > 0 || $stats['expired_bans_removed'] > 0)) {
                Logger::info("防火墙自动清理: 删除 {$stats['rate_files_deleted']} 个文件, 移除 {$stats['expired_bans_removed']} 个过期封禁");
            }
        } catch (\Exception $e) {
            // 清理失败不应影响正常请求
            Logger::error("防火墙自动清理失败: " . $e->getMessage());
        }
    }
}
