<?php

namespace App\Core;

use App\Services\FirewallConfig;

/**
 * API 防火墙
 * 
 * 功能说明：
 * - 防止API被恶意调用导致服务器资源耗尽
 * - 提供IP黑白名单管理
 * - 提供速率限制（Rate Limiting）
 * - 提供登录失败保护
 * - 提供可疑请求检测
 * - 提供自动封禁机制
 * 
 * 使用方式：
 * $firewall = Firewall::getInstance();
 * $result = $firewall->check();
 * if (!$result['allowed']) {
 *     // 请求被拒绝
 * }
 */
class Firewall
{
    private static ?Firewall $instance = null;
    private string $storageDir;
    private ?FirewallConfig $configService = null;
    
    /**
     * 构造函数
     * 初始化防火墙存储目录
     */
    public function __construct()
    {
        $this->storageDir = __DIR__ . '/../../storage/firewall';
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0755, true);
        }
    }
    
    /**
     * 获取防火墙单例
     * @return self 防火墙实例
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 获取配置服务
     * @return FirewallConfig 配置服务实例
     */
    private function getConfig(): FirewallConfig
    {
        if ($this->configService === null) {
            $this->configService = FirewallConfig::getInstance();
        }
        return $this->configService;
    }
    
    /**
     * 检查请求是否允许通过
     * 
     * 检查顺序：
     * 1. IP白名单（直接通过）
     * 2. IP黑名单（永久封禁）
     * 3. 临时封禁检查
     * 4. 管理API未登录限流
     * 5. 请求体大小检查
     * 6. 高消耗API特殊限制
     * 7. 普通速率限制
     * 8. 可疑请求检测
     * 
     * @return array ['allowed' => bool, 'reason' => string, 'code' => int]
     */
    public function check(): array
    {
        $config = $this->getConfig();
        
        // 检查防火墙是否启用
        if (!$config->get('enabled', true)) {
            return ['allowed' => true];
        }
        
        $ip = $this->getClientIP();
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $isAdminApi = strpos($uri, '/api/admin/') === 0;

        // Session可能还没启动
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $isLoggedIn = isset($_SESSION['user_id']);
        
        // 0. 检查IP白名单（最先检查）
        $whitelist = $config->get('ip_whitelist', []);
        if (in_array($ip, $whitelist)) {
            return ['allowed' => true];
        }
        
        // 1. 检查IP黑名单（永久封禁）
        $blacklist = $config->get('ip_blacklist', []);
        if (in_array($ip, $blacklist)) {
            return ['allowed' => false, 'reason' => 'IP已被永久封禁', 'code' => 403];
        }
        
        // 2. 检查临时封禁
        if ($this->isIPBanned($ip)) {
            return ['allowed' => false, 'reason' => 'IP已被封禁', 'code' => 403];
        }
        
        // 3. 管理API必须登录，未登录严格限流
        if ($isAdminApi && !$isLoggedIn) {
            if ($config->get('suspicious_detection_enabled', true)) {
                $this->incrementSuspiciousCount($ip);
            }
            
            if ($config->get('rate_limit_enabled', true)) {
                $rateCheck = $this->checkRateLimit($ip, 'guest', 
                    $config->get('guest_rate_limit', 30), 
                    $config->get('guest_rate_window', 60));
                    
                if (!$rateCheck['allowed']) {
                    if ($config->get('auto_ban_enabled', true) && 
                        $rateCheck['count'] > $config->get('auto_ban_threshold', 200)) {
                        $this->banIP($ip, $config->get('auto_ban_duration', 3600), 'unauthorized_api_abuse');
                    }
                    return ['allowed' => false, 'reason' => '请求过于频繁', 'code' => 429];
                }
            }
            return ['allowed' => true]; // 让认证中间件处理401
        }
        
        // 4. 检查请求体大小
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? 0;
        if ($contentLength > $config->get('max_body_size', 52428800)) {
            return ['allowed' => false, 'reason' => '请求体过大', 'code' => 413];
        }
        
        // 5. 高消耗API特殊限制
        if ($config->get('rate_limit_enabled', true) && $this->isHeavyApi($uri)) {
            $rateCheck = $this->checkRateLimit($ip, 'heavy', 
                $config->get('heavy_rate_limit', 10), 
                $config->get('heavy_rate_window', 60));
                
            if (!$rateCheck['allowed']) {
                return ['allowed' => false, 'reason' => '操作过于频繁，请稍后再试', 'code' => 429];
            }
        }
        
        // 6. 普通速率限制
        if ($config->get('rate_limit_enabled', true)) {
            $limit = $isLoggedIn ? $config->get('user_rate_limit', 120) : $config->get('guest_rate_limit', 30);
            $window = $isLoggedIn ? $config->get('user_rate_window', 60) : $config->get('guest_rate_window', 60);
            $rateCheck = $this->checkRateLimit($ip, $isLoggedIn ? 'user' : 'guest', $limit, $window);
            
            if (!$rateCheck['allowed']) {
                if ($config->get('auto_ban_enabled', true) && 
                    $rateCheck['count'] > $config->get('auto_ban_threshold', 200)) {
                    $this->banIP($ip, $config->get('auto_ban_duration', 3600), 'rate_limit_exceeded');
                }
                return ['allowed' => false, 'reason' => '请求过于频繁', 'code' => 429];
            }
        }
        
        // 7. 检查可疑请求
        if ($config->get('suspicious_detection_enabled', true)) {
            $suspiciousCheck = $this->checkSuspiciousRequest();
            if (!$suspiciousCheck['allowed']) {
                $this->incrementSuspiciousCount($ip);
                return $suspiciousCheck;
            }
        }
        
        return ['allowed' => true];
    }
    
    /**
     * 判断是否为高消耗API
     * @param string $uri 请求URI
     * @return bool 是否为高消耗API
     */
    private function isHeavyApi(string $uri): bool
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $heavyApis = $this->getConfig()->get('heavy_apis', []);
        
        foreach ($heavyApis as $api) {
            if (strpos($path, $api) === 0) return true;
        }
        return false;
    }
    
    /**
     * 检查登录尝试是否允许
     * 防止暴力破解攻击
     * 
     * @param string $username 用户名
     * @return array ['allowed' => bool, 'reason' => string, 'code' => int]
     */
    public function checkLoginAttempt(string $username): array
    {
        $config = $this->getConfig();
        $ip = $this->getClientIP();
        $key = 'login_' . md5($ip . '_' . $username);
        $data = $this->getRateLimitData($key);
        
        $now = time();
        $lockoutTime = $config->get('login_lockout_time', 300);
        $windowStart = $now - $lockoutTime;
        $data['attempts'] = array_filter($data['attempts'] ?? [], fn($t) => $t > $windowStart);
        
        $maxAttempts = $config->get('login_max_attempts', 5);
        if (count($data['attempts']) >= $maxAttempts) {
            $remaining = max(0, $lockoutTime - ($now - min($data['attempts'])));
            return ['allowed' => false, 'reason' => "登录尝试次数过多，请 {$remaining} 秒后再试", 'code' => 429];
        }
        
        return ['allowed' => true];
    }
    
    /**
     * 记录登录失败
     * 用于跟踪暴力破解尝试
     * 
     * @param string $username 用户名
     * @return void
     */
    public function recordLoginFailure(string $username): void
    {
        $ip = $this->getClientIP();
        $key = 'login_' . md5($ip . '_' . $username);
        $data = $this->getRateLimitData($key);
        
        $data['attempts'] = $data['attempts'] ?? [];
        $data['attempts'][] = time();
        $this->saveRateLimitData($key, $data);
        
        if (count($data['attempts']) >= 3) {
            $this->incrementSuspiciousCount($ip);
        }
        
        Logger::warning("登录失败: IP=$ip, username=$username");
    }
    
    /**
     * 清除登录失败记录
     * 登录成功后调用
     * 
     * @param string $username 用户名
     * @return void
     */
    public function clearLoginFailures(string $username): void
    {
        $ip = $this->getClientIP();
        $key = 'login_' . md5($ip . '_' . $username);
        $this->deleteRateLimitData($key);
    }
    
    /**
     * 检查上传速率限制
     * @return array ['allowed' => bool, 'count' => int, 'limit' => int]
     */
    public function checkUploadRate(): array
    {
        $config = $this->getConfig();
        $ip = $this->getClientIP();
        return $this->checkRateLimit($ip, 'upload', 
            $config->get('upload_rate_limit', 20), 
            $config->get('upload_rate_window', 60));
    }

    /**
     * 检查速率限制
     * 
     * @param string $ip IP地址
     * @param string $type 限制类型（guest/user/upload/heavy等）
     * @param int $limit 限制次数
     * @param int $window 时间窗口（秒）
     * @return array ['allowed' => bool, 'count' => int, 'limit' => int]
     */
    public function checkRateLimit(string $ip, string $type, int $limit, int $window): array
    {
        $key = "rate_{$type}_" . md5($ip);
        $data = $this->getRateLimitData($key);
        $now = time();
        
        $data['requests'] = array_filter($data['requests'] ?? [], fn($t) => $t > $now - $window);
        $count = count($data['requests']);
        
        if ($count >= $limit) {
            return ['allowed' => false, 'count' => $count, 'limit' => $limit];
        }
        
        $data['requests'][] = $now;
        $this->saveRateLimitData($key, $data);
        
        return ['allowed' => true, 'count' => $count + 1];
    }
    
    /**
     * 检查可疑请求
     * 检测路径遍历、恶意扫描工具等
     * 
     * @return array ['allowed' => bool, 'reason' => string, 'code' => int]
     */
    private function checkSuspiciousRequest(): array
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        
        // 路径遍历
        if (preg_match('/\.\.[\/\\\\]/', $uri) || preg_match('/\.\.[\/\\\\]/', urldecode($uri))) {
            return ['allowed' => false, 'reason' => '非法请求', 'code' => 400];
        }
        
        // 恶意扫描工具
        $badAgents = $this->getConfig()->get('bad_user_agents', []);
        foreach ($badAgents as $bad) {
            if (stripos($userAgent, $bad) !== false) {
                return ['allowed' => false, 'reason' => '请求被拒绝', 'code' => 403];
            }
        }
        
        return ['allowed' => true];
    }
    
    /**
     * 封禁IP地址
     * 
     * @param string $ip IP地址
     * @param int $duration 封禁时长（秒），默认1小时
     * @param string $reason 封禁原因
     * @return void
     */
    /**
     * 封禁IP地址
     * 
     * @param string $ip IP地址
     * @param int $duration 封禁时长（秒），默认1小时
     * @param string $reason 封禁原因
     * @return void
     */
    public function banIP(string $ip, int $duration = 3600, string $reason = ''): void
    {
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        $bans[$ip] = ['banned_at' => time(), 'expires_at' => time() + $duration, 'reason' => $reason];
        $this->saveJson($banFile, $bans);
        Logger::warning("IP封禁: $ip, 原因: $reason");
    }
    
    /**
     * 解除IP封禁
     * 
     * @param string $ip IP地址
     * @return void
     */
    public function unbanIP(string $ip): void
    {
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        unset($bans[$ip]);
        $this->saveJson($banFile, $bans);
    }
    
    /**
     * 检查IP是否被封禁
     * 自动清理过期的封禁记录
     * 
     * @param string $ip IP地址
     * @return bool 是否被封禁
     */
    public function isIPBanned(string $ip): bool
    {
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        
        if (!isset($bans[$ip])) return false;
        if ($bans[$ip]['expires_at'] < time()) {
            unset($bans[$ip]);
            $this->saveJson($banFile, $bans);
            return false;
        }
        return true;
    }
    
    /**
     * 获取所有被封禁的IP列表
     * 自动清理过期的封禁记录
     * 
     * @return array 封禁IP列表
     */
    public function getBannedIPs(): array
    {
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        $now = time();
        $bans = array_filter($bans, fn($b) => $b['expires_at'] > $now);
        $this->saveJson($banFile, $bans);
        return $bans;
    }
    
    /**
     * 增加可疑请求计数
     * 超过阈值自动封禁IP
     * 
     * @param string $ip IP地址
     * @return void
     */
    private function incrementSuspiciousCount(string $ip): void
    {
        $config = $this->getConfig();
        $key = 'suspicious_' . md5($ip);
        $data = $this->getRateLimitData($key);
        $now = time();
        
        $window = $config->get('suspicious_window', 300);
        $data['times'] = array_filter($data['times'] ?? [], fn($t) => $t > $now - $window);
        $data['times'][] = $now;
        
        // 超过阈值自动封禁
        $threshold = $config->get('suspicious_threshold', 20);
        if ($config->get('auto_ban_enabled', true) && count($data['times']) >= $threshold) {
            $this->banIP($ip, $config->get('auto_ban_duration', 3600), 'suspicious_requests');
            $data['times'] = [];
        }
        
        $this->saveRateLimitData($key, $data);
    }
    
    /**
     * 获取客户端真实IP地址
     * 支持CDN和代理环境
     * 
     * 检查顺序：
     * 1. Cloudflare: HTTP_CF_CONNECTING_IP
     * 2. 真实IP: HTTP_X_REAL_IP
     * 3. 转发IP: HTTP_X_FORWARDED_FOR
     * 4. 远程地址: REMOTE_ADDR
     * 
     * @return string IP地址，失败返回 '0.0.0.0'
     */
    public function getClientIP(): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];
                if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    // Normalize IPv6 localhost to IPv4
                    if ($ip === '::1') return '127.0.0.1';
                    return $ip;
                }
            }
        }
        return '0.0.0.0';
    }
    
    /**
     * 获取速率限制数据
     * 
     * @param string $key 数据键名
     * @return array 速率限制数据
     */
    private function getRateLimitData(string $key): array
    {
        $file = $this->storageDir . '/rate_' . $key . '.json';
        return $this->loadJson($file);
    }
    
    /**
     * 保存速率限制数据
     * 
     * @param string $key 数据键名
     * @param array $data 要保存的数据
     * @return void
     */
    private function saveRateLimitData(string $key, array $data): void
    {
        $file = $this->storageDir . '/rate_' . $key . '.json';
        $this->saveJson($file, $data);
    }
    
    /**
     * 删除速率限制数据
     * 
     * @param string $key 数据键名
     * @return void
     */
    private function deleteRateLimitData(string $key): void
    {
        $file = $this->storageDir . '/rate_' . $key . '.json';
        if (file_exists($file)) @unlink($file);
    }
    
    /**
     * 加载JSON文件
     * @param string $file 文件路径
     * @return array 解析后的数组，失败返回空数组
     */
    private function loadJson(string $file): array
    {
        if (!file_exists($file)) {
            return [];
        }
        
        $content = @file_get_contents($file);
        if ($content === false) {
            Logger::error("loadJson: 无法读取文件 $file");
            return [];
        }
        
        if (empty($content)) {
            return [];
        }
        
        $data = json_decode($content, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            Logger::error("loadJson: JSON解析失败 $file - " . json_last_error_msg());
            return [];
        }
        
        return is_array($data) ? $data : [];
    }
    
    /**
     * 保存JSON文件
     * @param string $file 文件路径
     * @param array $data 要保存的数据
     * @return bool 是否成功
     */
    private function saveJson(string $file, array $data): bool
    {
        $json = json_encode($data);
        if ($json === false) {
            Logger::error("saveJson: JSON编码失败 $file - " . json_last_error_msg());
            return false;
        }
        
        $result = @file_put_contents($file, $json, LOCK_EX);
        if ($result === false) {
            Logger::error("saveJson: 无法写入文件 $file");
            return false;
        }
        
        return true;
    }
    
    /**
     * 清理过期数据
     * @param int $maxAge 文件最大保留时间（秒），默认1小时
     * @return array 清理统计信息
     */
    public function cleanup(int $maxAge = 3600): array
    {
        $stats = [
            'rate_files_deleted' => 0,
            'expired_bans_removed' => 0,
            'total_files_before' => 0,
            'total_files_after' => 0,
        ];
        
        // 统计清理前的文件数
        $files = glob($this->storageDir . '/rate_*.json');
        if ($files === false) {
            Logger::error("cleanup: glob失败");
            $files = [];
        }
        $stats['total_files_before'] = count($files);
        
        // 1. 清理过期的速率限制文件
        $now = time();
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false) {
                Logger::warning("cleanup: 无法获取文件修改时间 $file");
                continue;
            }
            
            if ($mtime < $now - $maxAge) {
                if (@unlink($file)) {
                    $stats['rate_files_deleted']++;
                } else {
                    Logger::warning("cleanup: 无法删除文件 $file");
                }
            }
        }
        
        // 2. 清理过期的封禁记录
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        $originalCount = count($bans);
        
        $bans = array_filter($bans, fn($b) => isset($b['expires_at']) && $b['expires_at'] > $now);
        $stats['expired_bans_removed'] = $originalCount - count($bans);
        
        if ($stats['expired_bans_removed'] > 0) {
            $this->saveJson($banFile, $bans);
        }
        
        // 统计清理后的文件数
        $files = glob($this->storageDir . '/rate_*.json');
        $stats['total_files_after'] = ($files !== false) ? count($files) : 0;
        
        if ($stats['rate_files_deleted'] > 0 || $stats['expired_bans_removed'] > 0) {
            Logger::info("防火墙清理完成: 删除 {$stats['rate_files_deleted']} 个速率文件, 移除 {$stats['expired_bans_removed']} 个过期封禁");
        }
        
        return $stats;
    }
    
    /**
     * 深度清理 - 清理所有过期数据并整理文件
     * @return array 清理统计信息
     */
    public function deepCleanup(): array
    {
        $stats = [
            'rate_files_deleted' => 0,
            'expired_bans_removed' => 0,
            'empty_files_deleted' => 0,
            'total_size_freed' => 0,
        ];
        
        $now = time();
        
        // 1. 清理所有速率限制文件，检查内容是否过期
        $files = glob($this->storageDir . '/rate_*.json');
        if ($files === false) {
            Logger::error("deepCleanup: glob失败");
            $files = [];
        }
        
        foreach ($files as $file) {
            $size = @filesize($file);
            if ($size === false) {
                Logger::warning("deepCleanup: 无法获取文件大小 $file");
                $size = 0;
            }
            
            $data = $this->loadJson($file);
            
            // 检查文件是否为空或数据已过期
            $isEmpty = empty($data);
            $isExpired = false;
            
            if (!$isEmpty) {
                // 检查 requests 数组
                if (isset($data['requests']) && is_array($data['requests'])) {
                    $data['requests'] = array_filter($data['requests'], fn($t) => is_numeric($t) && $t > $now - 3600);
                    if (empty($data['requests'])) {
                        $isExpired = true;
                    }
                }
                
                // 检查 attempts 数组
                if (isset($data['attempts']) && is_array($data['attempts'])) {
                    $data['attempts'] = array_filter($data['attempts'], fn($t) => is_numeric($t) && $t > $now - 3600);
                    if (empty($data['attempts'])) {
                        $isExpired = true;
                    }
                }
                
                // 检查 times 数组
                if (isset($data['times']) && is_array($data['times'])) {
                    $data['times'] = array_filter($data['times'], fn($t) => is_numeric($t) && $t > $now - 3600);
                    if (empty($data['times'])) {
                        $isExpired = true;
                    }
                }
            }
            
            if ($isEmpty || $isExpired) {
                if (@unlink($file)) {
                    $stats['rate_files_deleted']++;
                    $stats['total_size_freed'] += $size;
                } else {
                    Logger::warning("deepCleanup: 无法删除文件 $file");
                }
            } else {
                // 更新文件内容，移除过期数据
                $this->saveJson($file, $data);
            }
        }
        
        // 2. 清理过期的封禁记录
        $banFile = $this->storageDir . '/banned_ips.json';
        $bans = $this->loadJson($banFile);
        $originalCount = count($bans);
        
        $bans = array_filter($bans, fn($b) => isset($b['expires_at']) && $b['expires_at'] > $now);
        $stats['expired_bans_removed'] = $originalCount - count($bans);
        
        if ($stats['expired_bans_removed'] > 0) {
            $this->saveJson($banFile, $bans);
        }
        
        Logger::info("防火墙深度清理完成: 删除 {$stats['rate_files_deleted']} 个文件, 移除 {$stats['expired_bans_removed']} 个封禁, 释放 " . round($stats['total_size_freed'] / 1024, 2) . " KB");
        
        return $stats;
    }
    
    /**
     * 获取防火墙统计信息
     * @return array 统计数据
     */
    public function getStats(): array
    {
        $files = glob($this->storageDir . '/rate_*.json');
        $rateFiles = ($files !== false) ? count($files) : 0;
        
        return [
            'banned_ips' => count($this->getBannedIPs()),
            'rate_files' => $rateFiles
        ];
    }
}
