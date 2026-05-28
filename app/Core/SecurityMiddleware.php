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
     * Get CSP Nonce for current request
     */
    public static function getCspNonce(): string
    {
        if (self::$cspNonce === null) {
            try {
                self::$cspNonce = base64_encode(random_bytes(16));
            } catch (\Exception $e) {
                // Fallback if random_bytes fails (unlikely)
                self::$cspNonce = base64_encode(uniqid('', true));
            }
        }
        return self::$cspNonce;
    }

    /**
     * 应用安全头部
     */
    public static function applySecurityHeaders(): void
    {
        $nonce = self::getCspNonce();
        foreach (Security::getSecurityHeaders($nonce) as $header => $value) {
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
        $firewall = Firewall::getInstance();
        $result = $firewall->checkRateLimit($key, 'mw', $limit, $window);
        return $result['allowed'];
    }
    
    /**
     * 获取客户端IP
     * 
     * Only trust proxy headers when REMOTE_ADDR is a trusted proxy.
     * This prevents IP spoofing via X-Forwarded-For etc.
     */
    public static function getClientIp(): string
    {
        return Firewall::getInstance()->getClientIP();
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
     * 概率触发（1/200），避免每个请求都实例化清理服务
     */
    private static function checkFirewallCleanup(): void
    {
        if (self::$cleanupChecked) {
            return;
        }
        self::$cleanupChecked = true;
        
        // 在中间件层做概率过滤，避免不必要的服务实例化
        if (mt_rand(1, 200) !== 1) {
            return;
        }
        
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
        // Use Request helper to avoid consuming php://input stream
        $body = Request::getRawBody();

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
