<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\Image;
use App\Core\Logger;
use App\Config\Security;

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
     * 检查是否已登录
     */
    private function checkAuth()
    {
        if (!isset($_SESSION['user_id'])) {
            $this->redirect('/imgadmin/login');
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
        
        if (isset($_SESSION['role']) && $_SESSION['role'] !== 'admin') {
            $userId = $_SESSION['user_id'];
        }
        
        try {
            $userModel = new User();
            $stats = $userModel->getStorageStats($userId);
            if (!is_array($stats)) {
                $stats = ['count' => 0, 'size' => 0];
            }
        } catch (\Throwable $e) {
            Logger::error('Dashboard stats error: ' . $e->getMessage());
        }

        $firstLoginResetRequired = false;
        if ($userId) {
            try {
                $currentUser = $userModel->findById($userId);
                if ($currentUser && isset($currentUser['first_login_reset_required']) && $currentUser['first_login_reset_required']) {
                    $firstLoginResetRequired = true;
                }
            } catch (\Throwable $e) {
                Logger::error('Fetch user error: ' . $e->getMessage());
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
            Logger::error('Dashboard images error: ' . $e->getMessage());
        }
        
        $this->view('admin/dashboard', [
            'stats' => $stats,
            'images' => $images,
            'csrf_token' => $this->generateCsrfToken(),
            'current_user_id' => $_SESSION['user_id'] ?? 0,
            'current_username' => $_SESSION['username'] ?? '',
            'first_login_reset_required' => $firstLoginResetRequired
        ]);
    }

    /**
     * 登录页面
     */
    public function login()
    {
        if (isset($_SESSION['user_id'])) {
            $this->redirect('/imgadmin');
        }
        $this->view('admin/login', ['csrf_token' => $this->generateCsrfToken()]);
    }

    /**
     * 处理登录请求
     */
    public function doLogin()
    {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        
        // Honeypot 检测：如果隐藏字段被填写，说明是机器人
        $honeypot1 = $_POST['website'] ?? '';
        $honeypot2 = $_POST['email_confirm'] ?? '';
        if (!empty($honeypot1) || !empty($honeypot2)) {
            Logger::warning('Honeypot triggered on login from ' . (\App\Core\Firewall::getInstance()->getClientIP()));
            // 静默拒绝，不给提示
            usleep(random_int(500000, 1500000));
            $this->view('admin/login', ['error' => '用户名或密码错误', 'csrf_token' => $this->generateCsrfToken()]);
            return;
        }
        
        // 表单提交时间检测：小于2秒视为机器人
        $formTime = (int)($_POST['form_time'] ?? 0);
        $minSubmitSeconds = 2;
        if ($formTime > 0 && (time() - $formTime) < $minSubmitSeconds) {
            Logger::warning('Form submitted too fast on login from ' . (\App\Core\Firewall::getInstance()->getClientIP()));
            usleep(random_int(500000, 1000000));
            $this->view('admin/login', ['error' => '用户名或密码错误', 'csrf_token' => $this->generateCsrfToken()]);
            return;
        }
        
        // 防火墙登录保护
        $firewall = \App\Core\Firewall::getInstance();
        $loginCheck = $firewall->checkLoginAttempt($username);
        if (!$loginCheck['allowed']) {
            $this->view('admin/login', [
                'error' => $loginCheck['reason'], 
                'csrf_token' => $this->generateCsrfToken()
            ]);
            return;
        }
        
        $this->verifyCsrfToken();

        $userModel = new User();
        $user = $userModel->findByUsername($username);

        // 统一错误信息，防止用户名枚举攻击
        $genericError = '用户名或密码错误';

        if ($user && password_verify($password, $user['password'])) {
            // 检查是否为账号
            if (!isset($user['is_account']) || $user['is_account'] != 1) {
                Logger::info("Non-account user attempted login: $username from " . $firewall->getClientIP());
                // 使用统一错误信息
                $this->view('admin/login', ['error' => $genericError, 'csrf_token' => $this->generateCsrfToken()]);
                return;
            }
            
            // 登录成功，清除失败记录
            $firewall->clearLoginFailures($username);
            
            // 重新生成会话ID防止会话固定攻击
            session_regenerate_id(true);
            
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['login_time'] = time();
            $_SESSION['login_ip'] = $firewall->getClientIP();
            
            Logger::info('管理员登录成功: ' . $username . ' from ' . $firewall->getClientIP());
            
            // Check for forced password reset
            if (!empty($user['first_login_reset_required'])) {
                $_SESSION['force_reset'] = true;
            }

            $this->redirect('/imgadmin');
        } else {
            // 添加随机延迟防止时序攻击（50-200ms）
            usleep(random_int(50000, 200000));
            
            // 登录失败，记录
            $firewall->recordLoginFailure($username);
            Logger::info("Admin login failed for username: $username from " . $firewall->getClientIP());
            $this->view('admin/login', ['error' => $genericError, 'csrf_token' => $this->generateCsrfToken()]);
        }
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        session_destroy();
        $this->redirect('/imgadmin/login');
    }

    /**
     * 修改密码
     */
    public function changePassword()
    {
        $this->checkAuth();
        $this->verifyCsrfToken();
        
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
            if (isset($_SESSION['role']) && $_SESSION['role'] !== 'admin') {
                if ($image['user_id'] != $_SESSION['user_id']) {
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
     * 生成 CSRF Token
     */
    private function generateCsrfToken()
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * 验证 CSRF Token
     */
    private function verifyCsrfToken()
    {
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
            Logger::error('CSRF 验证失败: ' . ($_SESSION['username'] ?? 'unknown') . ' IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            die('CSRF 验证失败');
        }
    }
}
