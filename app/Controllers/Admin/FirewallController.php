<?php

namespace App\Controllers\Admin;

use App\Core\Firewall;
use App\Core\Logger;
use App\Core\Request;
use App\Core\SecurityMiddleware;
use App\Models\User;
use App\Services\AdminSecurityGateway;
use App\Services\AdminDeviceCertificate;
use App\Services\CryptoService;
use App\Services\FirewallConfig;
use App\Services\SecurityToken;

class FirewallController extends BaseController
{
    public function getStats()
    {
        return $this->json(['stats' => Firewall::getInstance()->getStats()]);
    }

    public function getBannedIPs()
    {
        return $this->json(['banned_ips' => Firewall::getInstance()->getBannedIPs()]);
    }

    public function reportSecurityViolation()
    {
        $data = $this->readJsonBody();
        $type = trim((string)($data['type'] ?? 'unknown'));
        $details = $data['details'] ?? [];
        $timestamp = (int)($data['timestamp'] ?? 0);

        if ($type === '' || strlen($type) > 64) {
            $type = 'unknown';
        }

        if (!is_array($details)) {
            $details = ['value' => mb_substr((string)$details, 0, 500)];
        }

        Logger::security('admin_client_violation', [
            'type' => $type,
            'details' => $this->limitViolationDetails($details),
            'client_timestamp' => $timestamp,
            'user_id' => $_SESSION['user_id'] ?? null,
            'ip' => SecurityMiddleware::getClientIp(),
            'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200),
        ]);

        return $this->json(['success' => true]);
    }

    public function banIP()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $data = $this->readClientPayload();
        if ($data === null) {
            return;
        }
        $ip = trim((string)($data['ip'] ?? ''));
        $reason = trim((string)($data['reason'] ?? 'Manual Ban'));
        $duration = isset($data['duration']) ? (int)$data['duration'] : 3600;
        $duration = max(60, min($duration, 30 * 86400));

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return $this->json(['error' => 'Invalid IP'], 400);
        }

        Firewall::getInstance()->banIP($ip, $duration, $reason);
        return $this->json(['success' => true]);
    }

    public function unbanIP()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $data = $this->readClientPayload();
        if ($data === null) {
            return;
        }
        $ip = trim((string)($data['ip'] ?? ''));

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return $this->json(['error' => 'Invalid IP'], 400);
        }

        Firewall::getInstance()->unbanIP($ip);
        return $this->json(['success' => true]);
    }

    public function getAccessControlBatch()
    {
        $data = $this->readClientPayload();
        if ($data === null) {
            return;
        }
        if (!$this->requireSecurityToken(true)) {
            return;
        }
        $requests = $data['requests'] ?? [];

        if (!is_array($requests) || empty($requests)) {
            return $this->json(['error' => 'Invalid request list'], 400);
        }

        $result = [];
        $firewall = Firewall::getInstance();
        $configService = FirewallConfig::getInstance();

        foreach ($requests as $req) {
            try {
                switch ($req) {
                    case 'config':
                        $result['config'] = [
                            'config' => $configService->getConfig(),
                            'defaults' => $configService->getDefaults(),
                            'schema' => $configService->getSchema(),
                        ];
                        break;
                    case 'stats':
                        $result['stats'] = $firewall->getStats();
                        break;
                    case 'banned_ips':
                        $result['banned_ips'] = $firewall->getBannedIPs();
                        break;
                    default:
                        $result[$req] = ['error' => 'Unknown request type'];
                }
            } catch (\Throwable $e) {
                Logger::error("Access control batch item failed: {$req} - " . $e->getMessage());
                $result[$req] = ['error' => 'Request failed'];
            }
        }

        return $this->json([
            'success' => true,
            'data' => $result,
            'timestamp' => time(),
        ]);
    }

    public function getFirewallConfig()
    {
        if (!$this->requireSecurityToken(true, null, false)) {
            return;
        }

        $configService = FirewallConfig::getInstance();
        return $this->json([
            'success' => true,
            'config' => $configService->getConfig(),
            'defaults' => $configService->getDefaults(),
            'schema' => $configService->getSchema(),
        ]);
    }

    public function generateSecurityToken()
    {
        $this->checkAuth();
        $gateway = new AdminSecurityGateway();
        $secureCheck = $gateway->verifySignedRequest(true, false);
        if (!$secureCheck['valid']) {
            return $this->json([
                'error' => 'Security handshake verification failed',
                'reasons' => $secureCheck['errors'],
            ], 403);
        }

        $firewall = Firewall::getInstance();
        $ip = $firewall->getClientIP();
        $rateCheck = $firewall->checkRateLimit($ip, 'token_generation', 10, 60);
        if (empty($rateCheck['allowed'])) {
            Logger::warning('Security token generation rate limit exceeded: ' . $ip);
            return $this->json(['error' => 'Token generation is too frequent'], 429);
        }

        $input = $this->readClientPayload();
        if ($input === null) {
            return;
        }
        $isClientEncrypted = $this->isClientEncryptedRequest();

        $clientInfo = [
            'ip' => $ip,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $this->resolveFingerprint($input),
            'device_info' => is_array($input['device_info'] ?? null) ? $input['device_info'] : [],
            'cert_info' => is_array($input['cert_info'] ?? null) ? $input['cert_info'] : [],
        ];

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $username = (string)($_SESSION['username'] ?? '');
        if ($userId <= 0) {
            Logger::error('Generate security token failed: missing session user id');
            return $this->json(['error' => 'User not logged in'], 401);
        }

        try {
            if (!empty($input['device_cert']) && is_array($input['device_cert'])) {
                (new AdminDeviceCertificate())->register($userId, $input['device_cert']);
            }
            [$validityMinutes, $validitySeconds] = $this->getTokenValidity();
            $tokenService = SecurityToken::getInstance();
            $result = $tokenService->generateToken($clientInfo, $userId, $username, $validitySeconds);
            if (empty($result['token'])) {
                Logger::error('Generate security token failed: empty token result');
                return $this->json(['error' => 'Token generation failed'], 500);
            }

            $charMap = $tokenService->generateCharMap();

            return $this->json([
                'success' => true,
                'token' => $result['token'],
                'token_id' => $result['token_id'] ?? '',
                'expires_at' => $result['expires_at'] ?? 0,
                'expires_in' => $result['expires_in'] ?? 0,
                'issued_at' => $result['issued_at'] ?? time(),
                'validity_minutes' => $validityMinutes,
                'client_encrypted' => $isClientEncrypted,
                'char_map' => $charMap,
                'client_info' => $this->formatClientInfo($clientInfo),
                'binding_info' => $result['binding_info'] ?? [],
                'encryption_info' => $this->getEncryptionInfo($isClientEncrypted),
            ]);
        } catch (\Throwable $e) {
            Logger::error('Generate security token exception: ' . $e->getMessage(), [
                'user_id' => $userId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return $this->json(['error' => 'Token generation failed'], 500);
        }
    }

    public function renewSecurityToken()
    {
        $this->checkAuth();

        $firewall = Firewall::getInstance();
        $ip = $firewall->getClientIP();
        $rateCheck = $firewall->checkRateLimit($ip, 'token_renewal', 20, 60);
        if (empty($rateCheck['allowed'])) {
            Logger::warning('Security token renewal rate limit exceeded: ' . $ip);
            return $this->json(['error' => 'Token renewal is too frequent'], 429);
        }

        $input = $this->readClientPayload();
        if ($input === null) {
            return;
        }
        $isClientEncrypted = $this->isClientEncryptedRequest();
        $oldToken = (string)($input['token'] ?? $_POST['token'] ?? '');

        if ($oldToken === '') {
            return $this->json(['error' => 'Missing token'], 400);
        }

        if (!$this->requireSecurityToken(true, $oldToken, true)) {
            return;
        }

        $clientInfo = [
            'ip' => $ip,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $this->resolveFingerprint($input),
            'device_info' => is_array($input['device_info'] ?? null) ? $input['device_info'] : [],
            'cert_info' => is_array($input['cert_info'] ?? null) ? $input['cert_info'] : [],
        ];

        try {
            [$validityMinutes, $validitySeconds] = $this->getTokenValidity();
            $tokenService = SecurityToken::getInstance();
            $result = $tokenService->renewToken(
                $oldToken,
                $clientInfo,
                (int)($_SESSION['user_id'] ?? 0),
                (string)($_SESSION['username'] ?? ''),
                $validitySeconds
            );

            if (empty($result['success'])) {
                return $this->json([
                    'error' => 'Token renewal failed',
                    'reason' => $result['reason'] ?? 'unknown',
                ], 401);
            }

            $charMap = $tokenService->generateCharMap();

            return $this->json([
                'success' => true,
                'token' => $result['token'] ?? '',
                'token_id' => $result['token_id'] ?? '',
                'expires_at' => $result['expires_at'] ?? 0,
                'expires_in' => $result['expires_in'] ?? 0,
                'issued_at' => $result['issued_at'] ?? time(),
                'validity_minutes' => $validityMinutes,
                'client_encrypted' => $isClientEncrypted,
                'char_map' => $charMap,
                'client_info' => $this->formatClientInfo($clientInfo),
                'binding_info' => $result['binding_info'] ?? [],
                'encryption_info' => $this->getEncryptionInfo($isClientEncrypted),
            ]);
        } catch (\Throwable $e) {
            Logger::error('Renew security token exception: ' . $e->getMessage());
            return $this->json(['error' => 'Token renewal failed'], 500);
        }
    }

    public function verifySecurityToken()
    {
        $this->checkAuth();

        $input = $this->readClientPayload();
        if ($input === null) {
            return;
        }
        $token = (string)($input['token'] ?? $_POST['token'] ?? '');

        if ($token === '') {
            return $this->json(['error' => 'Missing token'], 400);
        }

        $clientInfo = [
            'ip' => Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $this->resolveFingerprint($input),
        ];

        try {
            return $this->json(SecurityToken::getInstance()->verifyToken($token, $clientInfo));
        } catch (\Throwable $e) {
            Logger::error('Verify security token exception: ' . $e->getMessage());
            return $this->json(['valid' => false, 'error' => 'Token verification failed'], 500);
        }
    }

    public function revokeSecurityToken()
    {
        $this->checkAuth();

        $input = $this->readClientPayload();
        if ($input === null) {
            return;
        }
        $token = (string)($input['token'] ?? $input['token_id'] ?? $_POST['token'] ?? '');

        if ($token === '') {
            return $this->json(['error' => 'Missing token'], 400);
        }

        try {
            SecurityToken::getInstance()->revokeToken($token);
            return $this->json(['success' => true]);
        } catch (\Throwable $e) {
            Logger::error('Revoke security token exception: ' . $e->getMessage());
            return $this->json(['error' => 'Token revoke failed'], 500);
        }
    }

    public function updateFirewallConfig()
    {
        $data = $this->readClientPayload();
        if ($data === null) {
            return;
        }
        if (!$this->requireSecurityToken(true)) {
            return;
        }
        if (empty($data) || !is_array($data)) {
            return $this->json(['error' => 'Invalid config data'], 400);
        }

        $configService = FirewallConfig::getInstance();
        $validation = $configService->validate($data, true);
        if (!$validation['valid']) {
            Logger::security('firewall_config_update_rejected', [
                'errors' => $validation['errors'],
                'user_id' => $_SESSION['user_id'] ?? null,
                'ip' => SecurityMiddleware::getClientIp(),
            ]);
            return $this->json([
                'error' => 'Invalid security config',
                'errors' => $validation['errors'],
            ], 422);
        }

        $configService->update($validation['config']);
        Logger::info('Firewall config updated: ' . json_encode(array_keys($data)));

        return $this->json([
            'success' => true,
            'message' => 'Config updated',
            'config' => $configService->getConfig(),
            'schema' => $configService->getSchema(),
        ]);
    }

    public function resetFirewallConfig()
    {
        if (!$this->requireSecurityToken(true, null, false)) {
            return;
        }

        $configService = FirewallConfig::getInstance();
        $configService->reset();
        Logger::info('Firewall config reset to defaults');

        return $this->json([
            'success' => true,
            'message' => 'Config reset',
            'config' => $configService->getConfig(),
            'schema' => $configService->getSchema(),
        ]);
    }

    public function exportFirewallConfig()
    {
        if (!$this->requireSecurityToken(true, null, false)) {
            return;
        }

        $configService = FirewallConfig::getInstance();
        $payload = json_decode($configService->export(), true);
        return $this->json([
            'success' => true,
            'config' => $payload['config'] ?? $configService->getConfig(),
            'export' => $payload,
            'schema' => $configService->getSchema(),
        ]);
    }

    public function importFirewallConfig()
    {
        $data = $this->readClientPayload();
        if ($data === null) {
            return;
        }
        if (!$this->requireSecurityToken(true)) {
            return;
        }
        $configJson = (string)($data['config'] ?? '');

        if ($configJson === '') {
            return $this->json(['error' => 'Missing config data'], 400);
        }

        $configService = FirewallConfig::getInstance();
        $validation = $configService->validate((json_decode($configJson, true)['config'] ?? json_decode($configJson, true) ?? []), true);
        if (!$validation['valid'] || !$configService->import($configJson)) {
            Logger::security('firewall_config_import_rejected', [
                'errors' => $validation['errors'] ?? ['config' => 'Invalid config format'],
                'user_id' => $_SESSION['user_id'] ?? null,
                'ip' => SecurityMiddleware::getClientIp(),
            ]);
            return $this->json([
                'error' => 'Invalid config format',
                'errors' => $validation['errors'] ?? [],
            ], 422);
        }

        Logger::info('Firewall config imported');
        return $this->json([
            'success' => true,
            'message' => 'Config imported',
            'config' => $configService->getConfig(),
            'schema' => $configService->getSchema(),
        ]);
    }

    private function readJsonBody(): array
    {
        $data = json_decode(Request::getRawBody(), true);
        return is_array($data) ? $data : [];
    }

    private function limitViolationDetails(array $details): array
    {
        $safe = [];
        foreach (array_slice($details, 0, 20, true) as $key => $value) {
            $safeKey = mb_substr((string)$key, 0, 64);
            if (is_scalar($value) || $value === null) {
                $safe[$safeKey] = mb_substr((string)$value, 0, 500);
            } elseif (is_array($value)) {
                $safe[$safeKey] = mb_substr(json_encode($value, JSON_UNESCAPED_UNICODE) ?: '', 0, 500);
            } else {
                $safe[$safeKey] = get_debug_type($value);
            }
        }
        return $safe;
    }

    private function readClientPayload(): ?array
    {
        $rawData = $this->readJsonBody();
        $isClientEncrypted = $this->isClientEncryptedRequest();
        $hasSessionEncryptedFields = isset($rawData['iv'], $rawData['ciphertext'], $rawData['tag']);

        if (!$isClientEncrypted && !$hasSessionEncryptedFields) {
            return $rawData;
        }

        if ($hasSessionEncryptedFields) {
            $aesKeyB64 = (string)($_SESSION['aes_session_key'] ?? '');
            $aesKey = base64_decode($aesKeyB64, true);
            if ($aesKey === false || strlen($aesKey) !== 32) {
                Logger::warning('Client encrypted request missing server session AES key');
                $this->json(['error' => 'Encrypted session is not established'], 400);
                return null;
            }
            $plaintext = CryptoService::decryptRequest($rawData, $aesKey);
            if ($plaintext === false) {
                Logger::warning('Client session encrypted payload decrypt failed');
                $this->json(['error' => 'Client encrypted payload decrypt failed'], 400);
                return null;
            }
            $decoded = json_decode($plaintext, true);
            if (!is_array($decoded)) {
                Logger::warning('Client session encrypted payload JSON decode failed');
                $this->json(['error' => 'Client encrypted payload decrypt failed'], 400);
                return null;
            }
            return $decoded;
        }

        Logger::warning('Client encrypted request missing encrypted payload fields');
        $this->json(['error' => 'Invalid encrypted payload'], 400);
        return null;
    }

    private function isClientEncryptedRequest(): bool
    {
        return ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') === '1';
    }

    private function resolveFingerprint(array $input): string
    {
        $fromInput = (string)($input['fingerprint'] ?? $_POST['fingerprint'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/i', $fromInput)) {
            return strtolower($fromInput);
        }

        return (new AdminSecurityGateway())->clientFingerprintFromHeader();
    }

    private function getTokenValidity(): array
    {
        $validityMinutes = (int)FirewallConfig::getInstance()->get('token_validity_minutes', 30);
        $maxMinutes = max(1, (int)(SecurityToken::MAX_VALIDITY / 60));
        $validityMinutes = max(1, min($maxMinutes, $validityMinutes));
        return [$validityMinutes, $validityMinutes * 60];
    }

    private function formatClientInfo(array $clientInfo): array
    {
        $ua = (string)($clientInfo['user_agent'] ?? '');
        return [
            'ip' => (string)($clientInfo['ip'] ?? ''),
            'ua' => substr($ua, 0, 100) . (strlen($ua) > 100 ? '...' : ''),
            'fingerprint' => (string)($clientInfo['fingerprint'] ?? ''),
        ];
    }

    private function getEncryptionInfo(bool $isClientEncrypted): array
    {
        return [
            'algorithm' => 'AES-256-GCM',
            'key_derivation' => 'PBKDF2-SHA256',
            'signature' => 'HMAC-SHA256',
            'client_layer' => $isClientEncrypted ? 'AES-256-GCM' : 'None',
            'transport_layer' => ($_SERVER['HTTPS'] ?? '') === 'on' ? 'TLS/SSL' : 'None',
        ];
    }
}
