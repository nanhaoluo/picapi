<?php

namespace App\Services;

/**
 * Portable policy for the admin security panel.
 *
 * It owns field metadata, normalization, and validation so controllers,
 * storage services, and UI clients share the same contract.
 */
class SecurityPanelPolicy
{
    public const MAX_IMPORT_BYTES = 65536;

    private const IPV4_CIDR_PATTERN = '/^(\d{1,3}(?:\.\d{1,3}){3})\/([0-9]|[12][0-9]|3[0-2])$/';
    private const IPV6_CIDR_PATTERN = '/^([0-9a-f:.]+)\/([0-9]|[1-9][0-9]|1[01][0-9]|12[0-8])$/i';

    private array $schema;

    public function __construct()
    {
        $this->schema = $this->buildSchema();
    }

    public function getDefaults(): array
    {
        $defaults = [];
        foreach ($this->schema as $key => $field) {
            $defaults[$key] = $field['default'];
        }
        return $defaults;
    }

    public function getSchema(): array
    {
        return $this->schema;
    }

    public function normalize(array $input, bool $partial = true): array
    {
        return $this->validate($input, $partial)['config'];
    }

    public function validate(array $input, bool $partial = true): array
    {
        $config = [];
        $errors = [];

        foreach ($input as $key => $value) {
            if (!isset($this->schema[$key])) {
                $errors[$key] = 'Unknown security setting';
                continue;
            }

            $field = $this->schema[$key];
            $normalized = $this->normalizeValue($key, $value, $field, $fieldErrors);
            if ($fieldErrors !== []) {
                $errors[$key] = implode('; ', $fieldErrors);
                continue;
            }

            $config[$key] = $normalized;
        }

        if (!$partial) {
            foreach ($this->schema as $key => $field) {
                if (!array_key_exists($key, $config)) {
                    $config[$key] = $field['default'];
                }
            }
        }

        return [
            'valid' => $errors === [],
            'config' => $config,
            'errors' => $errors,
        ];
    }

    public function importJson(string $json): array
    {
        if (strlen($json) > self::MAX_IMPORT_BYTES) {
            return [
                'valid' => false,
                'config' => [],
                'errors' => ['config' => 'Security config import is too large'],
            ];
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [
                'valid' => false,
                'config' => [],
                'errors' => ['config' => 'Security config JSON is invalid'],
            ];
        }

        if (isset($decoded['config']) && is_array($decoded['config'])) {
            $decoded = $decoded['config'];
        }

        return $this->validate($decoded, true);
    }

    public function exportPayload(array $config): array
    {
        return [
            'format' => 'picapi.security-panel.v1',
            'exported_at' => gmdate('c'),
            'config' => $this->normalize($config, false),
        ];
    }

    public function getClientSchema(): array
    {
        $fields = [];
        foreach ($this->schema as $key => $field) {
            $client = [
                'key' => $key,
                'type' => $field['type'],
                'label' => $field['label'],
                'group' => $field['group'],
                'default' => $field['default'],
                'portable' => true,
            ];
            foreach (['min', 'max', 'unit', 'subtype', 'max_items', 'max_length'] as $attr) {
                if (array_key_exists($attr, $field)) {
                    $client[$attr] = $field[$attr];
                }
            }
            $fields[] = $client;
        }

        return [
            'version' => 1,
            'max_import_bytes' => self::MAX_IMPORT_BYTES,
            'fields' => $fields,
        ];
    }

    private function normalizeValue(string $key, $value, array $field, ?array &$errors)
    {
        $errors = [];
        switch ($field['type']) {
            case 'int':
                if (is_string($value) && trim($value) === '') {
                    $errors[] = 'Value is required';
                    return null;
                }
                if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                    $errors[] = 'Value must be an integer';
                    return null;
                }
                $intValue = (int)$value;
                if ($intValue < $field['min'] || $intValue > $field['max']) {
                    $errors[] = "Value must be between {$field['min']} and {$field['max']}";
                }
                return $intValue;

            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;

            case 'list':
                $items = $this->coerceList($value);
                $items = array_values(array_unique(array_filter(array_map('trim', $items), static fn($item) => $item !== '')));
                $maxItems = (int)($field['max_items'] ?? 128);
                if (count($items) > $maxItems) {
                    $errors[] = "List can contain at most {$maxItems} items";
                    return [];
                }

                $clean = [];
                foreach ($items as $item) {
                    $itemErrors = $this->validateListItem($item, $field);
                    if ($itemErrors !== []) {
                        $errors[] = $item . ': ' . implode(', ', $itemErrors);
                        continue;
                    }
                    $clean[] = $item;
                }
                return $clean;
        }

        $errors[] = 'Unsupported field type';
        return null;
    }

    private function validateListItem(string $item, array $field): array
    {
        $errors = [];
        $maxLength = (int)($field['max_length'] ?? 128);
        if (strlen($item) > $maxLength) {
            $errors[] = "item length must be <= {$maxLength}";
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $item)) {
            $errors[] = 'control characters are not allowed';
        }

        switch ($field['subtype'] ?? 'string') {
            case 'ip':
                if (!$this->isIpOrCidr($item)) {
                    $errors[] = 'must be an IP address or CIDR range';
                }
                break;
            case 'cidr':
                if (!$this->isIpOrCidr($item)) {
                    $errors[] = 'must be an IP address or CIDR range';
                }
                break;
            case 'ua':
                if (strlen($item) < 2) {
                    $errors[] = 'keyword is too short';
                }
                if (preg_match('/[<>{}]/', $item)) {
                    $errors[] = 'unsafe pattern characters are not allowed';
                }
                break;
        }

        return $errors;
    }

    private function coerceList($value): array
    {
        if (is_array($value)) {
            return array_map(static fn($item) => is_scalar($item) ? (string)$item : '', $value);
        }

        if (is_string($value)) {
            return preg_split('/\r\n|\r|\n|,/', $value) ?: [];
        }

        return [];
    }

    private function isIpOrCidr(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP)) {
            return true;
        }

        if (preg_match(self::IPV4_CIDR_PATTERN, $value, $m)) {
            return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        if (preg_match(self::IPV6_CIDR_PATTERN, $value, $m)) {
            return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return false;
    }

    private function buildSchema(): array
    {
        return [
            'guest_rate_limit' => $this->intField('guest_rate_limit', 'Guest rate limit', 'Rate limits', 30, 1, 9999, 'req/min'),
            'guest_rate_window' => $this->intField('guest_rate_window', 'Guest rate window', 'Rate limits', 60, 1, 3600, 'seconds'),
            'user_rate_limit' => $this->intField('user_rate_limit', 'User rate limit', 'Rate limits', 120, 1, 9999, 'req/min'),
            'user_rate_window' => $this->intField('user_rate_window', 'User rate window', 'Rate limits', 60, 1, 3600, 'seconds'),
            'heavy_rate_limit' => $this->intField('heavy_rate_limit', 'Heavy API rate limit', 'Rate limits', 10, 1, 9999, 'req/min'),
            'heavy_rate_window' => $this->intField('heavy_rate_window', 'Heavy API window', 'Rate limits', 60, 1, 3600, 'seconds'),
            'upload_rate_limit' => $this->intField('upload_rate_limit', 'Upload rate limit', 'Rate limits', 20, 1, 9999, 'req/min'),
            'upload_rate_window' => $this->intField('upload_rate_window', 'Upload rate window', 'Rate limits', 60, 1, 3600, 'seconds'),
            'login_max_attempts' => $this->intField('login_max_attempts', 'Login max attempts', 'Login protection', 5, 1, 100, 'times'),
            'login_lockout_time' => $this->intField('login_lockout_time', 'Login lockout time', 'Login protection', 300, 30, 86400, 'seconds'),
            'auto_ban_threshold' => $this->intField('auto_ban_threshold', 'Auto-ban threshold', 'Auto ban', 200, 1, 99999, 'times'),
            'auto_ban_duration' => $this->intField('auto_ban_duration', 'Auto-ban duration', 'Auto ban', 3600, 60, 2592000, 'seconds'),
            'suspicious_threshold' => $this->intField('suspicious_threshold', 'Suspicious threshold', 'Detection', 20, 1, 99999, 'times'),
            'suspicious_window' => $this->intField('suspicious_window', 'Suspicious window', 'Detection', 300, 1, 86400, 'seconds'),
            'max_body_size' => $this->intField('max_body_size', 'Max request body', 'Request limits', 52428800, 1024, 104857600, 'bytes'),
            'token_validity_minutes' => $this->intField('token_validity_minutes', 'Token validity', 'Token settings', 15, 1, 30, 'minutes'),
            'cleanup_interval' => $this->intField('cleanup_interval', 'Cleanup interval', 'Cleanup', 3600, 60, 86400, 'seconds'),
            'cleanup_max_age' => $this->intField('cleanup_max_age', 'Cleanup max age', 'Cleanup', 3600, 60, 604800, 'seconds'),
            'heavy_apis' => $this->listField('heavy_apis', 'Heavy APIs', 'Rate limits', [
                '/api/admin/images/refresh',
                '/api/admin/images/upload',
                '/api/admin/compression/scan',
                '/api/admin/compression/process',
                '/api/admin/uploads/complete',
                '/api/admin/images/enhance',
                '/api/admin/images/replace',
            ], 'string', 64, 160),
            'bad_user_agents' => $this->listField('bad_user_agents', 'Bad user agents', 'Detection', [
                'sqlmap', 'nikto', 'nmap', 'masscan', 'zgrab',
                'gobuster', 'dirbuster', 'acunetix', 'nessus',
            ], 'ua', 128, 80),
            'ip_whitelist' => $this->listField('ip_whitelist', 'IP whitelist', 'IP rules', [], 'ip', 256, 64),
            'ip_blacklist' => $this->listField('ip_blacklist', 'IP blacklist', 'IP rules', [], 'ip', 256, 64),
            'trusted_cdn_ips' => $this->listField('trusted_cdn_ips', 'Trusted CDN ranges', 'CDN', [], 'cidr', 256, 64),
            'enabled' => $this->boolField('enabled', 'Firewall enabled', 'Switches', true),
            'rate_limit_enabled' => $this->boolField('rate_limit_enabled', 'Rate limit enabled', 'Switches', true),
            'auto_ban_enabled' => $this->boolField('auto_ban_enabled', 'Auto-ban enabled', 'Switches', true),
            'suspicious_detection_enabled' => $this->boolField('suspicious_detection_enabled', 'Suspicious detection enabled', 'Switches', true),
            'cleanup_enabled' => $this->boolField('cleanup_enabled', 'Cleanup enabled', 'Cleanup', true),
            'cleanup_deep_mode' => $this->boolField('cleanup_deep_mode', 'Deep cleanup', 'Cleanup', false),
            'cdn_mode' => $this->boolField('cdn_mode', 'CDN mode', 'CDN', false),
        ];
    }

    private function intField(string $key, string $label, string $group, int $default, int $min, int $max, string $unit): array
    {
        return compact('key', 'label', 'group') + [
            'type' => 'int',
            'default' => $default,
            'min' => $min,
            'max' => $max,
            'unit' => $unit,
        ];
    }

    private function boolField(string $key, string $label, string $group, bool $default): array
    {
        return compact('key', 'label', 'group') + [
            'type' => 'bool',
            'default' => $default,
        ];
    }

    private function listField(string $key, string $label, string $group, array $default, string $subtype, int $maxItems, int $maxLength): array
    {
        return compact('key', 'label', 'group') + [
            'type' => 'list',
            'default' => $default,
            'subtype' => $subtype,
            'max_items' => $maxItems,
            'max_length' => $maxLength,
        ];
    }
}
