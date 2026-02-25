<?php

namespace App\Controllers\Admin;

use App\Core\Logger;
use App\Core\Firewall;
use App\Models\User;
use App\Services\FirewallConfig;
use App\Services\SecurityToken;

class FirewallController extends BaseController
{
    // --- 防火墙管理 ---

    public function getStats()
    {
        $firewall = Firewall::getInstance();
        $this->json(['stats' => $firewall->getStats()]);
    }

    public function getBannedIPs()
    {
        $firewall = Firewall::getInstance();
        $this->json(['banned_ips' => $firewall->getBannedIPs()]);
    }

    public function banIP()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyAdminCsrfToken()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $ip = $data['ip'] ?? '';
        $reason = $data['reason'] ?? 'Manual Ban';
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $this->json(['error' => '无效IP'], 400);
            return;
        }
        $firewall = Firewall::getInstance();
        $firewall->banIP($ip, $reason);
        $this->json(['success' => true]);
    }

    public function unbanIP()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyAdminCsrfToken()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $ip = $data['ip'] ?? '';
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $this->json(['error' => '无效IP'], 400);
            return;
        }
        $firewall = Firewall::getInstance();
        $firewall->unbanIP($ip);
        $this->json(['success' => true]);
    }

    public function getAccessControlBatch()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        $requests = $data['requests'] ?? [];
        
        if (!is_array($requests) || empty($requests)) {
            $this->json(['error' => '无效的请求列表'], 400);
            return;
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
                            'defaults' => $configService->getDefaults()
                        ];
                        break;
                        
                    case 'stats':
                        $result['stats'] = $firewall->getStats();
                        break;
                        
                    case 'banned_ips':
                        $result['banned_ips'] = $firewall->getBannedIPs();
                        break;
                        
                    default:
                        $result[$req] = ['error' => '未知的请求类型'];
                }
            } catch (\Throwable $e) {
                Logger::error("批量请求失败: $req - " . $e->getMessage());
                $result[$req] = ['error' => '请求失败'];
            }
        }
        
        $this->json([
            'success' => true,
            'data' => $result,
            'timestamp' => time()
        ]);
    }

    public function getFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $configService = FirewallConfig::getInstance();
        
        $this->json([
            'success' => true,
            'config' => $configService->getConfig(),
            'defaults' => $configService->getDefaults()
        ]);
    }

    // --- 安全令牌相关 ---

    public function generateSecurityToken()
        {
            $this->checkAuth();

            // 前端通过 JSON body 发送数据
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }

            // 支持客户端加密数据解密
            if (!empty($input['encrypted']) && !empty($input['iv']) && !empty($input['key'])) {
                $tokenService = SecurityToken::getInstance();
                $decrypted = $tokenService->decryptClientData($input);
                if ($decrypted !== null) {
                    $input = $decrypted;
                } else {
                    Logger::warning('客户端加密数据解密失败');
                }
            }

            $fingerprint = $input['fingerprint'] ?? '';
            $deviceInfo = $input['device_info'] ?? [];
            $certInfo = $input['cert_info'] ?? [];

            $clientInfo = [
                'ip' => Firewall::getInstance()->getClientIP(),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'fingerprint' => $fingerprint,
                'device_info' => $deviceInfo,
                'cert_info' => $certInfo,
            ];

            $userId = (int)($_SESSION['user_id'] ?? 0);
            $username = $_SESSION['username'] ?? '';

            if ($userId <= 0) {
                Logger::error('生成安全令牌失败: 无效的用户ID');
                $this->json(['error' => '用户未登录'], 401);
                return;
            }

            try {
                $tokenService = SecurityToken::getInstance();
                $result = $tokenService->generateToken($clientInfo, $userId, $username);

                if (!empty($result['token'])) {
                    $this->json([
                        'success' => true,
                        'token' => $result['token'],
                        'token_id' => $result['token_id'] ?? '',
                        'expires_at' => $result['expires_at'] ?? 0,
                        'expires_in' => $result['expires_in'] ?? 0,
                        'issued_at' => $result['issued_at'] ?? time(),
                        'binding_info' => $result['binding_info'] ?? [],
                    ]);
                } else {
                    Logger::error('生成安全令牌失败: generateToken返回空结果');
                    $this->json(['error' => '生成令牌失败'], 500);
                }
            } catch (\Throwable $e) {
                Logger::error('生成安全令牌异常: ' . $e->getMessage(), [
                    'user_id' => $userId,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
                $this->json(['error' => '生成令牌失败'], 500);
            }
        }

    public function renewSecurityToken()
        {
            $this->checkAuth();

            // 支持 JSON body 和 POST 参数
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }

            $oldToken = $input['token'] ?? $_POST['token'] ?? '';
            if (!$oldToken) {
                $this->json(['error' => '缺少令牌'], 400);
                return;
            }

            $fingerprint = $input['fingerprint'] ?? $_POST['fingerprint'] ?? '';
            $deviceInfo = $input['device_info'] ?? [];
            $certInfo = $input['cert_info'] ?? [];

            $clientInfo = [
                'ip' => Firewall::getInstance()->getClientIP(),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'fingerprint' => $fingerprint,
                'device_info' => $deviceInfo,
                'cert_info' => $certInfo,
            ];

            $userId = (int)($_SESSION['user_id'] ?? 0);
            $username = $_SESSION['username'] ?? '';

            try {
                $tokenService = SecurityToken::getInstance();
                $result = $tokenService->renewToken($oldToken, $clientInfo, $userId, $username);

                if (!empty($result['success'])) {
                    $this->json([
                        'success' => true,
                        'token' => $result['token'] ?? '',
                        'token_id' => $result['token_id'] ?? '',
                        'expires_at' => $result['expires_at'] ?? 0,
                        'expires_in' => $result['expires_in'] ?? 0,
                        'binding_info' => $result['binding_info'] ?? [],
                    ]);
                } else {
                    $this->json(['error' => '刷新令牌失败', 'reason' => $result['reason'] ?? 'unknown'], 401);
                }
            } catch (\Throwable $e) {
                Logger::error('刷新安全令牌异常: ' . $e->getMessage());
                $this->json(['error' => '刷新令牌失败'], 500);
            }
        }

    public function verifySecurityToken()
        {
            $this->checkAuth();

            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }

            $token = $input['token'] ?? $_POST['token'] ?? '';
            if (!$token) {
                $this->json(['error' => '缺少令牌'], 400);
                return;
            }

            $clientInfo = [
                'ip' => Firewall::getInstance()->getClientIP(),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'fingerprint' => $input['fingerprint'] ?? $_POST['fingerprint'] ?? '',
            ];

            try {
                $tokenService = SecurityToken::getInstance();
                $result = $tokenService->verifyToken($token, $clientInfo);
                $this->json($result);
            } catch (\Throwable $e) {
                Logger::error('验证安全令牌异常: ' . $e->getMessage());
                $this->json(['valid' => false, 'error' => '验证失败'], 500);
            }
        }

    public function revokeSecurityToken()
        {
            $this->checkAuth();

            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }

            $token = $input['token'] ?? $_POST['token'] ?? '';
            if (!$token) {
                $this->json(['error' => '缺少令牌'], 400);
                return;
            }

            try {
                $tokenService = SecurityToken::getInstance();
                $tokenService->revokeToken($token);
                $this->json(['success' => true]);
            } catch (\Throwable $e) {
                Logger::error('撤销安全令牌异常: ' . $e->getMessage());
                $this->json(['error' => '撤销令牌失败'], 500);
            }
        }

    /**
     * 验证请求中的安全令牌（从 X-Security-Token 头）
     * @return array|null 验证结果，null 表示无令牌
     */
    private function verifyRequestToken(): ?array
    {
        $token = $_SERVER['HTTP_X_SECURITY_TOKEN'] ?? '';
        if (!$token) {
            return null;
        }
        
        $clientInfo = [
            'ip' => Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => ''
        ];
        
        $tokenService = SecurityToken::getInstance();
        return $tokenService->verifyToken($token, $clientInfo);
    }
    
    /**
     * 要求有效的安全令牌，否则返回401
     * @return bool 是否验证通过
     */
    private function requireSecurityToken(): bool
    {
        $verification = $this->verifyRequestToken();
        
        if ($verification === null) {
            Logger::warning('缺少安全令牌，来自IP: ' . (Firewall::getInstance()->getClientIP()));
            $this->json(['error' => '缺少安全令牌', 'reason' => 'token_missing'], 401);
            return false;
        }
        
        if (!$verification['valid']) {
            Logger::warning('安全令牌无效，来自IP: ' . (Firewall::getInstance()->getClientIP()) . ' 原因: ' . ($verification['error'] ?? 'unknown'));
            $this->json(['error' => '安全令牌无效', 'reason' => $verification['error'] ?? 'invalid'], 401);
            return false;
        }
        
        return true;
    }
}
