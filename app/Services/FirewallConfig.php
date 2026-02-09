<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 防火墙配置管理服务
 */
class FirewallConfig
{
    private static ?FirewallConfig $instance = null;
    private string $configFile;
    
    /** @var array|null In-memory config cache */
    private ?array $configCache = null;
    
    // 默认配置
    private array $defaults = [
        // 速率限制
        'guest_rate_limit' => 30,
        'guest_rate_window' => 60,
        'user_rate_limit' => 120,
        'user_rate_window' => 60,
        'heavy_rate_limit' => 10,
        'heavy_rate_window' => 60,
        'upload_rate_limit' => 20,
        'upload_rate_window' => 60,
        
        // 登录保护
        'login_max_attempts' => 5,
        'login_lockout_time' => 300,
        
        // 自动封禁
        'auto_ban_threshold' => 200,
        'auto_ban_duration' => 3600,
        'suspicious_threshold' => 20,
        'suspicious_window' => 300,
        
        // 请求限制
        'max_body_size' => 52428800, // 50MB
        
        // 安全令牌有效期（分钟）
        'token_validity_minutes' => 30,
        
        // 自动清理配置
        'cleanup_enabled' => true, // 是否启用自动清理
        'cleanup_interval' => 3600, // 清理间隔（秒），默认1小时
        'cleanup_max_age' => 3600, // 文件最大保留时间（秒），默认1小时
        'cleanup_deep_mode' => false, // 是否启用深度清理模式
        
        // 高消耗API列表
        'heavy_apis' => [
            '/api/admin/images/refresh',
            '/api/admin/images/upload',
            '/api/admin/compression/scan',
            '/api/admin/compression/process',
            '/api/admin/uploads/complete',
            '/api/admin/images/enhance',
            '/api/admin/images/replace',
        ],
        
        // 恶意UA列表
        'bad_user_agents' => [
            'sqlmap', 'nikto', 'nmap', 'masscan', 'zgrab', 
            'gobuster', 'dirbuster', 'acunetix', 'nessus'
        ],
        
        // IP白名单（不受限制）
        'ip_whitelist' => [],
        
        // IP黑名单（永久封禁）
        'ip_blacklist' => [],
        
        // 功能开关
        'enabled' => true,
        'rate_limit_enabled' => true,
        'auto_ban_enabled' => true,
        'suspicious_detection_enabled' => true,
    ];
    
    public function __construct()
    {
        $this->configFile = __DIR__ . '/../../storage/firewall_config.json';
    }
    
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 获取完整配置（带内存缓存）
     */
    public function getConfig(): array
    {
        if ($this->configCache !== null) {
            return $this->configCache;
        }
        
        $saved = $this->loadConfig();
        $this->configCache = array_merge($this->defaults, $saved);
        return $this->configCache;
    }
    
    /**
     * 获取单个配置项
     */
    public function get(string $key, $default = null)
    {
        $config = $this->getConfig();
        return $config[$key] ?? $default ?? ($this->defaults[$key] ?? null);
    }
    
    /**
     * 设置配置项
     */
    public function set(string $key, $value): void
    {
        $config = $this->loadConfig();
        $config[$key] = $value;
        $config['updated_at'] = time();
        $this->saveConfig($config);
        $this->configCache = null;
    }
    
    /**
     * 批量更新配置
     */
    public function update(array $updates): void
    {
        $config = $this->loadConfig();
        
        // 只允许更新已知的配置项
        foreach ($updates as $key => $value) {
            if (array_key_exists($key, $this->defaults)) {
                // 类型验证
                $config[$key] = $this->validateValue($key, $value);
            }
        }
        
        $config['updated_at'] = time();
        $this->saveConfig($config);
        $this->configCache = null;
        
        Logger::info('防火墙配置已更新: ' . json_encode(array_keys($updates)));
    }
    
    /**
     * 重置为默认配置
     */
    public function reset(): void
    {
        if (file_exists($this->configFile)) {
            @unlink($this->configFile);
        }
        $this->configCache = null;
        Logger::info('防火墙配置已重置为默认值');
    }
    
    /**
     * 获取默认配置
     */
    public function getDefaults(): array
    {
        return $this->defaults;
    }
    
    /**
     * 验证配置值类型
     */
    private function validateValue(string $key, $value)
    {
        $default = $this->defaults[$key] ?? null;
        
        if (is_int($default)) {
            return (int) $value;
        } elseif (is_bool($default)) {
            return (bool) $value;
        } elseif (is_array($default)) {
            return is_array($value) ? $value : $default;
        } elseif (is_string($default)) {
            return (string) $value;
        }
        
        return $value;
    }
    
    /**
     * 加载配置
     * 
     * @return array 配置数组
     */
    private function loadConfig(): array
    {
        if (!file_exists($this->configFile)) {
            return [];
        }
        
        $content = @file_get_contents($this->configFile);
        if ($content === false) {
            Logger::error("Failed to read firewall config file: {$this->configFile}");
            return [];
        }
        
        $data = @json_decode($content, true);
        if (!is_array($data)) {
            Logger::warning("Invalid JSON in firewall config file: {$this->configFile}");
            return [];
        }
        
        return $data;
    }
    
    /**
     * 保存配置
     * 
     * @param array $config 配置数组
     */
    private function saveConfig(array $config): void
    {
        $json = json_encode($config, JSON_PRETTY_PRINT);
        if ($json === false) {
            Logger::error("Failed to encode firewall config to JSON");
            return;
        }
        
        $result = @file_put_contents($this->configFile, $json, LOCK_EX);
        if ($result === false) {
            Logger::error("Failed to write firewall config file: {$this->configFile}");
        }
    }
    
    /**
     * 导出配置（用于备份）
     */
    public function export(): string
    {
        return json_encode($this->getConfig(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
    
    /**
     * 导入配置
     */
    public function import(string $json): bool
    {
        $config = json_decode($json, true);
        if (!$config || !is_array($config)) {
            return false;
        }
        
        $this->update($config);
        return true;
    }
}
