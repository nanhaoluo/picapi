<?php

namespace App\Core;

use App\Config\Security;
use App\Services\FirewallCleanupService;
use App\Services\SecurityLogger;
use App\Services\CryptoService;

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
     * 
     * Only trust proxy headers when REMOTE_ADDR is a trusted proxy.
     * This prevents IP spoofing via X-Forwarded-For etc.
     */
    public static function getClientIp(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        
        // Trusted proxy list (loopback, private ranges commonly used by reverse proxies)
        $trustedProxies = [
            '127.0.0.1',
            '::1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ];
        
        // Only read proxy headers if REMOTE_ADDR is a trusted proxy
        if (self::isInTrustedRange($remoteAddr, $trustedProxies)) {
            $proxyHeaders = [
                'HTTP_CF_CONNECTING_IP',  // Cloudflare
                'HTTP_X_FORWARDED_FOR',
                'HTTP_X_REAL_IP',
            ];
            
            foreach ($proxyHeaders as $header) {
                if (!empty($_SERVER[$header])) {
                    $ip = $_SERVER[$header];
                    // X-Forwarded-For may contain multiple IPs, take the first
                    if (strpos($ip, ',') !== false) {
                        $ip = trim(explode(',', $ip)[0]);
                    }
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        return $ip;
                    }
                }
            }
        }
        
        // Fallback to REMOTE_ADDR
        if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }
        
        return '0.0.0.0';
    }
    
    /**
     * Check if an IP is within trusted proxy ranges
     */
    private static function isInTrustedRange(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (strpos($range, '/') !== false) {
                // CIDR notation
                list($subnet, $bits) = explode('/', $range);
                $subnetLong = ip2long($subnet);
                $ipLong = ip2long($ip);
                if ($subnetLong === false || $ipLong === false) {
                    continue;
                }
                $mask = -1 << (32 - (int)$bits);
                if (($ipLong & $mask) === ($subnetLong & $mask)) {
                    return true;
                }
            } else {
                if ($ip === $range) {
                    return true;
                }
            }
        }
        return false;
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
            // Remove NULL bytes
            $data = str_replace("\0", '', $data);
            // Remove CRLF / LF / CR (prevent log injection and header injection)
            $data = str_replace(["\r\n", "\r", "\n"], ' ', $data);
            // Remove ANSI escape sequences (prevent log poisoning)
            $data = preg_replace('/\x1b\[[0-9;]*[a-zA-Z]/', '', $data);
            // Remove javascript: protocol (prevent XSS)
            $data = preg_replace('/javascript\s*:/i', 'blocked:', $data);
            // Remove data: URI with dangerous MIME types (prevent XSS)
            $data = preg_replace('/data\s*:\s*text\/html/i', 'blocked:text/html', $data);
            // Remove event handler attributes (onerror, onload, etc.)
            $data = preg_replace('/\bon\w+\s*=/i', 'blocked=', $data);
            // Escape HTML special characters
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
     * CleanupService 内部已有概率触发和日志记录
     */
    private static function checkFirewallCleanup(): void
    {
        if (self::$cleanupChecked) {
            return;
        }
        self::$cleanupChecked = true;
        
        try {
            $cleanupService = FirewallCleanupService::getInstance();
            $cleanupService->checkAndCleanup(false);
        } catch (\Throwable $e) {
            Logger::error('防火墙自动清理失败: ' . $e->getMessage());
        }
    }

    // ==================== V2 Security Enhancements ====================

    /** Maximum allowed request body size (2MB) */
    const MAX_REQUEST_BODY_SIZE = 2 * 1024 * 1024;

    /** HMAC timestamp tolerance in seconds */
    const TIMESTAMP_TOLERANCE = 300;

    /** CSP nonce for current request */
    private static ?string $cspNonce = null;

    /**
     * Validate HMAC request signature
     * Requirements: 12.1
     * @return bool
     */
    public static function validateHmacSignature(): bool
    {
        $signature = $_SERVER['HTTP_X_REQUEST_SIGNATURE'] ?? '';
        $timestamp = $_SERVER['HTTP_X_REQUEST_TIMESTAMP'] ?? '';

        if (empty($signature) || empty($timestamp)) {
            SecurityLogger::log('hmac_missing', [
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
                'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            ]);
            return false;
        }

        // Get HMAC key from session
        $hmacKey = $_SESSION['hmac_key'] ?? '';
        if (empty($hmacKey)) {
            SecurityLogger::log('hmac_no_key', [
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            return false;
        }

        // Reconstruct the signed message: URL + timestamp + body
        $url = $_SERVER['REQUEST_URI'] ?? '';
        $body = @file_get_contents('php://input');
        if ($body === false) {
            $body = '';
        }

        $message = $url . $timestamp . $body;
        $expected = hash_hmac('sha256', $message, $hmacKey);

        if (!hash_equals($expected, $signature)) {
            SecurityLogger::log('hmac_mismatch', [
                'endpoint' => $url,
                'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            ]);
            return false;
        }

        return true;
    }

    /**
     * Validate request timestamp (within ±300s)
     * Requirements: 11.2
     * @return bool
     */
    public static function validateTimestamp(): bool
    {
        $timestamp = $_SERVER['HTTP_X_REQUEST_TIMESTAMP'] ?? '';

        if (empty($timestamp)) {
            return false;
        }

        $requestTime = (int)$timestamp;
        $serverTime = time();
        $diff = abs($serverTime - $requestTime);

        if ($diff > self::TIMESTAMP_TOLERANCE) {
            SecurityLogger::log('timestamp_expired', [
                'request_time' => $requestTime,
                'server_time' => $serverTime,
                'diff' => $diff,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Validate session fingerprint
     * Requirements: 11.10, 11.11
     * @return bool
     */
    public static function validateSessionFingerprint(): bool
    {
        $fingerprint = $_SERVER['HTTP_X_SESSION_FINGERPRINT'] ?? '';

        if (empty($fingerprint)) {
            return true; // Skip if not provided (backward compat)
        }

        $storedFingerprint = $_SESSION['client_fingerprint'] ?? '';

        if (empty($storedFingerprint)) {
            // First request - store the fingerprint
            $_SESSION['client_fingerprint'] = $fingerprint;
            return true;
        }

        if (!hash_equals($storedFingerprint, $fingerprint)) {
            SecurityLogger::log('fingerprint_mismatch', [
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            // Invalidate session
            session_destroy();
            return false;
        }

        return true;
    }

    /**
     * Validate request body size
     * Requirements: 12.7
     * @param int|null $maxSize Custom max size, defaults to MAX_REQUEST_BODY_SIZE
     * @return bool
     */
    public static function validateRequestBodySize(?int $maxSize = null): bool
    {
        $limit = $maxSize ?? self::MAX_REQUEST_BODY_SIZE;
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? 0;

        if ((int)$contentLength > $limit) {
            SecurityLogger::log('request_too_large', [
                'content_length' => (int)$contentLength,
                'limit' => $limit,
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            return false;
        }

        return true;
    }

    /**
     * Generate CSP nonce for inline scripts
     * Requirements: 11.8
     * @return string
     */
    public static function generateCspNonce(): string
    {
        if (self::$cspNonce === null) {
            self::$cspNonce = base64_encode(random_bytes(16));
        }
        return self::$cspNonce;
    }

    /**
     * Apply security headers with CSP nonce
     * Overrides the base applySecurityHeaders with nonce support
     */
    public static function applySecurityHeadersV2(): void
    {
        $nonce = self::generateCspNonce();

        $headers = Security::getSecurityHeaders();

        // Replace CSP with nonce-based version
        // Note: 'unsafe-inline' is required for inline event handlers (onclick etc.)
        // CSP Level 2 ignores 'unsafe-inline' when nonce is present,
        // so we use 'unsafe-inline' without nonce in script-src.
        // The nonce is still generated and available for future migration
        // to fully nonce-based inline scripts.
        $cspParts = [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ];
        $headers['Content-Security-Policy'] = implode('; ', $cspParts);

        foreach ($headers as $header => $value) {
            header("$header: $value");
        }

        self::checkFirewallCleanup();
    }

    /**
     * Validate double-submit CSRF token
     * Compares X-CSRF-Token header with session token
     * Requirements: 12.5
     * @return bool
     */
    public static function validateDoubleSubmitCsrf(): bool
    {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            return true;
        }

        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $sessionToken = $_SESSION['csrf_token'] ?? '';

        if (empty($headerToken) || empty($sessionToken)) {
            SecurityLogger::log('csrf_missing', [
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            return false;
        }

        if (!hash_equals($sessionToken, $headerToken)) {
            SecurityLogger::log('csrf_mismatch', [
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            return false;
        }

        return true;
    }

    /**
     * Send generic security error response
     * Requirements: 12.8
     * @param int $statusCode HTTP status code
     * @param string $publicMessage Safe message for client
     */
    public static function sendSecurityError(int $statusCode = 403, string $publicMessage = 'Access denied'): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error' => $publicMessage,
        ]);
        exit;
    }
}
