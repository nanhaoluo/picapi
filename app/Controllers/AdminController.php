<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\Image;
use App\Core\Logger;
use App\Core\SecurityMiddleware;
use App\Config\Security;
use App\Config\Paths;

class AdminController extends Controller
{
    /**
     * 构造函数，初始化 Session
     */
    public function __construct()
    {
        if (session_status() == PHP_SESSION_NONE) {
            // 安全的 session cookie 配置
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
    }

    /**
     * 检查是否已登录（访问管理后台时自动恢复管理员身份）
     */
    private function checkAuth()
    {
        if (!isset($_SESSION['user_id'])) {
            $this->redirect('/login');
            return;
        }
        // 模拟状态下访问管理后台页面：自动恢复管理员身份
        if (!empty($_SESSION['impersonating']) && !empty($_SESSION['admin_id'])) {
            $adminId = (int)$_SESSION['admin_id'];
            $currentUserId = (int)($_SESSION['user_id'] ?? 0);
            $hmac = $_SESSION['impersonate_hmac'] ?? '';
            $userModel = new User();
            $adminUser = $userModel->findById($adminId);

            if (!$this->verifyImpersonateState($adminId, $currentUserId, $hmac)
                || !$adminUser
                || !User::isAdmin($adminUser)) {
                Logger::security('admin_page_impersonate_restore_failed', [
                    'admin_id' => $adminId,
                    'user_id' => $currentUserId,
                    'ip' => SecurityMiddleware::getClientIp()
                ]);
                $this->clearImpersonationState();
            } else {
                Logger::info('管理后台自动恢复管理员身份: admin_id=' . $adminId);
                $_SESSION['user_id'] = $adminId;
                $_SESSION['username'] = $_SESSION['admin_username'];
                $_SESSION['role'] = $_SESSION['admin_role'];
                $this->clearImpersonationState();
                $_SESSION['csrf_token'] = \App\Config\Security::generateToken();
                $_SESSION['csrf_token_time'] = time();
            }
        }
    }

    /**
     * 后台首页
     */
    public function index()
    {
        $this->checkAuth();
        
        $stats = ['count' => 0, 'size' => 0];
        $images = [];
        $userId = null;
        
        if (!User::isSessionAdmin()) {
            $userId = User::sessionUserId();
        }
        
        try {
            $userModel = new User();
            $stats = $userModel->getStorageStats($userId);
            if (!is_array($stats)) {
                $stats = ['count' => 0, 'size' => 0];
            }
        } catch (\Throwable $e) {
            Logger::error('仪表盘统计加载失败: ' . $e->getMessage());
        }

        $firstLoginResetRequired = false;
        if ($userId) {
            try {
                $currentUser = $userModel->findById($userId);
                if ($currentUser && isset($currentUser['first_login_reset_required']) && $currentUser['first_login_reset_required']) {
                    $firstLoginResetRequired = true;
                }
            } catch (\Throwable $e) {
                Logger::error('获取用户信息失败: ' . $e->getMessage());
            }
        }
        
        try {
            $imageModel = new Image();
            if ($userId) {
                $images = $imageModel->getList(100, 0, 'all', '', $_SESSION['username']);
            } else {
                $images = $imageModel->getAll(100);
            }
            if (!is_array($images)) {
                $images = [];
            }
        } catch (\Throwable $e) {
            Logger::error('仪表盘图片加载失败: ' . $e->getMessage());
        }
        
        $configFile = Paths::CONFIG;
        $simpleMode = false;
        if (file_exists($configFile)) {
            $config = include $configFile;
            $simpleMode = !empty($config['simple_mode']);
        }

        $this->view('admin/dashboard', [
            'stats' => $stats,
            'images' => $images,
            'csrf_token' => $this->generateCsrfToken(),
            'current_user_id' => $_SESSION['user_id'] ?? 0,
            'current_username' => $_SESSION['username'] ?? '',
            'first_login_reset_required' => $firstLoginResetRequired,
            'simple_mode' => $simpleMode
        ]);
    }

    // login() 和 doLogin() 已统一到 UserDashboardController，通过 /login 路由访问
    // logout 已统一到 /logout 路由

    /**
     * 修改密码
     */
    public function changePassword()
    {
        $this->checkAuth();
        $this->verifyFormCsrfToken();
        
        $newPassword = $_POST['new_password'] ?? '';
        if (!empty($newPassword)) {
            $validation = Security::validatePassword($newPassword, false);
            if (!$validation['valid']) {
                $this->redirect('/imgadmin?message=' . urlencode('密码不符合要求: ' . implode(', ', $validation['errors'])));
                return;
            }
            $userModel = new User();
            if ($userModel->updatePassword($_SESSION['user_id'], $newPassword)) {
                // Clear reset flag and temp password
                if (method_exists($userModel, 'setResetRequired')) {
                    $userModel->setResetRequired($_SESSION['user_id'], false);
                }
                if (method_exists($userModel, 'clearTempPassword')) {
                    $userModel->clearTempPassword($_SESSION['user_id']);
                }
                unset($_SESSION['force_reset']);
            }
        }
        
        $this->redirect('/imgadmin?message=密码已更新');
    }

    /**
     * 删除图片
     */
    public function deleteImage($hash)
    {
        $this->checkAuth();
        
        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);
        if ($image) {
            // Check ownership
            if (!User::isSessionAdmin()) {
                if ($image['user_id'] != User::sessionUserId()) {
                    http_response_code(403);
                    header('Content-Type: application/json');
                    echo json_encode(['error' => '无权操作']);
                    exit;
                }
            }

            $userModel = new User();
            $owner = $userModel->findById($image['user_id']);
            $username = $owner['username'];
            $type = $image['type'];
            
            $ext = pathinfo($image['original_name'], PATHINFO_EXTENSION);
            if (!$ext) {
                 $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                 $ext = $extMap[$image['mime_type']] ?? 'bin';
            }

            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $originalPath = $uploadDir . '/' . $hash . '.' . $ext;
            $webpPath = $uploadDir . '/' . $hash . '.webp';

            if (file_exists($originalPath)) unlink($originalPath);
            if (file_exists($webpPath)) unlink($webpPath);

            $imageModel->delete($hash);
        }
        
        $this->redirect('/imgadmin');
    }

    /**
     * 验证 CSRF Token
     */
    private function verifyFormCsrfToken()
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf_token'] ?? '';

        if (!$token || !$sessionToken || !hash_equals($sessionToken, $token)) {
            Logger::error('CSRF 验证失败: ' . ($_SESSION['username'] ?? 'unknown') . ' IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            http_response_code(403);
            die('CSRF 验证失败');
        }
    }

    private function clearImpersonationState(): void
    {
        unset(
            $_SESSION['admin_id'],
            $_SESSION['admin_username'],
            $_SESSION['admin_role'],
            $_SESSION['impersonating'],
            $_SESSION['impersonate_hmac']
        );
    }

    private function signImpersonateState(int $adminId, int $targetUserId): string
    {
        $secretFile = Paths::STORAGE . '.secret_key';
        $secret = file_exists($secretFile) ? trim((string)file_get_contents($secretFile)) : '';
        if ($secret === '') {
            Logger::error('signImpersonateState missing secret key');
            return '';
        }
        return hash_hmac('sha256', "impersonate:{$adminId}:{$targetUserId}", $secret);
    }

    private function verifyImpersonateState(int $adminId, int $targetUserId, string $hmac): bool
    {
        if ($hmac === '') {
            return false;
        }
        $expected = $this->signImpersonateState($adminId, $targetUserId);
        return $expected !== '' && hash_equals($expected, $hmac);
    }
}
