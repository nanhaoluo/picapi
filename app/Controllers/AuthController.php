<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\ApiKey;
use App\Core\Logger;
use App\Core\RateLimiter;

class AuthController extends Controller
{
    /**
     * Authenticate user via Basic Auth or API Key
     * @return array User information
     */
    public function authenticate()
    {
        // 1. Try API Key Authentication (Bearer Token)
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(sk_[a-f0-9]+)/i', $authHeader, $matches)) {
            $apiKey = $matches[1];
            return $this->authenticateByApiKey($apiKey);
        }

        // 2. Try API Key in custom header
        $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
        if (!empty($apiKey)) {
            return $this->authenticateByApiKey($apiKey);
        }

        // 3. Fallback to Basic Auth
        if (!isset($_SERVER['PHP_AUTH_USER'])) {
            header('WWW-Authenticate: Basic realm="PicAPI Realm"');
            $this->json(['status' => 'error', 'message' => '未授权'], 401);
            exit;
        }

        $username = $_SERVER['PHP_AUTH_USER'];
        $password = $_SERVER['PHP_AUTH_PW'];

        $userModel = new User();
        $user = $userModel->findByUsername($username);

        if ($user) {
            // 非账号记录（仅分类）不允许登录
            if (!User::isAccount($user)) {
                Logger::info("非账号用户尝试登录: $username 来自 " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
                header('WWW-Authenticate: Basic realm="PicAPI Realm"');
                $this->json(['status' => 'error', 'message' => '此分类不支持登录'], 403);
                exit;
            }

            if (($user['status'] ?? 'active') === 'suspended') {
                $this->json(['status' => 'error', 'message' => '账号已被禁用'], 403);
                exit;
            }
            
            if (password_verify($password, $user['password'])) {
                return $user;
            }
        }

        Logger::info("Basic认证失败: $username 来自 " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        header('WWW-Authenticate: Basic realm="PicAPI Realm"');
        $this->json(['status' => 'error', 'message' => '无效的凭据'], 401);
        exit;
    }

    /**
     * Authenticate by API Key
     * @param string $key
     * @return array
     */
    private function authenticateByApiKey($key)
    {
        $apiKeyModel = new ApiKey();
        $apiKeyData = $apiKeyModel->findByKey($key);

        if (!$apiKeyData) {
            Logger::warning("无效API Key尝试: " . substr($key, 0, 8) . "... 来自 " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            $this->json(['status' => 'error', 'message' => '无效的 API Key'], 401);
            exit;
        }

        $userModel = new User();
        $user = $userModel->findById($apiKeyData['user_id']);

        if (!$user) {
            $this->json(['status' => 'error', 'message' => '关联用户不存在'], 401);
            exit;
        }

        // Check Daily Limit
        $dailyLimit = $apiKeyData['daily_limit'] ?? 1000;
        if (!$apiKeyModel->checkAndIncrementUsage($apiKeyData['id'], $dailyLimit)) {
            $this->json(['status' => 'error', 'message' => 'API Key 每日限额已用尽'], 429);
            exit;
        }

        // Check QPS (using RateLimiter but with Key ID)
        $qpsLimit = $apiKeyData['qps_limit'] ?? 5; // Default 5 QPS
        RateLimiter::check($qpsLimit, 1, 'key:' . $apiKeyData['id']);
        
        // Record API call in usage_daily
        try {
            (new \App\Models\UsageDaily())->incrementApiCalls($user['id']);
        } catch (\Throwable $e) {
            // Non-critical, don't block the request
        }

        // Attach permissions to user object for this session
        $user['permissions'] = json_decode($apiKeyData['permissions'] ?? '[]', true);
        
        return $user;
    }

    /**
     * Create a new API Key
     * POST /auth/api-keys
     */
    public function createApiKey()
    {
        $user = $this->authenticate(); // Ensure logged in
        
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $name = $input['name'] ?? 'Default Key';
        $scopes = $input['scopes'] ?? []; // Array of scopes e.g. ['read', 'write']
        $expiresAt = $input['expires_at'] ?? null; // YYYY-MM-DD HH:MM:SS
        
        if (!is_array($scopes)) {
            $scopes = [];
        }
        
        $apiKeyModel = new ApiKey();
        $rawKey = $apiKeyModel->create($user['id'], $name, $scopes, $expiresAt);
        
        $this->json([
            'status' => 'success', 
            'data' => [
                'key' => $rawKey, 
                'name' => $name,
                'scopes' => $scopes,
                'expires_at' => $expiresAt
            ],
            'message' => 'API Key 已创建，请立即保存，之后将无法再次查看。'
        ]);
    }

    /**
     * List user's API Keys
     * GET /auth/api-keys
     */
    public function listApiKeys()
    {
        $user = $this->authenticate();
        
        $apiKeyModel = new ApiKey();
        $keys = $apiKeyModel->listByUser($user['id']);
        
        $data = array_map(function($k) {
            return [
                'id' => $k['id'],
                'name' => $k['name'],
                'prefix' => 'sk_...', // Don't show full key
                'scopes' => json_decode($k['scopes'] ?? $k['permissions'] ?? '[]', true),
                'created_at' => $k['created_at'],
                'last_used_at' => $k['last_used_at'],
                'expires_at' => $k['expires_at'] ?? null
            ];
        }, $keys);
        
        $this->json(['status' => 'success', 'data' => $data]);
    }

    /**
     * Revoke an API Key
     * DELETE /auth/api-keys/:id
     */
    public function revokeApiKey($id = null)
    {
        $user = $this->authenticate();
        
        // Handle REST style /auth/api-keys/:id or POST parameter
        if (!$id) {
            $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
            $id = (int)($input['id'] ?? 0);
        }
        
        if ($id <= 0) {
            $this->json(['status' => 'error', 'message' => '无效ID'], 400);
            exit;
        }
        
        $apiKeyModel = new ApiKey();
        $success = $apiKeyModel->revoke($id, $user['id']);
        
        if ($success) {
            $this->json(['status' => 'success']);
        } else {
            $this->json(['status' => 'error', 'message' => '吊销失败'], 500);
        }
    }
}
