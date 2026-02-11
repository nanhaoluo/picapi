<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 高安全性令牌服务
 * 多层加密 + 多重验证 + 防重放攻击
 */
class SecurityToken
{
    private static ?SecurityToken $instance = null;
    private string $storageDir;
    private string $masterKey;
    private string $hmacKey;
    private string $encryptionKey;
    
    const DEFAULT_VALIDITY = 1800; // 默认30分钟
    const MIN_VALIDITY = 60;       // 最小1分钟
    const MAX_VALIDITY = 1800;     // 最大30分钟
    const ALGORITHM = 'aes-256-gcm';
    
    public function __construct()
    {
        // Default storage directory
        $defaultDir = __DIR__ . '/../../storage/tokens';
        
        // Try to create/use default directory
        if (!is_dir($defaultDir)) {
            @mkdir($defaultDir, 0755, true);
        }
        
        // Check if writable, if not, fallback to temp dir
        if (is_dir($defaultDir) && is_writable($defaultDir)) {
            $this->storageDir = $defaultDir;
        } else {
            // Fallback to system temp directory
            $tempDir = sys_get_temp_dir() . '/picapi_tokens';
            if (!is_dir($tempDir)) {
                @mkdir($tempDir, 0755, true);
            }
            $this->storageDir = $tempDir;
            Logger::warning("Token storage directory not writable ($defaultDir), using fallback: $tempDir");
        }
        
        // 主密钥
        $keyFile = dirname($this->storageDir) . '/.secret_key';
        
        // If using fallback, store key in temp dir too to avoid permission issues
        if ($this->storageDir !== $defaultDir) {
            $keyFile = $this->storageDir . '/.secret_key';
        }

        if (file_exists($keyFile)) {
            $content = @file_get_contents($keyFile);
            if ($content === false) {
                Logger::error("Failed to read secret key file: $keyFile");
                // 生成新密钥（256位）
                $this->masterKey = bin2hex(random_bytes(64));
            } else {
                $content = trim($content);
                // 验证密钥长度（必须是128个十六进制字符 = 512位）
                if (strlen($content) < 128) {
                    Logger::warning("Secret key too short (" . strlen($content) . " chars), regenerating 512-bit key");
                    $this->masterKey = bin2hex(random_bytes(64));
                    $result = @file_put_contents($keyFile, $this->masterKey);
                    if ($result === false) {
                        Logger::error("Failed to upgrade secret key file: $keyFile");
                    } else {
                        @chmod($keyFile, 0600);
                        Logger::info("Secret key upgraded to 512-bit");
                    }
                } else {
                    $this->masterKey = $content;
                }
            }
        } else {
            // 生成512位主密钥（64字节 = 128个十六进制字符）
            $this->masterKey = bin2hex(random_bytes(64));
            $result = @file_put_contents($keyFile, $this->masterKey);
            if ($result === false) {
                Logger::error("Failed to write secret key file: $keyFile");
            } else {
                @chmod($keyFile, 0600);
                Logger::info("Generated new 512-bit secret key");
            }
        }
        
        // 派生子密钥
        $this->encryptionKey = hash_pbkdf2('sha256', $this->masterKey, 'enc_salt_v3', 5000, 32, true);
        $this->hmacKey = hash_pbkdf2('sha256', $this->masterKey, 'hmac_salt_v3', 5000, 32, true);
    }
    
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 生成安全令牌
     * @param array $clientInfo 客户端信息
     * @param int $userId 用户ID
     * @param string $username 用户名
     * @param int $validitySeconds 有效期（秒），1-30分钟
     */
    public function generateToken(array $clientInfo, int $userId, string $username = '', int $validitySeconds = self::DEFAULT_VALIDITY): array
    {
        // 限制有效期范围
        $validitySeconds = max(self::MIN_VALIDITY, min(self::MAX_VALIDITY, $validitySeconds));
        
        $tokenId = bin2hex(random_bytes(16));
        $now = time();
        $expiresAt = $now + $validitySeconds;
        $nonce = bin2hex(random_bytes(16));
        
        // 客户端信息哈希
        $uaHash = hash('sha256', $clientInfo['user_agent'] ?? '');
        $ipHash = hash('sha256', $clientInfo['ip'] ?? '');
        
        // 生成时间戳字符串（年月日时）
        $timeStr = date('YmdH', $now);
        
        // 硬件信息（从device_info中提取）
        $deviceInfo = $clientInfo['device_info'] ?? [];
        $hardwareInfo = implode('|', [
            $deviceInfo['screen'] ?? '',
            $deviceInfo['timezone'] ?? '',
            $deviceInfo['language'] ?? '',
        ]);
        $hardwareHash = hash('sha256', $hardwareInfo);
        
        // HTTPS证书信息哈希（仅HTTPS环境）
        $certInfo = $clientInfo['cert_info'] ?? [];
        $certHash = '';
        $isSecure = ($certInfo['isSecure'] ?? false) === true;
        
        // 只有在HTTPS环境下才使用证书信息
        if ($isSecure && !empty($certInfo)) {
            $certData = implode('|', [
                $certInfo['protocol'] ?? '',
                $certInfo['host'] ?? '',
                $certInfo['port'] ?? '',
                $certInfo['fingerprint'] ?? '',
                $certInfo['nextHopProtocol'] ?? ''
            ]);
            $certHash = hash('sha256', $certData);
        }
        
        // 增强绑定信息：用户名 + 年月日时 + UA哈希 + 指纹 + IP哈希 + 硬件哈希 + [证书哈希(仅HTTPS)]
        $bindingComponents = [
            $username,
            $timeStr,
            $uaHash,
            $clientInfo['fingerprint'] ?? '',
            $ipHash,
            $hardwareHash
        ];
        
        // 仅HTTPS环境下加入证书哈希
        if ($certHash) {
            $bindingComponents[] = $certHash;
        }
        
        $bindingData = implode('|', $bindingComponents);
        $bindingHash = hash('sha256', $bindingData);
        
        $tokenData = [
            'v' => 3,
            'id' => $tokenId,
            'uid' => $userId,
            'uname' => $username,
            'iat' => $now,
            'exp' => $expiresAt,
            'nonce' => $nonce,
            'ua' => $uaHash,
            'ip' => $ipHash,
            'hw' => $hardwareHash,
            'cert' => $certHash, // 证书哈希
            'bind' => $bindingHash, // 绑定哈希
            'ts' => $timeStr,       // 时间戳
        ];
        
        // 签名
        $signature = $this->sign($tokenData);
        $tokenData['sig'] = $signature;
        
        // 加密
        $encrypted = $this->encrypt(json_encode($tokenData));
        
        // 服务端存储
        $this->storeToken($tokenId, [
            'id' => $tokenId,
            'user_id' => $userId,
            'username' => $username,
            'expires_at' => $expiresAt,
            'nonce' => $nonce,
            'ua_hash' => $uaHash,
            'binding_hash' => $bindingHash,
            'cert_hash' => $certHash,
            'time_str' => $timeStr,
            'ip' => $clientInfo['ip'] ?? '',
            'fingerprint' => $clientInfo['fingerprint'] ?? '',
            'created_at' => $now,
        ]);
        
        return [
            'token' => $encrypted,
            'token_id' => $tokenId,
            'expires_at' => $expiresAt,
            'expires_in' => $validitySeconds,
            'issued_at' => $now,
            'binding_info' => [
                'username' => $username,
                'time_str' => $timeStr,
            ]
        ];
    }
    
    /**
     * 验证令牌
     */
    public function verifyToken(string $token, array $clientInfo): array
    {
        try {
            $decrypted = $this->decrypt($token);
            if (!$decrypted) {
                Logger::warning("Token decrypt failed");
                return ['valid' => false, 'reason' => 'decrypt_failed'];
            }
            
            $tokenData = json_decode($decrypted, true);
            if (!$tokenData || !isset($tokenData['id'], $tokenData['exp'], $tokenData['sig'])) {
                return ['valid' => false, 'reason' => 'invalid_format'];
            }
            
            // 检查过期
            if (time() > $tokenData['exp']) {
                return ['valid' => false, 'reason' => 'expired'];
            }
            
            // 验证签名
            $storedSig = $tokenData['sig'];
            unset($tokenData['sig']);
            $expectedSig = $this->sign($tokenData);
            
            if (!hash_equals($expectedSig, $storedSig)) {
                Logger::warning("Token signature mismatch");
                return ['valid' => false, 'reason' => 'signature_invalid'];
            }
            
            // 验证UA（严格模式）
            $currentUaHash = hash('sha256', $clientInfo['user_agent'] ?? '');
            if ($tokenData['ua'] !== $currentUaHash) {
                Logger::security('token_ua_mismatch', [
                    'token_id' => $tokenData['id'],
                    'user_id' => $tokenData['uid'],
                    'expected' => $tokenData['ua'],
                    'actual' => $currentUaHash,
                    'ip' => $clientInfo['ip'] ?? 'unknown'
                ]);
                return ['valid' => false, 'reason' => 'ua_mismatch'];
            }
            
            // 验证IP（严格模式）
            $currentIpHash = hash('sha256', $clientInfo['ip'] ?? '');
            if ($tokenData['ip'] !== $currentIpHash) {
                Logger::security('token_ip_mismatch', [
                    'token_id' => $tokenData['id'],
                    'user_id' => $tokenData['uid'],
                    'expected' => $tokenData['ip'],
                    'actual' => $currentIpHash
                ]);
                return ['valid' => false, 'reason' => 'ip_mismatch'];
            }
            
            // 服务端验证
            $storedToken = $this->getStoredToken($tokenData['id']);
            if (!$storedToken) {
                return ['valid' => false, 'reason' => 'token_revoked'];
            }
            
            // 验证nonce
            if (($storedToken['nonce'] ?? '') !== $tokenData['nonce']) {
                return ['valid' => false, 'reason' => 'nonce_mismatch'];
            }
            
            return [
                'valid' => true,
                'token_id' => $tokenData['id'],
                'user_id' => $tokenData['uid'],
                'expires_at' => $tokenData['exp'],
                'remaining' => $tokenData['exp'] - time()
            ];
            
        } catch (\Throwable $e) {
            Logger::error("Token verification error: " . $e->getMessage());
            return ['valid' => false, 'reason' => 'error: ' . $e->getMessage()];
        }
    }
    
    /**
     * 续签令牌
     */
    public function renewToken(string $token, array $clientInfo, int $userId, string $username = '', int $validitySeconds = self::DEFAULT_VALIDITY): array
    {
        $verification = $this->verifyToken($token, $clientInfo);
        
        if (!$verification['valid'] && $verification['reason'] !== 'expired') {
            return ['success' => false, 'reason' => $verification['reason']];
        }
        
        // 撤销旧令牌
        if (isset($verification['token_id'])) {
            $this->revokeToken($verification['token_id']);
        }
        
        // 生成新令牌
        $newToken = $this->generateToken($clientInfo, $userId, $username, $validitySeconds);
        
        return [
            'success' => true,
            'token' => $newToken['token'],
            'token_id' => $newToken['token_id'],
            'expires_at' => $newToken['expires_at'],
            'expires_in' => $newToken['expires_in'],
            'binding_info' => $newToken['binding_info']
        ];
    }
    
    /**
     * 撤销令牌
     */
    public function revokeToken(string $tokenId): void
    {
        $safeId = preg_replace('/[^a-f0-9]/i', '', $tokenId);
        if (strlen($safeId) !== 32) return;
        
        $file = $this->storageDir . '/' . $safeId . '.json';
        if (file_exists($file)) {
            @unlink($file);
            Logger::info("Token revoked: $safeId");
        }
    }
    
    private function sign(array $data): string
    {
        ksort($data);
        return hash_hmac('sha256', json_encode($data), $this->hmacKey);
    }
    
    private function encrypt(string $data): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($data, self::ALGORITHM, $this->encryptionKey, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        
        if ($encrypted === false) {
            throw new \Exception('Encryption failed: ' . openssl_error_string());
        }
        
        return base64_encode($iv . $tag . $encrypted);
    }
    
    private function decrypt(string $data): ?string
    {
        $decoded = base64_decode($data, true);
        if ($decoded === false || strlen($decoded) < 28) {
            return null;
        }
        
        $iv = substr($decoded, 0, 12);
        $tag = substr($decoded, 12, 16);
        $ciphertext = substr($decoded, 28);
        
        $decrypted = openssl_decrypt($ciphertext, self::ALGORITHM, $this->encryptionKey, OPENSSL_RAW_DATA, $iv, $tag);
        
        return $decrypted !== false ? $decrypted : null;
    }
    
    private function storeToken(string $tokenId, array $data): void
    {
        $safeId = preg_replace('/[^a-f0-9]/i', '', $tokenId);
        $file = $this->storageDir . '/' . $safeId . '.json';
        
        // Ensure directory exists
        if (!is_dir($this->storageDir)) {
            if (!@mkdir($this->storageDir, 0755, true)) {
                $e = error_get_last();
                Logger::error("Failed to create token directory: " . ($e['message'] ?? 'unknown'));
            }
        }
        
        $json = json_encode($data);
        
        // Try writing with lock
        $result = @file_put_contents($file, $json, LOCK_EX);
        
        // If failed, try without lock (some filesystems don't support locking)
        if ($result === false) {
            $result = @file_put_contents($file, $json);
        }
        
        if ($result === false) {
            $e = error_get_last();
            $reason = $e['message'] ?? 'unknown';
            
            // Check if directory is writable
            if (is_dir($this->storageDir) && !is_writable($this->storageDir)) {
                $reason .= " (Directory not writable: " . $this->storageDir . ")";
            }
            
            Logger::error("Failed to write token file: $file. Reason: $reason");
            throw new \RuntimeException("Failed to store token: $reason");
        }
        @chmod($file, 0600);
    }
    
    /**
     * 获取存储的令牌
     * 
     * @param string $tokenId 令牌ID
     * @return array|null 令牌数据，不存在或过期返回null
     */
    private function getStoredToken(string $tokenId): ?array
    {
        $safeId = preg_replace('/[^a-f0-9]/i', '', $tokenId);
        $file = $this->storageDir . '/' . $safeId . '.json';
        
        if (!file_exists($file)) {
            return null;
        }
        
        $content = @file_get_contents($file);
        if ($content === false) {
            Logger::error("Failed to read token file: $file");
            return null;
        }
        
        $data = @json_decode($content, true);
        if (!is_array($data)) {
            Logger::warning("Invalid token data in file: $file");
            @unlink($file);
            return null;
        }
        
        if (($data['expires_at'] ?? 0) < time()) {
            @unlink($file);
            return null;
        }
        
        return $data;
    }
    
    /**
     * 清理过期令牌
     * 
     * @return int 删除的令牌数量
     */
    public function cleanup(): int
    {
        $deleted = 0;
        $files = @glob($this->storageDir . '/*.json');
        if ($files === false) {
            Logger::warning("Failed to glob token directory: {$this->storageDir}");
            return 0;
        }
        
        foreach ($files as $file) {
            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }
            
            $data = @json_decode($content, true);
            if (!$data || ($data['expires_at'] ?? 0) < time()) {
                @unlink($file);
                $deleted++;
            }
        }
        
        return $deleted;
    }
    
    // Character map constants
    const CJK_START = 0x4E00;
    const CJK_END = 0x9FFF;
    const ASCII_MAP_START = 32;
    const ASCII_MAP_END = 126;

    /**
     * 生成随机字符映射表
     * ASCII 32-126 映射到随机 CJK 字符，用于前端混淆显示
     * 使用临时 AES-256-GCM 密钥加密，密钥随响应一起返回给前端解密
     * @return array ['key' => hex, 'iv' => hex, 'data' => hex]
     */
    public function generateCharMap(): array
    {
        $cjkRange = self::CJK_END - self::CJK_START + 1;
        $map = [];
        $usedCodes = [];

        for ($ascii = self::ASCII_MAP_START; $ascii <= self::ASCII_MAP_END; $ascii++) {
            $maxAttempts = 100;
            $attempts = 0;
            do {
                $cjkCode = self::CJK_START + random_int(0, $cjkRange - 1);
                $attempts++;
            } while (isset($usedCodes[$cjkCode]) && $attempts < $maxAttempts);

            $usedCodes[$cjkCode] = true;
            $map[$ascii] = $cjkCode;
        }

        $mapJson = json_encode($map);
        if ($mapJson === false) {
            Logger::error('Failed to encode char map to JSON');
            return [];
        }

        try {
            // Generate ephemeral AES-256-GCM key and IV for client decryption
            $key = random_bytes(32);
            $iv = random_bytes(12);
            $tag = '';

            $ciphertext = openssl_encrypt(
                $mapJson,
                self::ALGORITHM,
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                '',
                16
            );

            if ($ciphertext === false) {
                Logger::error('Char map encryption failed: ' . openssl_error_string());
                return [];
            }

            // Return hex-encoded key, iv, and ciphertext+tag for Web Crypto API
            return [
                'key' => bin2hex($key),
                'iv' => bin2hex($iv),
                'data' => bin2hex($ciphertext . $tag),
            ];
        } catch (\Throwable $e) {
            Logger::error('Char map generation failed: ' . $e->getMessage());
            return [];
        }
    }

    public function getCurrentClientInfo(): array
    {
        return [
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $_POST['fingerprint'] ?? $_GET['fingerprint'] ?? ''
        ];
    }
    
    /**
     * 解密客户端加密的数据（双重加密）
     * @param array $encryptedPackage 加密数据包 {key, iv, data}
     * @return array|null 解密后的数据
     */
    public function decryptClientData(array $encryptedPackage): ?array
    {
        try {
            if (!isset($encryptedPackage['key'], $encryptedPackage['iv'], $encryptedPackage['data'])) {
                Logger::warning('decryptClientData: missing required fields (key/iv/data)');
                return null;
            }
            
            // 解析十六进制字符串
            $key = @hex2bin($encryptedPackage['key']);
            $iv = @hex2bin($encryptedPackage['iv']);
            $ciphertext = @hex2bin($encryptedPackage['data']);
            
            if ($key === false || $iv === false || $ciphertext === false) {
                Logger::warning('decryptClientData: hex2bin failed for key/iv/data');
                return null;
            }
            
            // Validate key length (32 bytes for AES-256)
            if (strlen($key) !== 32) {
                Logger::warning('decryptClientData: invalid key length: ' . strlen($key));
                return null;
            }
            
            // Validate IV length (12 bytes for AES-GCM)
            if (strlen($iv) !== 12) {
                Logger::warning('decryptClientData: invalid IV length: ' . strlen($iv));
                return null;
            }
            
            // Minimum ciphertext length: at least 16 bytes for GCM tag
            if (strlen($ciphertext) < 16) {
                Logger::warning('decryptClientData: ciphertext too short: ' . strlen($ciphertext));
                return null;
            }
            
            // Web Crypto API的AES-GCM会自动附加tag到密文末尾（16字节）
            // 但PHP的openssl_decrypt需要单独传入tag
            $tag = substr($ciphertext, -16);
            $ciphertext = substr($ciphertext, 0, -16);
            
            $decrypted = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );
            
            if ($decrypted === false) {
                Logger::warning('decryptClientData: openssl_decrypt failed: ' . openssl_error_string());
                return null;
            }
            
            $data = json_decode($decrypted, true);
            if (!is_array($data)) {
                Logger::warning('decryptClientData: json_decode failed or non-array result');
                return null;
            }
            
            return $data;
            
        } catch (\Throwable $e) {
            Logger::error('decryptClientData error: ' . $e->getMessage());
            return null;
        }
    }
}
