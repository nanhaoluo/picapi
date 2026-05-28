<?php

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\SecurityMiddleware;
use App\Core\Logger;
use App\Models\User;
use App\Services\AdminSecurityGateway;
use App\Services\CryptoService;

class BaseController extends Controller
{
    public function __construct()
    {
        // Prevent HTML errors in API responses
        @ini_set('display_errors', 0);
        
        if (session_status() == PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
                'httponly' => true,
                'samesite' => 'Strict'
            ]);
            session_start();
        }
        SecurityMiddleware::applySecurityHeaders();
        
        if (!SecurityMiddleware::validateSession()) {
            $this->json(['error' => '会话已过期，请重新登录'], 401);
            exit;
        }
        
        $this->checkAuth();
        
        if ($_SERVER['REQUEST_METHOD'] !== 'GET'
            && !$this->isCsrfExemptRequest()
            && !$this->verifyAdminCsrfToken()) {
            Logger::warning('CSRF验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            exit;
        }
        
        // 自动清理过期令牌（非阻塞）
        if (class_exists('\\App\\Services\\TokenCleanupService')) {
            \App\Services\TokenCleanupService::getInstance()->tryCleanup();
        }
    }

    /**
     * 验证CSRF令牌
     * @return bool 是否验证通过
     */
    protected function verifyAdminCsrfToken(): bool
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        
        if (!$token || !$sessionToken) {
            return false;
        }
        
        return hash_equals($sessionToken, $token);
    }

    /**
     * 验证CSRF令牌（别名）
     */
    protected function verifyCsrf(): bool
    {
        return $this->verifyAdminCsrfToken();
    }

    private function isCsrfExemptRequest(): bool
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        return $path === '/api/admin/security/violation';
    }

    protected function checkAuth()
    {
        if (!isset($_SESSION['user_id'])) {
            Logger::error('未授权访问: ' . ($_SERVER['REQUEST_URI'] ?? ''));
            $this->json(['error' => '未授权访问'], 401);
            exit;
        }
        // 模拟状态下仅允许 stop-impersonate 端点
        if (!empty($_SESSION['impersonating']) && !empty($_SESSION['admin_id'])) {
            $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
            if ($requestPath === '/api/admin/users/stop-impersonate') {
                return;
            }
            Logger::warning('模拟状态下越权访问管理接口: user_id=' . $_SESSION['user_id'] . ' admin_id=' . $_SESSION['admin_id'] . ' uri=' . ($requestPath));
            $this->json(['error' => '模拟状态下无权访问管理接口'], 403);
            exit;
        }
        if (!User::isSessionAdmin()) {
            Logger::error('非管理员访问管理接口: user_id=' . $_SESSION['user_id'] . ' uri=' . ($_SERVER['REQUEST_URI'] ?? ''));
            $this->json(['error' => '权限不足'], 403);
            exit;
        }
    }

    /**
     * 解密客户端加密的请求体（如果需要）
     */
    protected function decryptClientPayloadIfNeeded(?array $rawData): array
    {
        if ($rawData === null) {
            return [];
        }

        $isClientEncrypted = ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') === '1';
        $hasSessionEncryptedFields = isset($rawData['iv'], $rawData['ciphertext'], $rawData['tag']);

        if (!$isClientEncrypted && !$hasSessionEncryptedFields) {
            return $rawData;
        }

        if (!$hasSessionEncryptedFields) {
            Logger::warning('客户端加密头已设置但载荷缺少加密字段');
            return $rawData;
        }

        try {
            $aesKeyB64 = (string)($_SESSION['aes_session_key'] ?? '');
            $aesKey = base64_decode($aesKeyB64, true);
            if ($aesKey === false || strlen($aesKey) !== 32) {
                Logger::warning('瀹㈡埛绔姞瀵嗚姹傜己灏戞湇鍔＄浼氳瘽瀵嗛挜');
                return $rawData;
            }
            $plaintext = CryptoService::decryptRequest($rawData, $aesKey);
            if ($plaintext === false) {
                Logger::error('瀹㈡埛绔浇鑽疯В瀵嗚繑鍥瀗ull');
                return $rawData;
            }
            $decrypted = json_decode($plaintext, true);

            if (!is_array($decrypted)) {
                Logger::error('客户端载荷解密返回null');
                return $rawData;
            }

            return is_array($decrypted) ? $decrypted : [];
        } catch (\Throwable $e) {
            Logger::error('客户端载荷解密失败: ' . $e->getMessage());
            return $rawData;
        }
    }

    /**
     * 双层解密管理员操作密码
     */
    protected function decryptAdminOperationPassword(array $data, string $operation): ?string
    {
        if (!$this->requireSecurityToken()) {
            return null;
        }
        
        $operationTokenId = $data['operation_token_id'] ?? '';
        $encryptedPassword = $data['encrypted_password'] ?? '';
        
        if (empty($operationTokenId) || empty($encryptedPassword)) {
            Logger::warning("缺少操作令牌数据: $operation 来自IP: " . \App\Core\Firewall::getInstance()->getClientIP());
            return $this->json(['error' => '缺少操作令牌或加密密码'], 400);
            return null;
        }
        
        $userId = (int)$_SESSION['user_id'];
        $opService = \App\Services\OperationToken::getInstance();
        $result = $opService->consume($operationTokenId, $encryptedPassword, $userId, $operation);
        
        if (!$result['success']) {
            Logger::security('operation_token_consume_failed', [
                'operation' => $operation,
                'user_id' => $userId,
                'error' => $result['error'] ?? 'unknown',
                'ip' => \App\Core\Firewall::getInstance()->getClientIP()
            ]);
            return $this->json(['error' => $result['error'] ?? '操作令牌验证失败'], 403);
            return null;
        }
        
        $decryptedPassword = $result['data'] ?? '';
        if (empty($decryptedPassword)) {
            Logger::error("解密后密码为空: $operation, user_id=$userId");
            return $this->json(['error' => '解密后的密码为空'], 500);
            return null;
        }
        
        return $decryptedPassword;
    }

    /**
     * 验证请求中的安全令牌（从 X-Security-Token 头）
     */
    protected function verifyRequestToken(?string $bodyToken = null): ?array
    {
        $token = $_SERVER['HTTP_X_SECURITY_TOKEN'] ?? '';
        if (!$token && $bodyToken) {
            $token = $bodyToken;
        }
        if (!$token) {
            return null;
        }
        
        $gateway = new AdminSecurityGateway();
        $clientInfo = [
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $gateway->clientFingerprintFromHeader()
        ];
        
        $tokenService = \App\Services\SecurityToken::getInstance();
        return $tokenService->verifyToken($token, $clientInfo);
    }

    /**
     * 要求有效的安全令牌，否则返回401
     */
    protected function requireSecurityToken(bool $requireSignedRequest = true, ?string $bodyToken = null, bool $requireEncryptedPayload = true, bool $requireDeviceSignature = true): bool
    {
        if ($requireSignedRequest) {
            $gateway = new AdminSecurityGateway();
            $signed = $gateway->verifySignedRequest($requireEncryptedPayload, $requireDeviceSignature);
            if (!$signed['valid']) {
                Logger::security('admin_signed_request_failed', [
                    'errors' => $signed['errors'],
                    'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
                    'uri' => $_SERVER['REQUEST_URI'] ?? '',
                ]);
                $this->json(['error' => '安全签名校验失败', 'reason' => implode(',', $signed['errors'])], 403);
                return false;
            }
        }

        $verification = $this->verifyRequestToken($bodyToken);
        
        if ($verification === null) {
            Logger::warning('缺少安全令牌，来自IP: ' . (\App\Core\Firewall::getInstance()->getClientIP()));
            return $this->json(['error' => '缺少安全令牌', 'reason' => 'token_missing'], 401);
            return false;
        }
        
        if (!$verification['valid']) {
            Logger::security('token_verification_failed', [
                'reason' => $verification['reason'],
                'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'timestamp' => time()
            ]);
            return $this->json(['error' => '安全令牌无效: ' . $verification['reason'], 'reason' => $verification['reason']], 401);
            return false;
        }
        
        return true;
    }
}
