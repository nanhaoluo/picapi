<?php

namespace App\Services;

use App\Core\Logger;

/**
 * Persistent firewall/security-panel configuration service.
 */
class FirewallConfig
{
    private static ?FirewallConfig $instance = null;

    private string $configFile;
    private SecurityPanelPolicy $policy;
    private array $defaults;

    /** @var array|null */
    private ?array $configCache = null;

    public function __construct()
    {
        $this->configFile = __DIR__ . '/../../storage/firewall_config.json';
        $this->policy = new SecurityPanelPolicy();
        $this->defaults = $this->policy->getDefaults();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConfig(): array
    {
        if ($this->configCache !== null) {
            return $this->configCache;
        }

        $saved = $this->loadConfig();
        $this->configCache = $this->policy->normalize(array_merge($this->defaults, $saved), false);
        return $this->configCache;
    }

    public function get(string $key, $default = null)
    {
        $config = $this->getConfig();
        return $config[$key] ?? $default ?? ($this->defaults[$key] ?? null);
    }

    public function set(string $key, $value): void
    {
        $validation = $this->policy->validate([$key => $value], true);
        if (!$validation['valid']) {
            throw new \InvalidArgumentException($validation['errors'][$key] ?? 'Invalid firewall config value');
        }

        $config = $this->loadConfig();
        $config[$key] = $validation['config'][$key];
        $config['updated_at'] = time();
        $this->saveConfig($config);
        $this->configCache = null;
    }

    public function update(array $updates): void
    {
        $validation = $this->policy->validate($updates, true);
        if (!$validation['valid']) {
            Logger::security('firewall_config_validation_failed', ['errors' => $validation['errors']]);
            throw new \InvalidArgumentException(json_encode($validation['errors'], JSON_UNESCAPED_UNICODE));
        }

        $config = array_merge($this->loadConfig(), $validation['config']);
        $config['updated_at'] = time();
        $this->saveConfig($config);
        $this->configCache = null;

        Logger::info('Firewall config updated: ' . json_encode(array_keys($validation['config'])));
    }

    public function reset(): void
    {
        if (file_exists($this->configFile)) {
            @unlink($this->configFile);
        }
        $this->configCache = null;
        Logger::info('Firewall config reset to defaults');
    }

    public function getDefaults(): array
    {
        return $this->defaults;
    }

    public function getSchema(): array
    {
        return $this->policy->getClientSchema();
    }

    public function validate(array $updates, bool $partial = true): array
    {
        return $this->policy->validate($updates, $partial);
    }

    public function export(): string
    {
        return json_encode($this->policy->exportPayload($this->getConfig()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public function import(string $json): bool
    {
        $validation = $this->policy->importJson($json);
        if (!$validation['valid']) {
            Logger::security('firewall_config_import_rejected', ['errors' => $validation['errors']]);
            return false;
        }

        $this->update($validation['config']);
        return true;
    }

    private function loadConfig(): array
    {
        if (!file_exists($this->configFile)) {
            return [];
        }

        $content = @file_get_contents($this->configFile);
        if ($content === false) {
            Logger::error("Read firewall config failed: {$this->configFile}");
            return [];
        }

        $data = @json_decode($content, true);
        if (!is_array($data)) {
            Logger::warning("Firewall config JSON is invalid: {$this->configFile}");
            return [];
        }

        if (isset($data['config']) && is_array($data['config'])) {
            $data = $data['config'];
        }

        return $this->policy->normalize($data, true);
    }

    private function saveConfig(array $config): void
    {
        $dir = dirname($this->configFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $normalized = $this->policy->normalize($config, true);
        if (isset($config['updated_at'])) {
            $normalized['updated_at'] = (int)$config['updated_at'];
        }

        $json = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            Logger::error('Encode firewall config JSON failed');
            return;
        }

        $result = @file_put_contents($this->configFile, $json, LOCK_EX);
        if ($result === false) {
            Logger::error("Write firewall config failed: {$this->configFile}");
        }
    }
}
