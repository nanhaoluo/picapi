<?php

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\SecurityMiddleware;
use App\Core\Logger;
use App\Models\User;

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
        
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$this->verifyAdminCsrfToken()) {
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
        // 支持从HTTP头部或POST参数获取CSRF令牌
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        
        if (!$token || !$sessionToken) {
            return false;
        }
        
        return hash_equals($sessionToken, $token);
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
}
