<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\Image;
use App\Models\Category;
use App\Core\Logger;
use App\Config\Security;

class UserDashboardController extends Controller
{
    public function __construct()
    {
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
    }

    private function checkAuth()
    {
        if (!isset($_SESSION['user_id'])) {
            $this->redirect('/login');
        }
    }

    /**
     * User Dashboard
     */
    public function index()
    {
        $this->checkAuth();
        
        $userId = $_SESSION['user_id'];
        $userModel = new User();
        $stats = $userModel->getStorageStats($userId);
        
        if (!is_array($stats)) {
            $stats = ['count' => 0, 'size' => 0];
        }

        $user = $userModel->findById($userId);
        $quota = $user ? (int)($user['storage_quota'] ?? 0) : 0;

        $catModel = new Category();
        $categories = $catModel->getByUser($userId);

        // Pass data to view
        $this->view('user/dashboard', [
            'stats' => $stats,
            'quota' => $quota,
            'user' => $user,
            'category_count' => count($categories),
            'csrf_token' => $this->generateCsrfToken(),
            'current_user_id' => $userId,
            'current_username' => $_SESSION['username'] ?? '',
            'is_impersonating' => !empty($_SESSION['impersonating']),
            'admin_username' => $_SESSION['admin_username'] ?? '',
        ]);
    }

    /**
     * Login Page
     */
    public function login()
    {
        if (isset($_SESSION['user_id'])) {
            if (User::isSessionAdmin()) {
                $this->redirect('/imgadmin');
            }
            $this->redirect('/dashboard');
        }
        $this->view('login', ['csrf_token' => $this->generateCsrfToken()]);
    }

    /**
     * Handle Login
     */
    public function doLogin()
    {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        
        // Honeypot & Rate Limiting (Copy from AdminController logic for security)
        $honeypot1 = $_POST['website'] ?? '';
        $honeypot2 = $_POST['email_confirm'] ?? '';
        if (!empty($honeypot1) || !empty($honeypot2)) {
            usleep(random_int(500000, 1500000));
            $this->view('login', ['error' => '用户名或密码错误', 'csrf_token' => $this->generateCsrfToken()]);
            return;
        }
        
        $formTime = (int)($_POST['form_time'] ?? 0);
        if ($formTime > 0 && (time() - $formTime) < 2) {
            usleep(random_int(500000, 1000000));
            $this->view('login', ['error' => '用户名或密码错误', 'csrf_token' => $this->generateCsrfToken()]);
            return;
        }
        
        $firewall = \App\Core\Firewall::getInstance();
        $loginCheck = $firewall->checkLoginAttempt($username);
        if (!$loginCheck['allowed']) {
            $this->view('login', ['error' => $loginCheck['reason'], 'csrf_token' => $this->generateCsrfToken()]);
            return;
        }
        
        $this->verifyCsrfToken();

        $userModel = new User();
        $user = $userModel->findByUsername($username);

        if ($user && password_verify($password, $user['password'])) {
            if (($user['status'] ?? 'active') === 'suspended') {
                $this->view('login', ['error' => '账号已被禁用', 'csrf_token' => $this->generateCsrfToken()]);
                return;
            }
            // 非账号记录（仅分类）不允许登录
            if (!User::isAccount($user)) {
                $this->view('login', ['error' => '此分类不支持登录', 'csrf_token' => $this->generateCsrfToken()]);
                return;
            }
            
            $firewall->clearLoginFailures($username);
            session_regenerate_id(true);
            
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['login_time'] = time();
            $_SESSION['login_ip'] = $firewall->getClientIP();
            
            Logger::info('用户登录成功: ' . $username . ' 来自 ' . $firewall->getClientIP());
            
            // 首次登录强制重置密码
            if (!empty($user['first_login_reset_required'])) {
                $_SESSION['force_reset'] = true;
            }
            
            // 根据角色跳转
            if (User::isAdmin($user)) {
                $this->redirect('/imgadmin');
            } else {
                $this->redirect('/dashboard');
            }
        } else {
            usleep(random_int(50000, 200000));
            $firewall->recordLoginFailure($username);
            $this->view('login', ['error' => '用户名或密码错误', 'csrf_token' => $this->generateCsrfToken()]);
        }
    }

    /**
     * Logout
     */
    public function logout()
    {
        session_destroy();
        $this->redirect('/login');
    }

    /**
     * Public user profile page
     */
    public function userProfile($username)
    {
        $userModel = new User();
        $profileUser = $userModel->findByUsername($username);
        if (!$profileUser || !User::isAccount($profileUser)) {
            http_response_code(404);
            echo '用户不存在';
            return;
        }

        $catModel = new Category();
        $categories = $catModel->getPublicByUser((int)$profileUser['id']);
        $stats = $userModel->getStorageStats((int)$profileUser['id']);

        $this->view('user/profile', [
            'profileUser' => $profileUser,
            'categories' => $categories,
            'imageCount' => $stats['count'] ?? 0,
        ]);
    }

    public function categoryRandom($username, $slug)
    {
        $userModel = new User();
        $profileUser = $userModel->findByUsername($username);
        if (!$profileUser || !User::isAccount($profileUser)) {
            http_response_code(404);
            echo '未找到';
            return;
        }
        $catModel = new Category();
        $cat = $catModel->findByUserAndSlug((int)$profileUser['id'], $slug);
        if (!$cat || !(int)($cat['is_public'] ?? 0)) {
            http_response_code(404);
            echo '分类不存在';
            return;
        }
        $imageModel = new Image();
        $image = $imageModel->getRandomByCategoryId((int)$cat['id']);
        if (!$image) {
            http_response_code(404);
            echo '该分类暂无图片';
            return;
        }
        $imgUser = $userModel->findById($image['user_id']);
        $path = '/uploads/' . ($imgUser['username'] ?? $username) . '/' . $image['type'] . '/' . $image['hash'] . '.webp';
        header('Location: ' . $path, true, 302);
    }

    public function categoryList($username, $slug)
    {
        $userModel = new User();
        $profileUser = $userModel->findByUsername($username);
        if (!$profileUser || !User::isAccount($profileUser)) {
            http_response_code(404);
            echo '未找到';
            return;
        }
        $catModel = new Category();
        $cat = $catModel->findByUserAndSlug((int)$profileUser['id'], $slug);
        if (!$cat || !(int)($cat['is_public'] ?? 0)) {
            http_response_code(404);
            echo '分类不存在';
            return;
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $imageModel = new Image();
        $result = $imageModel->getByCategoryIdPaginated((int)$cat['id'], $page);
        $this->view('user/category_list', [
            'profileUser' => $profileUser,
            'category' => $cat,
            'images' => $result['images'],
            'total' => $result['total'],
            'pages' => $result['pages'],
            'page' => $page,
        ]);
    }

    private function regViewData(array $extra = []): array
    {
        $a = random_int(1, 20);
        $b = random_int(1, 20);
        return array_merge([
            'csrf_token' => $this->generateCsrfToken(),
            'captcha_a' => $a,
            'captcha_b' => $b,
        ], $extra);
    }

    /**
     * Registration Page
     */
    public function register()
    {
        if (isset($_SESSION['user_id'])) {
            $this->redirect('/dashboard');
        }
        $this->view('register', $this->regViewData());
    }

    /**
     * Handle Registration
     */
    public function doRegister()
    {
        // Honeypot check
        if (!empty($_POST['website'] ?? '') || !empty($_POST['email_confirm'] ?? '')) {
            usleep(random_int(500000, 1500000));
            $this->view('register', $this->regViewData(['error' => '注册失败']));
            return;
        }

        // Form timing check
        $formTime = (int)($_POST['form_time'] ?? 0);
        if ($formTime > 0 && (time() - $formTime) < 2) {
            $this->view('register', $this->regViewData(['error' => '提交过快，请重试']));
            return;
        }

        // Rate limit: 3 registrations per hour per IP
        $firewall = \App\Core\Firewall::getInstance();
        $ip = $firewall->getClientIP();
        $rlResult = $firewall->checkRateLimit($ip, 'register', 3, 3600);
        if (!$rlResult['allowed']) {
            $this->view('register', $this->regViewData(['error' => '注册过于频繁，请稍后再试']));
            return;
        }

        $this->verifyCsrfToken();

        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $passwordConfirm = $_POST['password_confirm'] ?? '';
        $captcha = (int)($_POST['captcha'] ?? 0);
        $captchaAnswer = (int)($_POST['captcha_answer'] ?? 0);

        // Captcha check
        if ($captcha !== $captchaAnswer) {
            $this->view('register', $this->regViewData(['error' => '验证码错误', 'old_username' => $username]));
            return;
        }

        // Username validation
        if (!preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username)) {
            $this->view('register', $this->regViewData(['error' => '用户名需为3-20位字母、数字或下划线', 'old_username' => $username]));
            return;
        }

        // Password match
        if ($password !== $passwordConfirm) {
            $this->view('register', $this->regViewData(['error' => '两次密码不一致', 'old_username' => $username]));
            return;
        }

        // Password strength
        $pwCheck = Security::validatePassword($password);
        if (!$pwCheck['valid']) {
            $this->view('register', $this->regViewData(['error' => implode('；', $pwCheck['errors']), 'old_username' => $username]));
            return;
        }

        // Check username uniqueness
        $userModel = new User();
        if ($userModel->findByUsername($username)) {
            $this->view('register', $this->regViewData(['error' => '用户名已被占用', 'old_username' => $username]));
            return;
        }

        // Create user
        $created = $userModel->create($username, $password, 'user', true);
        if (!$created) {
            $this->view('register', $this->regViewData(['error' => '注册失败，请重试', 'old_username' => $username]));
            return;
        }

        // Get new user and create default category
        $newUser = $userModel->findByUsername($username);
        if ($newUser) {
            $catModel = new Category();
            $catModel->create((int)$newUser['id'], '默认', 'default', '默认分类', true);
        }

        Logger::info("新用户注册: $username");
        $this->view('register', $this->regViewData(['success' => '注册成功！请登录。']));
    }
}
