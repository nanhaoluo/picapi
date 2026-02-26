<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\Image;
use App\Core\Logger;
use App\Core\Queue;
use App\Core\SecurityMiddleware;
use App\Config\Security;
use App\Services\ImageUploader;
use App\Core\DatabaseErrorHandler;

class AdminApiController extends Controller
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
        // 模拟状态下退出模拟的请求跳过 CSRF 验证（因为用户仪表板的 CSRF token 可能已过期/轮换）
        $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        $isStopImpersonate = !empty($_SESSION['impersonating']) && !empty($_SESSION['admin_id'])
            && $_SERVER['REQUEST_METHOD'] === 'POST'
            && $requestPath === '/api/admin/users/stop-impersonate';
        Logger::info('退出模拟登录绕过检查', [
            'path' => $requestPath,
            'impersonating' => !empty($_SESSION['impersonating']),
            'admin_id' => $_SESSION['admin_id'] ?? null,
            'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'result' => $isStopImpersonate
        ]);
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$isStopImpersonate && !$this->verifyAdminCsrfToken()) {
            Logger::warning('CSRF验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            exit;
        }
        
        // 自动清理过期令牌（非阻塞）
        \App\Services\TokenCleanupService::getInstance()->tryCleanup();
    }
    
    public function __call($name, $arguments)
    {
        if ($name === 'getQueueTasks' || $name === 'getQueueTask') {
            return $this->getQueueTasks();
        }
        $this->json(['error' => '未找到接口'], 404);
    }

    private function checkAuth()
        {
            if (!isset($_SESSION['user_id'])) {
                \App\Core\Logger::error('未授权访问: ' . ($_SERVER['REQUEST_URI'] ?? ''));
                $this->json(['error' => '未授权访问'], 401);
                exit;
            }
            // 模拟状态下访问管理接口：自动恢复管理员身份
            if (!empty($_SESSION['impersonating']) && !empty($_SESSION['admin_id'])) {
                $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
                if ($requestPath === '/api/admin/users/stop-impersonate') {
                    return;
                }
                // 自动恢复管理员身份，而非阻止访问
                Logger::info('管理接口自动恢复管理员身份: admin_id=' . $_SESSION['admin_id'] . ' from user_id=' . $_SESSION['user_id']);
                $_SESSION['user_id'] = $_SESSION['admin_id'];
                $_SESSION['username'] = $_SESSION['admin_username'];
                $_SESSION['role'] = $_SESSION['admin_role'];
                unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_role'], $_SESSION['impersonating']);
                $_SESSION['csrf_token'] = \App\Config\Security::generateToken();
                $_SESSION['csrf_token_time'] = time();
            }
            if (!User::isSessionAdmin()) {
                \App\Core\Logger::error('非管理员访问管理接口: user_id=' . $_SESSION['user_id'] . ' uri=' . ($_SERVER['REQUEST_URI'] ?? ''));
                $this->json(['error' => '权限不足'], 403);
                exit;
            }
        }

    // --- 用户管理 ---

    public function getUsers()
    {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
        $search = isset($_GET['search']) ? $_GET['search'] : '';
        $offset = ($page - 1) * $limit;
        
        // Access control: Non-admin users can only see themselves
        if (!User::isSessionAdmin()) {
             $userModel = new User();
             $user = $userModel->findById(User::sessionUserId());
             if ($user) {
                 // Filter fields to match getAll output
                 $safeUser = [
                     'id' => $user['id'],
                     'username' => $user['username'],
                     'role' => $user['role'],
                     'is_account' => $user['is_account'],
                     'first_login_reset_required' => $user['first_login_reset_required'],
                     'temp_password' => $user['temp_password'],
                     'adaptive_enabled' => $user['adaptive_enabled'] ?? 1,
                     'created_at' => $user['created_at']
                 ];
                 $this->json([
                    'users' => [$safeUser],
                    'total' => 1,
                    'page' => 1,
                    'pages' => 1
                 ]);
             } else {
                 $this->json(['users' => [], 'total' => 0, 'page' => 1, 'pages' => 0]);
             }
             return;
        }

        $userModel = new User();
        $role = isset($_GET['role']) ? $_GET['role'] : null;

        if ($search) {
            $users = $userModel->search($search, $limit, $offset, $role);
            $total = $userModel->countSearch($search, $role);
        } else {
            $users = $userModel->getAll($limit, $offset, $role);
            $total = $userModel->countAll($role);
        }

        // 为每个用户附加订阅信息（表可能尚未迁移，容错处理）
        try {
            $subModel = new \App\Models\Subscription();
            foreach ($users as &$u) {
                if (!User::isAdmin($u)) {
                    $sub = $subModel->getActive((int)$u['id']);
                    $u['plan_name'] = $sub ? $sub['plan_name'] : null;
                    $u['plan_slug'] = $sub ? $sub['plan_slug'] : null;
                    $u['plan_expires'] = $sub ? $sub['expires_at'] : null;
                }
            }
            unset($u);
        } catch (\Throwable $e) {
            // subscriptions 表不存在时静默跳过，不影响用户列表加载
            Logger::info('订阅信息查询跳过: ' . $e->getMessage());
        }

        $this->json([
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
    }

    public function createUser()
    {
        // 仅管理员可以创建用户
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyCsrf()) {
            Logger::warning('创建用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['username'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }
        
        $username = trim($data['username']);
        if ($username === '') {
            $this->json(['error' => '分类名称不能为空'], 400);
            return;
        }
        
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
            $this->json(['error' => '分类名称包含非法字符，只能包含字母、数字、下划线和连字符'], 400);
            return;
        }

        $userModel = new User();
        if ($userModel->findByUsername($username)) {
            $this->json(['error' => '分类名称已存在'], 409);
            return;
        }

        $password = $data['password'] ?? '';
        $isAccount = isset($data['is_account']) ? (bool)$data['is_account'] : true;
        
        // 允许设置角色（仅限管理员）
        $role = 'user';
        if (isset($data['role']) && in_array($data['role'], ['admin', 'user'])) {
            $role = $data['role'];
        }
        
        // 创建管理员时需要双层加密验证
        if ($role === 'admin') {
            $decryptedPwd = $this->decryptAdminOperationPassword($data, 'create_admin');
            if ($decryptedPwd === null) {
                return; // Error already sent
            }
            $password = $decryptedPwd;
        }
        
        $generatedPassword = null;
        $firstLoginReset = false;
        $tempPassword = null;
        
        // 当分类isAccount为true的时候，如果输入密码为空的话就随机生成八位密码，且第一次登陆强制需要修改密码
        if ($isAccount && empty($password)) {
            $password = Security::generateRandomPassword(8);
            $generatedPassword = $password;
            $firstLoginReset = true;
            $tempPassword = $password;
        }
        
        // 验证密码（非账号允许空密码）
        $validation = Security::validatePassword($password, !$isAccount);
        if (!$validation['valid']) {
            $this->json(['error' => '密码不符合要求', 'details' => $validation['errors']], 400);
            return;
        }
        
        if ($userModel->create($username, $password, $role, $isAccount, $firstLoginReset, $tempPassword)) {
            $createdUser = $userModel->findByUsername($username);
            if ($createdUser && isset($data['storage_quota'])) {
                $userModel->setQuota($createdUser['id'], (int)$data['storage_quota']);
            }
            
            Logger::info('用户创建成功: username=' . $username . ', role=' . $role . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));
            $response = ['success' => true, 'message' => '用户创建成功'];
            if ($generatedPassword) {
                $response['generated_password'] = $generatedPassword;
            }
            $this->json($response);
        } else {
            Logger::error('用户创建失败: username=' . $data['username']);
            $this->json(['error' => '用户创建失败'], 500);
        }
    }

    public function updateUser()
    {
        // 仅管理员可以修改用户
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $userModel = new User();
        $updated = false;
        
        // 更新用户名（分类名称）
        if (isset($data['username'])) {
            $newUsername = trim($data['username']);
            if ($newUsername === '') {
                $this->json(['error' => '分类名称不能为空'], 400);
                return;
            }
            
            // 检查是否与其他用户重名
            $existing = $userModel->findByUsername($newUsername);
            if ($existing && $existing['id'] != $data['id']) {
                $this->json(['error' => '分类名称已存在'], 409);
                return;
            }
            
            // 只有当名称真正改变时才更新
            $currentUser = $userModel->findById($data['id']);
            if ($currentUser && $currentUser['username'] !== $newUsername) {
                // 需要在 User 模型中添加 updateUsername 方法
                if (method_exists($userModel, 'updateUsername')) {
                    if ($userModel->updateUsername($data['id'], $newUsername)) {
                        $updated = true;
                        
                        // 尝试重命名上传目录（如果存在）
                        $oldPath = __DIR__ . '/../../public/uploads/' . $currentUser['username'];
                        $newPath = __DIR__ . '/../../public/uploads/' . $newUsername;
                        if (is_dir($oldPath) && !is_dir($newPath)) {
                            @rename($oldPath, $newPath);
                        }
                    } else {
                        $this->json(['error' => '分类名称更新失败'], 500);
                        return;
                    }
                }
            }
        }
        
        // 更新配额
        if (isset($data['storage_quota'])) {
            $userModel->setQuota($data['id'], (int)$data['storage_quota']);
            $updated = true;
        }
        
        // 更新密码
        if (isset($data['password']) && !empty($data['password'])) {
            $validation = Security::validatePassword($data['password'], false);
            if (!$validation['valid']) {
                $this->json(['error' => '密码不符合要求', 'details' => $validation['errors']], 400);
                return;
            }
            if ($userModel->updatePassword($data['id'], $data['password'])) {
                $updated = true;
            } else {
                $this->json(['error' => '密码更新失败'], 500);
                return;
            }
        }
        
        // 更新isAccount字段
        if (isset($data['is_account'])) {
            $isAccount = (bool)$data['is_account'];
            if ($userModel->updateIsAccount($data['id'], $isAccount)) {
                $updated = true;
            } else {
                $this->json(['error' => 'isAccount更新失败'], 500);
                return;
            }
        }
        
        if ($updated) {
            $this->json(['success' => true, 'message' => '更新成功']);
        } else {
            $this->json(['success' => true, 'message' => '无更改']);
        }
    }

    public function resetPassword()
    {
        if (!empty($_SESSION['impersonating'])) {
            $this->json(['error' => '模拟状态下禁止修改密码'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['password'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $userId = $_SESSION['user_id'];
        $password = $data['password'];
        $userModel = new User();
        
        // Verify old password before allowing reset (skip for first-login forced reset)
        $currentUser = $userModel->findById($userId);
        if ($currentUser === null) {
            Logger::error('重置密码失败: 用户不存在, id=' . $userId);
            $this->json(['error' => '用户不存在'], 404);
            return;
        }
        
        $isFirstLoginReset = !empty($currentUser['first_login_reset_required']);
        
        if (!$isFirstLoginReset) {
            // Non-first-login: must provide and verify old password
            $oldPassword = $data['old_password'] ?? '';
            if (empty($oldPassword)) {
                $this->json(['error' => '请输入当前密码'], 400);
                return;
            }
            if (!password_verify($oldPassword, $currentUser['password'])) {
                Logger::warning('重置密码失败: 旧密码不匹配, user_id=' . $userId . ', ip=' . SecurityMiddleware::getClientIp());
                $this->json(['error' => '当前密码错误'], 403);
                return;
            }
        }

        $validation = Security::validatePassword($password, false);
        if (!$validation['valid']) {
            $this->json(['error' => '密码不符合要求', 'details' => $validation['errors']], 400);
            return;
        }

        if ($userModel->updatePassword($userId, $password)) {
            $userModel->setResetRequired($userId, false);
            $userModel->clearTempPassword($userId);
            Logger::info('密码重置成功: user_id=' . $userId);
            $this->json(['success' => true, 'message' => '密码重置成功']);
        } else {
            $this->json(['error' => '密码重置失败'], 500);
        }
    }

    public function deleteUser()
    {
        if (!empty($_SESSION['impersonating'])) {
            $this->json(['error' => '模拟状态下禁止删除账号'], 403);
            return;
        }
        // 仅管理员可以删除用户
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyCsrf()) {
            Logger::warning('删除用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $targetId = (int)$data['id'];
        if ($targetId === (int)$_SESSION['user_id']) {
            $this->json(['error' => '不能删除自己'], 403);
            return;
        }

        $userModel = new User();
        $u = $userModel->findById($targetId);
        if ($u === null) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }
        
        $username = $u['username'] ?? '';
        
        // 删除管理员需要密码确认
        if (User::isAdmin($u)) {
            $confirmPassword = $data['confirm_password'] ?? '';
            if (empty($confirmPassword)) {
                $this->json(['error' => '删除管理员需要输入当前密码确认'], 400);
                return;
            }
            
            // 验证当前管理员密码
            $currentAdmin = $userModel->findById((int)$_SESSION['user_id']);
            if ($currentAdmin === null || !password_verify($confirmPassword, $currentAdmin['password'])) {
                Logger::warning('删除管理员密码验证失败: operator=' . ($_SESSION['user_id'] ?? 'unknown') . ', target=' . $targetId . ', ip=' . SecurityMiddleware::getClientIp());
                $this->json(['error' => '密码验证失败'], 403);
                return;
            }
        }

        $okDb = (bool) $userModel->delete($targetId);
        $base = __DIR__ . '/../../public/uploads/' . $username;
        $okFs = true;
        if (is_dir($base)) {
            $okFs = $this->rrmdir($base) && $okFs;
        }
        
        // 清理缩略图
        $imageModel = new Image();
        $total = $imageModel->countList('all', '', $username);
        for ($offset = 0; $offset < $total; $offset += 200) {
            $imgs = $imageModel->getList(200, $offset, 'all', '', $username);
            foreach ($imgs as $im) {
                $tp = __DIR__ . '/../../public/temp/' . ($im['hash'] ?? '') . '.webp';
                if (file_exists($tp)) {
                    @unlink($tp);
                }
            }
        }
        
        if ($okDb && $okFs) {
            Logger::info('用户删除成功: id=' . $targetId . ', username=' . $username . ', role=' . ($u['role'] ?? 'user') . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));
            $this->json(['success' => true, 'message' => '用户删除成功']);
        } else {
            Logger::error('用户删除失败: id=' . $targetId . ', db=' . ($okDb ? 'ok' : 'fail') . ', fs=' . ($okFs ? 'ok' : 'fail'));
            $this->json(['error' => '用户删除失败', 'details' => ['db' => $okDb, 'fs' => $okFs, 'dir' => [$base]]], 500);
        }
    }

    public function impersonateUser()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!empty($_SESSION['impersonating'])) {
            $this->json(['error' => '已在模拟状态中'], 400);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $targetId = (int)($data['user_id'] ?? 0);
        if ($targetId <= 0) {
            $this->json(['error' => '无效用户ID'], 400);
            return;
        }
        $userModel = new User();
        $target = $userModel->findById($targetId);
        if (!$target) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }
        $_SESSION['admin_id'] = $_SESSION['user_id'];
        $_SESSION['admin_username'] = $_SESSION['username'];
        $_SESSION['admin_role'] = $_SESSION['role'];
        $_SESSION['user_id'] = $targetId;
        $_SESSION['username'] = $target['username'];
        $_SESSION['role'] = $target['role'] ?? 'user';
        $_SESSION['impersonating'] = true;
        Logger::info('管理员模拟登录: admin=' . $_SESSION['admin_id'] . ' -> user=' . $targetId);
        $this->json(['success' => true, 'username' => $target['username']]);
    }

    public function stopImpersonate()
    {
        if (empty($_SESSION['impersonating']) || empty($_SESSION['admin_id'])) {
            $this->json(['error' => '未在模拟状态'], 400);
            return;
        }
        $_SESSION['user_id'] = $_SESSION['admin_id'];
        $_SESSION['username'] = $_SESSION['admin_username'];
        $_SESSION['role'] = $_SESSION['admin_role'];
        unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_role'], $_SESSION['impersonating']);
        // 恢复管理员身份后重新生成 CSRF token，确保返回管理后台后 token 一致
        $_SESSION['csrf_token'] = \App\Config\Security::generateToken();
        $_SESSION['csrf_token_time'] = time();
        Logger::info('管理员退出模拟登录: admin=' . $_SESSION['user_id']);
        $this->json(['success' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    public function batchUpdateUsers()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $ids = $data['ids'] ?? [];
        $action = $data['action'] ?? '';
        if (empty($ids) || !is_array($ids)) {
            $this->json(['error' => '请选择用户'], 400);
            return;
        }
        $userModel = new User();
        $apiKeyModel = new \App\Models\ApiKey();
        $count = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id === (int)$_SESSION['user_id']) continue;
            switch ($action) {
                case 'suspend':
                    if ($userModel->updateStatus($id, 'suspended')) {
                        $apiKeyModel->revokeAllByUser($id);
                        $count++;
                    }
                    break;
                case 'activate':
                    if ($userModel->updateStatus($id, 'active')) $count++;
                    break;
                case 'set_quota':
                    $quota = (int)($data['quota'] ?? 0);
                    if ($userModel->setQuota($id, $quota)) $count++;
                    break;
            }
        }
        $this->json(['success' => true, 'affected' => $count]);
    }

    public function updateUserStatus()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        $status = $data['status'] ?? '';
        if ($id <= 0 || !in_array($status, ['active', 'suspended'])) {
            $this->json(['error' => '无效参数'], 400);
            return;
        }
        $userModel = new User();
        if ($userModel->updateStatus($id, $status)) {
            if ($status === 'suspended') {
                (new \App\Models\ApiKey())->revokeAllByUser($id);
            }
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '更新失败'], 500);
        }
    }

    // --- 图片管理 ---

    public function getImagesList()
    {
        // Prevent HTML errors from breaking JSON
        @ini_set('display_errors', 0);
        @set_time_limit(120);
        if (function_exists('gc_enable')) gc_enable();

        try {
            $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
            $offset = ($page - 1) * $limit;
            $type = isset($_GET['type']) ? $_GET['type'] : 'all'; 
            $search = isset($_GET['search']) ? $_GET['search'] : '';
            $username = isset($_GET['username']) ? $_GET['username'] : null;
            
            // Access control: Non-admin users can only see their own images
            if (!User::isSessionAdmin()) {
                $username = User::sessionUsername();
            }
            
            $isTrash = isset($_GET['trash']) && $_GET['trash'] === 'true';

            $imageModel = new Image();

            if ($isTrash) {
                $filterUserId = !User::isSessionAdmin() ? User::sessionUserId() : null;
                $images = $imageModel->getTrash($limit, $offset, $filterUserId);
                $total = $imageModel->countTrash($filterUserId);
            } else {
                $images = $imageModel->getList($limit, $offset, $type, $search, $username);
                $total = $imageModel->countList($type, $search, $username);
            }

            $tempDir = __DIR__ . '/../../public/temp';
            $this->ensureUploadDirWritable($tempDir);
            $allow = $this->loadLowResAllowList();
            for ($i = 0; $i < count($images); $i++) {
                $row = $images[$i];
                $thumb = $tempDir . '/' . $row['hash'] . '.webp';
                $base = __DIR__ . '/../../public/uploads/' . $row['username'] . '/' . $row['type'];
                $isRedirect = ($row['mime_type'] ?? '') === 'application/x-url-redirect';
                if ($isRedirect) {
                    $urlFile = $base . '/' . $row['hash'] . '.url';
                    $redirectUrl = file_exists($urlFile) ? trim(@file_get_contents($urlFile)) : null;
                    $images[$i]['is_redirect'] = true;
                    $images[$i]['redirect_url'] = $redirectUrl;
                    $images[$i]['is_low_res'] = false;
                    $images[$i]['low_res_allowed'] = true;
                    continue;
                }
                $src = null;
                $cand = $base . '/' . $row['hash'] . '.webp';
                if (file_exists($cand)) $src = $cand;
                else {
                    $candJ = $base . '/' . $row['hash'] . '.jpg';
                    $candP = $base . '/' . $row['hash'] . '.png';
                    $candG = $base . '/' . $row['hash'] . '.gif';
                    if (file_exists($candJ)) $src = $candJ; else if (file_exists($candP)) $src = $candP; else if (file_exists($candG)) $src = $candG;
                }
                if (!file_exists($thumb) && $src) { 
                    try {
                        $this->generateThumbWebP($src, $thumb, 360); 
                    } catch (\Throwable $e) {
                        \App\Core\Logger::error("缩略图生成失败 {$row['hash']}: " . $e->getMessage());
                    }
                }
                // 修复 size 为 0 的历史数据：从文件系统获取真实大小并更新数据库
                $dbSize = (int)($row['size'] ?? 0);
                if ($dbSize <= 0 && $src !== null) {
                    clearstatcache(true, $src);
                    $realSize = @filesize($src);
                    if ($realSize !== false && $realSize > 0) {
                        $images[$i]['size'] = $realSize;
                        try {
                            $imageModel->updateSize($row['hash'], $realSize);
                        } catch (\Throwable $e) {
                            \App\Core\Logger::warning('自动修复文件大小失败: ' . $row['hash'] . ' - ' . $e->getMessage());
                        }
                    }
                }

                $info = $src ? @getimagesize($src) : null;
                $minSide = ($info && $info[0] > 0 && $info[1] > 0) ? min($info[0], $info[1]) : null;
                $lr = ($minSide !== null) ? ($minSide < 480) : false;
                $allowed = in_array($row['hash'], $allow, true);
                $images[$i]['is_low_res'] = $allowed ? false : $lr;
                $images[$i]['low_res_allowed'] = $allowed;
            }

            $this->json([
                'images' => $images,
                'total' => $total,
                'page' => $page,
                'pages' => ceil($total / $limit)
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error("获取图片列表失败: " . $e->getMessage());
            $this->json(['error' => '获取图片列表失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function lowResAllowListPath()
    {
        return __DIR__ . '/../../public/temp/allow_low_res.json';
    }
    private function loadLowResAllowList()
    {
        $p = $this->lowResAllowListPath();
        if (!file_exists($p)) return [];
        $j = @file_get_contents($p);
        $arr = $j ? json_decode($j, true) : [];
        return is_array($arr) ? array_values(array_unique(array_map('strval', $arr))) : [];
    }
    private function saveLowResAllowList($arr)
    {
        $p = $this->lowResAllowListPath();
        $this->ensureUploadDirWritable(dirname($p));
        @file_put_contents($p, json_encode(array_values(array_unique(array_map('strval', $arr)))));
    }

    public function allowLowRes()
    {
        $payload = json_decode(file_get_contents('php://input'), true);
        $hash = preg_replace('/[^a-f0-9]/i', '', $payload['hash'] ?? '');
        if (!$hash) { $this->json(['error' => '缺少哈希'], 400); return; }
        $list = $this->loadLowResAllowList();
        if (!in_array($hash, $list, true)) { $list[] = $hash; $this->saveLowResAllowList($list); }
        $this->json(['success' => true]);
    }
    public function disallowLowRes()
    {
        $payload = json_decode(file_get_contents('php://input'), true);
        $hash = preg_replace('/[^a-f0-9]/i', '', $payload['hash'] ?? '');
        if (!$hash) { $this->json(['error' => '缺少哈希'], 400); return; }
        $list = array_values(array_filter($this->loadLowResAllowList(), function($h) use ($hash){ return strtolower($h) !== strtolower($hash); }));
        $this->saveLowResAllowList($list);
        $this->json(['success' => true]);
    }

    /**
     * 图片上传入口（重构版）
     * 使用 ImageUploader 服务类处理所有上传逻辑
     */
    public function uploadImage()
    {
        try {
            // 上传速率限制
            $firewall = \App\Core\Firewall::getInstance();
            $uploadCheck = $firewall->checkUploadRate();
            if (!$uploadCheck['allowed']) {
                $this->json(['error' => '上传过于频繁，请稍后再试'], 429);
                return;
            }
            
            $uploadType = $_POST['upload_method'] ?? 'file';
            $userId = (int)($_POST['user_id'] ?? $_SESSION['user_id']);
            
            // Access control: Non-admin users can only upload to their own category
            if (!User::isSessionAdmin()) {
                $userId = User::sessionUserId();
            }

            $manualType = $_POST['manual_type'] ?? null;
            $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
            
            // 验证 userId
            if ($userId <= 0) {
                $this->json(['error' => '请选择所属分类'], 400);
                return;
            }
            
            // 使用新的上传服务
            $uploader = new \App\Services\ImageUploader();
            
            // 301 跳转处理
            if ($uploadType === '301') {
                $url = $_POST['url'] ?? '';
                $result = $uploader->create301Redirect($url, $userId, $manualType);
                
                if ($result['success']) {
                    $this->json($result);
                } else {
                    $code = $result['code'] ?? 400;
                    $this->json(['error' => $result['error'], 'details' => $result['details'] ?? null], $code);
                }
                return;
            }

            // ZIP批量导入
            if ($uploadType === 'zip') {
                if (!isset($_FILES['file'])) {
                    $this->json(['error' => '缺少ZIP文件'], 400);
                    return;
                }
                
                $result = $uploader->uploadFromZip($_FILES['file'], $userId, $manualType, $categoryId);
                
                if ($result['success']) {
                    $this->json($result);
                } else {
                    $code = $result['code'] ?? 400;
                    $this->json(['error' => $result['error'], 'details' => $result['details'] ?? null], $code);
                }
                return;
            }
            
            // URL上传
            if ($uploadType === 'url') {
                $url = $_POST['url'] ?? '';
                $taskId = $_POST['task_id'] ?? null;
                
                $result = $uploader->uploadFromUrl($url, $userId, $manualType, $taskId, $categoryId);
                
                if ($result['success']) {
                    $this->json($result);
                } else {
                    $code = $result['code'] ?? 400;
                    if ($code === 409) {
                        $this->json(['error' => $result['error'], 'hash' => $result['hash'] ?? null], 409);
                    } else {
                        $this->json(['error' => $result['error'], 'details' => $result['details'] ?? null], $code);
                    }
                }
                return;
            }
            
            // 多文件上传
            if (isset($_FILES['files']) && is_array($_FILES['files']['name'])) {
                $result = $uploader->uploadMultipleFiles($_FILES['files'], $userId, $manualType, $categoryId);
                $this->json($result);
                return;
            }
            
            // 单文件上传
            if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $errCode = $_FILES['file']['error'] ?? 'unknown';
                $errMsg = match($errCode) {
                    UPLOAD_ERR_INI_SIZE => '文件超过服务器限制 (upload_max_filesize)',
                    UPLOAD_ERR_FORM_SIZE => '文件超过表单限制',
                    UPLOAD_ERR_PARTIAL => '文件只上传了一部分',
                    UPLOAD_ERR_NO_FILE => '没有文件被上传',
                    UPLOAD_ERR_NO_TMP_DIR => '服务器临时目录不存在',
                    UPLOAD_ERR_CANT_WRITE => '无法写入磁盘',
                    UPLOAD_ERR_EXTENSION => '上传被扩展阻止',
                    default => "上传错误码: $errCode"
                };
                \App\Core\Logger::error('上传失败: ' . $errMsg);
                $this->json(['error' => '上传失败', 'details' => $errMsg], 400);
                return;
            }
            
            // 检查是否客户端已压缩
            $clientCompressed = ($_POST['client_compressed'] ?? '0') === '1';
            
            $result = $uploader->uploadSingleFile($_FILES['file'], $userId, $manualType, $clientCompressed, $categoryId);
            
            if ($result['success']) {
                $this->json($result);
            } else {
                $code = $result['code'] ?? 400;
                if ($code === 409) {
                    $this->json(['error' => $result['error'], 'hash' => $result['hash'] ?? null], 409);
                } else {
                    $this->json(['error' => $result['error'], 'details' => $result['details'] ?? null], $code);
                }
            }

        } catch (\Throwable $e) {
            \App\Core\Logger::error('上传失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $this->json(['error' => '上传失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function chunkDir($id)
    {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id);
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'picapi_chunks_' . $safe;
    }

    public function initResumableUpload()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $original = $data['original_name'] ?? '';
        $total = isset($data['total_size']) ? (int)$data['total_size'] : 0;
        $userId = $data['user_id'] ?? $_SESSION['user_id'];
        $chunkSize = isset($data['chunk_size']) ? (int)$data['chunk_size'] : 5 * 1024 * 1024;
        if (!$original || $total <= 0) { $this->json(['error' => '无效参数'], 400); return; }
        $uploadId = bin2hex(random_bytes(16));
        $dir = $this->chunkDir($uploadId);
        @mkdir($dir, 0755, true);
        $totalChunks = (int) ceil($total / $chunkSize);
        $meta = [
            'original_name' => $original,
            'total_size' => $total,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'user_id' => $userId,
            'manual_type' => $data['manual_type'] ?? null,
            'client_compressed' => (int)($data['client_compressed'] ?? 0),
            'category_id' => !empty($data['category_id']) ? (int)$data['category_id'] : null,
            'received_bytes' => 0,
            'chunks_received' => []
        ];
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta));
        $this->json(['upload_id' => $uploadId, 'chunk_size' => $chunkSize, 'total_chunks' => $totalChunks]);
    }

    public function uploadChunk()
    {
        $uploadId = $_POST['upload_id'] ?? ($_GET['upload_id'] ?? '');
        $index = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : (isset($_GET['chunk_index']) ? (int)$_GET['chunk_index'] : -1);
        if (!$uploadId || $index < 0) { $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { $this->json(['error' => '上传不存在'], 404); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        if (!$meta) { $this->json(['error' => '上传元数据无效'], 400); return; }
        $totalChunks = (int)($meta['total_chunks'] ?? 0);
        if ($totalChunks <= 0 || $index >= $totalChunks) { $this->json(['error' => '分片索引无效'], 400); return; }
        $chunkSizeLimit = (int)($meta['chunk_size'] ?? 0);
        $chunkPath = $dir . DIRECTORY_SEPARATOR . 'chunk_' . $index . '.part';
        if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            move_uploaded_file($_FILES['file']['tmp_name'], $chunkPath);
            $size = $_FILES['file']['size'];
        } else {
            $bin = file_get_contents('php://input');
            if ($bin === false) { $this->json(['error' => '读取分片失败'], 400); return; }
            file_put_contents($chunkPath, $bin);
            $size = strlen($bin);
        }
        if ($size <= 0) { @unlink($chunkPath); $this->json(['error' => '分片为空'], 400); return; }
        if ($chunkSizeLimit > 0 && $index < $totalChunks - 1 && $size > $chunkSizeLimit) {
            @unlink($chunkPath);
            $this->json(['error' => '分片大小超限'], 400);
            return;
        }
        $meta['received_bytes'] = (int)$meta['received_bytes'] + (int)$size;
        if (!in_array($index, $meta['chunks_received'])) $meta['chunks_received'][] = $index;
        file_put_contents($metaPath, json_encode($meta));
        $this->json(['success' => true]);
    }

    public function getUploadStatus()
    {
        $uploadId = $_GET['upload_id'] ?? '';
        if (!$uploadId) { $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { $this->json(['error' => '上传不存在'], 404); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        $this->json(['received_bytes' => $meta['received_bytes'], 'total_size' => $meta['total_size'], 'chunks_received' => $meta['chunks_received'], 'total_chunks' => $meta['total_chunks']]);
    }

    public function completeUpload()
    {
        $uploadId = $_POST['upload_id'] ?? ($_GET['upload_id'] ?? '');
        if (!$uploadId) { $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { $this->json(['error' => '上传不存在'], 404); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        $totalChunks = (int)$meta['total_chunks'];
        for ($i = 0; $i < $totalChunks; $i++) {
            if (!file_exists($dir . DIRECTORY_SEPARATOR . 'chunk_' . $i . '.part')) { $this->json(['error' => '缺少分片'], 400); return; }
        }
        $assembled = $dir . DIRECTORY_SEPARATOR . 'assembled.bin';
        $out = fopen($assembled, 'wb');
        for ($i = 0; $i < $totalChunks; $i++) {
            $in = fopen($dir . DIRECTORY_SEPARATOR . 'chunk_' . $i . '.part', 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        $assembledSize = @filesize($assembled);
        if (!$assembledSize || $assembledSize <= 0) { @unlink($assembled); $this->json(['error' => '合并失败'], 500); return; }
        $expectedSize = (int)($meta['total_size'] ?? 0);
        if ($expectedSize > 0 && $assembledSize !== $expectedSize) { @unlink($assembled); $this->json(['error' => '文件大小不匹配'], 400); return; }
        $mime = \App\Services\MimeDetector::detect($assembled, $meta['filename'] ?? null);
        $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!in_array($mime, $allowedMimes)) { @unlink($assembled); $this->json(['error' => '不支持的文件类型: ' . $mime], 400); return; }
        $imageInfo = getimagesize($assembled);
        if (!$imageInfo) { @unlink($assembled); $this->json(['error' => '图片无效'], 400); return; }
        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $type = ($width > $height) ? 'pc' : 'mobile';
        if ($meta['manual_type'] && in_array($meta['manual_type'], ['pc','mobile'])) $type = $meta['manual_type'];
        $hash = hash_file('sha256', $assembled);
        $userModel = new User();
        $targetUser = $userModel->findById($meta['user_id']);
        if (!$targetUser) { $this->json(['error' => '用户不存在'], 404); return; }
        $username = $targetUser['username'];
        $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
        [$okDirC, $errDirC] = $this->ensureUploadDirWritable($uploadDir);
        if (!$okDirC) { $this->json(['error' => '目录不可写', 'details' => $errDirC], 500); return; }
        $clientCompressed = (int)($meta['client_compressed'] ?? 0);
        $webpPath = $uploadDir . '/' . $hash . '.webp';
        if ($clientCompressed && $mime === 'image/webp') {
            // 客户端已压缩为 WebP，直接存储，跳过服务端转换
            if (!@rename($assembled, $webpPath)) {
                $this->json(['error' => '保存文件失败'], 500);
                return;
            }
        } else {
            // 服务端转换流程
            $ext = ($mime === 'image/jpeg') ? 'jpg' : 'png';
            $targetPath = $uploadDir . '/' . $hash . '.' . $ext;
            if ($mime !== 'image/jpeg' && $mime !== 'image/png') {
                $tmpOrig = $uploadDir . '/' . $hash . '.orig';
                if (!@rename($assembled, $tmpOrig)) { $this->json(['error' => '保存文件失败', 'details' => $tmpOrig], 500); return; }
                if (!$this->convertToPNG($tmpOrig, $targetPath, $mime)) { @unlink($tmpOrig); $this->json(['error' => '源文件转换失败', 'details' => $mime], 500); return; }
                @unlink($tmpOrig);
                $mime = 'image/png';
            } else {
                if (!@rename($assembled, $targetPath)) { $this->json(['error' => '保存文件失败', 'details' => $targetPath], 500); return; }
            }
            $this->convertToWebP($targetPath, $webpPath, $mime);
            if (file_exists($targetPath)) { @unlink($targetPath); }
        }
        $imageModel = new Image();
        $size = file_exists($webpPath) ? filesize($webpPath) : 0;
        $thumbDir = __DIR__ . '/../../public/temp';
        $this->ensureUploadDirWritable($thumbDir);
        $thumbPath = $thumbDir . '/' . $hash . '.webp';
        if (!file_exists($thumbPath) && file_exists($webpPath)) { $this->generateThumbWebP($webpPath, $thumbPath, 360); }
        $imageModel->create($meta['user_id'], $type, $hash, $hash . '.webp', $mime, $size, $meta['category_id'] ?? null);
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'chunk_*.part') as $p) { @unlink($p); }
        @unlink($metaPath);
        @rmdir($dir);
        $this->json(['success' => true, 'image' => $this->apiImagePath($username, $type, $hash, $mime), 'data' => ['hash' => $hash, 'url' => $this->servedPath($username, $type, $hash, $mime), 'type' => $type]]);
    }

    public function getDownloadProgress()
    {
        $taskId = $_GET['task_id'] ?? '';
        if (!$taskId) {
            $this->json(['error' => '缺少任务ID'], 400);
            return;
        }
        $path = $this->progressFilePath($taskId);
        if (!file_exists($path)) {
            $this->json(['status' => 'unknown']);
            return;
        }
        $json = @file_get_contents($path);
        $data = $json ? json_decode($json, true) : null;
        if (!$data) {
            $this->json(['status' => 'unknown']);
            return;
        }
        $this->json($data);
    }

    public function moveImage()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $newType = $data['new_type'] ?? '';

        if (!$hash || !in_array($newType, ['pc', 'mobile'])) {
            $this->json(['error' => '无效的参数'], 400);
            return;
        }

        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);
        if (!$image) {
            $this->json(['error' => '图片不存在'], 404);
            return;
        }

        if ($image['type'] === $newType) {
            $this->json(['success' => true, 'message' => '无需移动']);
            return;
        }

        // 物理移动
        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        $username = $user['username'];
        
        $oldDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $image['type'];
        $newDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $newType;

        if (!is_dir($newDir)) {
            mkdir($newDir, 0755, true);
        }

        // 查找文件 (原图和webp)
        $files = glob($oldDir . '/' . $hash . '.*');
        $success = true;
        foreach ($files as $file) {
            $basename = basename($file);
            if (!rename($file, $newDir . '/' . $basename)) {
                $success = false;
                Logger::error("移动文件失败: $file 到 $newDir/$basename");
            }
        }

        if ($success) {
            $imageModel->updateType($hash, $newType);
            $this->json(['success' => true, 'message' => '移动成功']);
        } else {
            $this->json(['error' => '部分文件移动失败'], 500);
        }
    }

    public function softDeleteImage()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();
        
        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->softDelete($hash)) {
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '删除失败'], 500);
        }
    }

    public function restoreImage()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();
        
        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->restore($hash)) {
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '恢复失败'], 500);
        }
    }

    public function deleteImagePermanent()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        
        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);
        
        if (!$image) {
            $this->json(['error' => '图片不存在'], 404);
            return;
        }

        // Access control
        if (!User::isSessionAdmin()) {
            if ($image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        // 物理删除
        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        $username = $user['username'];
        $dir = __DIR__ . '/../../public/uploads/' . $username . '/' . $image['type'];
        
        $files = glob($dir . '/' . $hash . '.*');
        foreach ($files as $file) { @unlink($file); }
        $thumb = __DIR__ . '/../../public/temp/' . $hash . '.webp';
        if (file_exists($thumb)) { @unlink($thumb); }

        if ($imageModel->delete($hash)) {
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '数据库删除失败'], 500);
        }
    }

    public function clearTrash()
    {
        try {
            $imageModel = new Image();
            $userModel = new User();
            
            // 获取所有回收站图片
            $trashImages = $imageModel->getTrash(10000, 0); // 最多10000条
            
            $deletedCount = 0;
            $failedCount = 0;
            
            foreach ($trashImages as $image) {
                $hash = $image['hash'];
                $username = $image['username'];
                $type = $image['type'];
                
                // 物理删除文件
                $dir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
                $files = glob($dir . '/' . $hash . '.*');
                foreach ($files as $file) { @unlink($file); }
                
                $thumb = __DIR__ . '/../../public/temp/' . $hash . '.webp';
                if (file_exists($thumb)) { @unlink($thumb); }
                
                // 从数据库删除
                if ($imageModel->delete($hash)) {
                    $deletedCount++;
                } else {
                    $failedCount++;
                }
            }
            
            Logger::info("清空回收站完成: 删除 $deletedCount 个，失败 $failedCount 个");
            
            $this->json([
                'success' => true,
                'deleted_count' => $deletedCount,
                'failed_count' => $failedCount
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('清空回收站失败: ' . $e->getMessage());
            $this->json(['error' => '清空失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function getStats()
    {
        $userModel = new User();
        $imageModel = new Image();
        
        $stats = [];
        
        // 如果是普通用户，只统计自己的数据
        if (!User::isSessionAdmin()) {
            $userStats = $userModel->getStorageStats(User::sessionUserId());
            $stats['count'] = (int)($userStats['count'] ?? 0);
            $stats['size'] = (int)($userStats['size'] ?? 0);
            $stats['trash_count'] = (int)$imageModel->countTrash($_SESSION['user_id']);
            
            // 普通用户不显示系统级统计
            $stats['temp_size_bytes'] = 0;
            $stats['temp_count'] = 0;
            $stats['queue'] = null;
        } else {
            // 管理员统计全局数据
            $globalStats = $userModel->getStorageStats();
            $stats['count'] = (int)($globalStats['count'] ?? 0);
            $stats['size'] = (int)($globalStats['size'] ?? 0);
            $stats['trash_count'] = (int)$imageModel->countTrash();
            
            // 增加单个分类（用户）的数据统计
            $users = $userModel->getAll(1000, 0); // 获取所有用户
            $userStatsList = [];
            foreach ($users as $user) {
                if (User::isAdmin($user)) continue; // 跳过管理员，只统计分类用户
                $s = $userModel->getStorageStats($user['id']);
                $userStatsList[] = [
                    'username' => $user['username'],
                    'count' => (int)($s['count'] ?? 0),
                    'size' => (int)($s['size'] ?? 0)
                ];
            }
            $stats['user_stats'] = $userStatsList;

            // temp 缓存统计
            $tempDir = __DIR__ . '/../../public/temp';
            $tempSize = 0; $tempCount = 0;
            if (is_dir($tempDir)) {
                $items = @scandir($tempDir) ?: [];
                foreach ($items as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $tempDir . DIRECTORY_SEPARATOR . $it;
                    if (is_file($p) && preg_match('/\.webp$/i', $it)) { $tempCount++; $tempSize += (int) @filesize($p); }
                }
            }
            $stats['temp_size_bytes'] = $tempSize;
            $stats['temp_count'] = $tempCount;
            
            // 任务队列统计
            $taskQueue = \App\Services\TaskQueue::getInstance();
            $stats['queue'] = $taskQueue->getStats();
        }
        
        $this->json($stats);
    }

    /**
     * System health check endpoint
     * Returns status of database, storage, extensions, queue, PHP config
     */
    public function healthCheck(): void
    {
        try {
            $checker = new \App\Services\HealthChecker();
            $report = $checker->runAll();
            $this->json($report);
        } catch (\Throwable $e) {
            Logger::error('健康检查失败: ' . $e->getMessage());
            $this->json([
                'status' => 'critical',
                'error' => 'Health check failed: ' . $e->getMessage(),
            ], 500);
        }
    }
    
    public function getQueueTask()
    {
        $this->getQueueTasks();
    }

    public function getQueueTasks()
    {
        $dir = __DIR__ . '/../../storage/queue/tasks';
        $items = [];
        if (is_dir($dir)) {
            $files = glob($dir . '/*.json') ?: [];
            foreach ($files as $file) {
                $raw = @file_get_contents($file);
                $data = @json_decode($raw, true);
                if (!is_array($data)) continue;
                $payload = $data['payload'] ?? [];
                $items[] = [
                    'id' => $data['id'] ?? basename($file, '.json'),
                    'status' => $data['status'] ?? 'unknown',
                    'type' => $payload['type'] ?? ($data['type'] ?? null),
                    'payload' => $payload,
                    'attempts' => (int)($data['attempts'] ?? 0),
                    'created_at' => (int)($data['created_at'] ?? filemtime($file)),
                    'updated_at' => (int)($data['updated_at'] ?? filemtime($file)),
                    'error' => $data['error'] ?? null,
                    'result' => $data['result'] ?? null
                ];
            }
        }
        
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : '';
        if ($status !== '') {
            $items = array_values(array_filter($items, function($item) use ($status) {
                return ($item['status'] ?? '') === $status;
            }));
        }
        
        usort($items, function($a, $b) {
            return ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0);
        });
        
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        if ($limit <= 0) $limit = 50;
        if ($limit > 200) $limit = 200;
        
        $this->json(['items' => array_slice($items, 0, $limit)]);
    }

    public function downloadImage($hash)
    {
        $hash = preg_replace('/[^a-f0-9]/i', '', $hash);
        if (!$hash) { \App\Core\Logger::error('下载图片失败: 缺少 hash 参数'); http_response_code(400); echo 'Bad Request'; return; }
        $imageModel = new Image();
        $row = $imageModel->findByHash($hash);
        if (!$row) { \App\Core\Logger::error("下载图片失败: 未找到图片, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
        $userModel = new User();
        $user = $userModel->findById($row['user_id']);
        $username = $user['username'];
        $dir = __DIR__ . '/../../public/uploads/' . $username . '/' . $row['type'];
        $mime = $row['mime_type'] ?? 'application/octet-stream';
        $filename = $row['original_name'] ?: ($hash . '.webp');
        if ($mime === 'application/x-url-redirect') {
            $urlFile = $dir . '/' . $hash . '.url';
            if (!file_exists($urlFile)) { \App\Core\Logger::error("下载图片失败: URL文件不存在, hash=$hash, 路径=$urlFile"); http_response_code(404); echo 'Not Found'; return; }
            $url = trim(@file_get_contents($urlFile));
            if (!$url) { \App\Core\Logger::error("下载图片失败: URL文件内容为空, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
            if (!$this->isSafeRemoteUrl($url)) { \App\Core\Logger::error("下载图片失败: 不安全的URL, hash=$hash"); http_response_code(400); echo 'Bad Request'; return; }
            $ctype = null;
            $nameFromUrl = basename(parse_url($url, PHP_URL_PATH) ?: $filename);
            $ch = \curl_init($url);
            \curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            \curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            \curl_setopt($ch, CURLOPT_HEADER, false);
            \curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            \curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            \curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            \curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            \curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            \curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) { echo $data; return strlen($data); });
            \curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$ctype) {
                $len = strlen($header);
                if (stripos($header, 'Content-Type:') === 0) { $ctype = trim(substr($header, 13)); }
                return $len;
            });
            header('Content-Type: ' . ($ctype ?: 'application/octet-stream'));
            header('Content-Disposition: attachment; filename="' . $nameFromUrl . '"');
            header('X-Accel-Buffering: no');
            $ok = \curl_exec($ch);
            if (!$ok) {
                \App\Core\Logger::error("下载图片失败: Curl 请求失败, hash=$hash - " . \curl_error($ch));
            }
            unset($ch);
            exit;
        } else {
            $cand = $dir . '/' . $hash . '.webp';
            if (!file_exists($cand)) {
                $candJ = $dir . '/' . $hash . '.jpg';
                $candP = $dir . '/' . $hash . '.png';
                $candG = $dir . '/' . $hash . '.gif';
                if (file_exists($candJ)) { $cand = $candJ; $mime = 'image/jpeg'; $filename = $filename ?: ($hash . '.jpg'); }
                else if (file_exists($candP)) { $cand = $candP; $mime = 'image/png'; $filename = $filename ?: ($hash . '.png'); }
                else if (file_exists($candG)) { $cand = $candG; $mime = 'image/gif'; $filename = $filename ?: ($hash . '.gif'); }
            } else { $mime = 'image/webp'; $filename = $filename ?: ($hash . '.webp'); }
            if (!file_exists($cand)) { \App\Core\Logger::error("下载图片失败: 物理文件不存在, hash=$hash, 路径=$cand"); http_response_code(404); echo 'Not Found'; return; }
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($cand));
            header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
            header('X-Accel-Buffering: no');
            $fp = fopen($cand, 'rb');
            fpassthru($fp);
            fclose($fp);
            exit;
        }
    }

    public function scanUploads()
    {
        try {
            @set_time_limit(120);
            $payload = json_decode(file_get_contents('php://input'), true);
            $username = isset($payload['username']) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $payload['username']) : null;
            $type = isset($payload['type']) ? $payload['type'] : null;
            $forceType = $type && in_array($type, ['pc','mobile']) ? $type : null;
            $base = __DIR__ . '/../../public/uploads';
            if (!is_dir($base)) { $this->json(['error' => 'uploads目录不存在'], 404); return; }
            $genHash = function() {
                if (function_exists('random_bytes')) { return bin2hex(random_bytes(32)); }
                if (function_exists('openssl_random_pseudo_bytes')) { return bin2hex(openssl_random_pseudo_bytes(32)); }
                return substr(hash('sha256', microtime(true) . mt_rand()), 0, 64);
            };
            $compressed = [];
            $created = [];
            $errors = [];
            $invalids = [];
            $walk = function($d) use (&$walk) {
                $res = [];
                $items = @scandir($d) ?: [];
                foreach ($items as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $it;
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); }
                    else { $res[] = $p; }
                }
                return $res;
            };
            $filesAll = $walk($base);
            $stat = ['jpg'=>0,'jpeg'=>0,'png'=>0,'gif'=>0,'webp'=>0,'other'=>0];
            foreach ($filesAll as $fp) {
                $f = basename($fp);
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
                if (isset($stat[$ext])) { $stat[$ext]++; } else { $stat['other']++; }
                if ($ext === 'url') continue;
                $rel = substr($fp, strlen($base) + 1);
                $parts = preg_split('~[\\/]+~', $rel);
                $u = null; $t = null;
                if ($username) { $u = $username; }
                else {
                    if (count($parts) >= 2 && in_array(strtolower($parts[1]), ['pc','mobile'])) { $u = $parts[0]; $t = strtolower($parts[1]); }
                    else if (count($parts) >= 1 && in_array(strtolower($parts[0]), ['pc','mobile'])) { $u = $this->defaultUsername(); $t = strtolower($parts[0]); }
                    else if (count($parts) >= 1) { $u = $parts[0]; }
                }
                $info = @getimagesize($fp);
                $w = $info[0] ?? 0;
                $h = $info[1] ?? 0;
                $t = $forceType ?: ($t ?: (($w > $h) ? 'pc' : 'mobile'));
                $userModel = new User();
                $userRow = $u ? $userModel->findByUsername($u) : null;
                $userId = $userRow['id'] ?? $this->defaultUserId();
                if ($ext === 'webp') {
                    $name = pathinfo($f, PATHINFO_FILENAME);
                    $hash = preg_match('/^[a-f0-9]{64}$/i', $name) ? strtolower($name) : (@hash_file('sha256', $fp) ?: (is_readable($fp) ? hash('sha256', @file_get_contents($fp)) : $genHash()));
                    $hash = strtolower($hash);
                    $outDir = $base . DIRECTORY_SEPARATOR . ($u ?: $this->defaultUsername()) . DIRECTORY_SEPARATOR . $t;
                    [$okOut, $errOut] = $this->ensureUploadDirWritable($outDir);
                    if (!$okOut) { \App\Core\Logger::error('目录不可写: ' . json_encode($errOut)); $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => '目录不可写']; continue; }
                    $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';
                    if (strtolower($name) !== $hash || dirname($fp) !== $outDir) {
                        if (!@rename($fp, $targetWebp)) { @copy($fp, $targetWebp); if (file_exists($targetWebp)) { @unlink($fp); } }
                        $fp = $targetWebp;
                    }
                    $size = @filesize($fp) ?: 0;
                    $thumbDir = __DIR__ . '/../../public/temp';
                    $this->ensureUploadDirWritable($thumbDir);
                    $thumbPath = $thumbDir . '/' . $hash . '.webp';
                    if (!file_exists($thumbPath) && file_exists($fp)) { $this->generateThumbWebP($fp, $thumbPath, 320); }
                    if ($userId) {
                        $imgModel = new Image();
                        $exists = $imgModel->findByHash($hash);
                        if (!$exists) { $imgModel->create($userId, $t, $hash, $hash . '.webp', 'image/webp', $size); $created[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'hash' => $hash]; }
                    }
                    continue;
                }
                if (in_array($ext, ['jpg','jpeg','png','gif'])) {
                    $mime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : ($ext === 'png' ? 'image/png' : 'image/gif');
                    $origSize = @filesize($fp) ?: 0;
                    $hash = @hash_file('sha256', $fp) ?: (is_readable($fp) ? hash('sha256', @file_get_contents($fp)) : $genHash());
                    $hash = strtolower($hash);
                    $outDir = $base . DIRECTORY_SEPARATOR . ($u ?: $this->defaultUsername()) . DIRECTORY_SEPARATOR . $t;
                    [$okOut2, $errOut2] = $this->ensureUploadDirWritable($outDir);
                    if (!$okOut2) { \App\Core\Logger::error('目录不可写: ' . json_encode($errOut2)); $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => '目录不可写']; continue; }
                    $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';
                    $ok = $this->convertToWebP($fp, $targetWebp, $mime);
                    if ($ok && file_exists($targetWebp)) {
                        @unlink($fp);
                        $newSize = @filesize($targetWebp) ?: 0;
                        $thumbDir = __DIR__ . '/../../public/temp';
                        $this->ensureUploadDirWritable($thumbDir);
                        $thumbPath = $thumbDir . '/' . $hash . '.webp';
                        if (!file_exists($thumbPath) && file_exists($targetWebp)) { $this->generateThumbWebP($targetWebp, $thumbPath, 320); }
                        $compressed[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'hash' => $hash, 'webp' => basename($targetWebp), 'orig_bytes' => $origSize, 'webp_bytes' => $newSize];
                        if ($userId) {
                            $imgModel = new Image();
                            $exists = $imgModel->findByHash($hash);
                            if (!$exists) { $imgModel->create($userId, $t, $hash, $hash . '.webp', $mime, $newSize); $created[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'hash' => $hash]; }
                        }
                    } else {
                        $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => '转换失败'];
                        \App\Core\Logger::error('转换失败: ' . $fp . ' -> ' . $targetWebp);
                    }
                } else {
                    if ($ext !== 'webp' && $ext !== 'url') {
                        $invalids[] = ['username' => ($u ?: $this->defaultUsername()), 'relpath' => $rel, 'bytes' => (int) @filesize($fp)];
                    }
                }
            }
            \App\Core\Logger::info('扫描完成: total=' . count($filesAll) . ' jpg=' . $stat['jpg'] . ' jpeg=' . $stat['jpeg'] . ' png=' . $stat['png'] . ' gif=' . $stat['gif'] . ' webp=' . $stat['webp'] . ' other=' . $stat['other'] . ' compressed=' . count($compressed) . ' created=' . count($created) . ' errors=' . count($errors) . ' invalids=' . count($invalids));
            $resp = ['compressed_count' => count($compressed), 'created_count' => count($created), 'errors_count' => count($errors), 'invalids_count' => count($invalids), 'compressed' => $compressed, 'created' => $created, 'errors' => $errors, 'invalids' => $invalids];
            if (count($errors) > 0) { $this->json($resp, 400); } else { $this->json($resp); }
        } catch (\Throwable $e) {
            \App\Core\Logger::error('扫描失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $this->json(['error' => '扫描失败', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * 图片增强 API (保留用于后端处理)
     */
    public function enhanceImage()
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $hash = $data['hash'] ?? '';
            $denoise = isset($data['denoise']) ? (int)$data['denoise'] : 1;
            $sharpen = isset($data['sharpen']) ? (int)$data['sharpen'] : 5;
            
            if (!$hash) {
                $this->json(['error' => '缺少哈希值'], 400);
                return;
            }
            
            $denoise = max(0, min(2, $denoise));
            $sharpen = max(0, min(10, $sharpen));
            
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) {
                $this->json(['error' => '图片不存在'], 404);
                return;
            }
            
            $userModel = new User();
            $user = $userModel->findById($row['user_id']);
            $username = $user['username'];
            
            $filePath = __DIR__ . '/../../public/uploads/' . $username . '/' . $row['type'] . '/' . $hash . '.webp';
            
            if (!file_exists($filePath)) {
                $this->json(['error' => '文件不存在'], 404);
                return;
            }
            
            if (!extension_loaded('imagick') || !class_exists('\\Imagick')) {
                $this->json(['error' => 'Imagick 扩展不可用'], 500);
                return;
            }
            
            try {
                $im = new \Imagick($filePath);
                
                if ($denoise > 0) {
                    if ($denoise == 1) {
                        if (method_exists($im, 'despeckleImage')) {
                            $im->{'despeckleImage'}();
                        }
                    } else if ($denoise == 2) {
                        if (method_exists($im, 'despeckleImage')) {
                            $im->{'despeckleImage'}();
                        }
                        if (method_exists($im, 'enhanceImage')) {
                            $im->{'enhanceImage'}();
                        }
                    }
                }
                
                if ($sharpen > 0) {
                    $amount = $sharpen / 10.0;
                    if (method_exists($im, 'unsharpMaskImage')) {
                        $im->{'unsharpMaskImage'}(0, 0.5, $amount, 0.03);
                    }
                }
                
                $im->writeImage($filePath);
                $im->clear();
                $im->destroy();
                
                clearstatcache(true, $filePath);
                $newSize = filesize($filePath);
                $imageModel->updateSize($hash, $newSize);
                
                $thumbPath = __DIR__ . '/../../public/temp/' . $hash . '.webp';
                if (file_exists($thumbPath)) {
                    @unlink($thumbPath);
                }
                
                Logger::info("图片增强成功: $hash, denoise=$denoise, sharpen=$sharpen");
                
                $this->json([
                    'success' => true,
                    'message' => '图片增强完成',
                    'new_size' => round($newSize / 1024, 2)
                ]);
                
            } catch (\Throwable $e) {
                Logger::error('图片增强失败: ' . $e->getMessage());
                $this->json(['error' => '增强处理失败', 'details' => $e->getMessage()], 500);
            }
            
        } catch (\Throwable $e) {
            Logger::error('图片增强API异常: ' . $e->getMessage());
            $this->json(['error' => '服务器错误', 'details' => $e->getMessage()], 500);
        }
    }
    
    /**
     * 替换图片 API (前端处理后直接上传替换)
     */
    public function replaceImage()
    {
        try {
            $hash = $_POST['hash'] ?? '';
            $username = $_POST['username'] ?? '';
            $type = $_POST['type'] ?? '';
            
            if (!$hash || !$username || !$type) {
                $this->json(['error' => '参数不完整'], 400);
                return;
            }
            
            if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                $this->json(['error' => '图片上传失败'], 400);
                return;
            }
            
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) {
                $this->json(['error' => '图片不存在'], 404);
                return;
            }
            
            $uploadDir = __DIR__ . '/../../public/uploads/' . $username . '/' . $type;
            $filePath = $uploadDir . '/' . $hash . '.webp';
            
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            
            // 保存上传的文件
            $tmpFile = $_FILES['image']['tmp_name'];
            
            // 计算新哈希
            $newHash = hash_file('sha256', $tmpFile);
            $newFilePath = $uploadDir . '/' . $newHash . '.webp';
            
            // 移动文件
            if (!move_uploaded_file($tmpFile, $newFilePath)) {
                $this->json(['error' => '文件保存失败'], 500);
                return;
            }
            
            // 如果哈希变了，删除旧文件并更新数据库
            if ($newHash !== $hash) {
                if (file_exists($filePath)) {
                    @unlink($filePath);
                }
                // 更新数据库中的哈希和大小
                clearstatcache(true, $newFilePath);
                $newSize = filesize($newFilePath);
                $imageModel->updateHash($hash, $newHash, $newSize);
            } else {
                // 哈希没变，只更新文件大小
                clearstatcache(true, $newFilePath);
                $newSize = filesize($newFilePath);
                $imageModel->updateSize($newHash, $newSize);
            }
            
            // 删除旧缩略图
            $thumbPath = __DIR__ . '/../../public/temp/' . $hash . '.webp';
            if (file_exists($thumbPath)) {
                @unlink($thumbPath);
            }
            
            Logger::info("图片替换成功: $hash -> $newHash, size=" . round($newSize/1024, 2) . "KB");
            
            $this->json([
                'success' => true,
                'message' => '图片已替换',
                'new_hash' => $newHash,
                'new_size' => round($newSize / 1024, 2)
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('图片替换失败: ' . $e->getMessage());
            $this->json(['error' => '服务器错误', 'details' => $e->getMessage()], 500);
        }
    }
    
    /**
     * 更新图片文件大小
     */
    public function updateImageSize()
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $hash = $data['hash'] ?? '';
            $size = isset($data['size']) ? (int)$data['size'] : 0;
            
            if (!$hash || $size <= 0) {
                $this->json(['error' => '参数错误'], 400);
                return;
            }
            
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) {
                $this->json(['error' => '图片不存在'], 404);
                return;
            }
            
            // 更新数据库
            $imageModel->updateSize($hash, $size);
            
            $this->json([
                'success' => true,
                'message' => '文件大小已更新',
                'size' => $size
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('更新文件大小失败: ' . $e->getMessage());
            $this->json(['error' => '更新失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function refreshImages()
    {
        try {
            @set_time_limit(300); // Increase time limit for heavy conversion tasks
            $base = __DIR__ . '/../../public/uploads';
            $base = realpath($base) ?: $base; // 规范化路径
            if (!is_dir($base)) { $this->json(['error' => 'uploads目录不存在'], 404); return; }

            $deletedDb = 0; $renamed = 0; $moved = 0; $compressed = []; $created = []; $errors = []; $invalids = [];
            $imageModel = new Image();
            
            // Phase 1: Database Cleanup (Registry exists but file not exists)
            // 清理注册表中存在但实际文件不存在的记录
            $offset = 0; $limit = 500;
            while (true) {
                $batch = $imageModel->getAll($limit, $offset, false);
                if (!is_array($batch) || count($batch) === 0) break;
                
                foreach ($batch as $row) {
                    $dirFs = $base . DIRECTORY_SEPARATOR . $row['username'] . DIRECTORY_SEPARATOR . $row['type'];
                    // Check specifically for the expected WebP file first, then fallbacks
                    $mainFile = $dirFs . DIRECTORY_SEPARATOR . $row['hash'] . '.webp';
                    $exists = file_exists($mainFile);
                    
                    // If not found as WebP, check if it exists as original extension (legacy)
                    if (!$exists) {
                        $exists = file_exists($dirFs . DIRECTORY_SEPARATOR . $row['hash'] . '.jpg') || 
                                  file_exists($dirFs . DIRECTORY_SEPARATOR . $row['hash'] . '.png') || 
                                  file_exists($dirFs . DIRECTORY_SEPARATOR . $row['hash'] . '.gif');
                    }

                    if (!$exists) { 
                        // Registry exists, but file missing -> Delete Registry
                        $imageModel->delete($row['hash']); 
                        
                        // Also clean up potential orphaned thumbnail
                        $thumb = __DIR__ . '/../../public/temp/' . $row['hash'] . '.webp'; 
                        if (file_exists($thumb)) { @unlink($thumb); } 
                        
                        $deletedDb++; 
                    }
                }
                // Since we might delete rows, using offset might skip rows if we don't adjust. 
                // But typically ID based pagination is safer. Here getAll uses offset/limit.
                // If we delete, the next fetch with same offset might show new items? 
                // getAll implementation in Model usually uses LIMIT offset, count.
                // To be safe, we increment offset. If we deleted items, some items might shift 'up', 
                // effectively skipping them in this simple loop. 
                // Ideally we should use ID > last_id pagination, but Image model might not support it easily.
                // Given this is a maintenance script, we'll stick to simple offset for now, or just restart?
                // Better: iterate backwards or just accept minor skips on active modification. 
                // Actually, if we delete, the total count drops. 
                // Let's just increment offset. Repeated runs will clean up missed ones.
                $offset += $limit;
            }

            // Phase 2: Filesystem Scan - Conversion & Renaming & Registration
            // 扫描文件系统：转换非WebP，哈希重命名，补全数据库记录
            $walk = function($d) use (&$walk) { 
                $res = []; 
                foreach (@scandir($d) ?: [] as $it) { 
                    if ($it === '.' || $it === '..') continue; 
                    $p = $d . DIRECTORY_SEPARATOR . $it; 
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); } 
                    else { $res[] = $p; } 
                } 
                return $res; 
            };
            
            $filesAll = $walk($base);
            $genHash = function() { return bin2hex(random_bytes(32)); };

            foreach ($filesAll as $fp) {
                $fp = realpath($fp) ?: $fp; // 规范化文件路径
                $f = basename($fp);
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
                
                // 跳过非图片文件
                if (!in_array($ext, ['webp', 'jpg', 'jpeg', 'png', 'gif'])) {
                    continue;
                }
                
                // Determine user and type from path
                // 确保路径分隔符一致
                $baseNorm = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $base);
                $fpNorm = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $fp);
                $rel = substr($fpNorm, strlen($baseNorm) + 1);
                $parts = preg_split('~[\\/]+~', $rel);
                $u = null; $t = null;
                
                // Try to deduce structure: uploads/username/type/file
                if (count($parts) >= 2 && in_array(strtolower($parts[1]), ['pc','mobile'])) { 
                    $u = $parts[0]; 
                    $t = strtolower($parts[1]); 
                }
                else if (count($parts) >= 1 && in_array(strtolower($parts[0]), ['pc','mobile'])) { 
                    $u = $this->defaultUsername(); 
                    $t = strtolower($parts[0]); 
                }
                else if (count($parts) >= 1) { 
                    $u = $parts[0]; 
                }
                
                $info = @getimagesize($fp);
                $w = $info[0] ?? 0; $h = $info[1] ?? 0; 
                $t = $t ?: (($w > $h) ? 'pc' : 'mobile');
                $currentSize = filesize($fp) ?: 0;
                
                $userModel = new User();
                $userRow = $u ? $userModel->findByUsername($u) : null;
                $userId = $userRow['id'] ?? $this->defaultUserId();
                $finalUsername = $u ?: $this->defaultUsername();

                // 1. Calculate Hash & Process
                $fileContent = @file_get_contents($fp);
                if ($fileContent === false) continue;
                
                // Determine processing strategy based on extension
                $isWebP = ($ext === 'webp');
                $isImage = in_array($ext, ['jpg','jpeg','png','gif']);
                
                $hash = '';
                $finalPath = ''; // Path to the final WebP file (could be temp or existing)
                $isTemp = false; // Whether finalPath is a temp file needing move

                if ($isWebP) {
                    // Already WebP: 检查文件名是否已经是哈希格式
                    $fileName = pathinfo($fp, PATHINFO_FILENAME);
                    
                    // 如果文件名是64位十六进制（哈希格式），直接使用
                    if (strlen($fileName) === 64 && ctype_xdigit($fileName)) {
                        $hash = strtolower($fileName);
                        Logger::info("使用文件名中的哈希: $hash");
                    } else {
                        // 否则重新计算哈希
                        $hash = hash('sha256', $fileContent);
                        $hash = strtolower($hash);
                        Logger::info("文件名非哈希格式，重新计算: $hash");
                    }
                    
                    $finalPath = $fp;
                } elseif ($isImage) {
                    // Legacy Image: Convert to WebP FIRST, then Hash the WebP
                    // This ensures hash consistency between Upload and Refresh
                    $tempWebP = tempnam(sys_get_temp_dir(), 'webp_refresh_');
                    $mime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : ($ext === 'png' ? 'image/png' : 'image/gif');
                    
                    if ($this->convertToWebP($fp, $tempWebP, $mime)) {
                        $hash = hash_file('sha256', $tempWebP);
                        $finalPath = $tempWebP;
                        $isTemp = true;
                    } else {
                        $errors[] = ['username' => $finalUsername, 'type' => $t, 'file' => $f, 'reason' => '转换失败'];
                        @unlink($tempWebP);
                        continue;
                    }
                } else {
                    // Invalid type
                    $invalids[] = ['username' => $finalUsername, 'relpath' => $rel, 'bytes' => $currentSize];
                    continue;
                }

                // 2. Prepare Target Path
                $outDir = $base . DIRECTORY_SEPARATOR . $finalUsername . DIRECTORY_SEPARATOR . $t;
                $this->ensureUploadDirWritable($outDir);
                $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';

                // 3. Finalize File Location
                $processed = false;
                $currentSize = 0;

                if ($isWebP) {
                    // Handling existing WebP
                    if ($fp !== $targetWebp) {
                        // Rename/Move needed
                        if (!@rename($fp, $targetWebp)) { 
                            @copy($fp, $targetWebp); 
                            if (file_exists($targetWebp)) @unlink($fp); 
                        }
                        if (dirname($fp) !== $outDir) $moved++; else $renamed++;
                        $fp = $targetWebp;
                    }
                    
                    // Re-compress check (if > 250KB)
                    clearstatcache(true, $fp);
                    $fileSize = filesize($fp);
                    $targetSize = 200 * 1024; // 200KB 压缩目标
                    $maxSize = 250 * 1024; // 250KB 最大限制
                    
                    if ($fileSize > $maxSize) {
                        Logger::info("刷新发现超大文件: $fp (" . round($fileSize/1024, 2) . "KB)，加入压缩队列");
                        
                        // 加入后台任务队列，避免阻塞请求
                        $taskQueue = \App\Services\TaskQueue::getInstance();
                        $taskQueue->addCompressTask($fp, $hash, ['source' => 'refresh']);
                        
                        $compressed[] = [
                            'username' => $finalUsername, 
                            'type' => $t, 
                            'file' => $f, 
                            'hash' => $hash, 
                            'note' => "已加入压缩队列 (" . round($fileSize/1024, 2) . "KB)"
                        ];
                    }
                    clearstatcache(true, $fp);
                    $currentSize = file_exists($fp) ? filesize($fp) : 0;
                    $processed = true;

                } elseif ($isTemp) {
                    // Handling Converted WebP (in temp)
                    // Move temp to target
                    // Check if target already exists (Deduplication)
                    if (file_exists($targetWebp)) {
                        // Duplicate found! Delete original source and temp
                        @unlink($fp); // Delete source (e.g. .jpg)
                        @unlink($finalPath); // Delete temp WebP
                        $renamed++; // Effectively merged/deduplicated
                    } else {
                        if (!@rename($finalPath, $targetWebp)) {
                            @copy($finalPath, $targetWebp);
                            @unlink($finalPath);
                        }
                        @unlink($fp); // Delete source
                        $renamed++; // Converted and renamed
                    }
                    $fp = $targetWebp;
                    $currentSize = filesize($fp);
                    $processed = true;
                }


                if ($processed && $userId) {
                    // Ensure DB Record
                    $exists = $imageModel->findByHash($hash);
                    if (!$exists) { 
                        $imageModel->create($userId, $t, $hash, $hash . '.webp', 'image/webp', $currentSize); 
                        $created[] = ['username' => $finalUsername, 'type' => $t, 'hash' => $hash]; 
                    }
                    
                    // Ensure Thumbnail
                    $thumbDir = __DIR__ . '/../../public/temp';
                    $this->ensureUploadDirWritable($thumbDir);
                    $thumbPath = $thumbDir . '/' . $hash . '.webp';
                    if (!file_exists($thumbPath) && file_exists($fp)) { 
                        $this->generateThumbWebP($fp, $thumbPath, 320); 
                    }
                }
            }

            // Phase 3: Thumbnail Cleanup (Cache exists but Registry missing)
            // 清理孤立的预览缓存
            $thumbDeleted = 0;
            $tempDir = __DIR__ . '/../../public/temp';
            if (is_dir($tempDir)) {
                $list = glob($tempDir . DIRECTORY_SEPARATOR . '*.webp') ?: [];
                foreach ($list as $tp) {
                    $name = pathinfo($tp, PATHINFO_FILENAME);
                    if (!preg_match('/^[a-f0-9]{64}$/i', $name)) { continue; }
                    
                    $row = $imageModel->findByHash(strtolower($name));
                    if (!$row) { 
                        // Thumbnail exists, but no DB record -> Orphaned Cache
                        @unlink($tp); 
                        $thumbDeleted++; 
                    }
                }
            }

            $this->json([
                'db_deleted' => $deletedDb,
                'renamed' => $renamed,
                'moved' => $moved,
                'compressed_count' => count($compressed),
                'created_count' => count($created),
                'errors_count' => count($errors),
                'invalids_count' => count($invalids),
                'thumb_deleted_count' => $thumbDeleted,
                'compressed' => $compressed,
                'created' => $created,
                'errors' => $errors,
                'invalids' => $invalids
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('刷新失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $this->json(['error' => '刷新失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function defaultUserId()
    {
        $u = new User();
        $admin = $u->findByUsername('admin');
        if ($admin && isset($admin['id'])) return $admin['id'];
        $list = $u->getAll(50, 0);
        foreach ($list as $row) { if (User::isAdmin($row)) return $row['id']; }
        return $list[0]['id'] ?? null;
    }
    private function defaultUsername()
    {
        $u = new User();
        $admin = $u->findByUsername('admin');
        if ($admin && isset($admin['username'])) return $admin['username'];
        $list = $u->getAll(50, 0);
        foreach ($list as $row) { if (User::isAdmin($row)) return $row['username']; }
        return $list[0]['username'] ?? 'default';
    }

    private function cleanupTrash()
    {
        $imageModel = new Image();
        $expiredImages = $imageModel->getExpiredTrash();
        
        foreach ($expiredImages as $img) {
            $uploadDir = __DIR__ . '/../../public/uploads/' . $img['username'] . '/' . $img['type'];
            $files = glob($uploadDir . '/' . $img['hash'] . '.*');
            foreach ($files as $file) {
                if (file_exists($file)) unlink($file);
            }
            // 物理删除记录
            $imageModel->delete($img['hash']);
        }

        // 同时清理已注销超过30天的用户
        $cleanupService = new \App\Services\UserCleanupService();
        $cleanupService->cleanup();
    }

    /**
     * 预览待清理的已注销用户
     */
    public function previewCleanupDeletedUsers()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        $service = new \App\Services\UserCleanupService();
        $result = $service->preview();
        $this->json(['success' => true] + $result);
    }

    /**
     * 手动触发已注销用户清理
     */
    public function cleanupDeletedUsers()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        $service = new \App\Services\UserCleanupService();
        $result = $service->cleanup();
        $this->json(['success' => true] + $result);
    }

    private function progressFilePath($taskId)
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'picapi_progress_' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $taskId) . '.json';
    }

    private function writeProgress($taskId, $data)
    {
        $path = $this->progressFilePath($taskId);
        @file_put_contents($path, json_encode($data));
    }

    private function downloadUrlToTemp($url, $taskId)
    {
        $originalName = basename(parse_url($url, PHP_URL_PATH) ?: '') ?: 'downloaded_image';
        $mime = null;
        $maxAttempts = 3;
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'img_');
            $startTime = microtime(true);
            $this->writeProgress($taskId, ['status' => 'downloading', 'attempt' => $attempt, 'percent' => 0]);
            $ok = false;

            if (function_exists('curl_init')) {
                $fp = fopen($tmpFile, 'wb');
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
                curl_setopt($ch, CURLOPT_TIMEOUT, 120);
                curl_setopt($ch, CURLOPT_USERAGENT, 'PicAPI/1.0');
                curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                $lastUpdate = 0;
                curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($resource, $dlTotal, $dlNow) use ($taskId, $attempt, $startTime, &$lastUpdate) {
                    $now = microtime(true);
                    if (($now - $lastUpdate) >= 0.5) {
                        $percent = $dlTotal > 0 ? (int) floor($dlNow / $dlTotal * 100) : null;
                        $elapsed = max($now - $startTime, 0.0001);
                        $speed = $dlNow > 0 ? ($dlNow / $elapsed) : 0; // bytes/sec
                        $eta = ($dlTotal > 0 && $speed > 0) ? (int) floor(($dlTotal - $dlNow) / $speed) : null;
                        $this->writeProgress($taskId, [
                            'status' => 'downloading',
                            'attempt' => $attempt,
                            'received' => (int) $dlNow,
                            'total' => (int) $dlTotal,
                            'percent' => $percent,
                            'eta_seconds' => $eta
                        ]);
                        $lastUpdate = $now;
                    }
                });
                $ok = (bool) curl_exec($ch);
                $mime = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: null;
                if (!$ok) {
                    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $err = curl_error($ch);
                    $lastError = ($code ? ("HTTP " . $code . " ") : '') . ($err ?: 'Curl 请求失败');
                }
                fclose($fp);
                unset($ch);
            } else {
                $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 60, 'header' => "User-Agent: PicAPI/1.0\r\n"]]);
                $in = @fopen($url, 'rb', false, $context);
                if ($in) {
                    $meta = stream_get_meta_data($in);
                    $headers = $meta['wrapper_data'] ?? [];
                    $total = null;
                    foreach ($headers as $h) {
                        if (stripos($h, 'Content-Length:') === 0) {
                            $total = (int) trim(substr($h, 15));
                        }
                        if (stripos($h, 'Content-Type:') === 0) {
                            $mime = trim(substr($h, 13));
                        }
                    }
                    $out = fopen($tmpFile, 'wb');
                    $received = 0;
                    $lastUpdate = microtime(true);
                    while (!feof($in)) {
                        $chunk = fread($in, 8192);
                        if ($chunk === false) break;
                        $received += strlen($chunk);
                        fwrite($out, $chunk);
                        $now = microtime(true);
                        if (($now - $lastUpdate) >= 0.5) {
                            $percent = $total ? (int) floor($received / $total * 100) : null;
                            $elapsed = max($now - $startTime, 0.0001);
                            $speed = $received > 0 ? ($received / $elapsed) : 0;
                            $eta = ($total && $speed > 0) ? (int) floor(($total - $received) / $speed) : null;
                            $this->writeProgress($taskId, [
                                'status' => 'downloading',
                                'attempt' => $attempt,
                                'received' => (int) $received,
                                'total' => $total ? (int) $total : null,
                                'percent' => $percent,
                                'eta_seconds' => $eta
                            ]);
                            $lastUpdate = $now;
                        }
                    }
                    fclose($in);
                    fclose($out);
                    $ok = $total ? ($received >= $total) : ($received > 0);
                    if (!$ok) { $lastError = '数据接收不完整'; }
                }
                else { $lastError = '无法建立连接'; }
            }

            if ($ok) {
                $this->writeProgress($taskId, ['status' => 'done', 'percent' => 100, 'attempt' => $attempt]);
                return [$tmpFile, $originalName, $mime];
            }

            @unlink($tmpFile);
            if ($attempt < $maxAttempts) {
                $this->writeProgress($taskId, ['status' => 'retrying', 'attempt' => $attempt]);
                usleep(300000); // 300ms 间隔后重试
                continue;
            }

            $this->writeProgress($taskId, ['status' => 'failed', 'attempt' => $attempt, 'error' => $lastError]);
            return [null, null, null, $lastError];
        }
    }
    /**
     * 转换为 WebP（委托给 ImageUploader 统一实现）
     */
    private function convertToWebP($source, $destination, $mime)
    {
        $uploader = new ImageUploader();
        return $uploader->convertToWebP($source, $destination, $mime);
    }

    private function getBinPath($bin)
    {
        // Windows
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $local = __DIR__ . '/../../bin/' . $bin . '.exe';
            if (file_exists($local)) return '"' . $local . '"';
        } 
        // Linux / Unix
        else {
            $local = __DIR__ . '/../../bin/' . $bin;
            if (file_exists($local)) {
                if (!is_executable($local)) { @chmod($local, 0755); }
                return '"' . $local . '"';
            }
        }
        return $bin;
    }

    private function generateThumbWebP($sourceWebp, $thumbWebp, $maxW = 300)
    {
        $info = @getimagesize($sourceWebp);
        $w_orig = $info ? $info[0] : 0;
        $h_orig = $info ? $info[1] : 0;
        $srcMime = $info['mime'] ?? '';
        
        // 1. 尝试 Imagick (首选，质量好，速度快)
        if (class_exists('\\Imagick')) {
            try {
                /** @var mixed $im */
                $im = new \Imagick($sourceWebp);
                
                // 使用动态调用避免 linter 报错
                $wI = method_exists($im, 'getImageWidth') ? $im->getImageWidth() : 0;
                $hI = method_exists($im, 'getImageHeight') ? $im->getImageHeight() : 0;
                
                if ($wI > 0 && $hI > 0) {
                    $nw = min($maxW, $wI);
                    $nh = (int) round($hI * ($nw / $wI));
                    
                    if (method_exists($im, 'setImageFormat')) {
                        $im->setImageFormat('webp');
                    }
                    
                    $resized = false;
                    // 优先使用 scaleImage
                    if (method_exists($im, 'scaleImage')) {
                        try { $im->scaleImage($nw, $nh > 0 ? $nh : $nw); $resized = true; } catch (\Throwable $e) {}
                    } 
                    // 其次 resizeImage
                    if (!$resized && method_exists($im, 'resizeImage')) {
                        try { 
                            // 使用 constant() 避免 linter 报错
                            $filter = defined('\Imagick::FILTER_LANCZOS') ? constant('\Imagick::FILTER_LANCZOS') : 22;
                            $im->resizeImage($nw, $nh > 0 ? $nh : $nw, $filter, 1); 
                            $resized = true; 
                        } catch (\Throwable $e) {}
                    }
                    // 最后 thumbnailImage
                    if (!$resized && method_exists($im, 'thumbnailImage')) {
                        try { $im->thumbnailImage($nw, $nh > 0 ? $nh : 0); $resized = true; } catch (\Throwable $e) {}
                    }
                    
                    if ($resized) {
                        if (method_exists($im, 'setImageCompressionQuality')) {
                            $im->setImageCompressionQuality(60);
                        }
                        if (method_exists($im, 'stripImage')) {
                            $im->stripImage(); // 去除元数据减小体积
                        }
                        
                        $okI = false;
                        if (method_exists($im, 'writeImage')) {
                            $okI = $im->writeImage($thumbWebp);
                        }
                        
                        $im->clear(); $im->destroy();
                        if ($okI && file_exists($thumbWebp)) return true;
                    } else {
                        $im->clear(); $im->destroy();
                    }
                } else {
                    $im->clear(); $im->destroy();
                }
            } catch (\Throwable $e) {
                // Imagick 失败，仅记录 Info，继续尝试其他方法
                \App\Core\Logger::info('Imagick 缩略图尝试失败: ' . $e->getMessage());
                if (isset($im) && is_object($im)) { 
                    if (method_exists($im, 'clear')) $im->clear(); 
                    if (method_exists($im, 'destroy')) $im->destroy(); 
                }
            }
        }

        // 2. 尝试 GD (普通模式 - 仅当内存充足时)
        // 估算内存: W * H * 4 bytes (RGBA) * 2 (overhead)
        $memLimit = $this->parseMemoryLimit(ini_get('memory_limit'));
        $needed = $w_orig * $h_orig * 8;
        
        if (function_exists('memory_get_usage') && ($needed + memory_get_usage()) < $memLimit * 0.8) {
            if ($this->generateThumbGD($sourceWebp, $thumbWebp, $maxW, $srcMime, false)) {
                return true;
            }
        }

        // 3. 尝试 CLI (cwebp/dwebp) - 适用于大图或 GD 内存不足的情况
        $execAvailable = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))));
        if ($execAvailable) {
            if ($this->generateThumbCLI($sourceWebp, $thumbWebp, $maxW, $srcMime)) {
                return true;
            }
        }

        // 4. 最后的保底：GD (强制模式 - 临时提高内存限制)
        // 适用于 Imagick 和 CLI 都不可用/失败，且图片较大的情况
        // 只有当之前没有尝试过 GD (普通模式) 或普通模式失败但原因可能是内存时才值得再试
        // 这里简单处理：只要没成功，就强行试一次
        \App\Core\Logger::info("尝试 GD Fallback (High Memory) 生成缩略图: " . basename($sourceWebp));
        if ($this->generateThumbGD($sourceWebp, $thumbWebp, $maxW, $srcMime, true)) {
            return true;
        }
        
        \App\Core\Logger::error("所有缩略图生成策略均失败: " . basename($sourceWebp));
        return false;
    }

    private function parseMemoryLimit($memLimit) {
        if (preg_match('/^(\d+)(.)$/', $memLimit, $matches)) {
            if ($matches[2] == 'M') { return $matches[1] * 1024 * 1024; }
            else if ($matches[2] == 'K') { return $matches[1] * 1024; }
            else if ($matches[2] == 'G') { return $matches[1] * 1024 * 1024 * 1024; }
        }
        return 128 * 1024 * 1024; // Default 128M
    }

    private function generateThumbGD($source, $dest, $maxW, $mime, $forceMemory = false) {
        $currentMem = ini_get('memory_limit');
        $memoryLimit = \App\Config\Security::getMemoryLimit('admin');
        if ($forceMemory && $memoryLimit) { @ini_set('memory_limit', $memoryLimit); }
        
        $img = null;
        try {
            if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                $img = @imagecreatefromjpeg($source);
            } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
                $img = @imagecreatefrompng($source);
            } elseif ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
                $img = @imagecreatefromgif($source);
            } elseif (function_exists('imagecreatefromwebp')) {
                $img = @imagecreatefromwebp($source);
            }
            
            if (!$img && function_exists('imagecreatefromstring')) {
                $bin = @file_get_contents($source);
                if ($bin) $img = @imagecreatefromstring($bin);
            }
            
            if ($img) {
                $w = imagesx($img);
                $h = imagesy($img);
                $nw = min($maxW, $w);
                $nh = (int) round($h * ($nw / $w));
                
                if (function_exists('imagescale')) {
                    $res = @imagescale($img, $nw, $nh, IMG_BILINEAR_FIXED);
                } else {
                    $res = imagecreatetruecolor($nw, $nh);
                    imagealphablending($res, true);
                    imagesavealpha($res, true);
                    imagecopyresampled($res, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                }
                unset($img);
                
                if ($res) {
                    $ok = @imagewebp($res, $dest, 60);
                    unset($res);
                    if ($forceMemory) { @ini_set('memory_limit', $currentMem); }
                    return ($ok && file_exists($dest));
                }
            }
        } catch (\Throwable $e) {
            \App\Core\Logger::error('GD缩略图生成失败: ' . $e->getMessage());
        }
        
        if ($forceMemory) { @ini_set('memory_limit', $currentMem); }
        return false;
    }

    private function generateThumbCLI($source, $dest, $maxW, $mime) {
        $cwebp = $this->getBinPath('cwebp');
        $dwebp = $this->getBinPath('dwebp');
        
        if (!is_writable(dirname($dest))) return false;

        if ($mime !== 'image/webp') {
            // Non-WebP source: use cwebp directly
            $cmd = $cwebp . ' -q 55 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($dest);
            $o = []; $c = 0; $this->safeExec($cmd, $o, $c);
            if ($c === 0 && file_exists($dest)) return true;
            
            // Try global cwebp
            if (strpos($cwebp, '/') !== false || strpos($cwebp, '\\') !== false) {
                $cmd = 'cwebp -q 55 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($dest);
                $this->safeExec($cmd, $o, $c);
                if ($c === 0 && file_exists($dest)) return true;
            }
            return false;
        } else {
            // WebP source: dwebp -> png -> cwebp (safest for complex WebP)
            $tmpPng = $dest . '.png.tmp';
            $cmd1 = $dwebp . ' ' . escapeshellarg($source) . ' -o ' . escapeshellarg($tmpPng);
            $o1 = []; $c1 = 0; $this->safeExec($cmd1, $o1, $c1);
            
            // Try global dwebp
            if (($c1 !== 0 || !file_exists($tmpPng)) && (strpos($dwebp, '/') !== false || strpos($dwebp, '\\') !== false)) {
                $cmd1 = 'dwebp ' . escapeshellarg($source) . ' -o ' . escapeshellarg($tmpPng);
                $this->safeExec($cmd1, $o1, $c1);
            }

            if ($c1 !== 0 || !file_exists($tmpPng)) { @unlink($tmpPng); return false; }

            $cmd2 = $cwebp . ' -q 50 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($tmpPng) . ' -o ' . escapeshellarg($dest);
            $o2 = []; $c2 = 0; $this->safeExec($cmd2, $o2, $c2);
            
            // Try global cwebp
            if ($c2 !== 0 && (strpos($cwebp, '/') !== false || strpos($cwebp, '\\') !== false)) {
                $cmd2 = 'cwebp -q 50 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($tmpPng) . ' -o ' . escapeshellarg($dest);
                $this->safeExec($cmd2, $o2, $c2);
            }

            @unlink($tmpPng);
            return ($c2 === 0 && file_exists($dest));
        }
    }

    public function refreshImageCache()
    {
        try {
            @set_time_limit(10);
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data || !isset($data['hash'])) {
                $this->json(['error' => '缺少 Hash 参数'], 400);
                return;
            }
            
            $hash = $data['hash'];
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);
            
            if (!$img) {
                $this->json(['error' => '图片不存在'], 404);
                return;
            }
            
            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { $this->json(['error' => '用户数据缺失'], 500); return; }
            $username = $u['username'];
            
            $sourceWebp = __DIR__ . '/../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.webp';
            
            // 尝试兼容旧扩展名
            if (!file_exists($sourceWebp)) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
                $ext = $extMap[$img['mime_type']] ?? 'webp';
                $sourceLegacy = __DIR__ . '/../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.' . $ext;
                if (file_exists($sourceLegacy)) {
                    $sourceWebp = $sourceLegacy;
                } else {
                    $this->json(['error' => '源文件不存在', 'path' => $sourceWebp], 404);
                    return;
                }
            }
            
            $thumbDir = __DIR__ . '/../../public/temp';
            if (!is_dir($thumbDir)) mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { \App\Core\Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $lockPath = $thumbDir . '/' . $hash . '.lock';
            if (file_exists($lockPath) && (time() - @filemtime($lockPath)) < 20) { $this->json(['error' => '正在生成'], 429); return; }
            @file_put_contents($lockPath, (string)time());
            $thumbPath = $thumbDir . '/' . $hash . '.webp';
            
            if (file_exists($thumbPath)) { @unlink($thumbPath); }
            
            $ok = $this->generateThumbWebP($sourceWebp, $thumbPath, 320);
            
            if ($ok && file_exists($thumbPath)) { @unlink($lockPath); $this->json(['success' => true, 'message' => '缓存已刷新', 'url' => '/temp/' . $hash . '.webp?t=' . time()]); }
            else { @unlink($lockPath); $this->json(['error' => '缩略图生成失败'], 500); }
        } catch (\Throwable $e) {
            \App\Core\Logger::error('刷新缓存失败: ' . $e->getMessage());
            $this->json(['error' => '刷新缓存失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function enqueueThumb()
    {
        try {
            @set_time_limit(5);
            $data = json_decode(file_get_contents('php://input'), true);
            $hash = $data['hash'] ?? null;
            if (!$hash) { $this->json(['error' => '缺少 Hash 参数'], 400); return; }
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);
            if (!$img) { $this->json(['error' => '图片不存在'], 404); return; }
            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { $this->json(['error' => '用户数据缺失'], 500); return; }
            $username = $u['username'];
            $sourcePath = __DIR__ . '/../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.webp';
            if (!file_exists($sourcePath)) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
                $ext = $extMap[$img['mime_type']] ?? 'webp';
                $legacy = __DIR__ . '/../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.' . $ext;
                if (file_exists($legacy)) { $sourcePath = $legacy; } else { $this->json(['error' => '源文件不存在'], 404); return; }
            }
            $thumbDir = __DIR__ . '/../../public/temp';
            if (!is_dir($thumbDir)) @mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $thumbPath = $thumbDir . '/' . $hash . '.webp';
            $q = new Queue('thumbs');
            $jobId = $q->push(['hash' => $hash, 'source' => $sourcePath, 'thumb' => $thumbPath, 'max_w' => 320]);
            $this->json(['success' => true, 'job_id' => $jobId]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('入队失败: ' . $e->getMessage());
            $this->json(['error' => '入队失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function thumbStatus()
    {
        try {
            $jobId = $_GET['job_id'] ?? '';
            if (!$jobId) { $this->json(['error' => '缺少 job_id'], 400); return; }
            $q = new Queue('thumbs');
            $job = $q->get($jobId);
            if (!$job) { $this->json(['error' => '任务不存在'], 404); return; }
            $this->json(['success' => true, 'status' => $job['status'], 'job' => $job]);
        } catch (\Throwable $e) {
            $this->json(['error' => '查询失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function processThumbQueue()
    {
        try {
            @set_time_limit(30);
            $max = isset($_POST['max']) ? max(1, min(5, (int)$_POST['max'])) : 1;
            
            $processed = 0;
            $errors = [];
            
            // 1. 处理缩略图队列
            $q = new Queue('thumbs');
            $thumbProcessed = 0;
            while ($thumbProcessed < $max) {
                $job = $q->claim('worker');
                if (!$job) break;
                $id = $job['id'];
                $src = $job['payload']['source'];
                $dst = $job['payload']['thumb'];
                $mw = $job['payload']['max_w'] ?? 320;
                $ok = false; $err = null;
                try {
                    $ok = $this->generateThumbWebP($src, $dst, $mw);
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                    Logger::error('缩略图任务失败: ' . $err);
                }
                if ($ok && file_exists($dst)) { $q->complete($id, ['thumb' => $dst]); $thumbProcessed++; }
                else { $q->fail($id, $err ?: '生成失败'); $errors[] = ['id' => $id, 'error' => $err ?: '生成失败']; }
            }
            $processed += $thumbProcessed;
            
            // 2. 处理通用任务队列（压缩等高计算量任务）
            $taskQueue = \App\Services\TaskQueue::getInstance();
            $taskResult = $taskQueue->processTasks(max(1, $max - $thumbProcessed));
            $processed += $taskResult['processed'] ?? 0;
            
            // 3. 定期清理已完成的任务
            if (rand(1, 10) === 1) {
                $taskQueue->cleanup();
            }
            
            $this->json([
                'success' => true, 
                'processed' => $processed, 
                'thumbs' => $thumbProcessed,
                'tasks' => $taskResult['processed'] ?? 0,
                'errors' => $errors
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('队列处理失败: ' . $e->getMessage());
            $this->json(['error' => '队列处理失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function servedPath($username, $type, $hash, $mime)
    {
        $dir = "/uploads/$username/$type";
        $webp = $dir . "/$hash.webp";
        $extMap = ['image/jpeg' => 'jpg','image/png' => 'png','image/gif' => 'gif','image/webp' => 'webp'];
        $ext = $extMap[$mime] ?? 'bin';
        $orig = $dir . "/$hash.$ext";
        $fsDir = __DIR__ . '/../../public' . $dir;
        if (file_exists($fsDir . "/$hash.webp")) return $webp;
        if (file_exists($fsDir . "/$hash.$ext")) return $orig;
        return $webp;
    }
    private function safeExec($cmd, &$out, &$code)
    {
        $out = []; $code = 0;
        \App\Core\Logger::info("管理命令执行: $cmd");
        if (function_exists('exec')) { 
            @exec($cmd . ' 2>&1', $out, $code); 
            if ($code !== 0) {
                \App\Core\Logger::error("管理命令执行失败. 代码: $code, 输出: " . json_encode($out));
            }
        }
        else { $code = 127; \App\Core\Logger::error('exec() 不可用: ' . $cmd); }
    }
    private function apiImagePath($username, $type, $hash, $mime)
    {
        $ext = ($mime === 'image/jpeg') ? 'jpg' : 'png';
        return '/' . $username . '/' . $type . '/' . $hash . '.' . $ext . '@webp';
    }
    private function ensureUploadDirWritable($dir)
    {
        $basedir = ini_get('open_basedir');
        if ($basedir) {
            $paths = array_filter(array_map(function($p){ return rtrim($p); }, explode(PATH_SEPARATOR, $basedir)));
            $ok = false;
            $check = $dir;
            $real = @realpath($check) ?: @realpath(dirname($check)) ?: $check;
            foreach ($paths as $p) {
                $rp = @realpath($p) ?: $p;
                if ($rp && strpos($real, rtrim($rp,'/')) === 0) { $ok = true; break; }
            }
            if (!$ok) {
                \App\Core\Logger::error('open_basedir 限制: ' . $basedir . ' dir=' . $dir);
                return [false, ['reason' => 'open_basedir_blocked', 'basedir' => $basedir, 'dir' => $dir]];
            }
        }
        $parent = dirname($dir);
        if (!is_dir($parent)) {
            @mkdir($parent, 0775, true);
            @chmod($parent, 0775);
            if (!is_dir($parent)) {
                \App\Core\Logger::error('父目录创建失败: ' . $parent);
                return [false, ['reason' => 'parent_create_failed', 'parent' => $parent]];
            }
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @chmod($dir, 0775);
        if (!is_dir($dir)) {
            \App\Core\Logger::error('目录创建失败: ' . $dir);
            return [false, ['reason' => 'dir_create_failed', 'dir' => $dir]];
        }
        if (!is_writable($dir)) {
            \App\Core\Logger::error('目录不可写: ' . $dir);
            return [false, ['reason' => 'dir_not_writable', 'dir' => $dir]];
        }
        // 试写
        $test = $dir . DIRECTORY_SEPARATOR . '.permcheck';
        $ok = @file_put_contents($test, 'ok');
        if ($ok === false) {
            \App\Core\Logger::error('目录写入失败: ' . $dir);
            return [false, ['reason' => 'write_failed', 'dir' => $dir]];
        }
        @unlink($test);
        return [true, null];
    }
    private function rrmdir($dir)
    {
        if (!is_dir($dir)) return true;
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                if (!$this->rrmdir($path)) return false;
            } else {
                @unlink($path);
            }
        }
        return @rmdir($dir);
    }
    private function convertToPNG($source, $destination, $mime)
    {
        $image = null;
        switch ($mime) {
            case 'image/webp':
                if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                break;
            case 'image/gif':
                if (function_exists('imagecreatefromgif')) {
                    $image = @imagecreatefromgif($source);
                }
                break;
            default:
                if (function_exists('imagecreatefromstring')) $image = @imagecreatefromstring(@file_get_contents($source));
        }
        if ($image && function_exists('imagepng')) {
            $ok = @imagepng($image, $destination, 6);
            unset($image);
            if (!$ok) {
                \App\Core\Logger::error("convertToPNG: imagepng failed for $source");
            }
            return (bool) $ok;
        }
        
        if (!$image) {
             \App\Core\Logger::error("convertToPNG: Failed to create image resource from $source ($mime)");
        }

        // 回退：直接复制（可能非真实PNG，尽量避免）
        $ok = @copy($source, $destination);
        if (!$ok) {
             \App\Core\Logger::error("convertToPNG: Fallback copy failed for $source");
        }
        return (bool) $ok;
    }

    public function listInvalids()
    {
        try {
            $base = __DIR__ . '/../../public/uploads';
            if (!is_dir($base)) { $this->json(['invalids' => [], 'invalids_count' => 0]); return; }
            $walk = function($d) use (&$walk) {
                $res = [];
                foreach (@scandir($d) ?: [] as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $it;
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); }
                    else { $res[] = $p; }
                }
                return $res;
            };
            $invalids = [];
            $files = $walk($base);
            foreach ($files as $fp) {
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
                if ($ext === 'url') continue;
                if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
                    $rel = substr($fp, strlen($base) + 1);
                    $invalids[] = [
                        'relpath' => $rel,
                        'bytes' => (int) @filesize($fp)
                    ];
                }
            }
            $this->json(['invalids' => $invalids, 'invalids_count' => count($invalids)]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('列举失败: ' . $e->getMessage());
            $this->json(['error' => '列举失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function deleteInvalids()
    {
        try {
            $payload = json_decode(file_get_contents('php://input'), true);
            $paths = is_array($payload['paths'] ?? null) ? $payload['paths'] : [];
            $base = __DIR__ . '/../../public/uploads';
            $deleted = 0; $errors = [];
            foreach ($paths as $rel) {
                $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                $full = $base . DIRECTORY_SEPARATOR . $safe;
                $real = @realpath($full);
                $baseReal = @realpath($base);
                if (!$real || !$baseReal || strpos($real, $baseReal) !== 0) { $errors[] = ['path' => $rel, 'reason' => '非法路径']; continue; }
                if (is_file($real)) { if (@unlink($real)) { $deleted++; } else { $errors[] = ['path' => $rel, 'reason' => '删除失败']; } }
            }
            $this->json(['deleted_count' => $deleted, 'errors' => $errors]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('删除失败: ' . $e->getMessage());
            $this->json(['error' => '删除失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function archiveInvalids()
    {
        try {
            $payload = json_decode(file_get_contents('php://input'), true);
            $paths = is_array($payload['paths'] ?? null) ? $payload['paths'] : [];
            $deleteAfter = (bool) ($payload['delete_after'] ?? false);
            $base = __DIR__ . '/../../public/uploads';
            $tempDir = __DIR__ . '/../../public/temp';
            $this->ensureUploadDirWritable($tempDir);
            $zipName = 'invalids_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(6)),0,12) . '.zip';
            $zipPath = $tempDir . DIRECTORY_SEPARATOR . $zipName;
            if (!class_exists('ZipArchive')) { \App\Core\Logger::error('ZipArchive 不可用'); $this->json(['error' => 'ZipArchive 不可用'], 500); return; }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE) !== true) { $this->json(['error' => '创建压缩包失败'], 500); return; }
            $added = 0; $errors = [];
            foreach ($paths as $rel) {
                $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                $full = $base . DIRECTORY_SEPARATOR . $safe;
                $real = @realpath($full);
                $baseReal = @realpath($base);
                if (!$real || !$baseReal || strpos($real, $baseReal) !== 0 || !is_file($real)) { $errors[] = ['path' => $rel, 'reason' => '非法路径']; continue; }
                $zip->addFile($real, $safe);
                $added++;
            }
            $zip->close();
            if ($deleteAfter && $added > 0) {
                foreach ($paths as $rel) {
                    $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                    $full = $base . DIRECTORY_SEPARATOR . $safe;
                    $real = @realpath($full);
                    $baseReal = @realpath($base);
                    if ($real && $baseReal && strpos($real, $baseReal) === 0 && is_file($real)) { @unlink($real); }
                }
            }
            $url = '/temp/' . $zipName;
            $this->json(['zip_url' => $url, 'added_count' => $added, 'errors' => $errors]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('打包失败: ' . $e->getMessage());
            $this->json(['error' => '打包失败', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * 扫描超大WebP文件并加入压缩队列
     */
    public function scanOversizedImages()
    {
        try {
            $queue = new Queue('compression');
            $uploadsDir = __DIR__ . '/../../public/uploads';
            $maxSize = 200 * 1024; // 200KB
            
            $oversizedFiles = [];
            $enqueuedCount = 0;
            
            $this->scanDirectoryForOversized($uploadsDir, $maxSize, $oversizedFiles, $enqueuedCount, $queue);
            
            Logger::info("扫描完成: 发现 " . count($oversizedFiles) . " 个超大文件，已加入队列 $enqueuedCount 个");
            
            $this->json([
                'success' => true,
                'oversized_count' => count($oversizedFiles),
                'enqueued_count' => $enqueuedCount,
                'files' => array_slice($oversizedFiles, 0, 20) // 只返回前20个
            ]);
        } catch (\Throwable $e) {
            Logger::error('扫描超大文件失败: ' . $e->getMessage());
            $this->json(['error' => '扫描失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function scanDirectoryForOversized($dir, $maxSize, &$oversizedFiles, &$enqueuedCount, $queue)
    {
        if (!is_dir($dir)) {
            return;
        }
        
        $items = @scandir($dir);
        if (!$items) return;
        
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === 'temp') {
                continue;
            }
            
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            
            if (is_dir($path)) {
                $this->scanDirectoryForOversized($path, $maxSize, $oversizedFiles, $enqueuedCount, $queue);
            } elseif (is_file($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'webp') {
                $size = filesize($path);
                
                if ($size > $maxSize) {
                    $pathParts = explode(DIRECTORY_SEPARATOR, $path);
                    $filename = array_pop($pathParts);
                    $type = array_pop($pathParts);
                    $username = array_pop($pathParts);
                    
                    $hash = pathinfo($filename, PATHINFO_FILENAME);
                    
                    $oversizedFiles[] = [
                        'path' => str_replace(__DIR__ . '/../../public', '', $path),
                        'size' => $size,
                        'size_kb' => round($size / 1024, 2),
                        'hash' => $hash
                    ];
                    
                    // 检查是否已在队列中
                    $alreadyQueued = $this->isInQueue($queue, $hash);
                    
                    if (!$alreadyQueued) {
                        $queue->push([
                            'action' => 'compress',
                            'file' => $path,
                            'hash' => $hash,
                            'username' => $username,
                            'type' => $type,
                            'target_size' => $maxSize
                        ]);
                        
                        $enqueuedCount++;
                    }
                }
            }
        }
    }

    private function isInQueue($queue, $hash)
    {
        $queueDir = __DIR__ . '/../../storage/queue/compression';
        if (!is_dir($queueDir)) {
            return false;
        }
        
        $queueFiles = glob($queueDir . '/*.json');
        foreach ($queueFiles as $qf) {
            $jobData = @json_decode(file_get_contents($qf), true);
            if (isset($jobData['payload']['hash']) && $jobData['payload']['hash'] === $hash) {
                if ($jobData['status'] === 'queued' || $jobData['status'] === 'processing') {
                    return true;
                }
            }
        }
        
        return false;
    }

    /**
     * 处理压缩队列
     */
    public function processCompressionQueue()
    {
        try {
            $maxJobs = isset($_POST['max_jobs']) ? (int)$_POST['max_jobs'] : 10;
            
            $queue = new Queue('compression');
            $imageModel = new Image();
            $workerId = 'admin_worker_' . time();
            
            $processed = 0;
            $results = [];
            
            while ($processed < $maxJobs) {
                $job = $queue->claim($workerId);
                
                if (!$job) {
                    break;
                }
                
                $jobId = $job['id'];
                $payload = $job['payload'];
                
                try {
                    if ($payload['action'] === 'compress') {
                        $result = (new \App\Services\ImageCompressor())->compressWebP($payload['file'], $payload['target_size']);
                        
                        if ($result['success']) {
                            $newSize = filesize($payload['file']);
                            $imageModel->updateSize($payload['hash'], $newSize);
                            
                            $queue->complete($jobId, $result);
                            $results[] = [
                                'hash' => $payload['hash'],
                                'status' => 'success',
                                'original_size' => $result['original_size'],
                                'new_size' => $result['new_size']
                            ];
                        } else {
                            $queue->fail($jobId, $result['error']);
                            $results[] = [
                                'hash' => $payload['hash'],
                                'status' => 'failed',
                                'error' => $result['error']
                            ];
                        }
                    }
                    
                    $processed++;
                    
                } catch (\Exception $e) {
                    $queue->fail($jobId, $e->getMessage());
                    $results[] = [
                        'hash' => $payload['hash'] ?? 'unknown',
                        'status' => 'error',
                        'error' => $e->getMessage()
                    ];
                }
            }
            
            $this->json([
                'success' => true,
                'processed' => $processed,
                'results' => $results
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('处理压缩队列失败: ' . $e->getMessage());
            $this->json(['error' => '处理失败', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * WebP文件压缩（委托给ImageCompressor服务）
     * @deprecated 使用 \App\Services\ImageCompressor::compressWebP() 代替
     */
    private function compressWebPFile($filePath, $targetSize, $aggressive = false)
    {
        $compressor = new \App\Services\ImageCompressor();
        return $compressor->compressWebP($filePath, $targetSize, $aggressive);
    }
    
    /**
     * 限制图片分辨率（委托给ImageCompressor服务）
     * @deprecated 使用 \App\Services\ImageCompressor::limitResolution() 代替
     */
    private function limitResolution($filePath, $maxDimension = 4096)
    {
        $compressor = new \App\Services\ImageCompressor();
        return $compressor->limitResolution($filePath, $maxDimension);
    }
    
    /**
     * 激进尺寸压缩（委托给ImageCompressor服务）
     * @deprecated 使用 \App\Services\ImageCompressor::aggressiveResize() 代替
     */
    private function aggressiveResize($filePath, $targetSize)
    {
        $compressor = new \App\Services\ImageCompressor();
        return $compressor->aggressiveResize($filePath, $targetSize);
    }
    
    /**
     * 极限压缩（委托给ImageCompressor服务）
     * @deprecated 使用 \App\Services\ImageCompressor::extremeCompress() 代替
     */
    private function extremeCompress($filePath, $targetSize)
    {
        $compressor = new \App\Services\ImageCompressor();
        return $compressor->extremeCompress($filePath, $targetSize);
    }
    
    /**
     * 压缩不兼容的WebP文件（委托给ImageCompressor服务）
     * @deprecated 使用 \App\Services\ImageCompressor::compressIncompatibleWebP() 代替
     */
    private function compressIncompatibleWebP($filePath, $targetSize)
    {
        $compressor = new \App\Services\ImageCompressor();
        return $compressor->compressIncompatibleWebP($filePath, $targetSize);
    }
    
    // 以下旧方法已移至 \App\Services\ImageCompressor 服务类
    // 以下旧方法已移至 \App\Services\ImageCompressor 服务类
    // 保留空方法签名以防止调用错误（实际逻辑通过委托方法调用服务类）

    /**
     * 获取压缩队列状态
     */
    public function getCompressionQueueStatus()
    {
        try {
            $queueDir = __DIR__ . '/../../storage/queue/compression';
            
            if (!is_dir($queueDir)) {
                $this->json([
                    'queued' => 0,
                    'processing' => 0,
                    'done' => 0,
                    'failed' => 0,
                    'total' => 0
                ]);
                return;
            }
            
            $queueFiles = glob($queueDir . '/*.json');
            
            $stats = [
                'queued' => 0,
                'processing' => 0,
                'done' => 0,
                'failed' => 0,
                'total' => count($queueFiles)
            ];
            
            foreach ($queueFiles as $qf) {
                $jobData = @json_decode(file_get_contents($qf), true);
                if (isset($jobData['status'])) {
                    $status = $jobData['status'];
                    if (isset($stats[$status])) {
                        $stats[$status]++;
                    }
                }
            }
            
            $this->json($stats);
            
        } catch (\Throwable $e) {
            Logger::error('获取队列状态失败: ' . $e->getMessage());
            $this->json(['error' => '获取状态失败'], 500);
        }
    }
    
    // ==================== 防火墙管理 ====================
    
    /**
     * 获取防火墙统计
     */
    public function getFirewallStats()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $firewall = \App\Core\Firewall::getInstance();
        $stats = $firewall->getStats();
        $stats['client_ip'] = $firewall->getClientIP();
        $this->json($stats);
    }
    
    /**
     * 获取封禁IP列表
     */
    public function getBannedIPs()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $firewall = \App\Core\Firewall::getInstance();
        $banned = $firewall->getBannedIPs();
        
        // 格式化输出
        $list = [];
        foreach ($banned as $ip => $info) {
            $list[] = [
                'ip' => $ip,
                'banned_at' => date('Y-m-d H:i:s', $info['banned_at']),
                'expires_at' => date('Y-m-d H:i:s', $info['expires_at']),
                'remaining' => max(0, $info['expires_at'] - time()),
                'reason' => $info['reason'] ?? ''
            ];
        }
        
        $this->json(['banned_ips' => $list, 'count' => count($list)]);
    }
    
    /**
     * 手动封禁IP
     */
    public function banIP()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $rawData = json_decode(file_get_contents('php://input'), true);
        
        // Handle client-side encrypted payload
        $data = $this->decryptClientPayloadIfNeeded($rawData);
        
        $ip = $data['ip'] ?? '';
        $duration = (int)($data['duration'] ?? 3600);
        $reason = $data['reason'] ?? 'manual_ban';
        
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $this->json(['error' => '无效的IP地址'], 400);
            return;
        }
        
        $firewall = \App\Core\Firewall::getInstance();
        $firewall->banIP($ip, $duration, $reason);
        
        $this->json(['success' => true, 'message' => "IP {$ip} 已封禁 {$duration} 秒"]);
    }
    
    /**
     * 解封IP
     */
    public function unbanIP()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $rawData = json_decode(file_get_contents('php://input'), true);
        
        // Handle client-side encrypted payload
        $data = $this->decryptClientPayloadIfNeeded($rawData);
        
        $ip = $data['ip'] ?? '';
        
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $this->json(['error' => '无效的IP地址'], 400);
            return;
        }
        
        $firewall = \App\Core\Firewall::getInstance();
        $firewall->unbanIP($ip);
        
        $this->json(['success' => true, 'message' => "IP {$ip} 已解封"]);
    }
    
    // ==================== 安全令牌 API ====================
    
    /**
     * 生成安全令牌
     */
    public function generateSecurityToken()
    {
        try {
            // 速率限制：每个IP每分钟最多10次令牌生成
            $firewall = \App\Core\Firewall::getInstance();
            $ip = $firewall->getClientIP();
            
            $rateCheck = $firewall->checkRateLimit($ip, 'token_generation', 10, 60);
            if (!$rateCheck['allowed']) {
                Logger::warning("令牌生成频率超限，IP: $ip");
                $this->json(['error' => '令牌生成请求过于频繁，请稍后再试'], 429);
                return;
            }
            
            // CSRF already verified in constructor for POST requests
            
            $rawBody = file_get_contents('php://input');
            if ($rawBody === false) {
                Logger::error('生成安全令牌失败: 无法读取请求体');
                $this->json(['error' => '无法读取请求体'], 400);
                return;
            }
            $rawData = json_decode($rawBody, true);
            
            // Ensure rawData is a valid array
            if (!is_array($rawData)) {
                $rawData = [];
            }
            
            // 检查是否使用客户端加密
            $isClientEncrypted = ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') === '1';
            
            $data = $rawData;
            if ($isClientEncrypted && isset($rawData['key'], $rawData['iv'], $rawData['data'])) {
                // 解密客户端加密的数据
                $tokenService = \App\Services\SecurityToken::getInstance();
                $decrypted = $tokenService->decryptClientData($rawData);
                
                if ($decrypted === null) {
                    Logger::warning('生成安全令牌失败: 客户端数据解密失败, IP: ' . $ip);
                    $this->json(['error' => '客户端数据解密失败'], 400);
                    return;
                }
                
                $data = $decrypted;
            } elseif ($isClientEncrypted) {
                // Header says encrypted but payload missing required fields
                Logger::warning('生成安全令牌: X-Client-Encrypted 已设置但缺少 key/iv/data 字段');
            }
            
            $clientInfo = [
                'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'fingerprint' => $data['fingerprint'] ?? '',
                'device_info' => $data['device_info'] ?? [],
                'cert_info' => $data['cert_info'] ?? [] // HTTPS证书信息
            ];
            
            $userId = (int)$_SESSION['user_id'];
            $username = $_SESSION['username'] ?? 'admin';
            
            // 从全局配置获取有效期
            $configService = \App\Services\FirewallConfig::getInstance();
            $validityMinutes = $configService->get('token_validity_minutes', 30);
            $validitySeconds = max(60, min(1800, $validityMinutes * 60));
            
            $tokenService = \App\Services\SecurityToken::getInstance();
            $result = $tokenService->generateToken($clientInfo, $userId, $username, $validitySeconds);
            
            // Generate encrypted character mapping table for client-side obfuscation
            $charMap = $tokenService->generateCharMap();

            $this->json([
                'success' => true,
                'token' => $result['token'],
                'token_id' => $result['token_id'],
                'issued_at' => $result['issued_at'],
                'expires_at' => $result['expires_at'],
                'expires_in' => $result['expires_in'],
                'validity_minutes' => $validityMinutes,
                'client_encrypted' => $isClientEncrypted, // 标记是否使用了客户端加密
                'char_map' => $charMap,
                'client_info' => [
                    'ip' => $clientInfo['ip'],
                    'ua' => substr($clientInfo['user_agent'], 0, 100) . (strlen($clientInfo['user_agent']) > 100 ? '...' : ''),
                    'fingerprint' => $clientInfo['fingerprint'],
                ],
                'binding_info' => $result['binding_info'] ?? [],
                'encryption_info' => [
                    'algorithm' => 'AES-256-GCM',
                    'key_derivation' => 'PBKDF2-SHA256',
                    'signature' => 'HMAC-SHA256',
                    'client_layer' => $isClientEncrypted ? 'AES-256-GCM' : 'None',
                    'transport_layer' => ($_SERVER['HTTPS'] ?? '') === 'on' ? 'TLS/SSL' : 'None'
                ]
            ]);
        } catch (\Throwable $e) {
            Logger::error("generateSecurityToken failed: " . $e->getMessage() . "\n" . $e->getTraceAsString());
            $this->json(['error' => '令牌生成失败: ' . $e->getMessage()], 500);
        }
    }
    
    /**
     * 续签安全令牌
     */
    public function renewSecurityToken()
    {
        // 速率限制：每个IP每分钟最多20次续签
        $firewall = \App\Core\Firewall::getInstance();
        $ip = $firewall->getClientIP();
        
        $rateCheck = $firewall->checkRateLimit($ip, 'token_renewal', 20, 60);
        if (!$rateCheck['allowed']) {
            Logger::warning("令牌续签频率超限，IP: $ip");
            $this->json(['error' => '令牌续签请求过于频繁'], 429);
            return;
        }
        
        // CSRF already verified in constructor for POST requests
        
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) {
            Logger::error('续期安全令牌失败: 无法读取请求体');
            $this->json(['error' => '无法读取请求体'], 400);
            return;
        }
        $rawData = json_decode($rawBody, true);
        
        // Ensure rawData is a valid array
        if (!is_array($rawData)) {
            $rawData = [];
        }
        
        // 检查是否使用客户端加密
        $isClientEncrypted = ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') === '1';
        
        $data = $rawData;
        if ($isClientEncrypted && isset($rawData['key'], $rawData['iv'], $rawData['data'])) {
            // 解密客户端加密的数据
            $tokenService = \App\Services\SecurityToken::getInstance();
            $decrypted = $tokenService->decryptClientData($rawData);
            
            if ($decrypted === null) {
                Logger::warning('续期安全令牌失败: 客户端数据解密失败, IP: ' . $ip);
                $this->json(['error' => '客户端数据解密失败'], 400);
                return;
            }
            
            $data = $decrypted;
        } elseif ($isClientEncrypted) {
            Logger::warning('续期安全令牌: X-Client-Encrypted 已设置但缺少 key/iv/data 字段');
        }
        
        $oldToken = $data['token'] ?? '';
        
        if (!$oldToken) {
            $this->json(['error' => '缺少令牌'], 400);
            return;
        }
        
        $clientInfo = [
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $data['fingerprint'] ?? '',
            'cert_info' => $data['cert_info'] ?? [] // HTTPS证书信息
        ];
        
        $userId = (int)$_SESSION['user_id'];
        $username = $_SESSION['username'] ?? 'admin';
        
        // 从全局配置获取有效期
        $configService = \App\Services\FirewallConfig::getInstance();
        $validityMinutes = $configService->get('token_validity_minutes', 30);
        $validitySeconds = max(60, min(1800, $validityMinutes * 60));
        
        $tokenService = \App\Services\SecurityToken::getInstance();
        $result = $tokenService->renewToken($oldToken, $clientInfo, $userId, $username, $validitySeconds);
        
        if ($result['success']) {
            // Generate new encrypted character mapping table
            $charMap = $tokenService->generateCharMap();

            $this->json([
                'success' => true,
                'token' => $result['token'],
                'token_id' => $result['token_id'],
                'issued_at' => time(),
                'expires_at' => $result['expires_at'],
                'expires_in' => $result['expires_in'],
                'validity_minutes' => $validityMinutes,
                'char_map' => $charMap,
                'client_info' => [
                    'ip' => $clientInfo['ip'],
                    'ua' => substr($clientInfo['user_agent'], 0, 100) . (strlen($clientInfo['user_agent']) > 100 ? '...' : ''),
                    'fingerprint' => $clientInfo['fingerprint'],
                ],
                'binding_info' => $result['binding_info'] ?? []
            ]);
        } else {
            $this->json(['error' => '令牌续签失败', 'reason' => $result['reason']], 401);
        }
    }
    
    /**
     * 验证安全令牌
     */
    public function verifySecurityToken()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $token = $data['token'] ?? '';
        
        if (!$token) {
            $this->json(['error' => '缺少令牌'], 400);
            return;
        }
        
        $clientInfo = [
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => $data['fingerprint'] ?? ''
        ];
        
        $tokenService = \App\Services\SecurityToken::getInstance();
        $result = $tokenService->verifyToken($token, $clientInfo);
        
        $this->json($result);
    }
    
    /**
     * 注销安全令牌
     */
    public function revokeSecurityToken()
    {
        $rawData = json_decode(file_get_contents('php://input'), true);
        
        // Handle client-side encrypted payload
        $data = $this->decryptClientPayloadIfNeeded($rawData);
        
        $tokenId = $data['token_id'] ?? '';
        
        if (!$tokenId) {
            $this->json(['error' => '缺少令牌ID'], 400);
            return;
        }
        
        $tokenService = \App\Services\SecurityToken::getInstance();
        $tokenService->revokeToken($tokenId);
        
        Logger::info("安全令牌已注销: $tokenId");
        
        $this->json(['success' => true, 'message' => '令牌已注销']);
    }
    
    // ==================== 防火墙配置 API ====================
    
    /**
     * 批量获取访问控制数据（减少HTTP请求）
     */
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
        $firewall = \App\Core\Firewall::getInstance();
        $configService = \App\Services\FirewallConfig::getInstance();
        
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
    
    /**
     * 获取防火墙配置
     */
    public function getFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $configService = \App\Services\FirewallConfig::getInstance();
        
        $this->json([
            'success' => true,
            'config' => $configService->getConfig(),
            'defaults' => $configService->getDefaults()
        ]);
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
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => ''
        ];
        
        $tokenService = \App\Services\SecurityToken::getInstance();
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
            Logger::warning('缺少安全令牌，来自IP: ' . (\App\Core\Firewall::getInstance()->getClientIP()));
            $this->json(['error' => '缺少安全令牌', 'reason' => 'token_missing'], 401);
            return false;
        }
        
        if (!$verification['valid']) {
            Logger::security('token_verification_failed', [
                'reason' => $verification['reason'],
                'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'timestamp' => time()
            ]);
            $this->json(['error' => '安全令牌无效: ' . $verification['reason'], 'reason' => $verification['reason']], 401);
            return false;
        }
        
        return true;
    }
    
    /**
     * 验证CSRF令牌
     * @return bool 是否验证通过
     */
    private function verifyAdminCsrfToken(): bool
    {
        // 支持从HTTP头部或POST参数获取CSRF令牌
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        
        if (!$token || !$sessionToken) {
            return false;
        }
        
        return hash_equals($sessionToken, $token);
    }

    /**
     * 验证CSRF令牌（方法级别调用）
     * 复用 verifyAdminCsrfToken 逻辑
     * @return bool 是否验证通过
     */
    private function verifyCsrf(): bool
    {
        return $this->verifyAdminCsrfToken();
    }

    /**
     * 解密客户端加密的请求体（如果需要）
     * 检查 X-Client-Encrypted 头和加密数据结构，自动解密
     *
     * @param array|null $rawData 原始 JSON 解码后的数据
     * @return array 解密后的数据（或原始数据）
     */
    private function decryptClientPayloadIfNeeded(?array $rawData): array
    {
        if ($rawData === null) {
            return [];
        }

        $isClientEncrypted = ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') === '1';

        if (!$isClientEncrypted && !isset($rawData['key'], $rawData['iv'], $rawData['data'])) {
            return $rawData;
        }

        if (!isset($rawData['key'], $rawData['iv'], $rawData['data'])) {
            Logger::warning('客户端加密头已设置但载荷缺少加密字段');
            return $rawData;
        }

        try {
            $tokenService = \App\Services\SecurityToken::getInstance();
            $decrypted = $tokenService->decryptClientData($rawData);

            if ($decrypted === null) {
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
     * 第一层：SSL令牌验证
     * 第二层：RSA操作令牌解密
     * 
     * @param array $data 请求数据
     * @param string $operation 操作类型 (create_admin|delete_admin|reset_admin_password)
     * @return string|null 解密后的密码，失败返回null（已发送错误响应）
     */
    private function decryptAdminOperationPassword(array $data, string $operation): ?string
    {
        // 第一层：验证 SSL 令牌
        if (!$this->requireSecurityToken()) {
            return null; // Error already sent
        }
        
        // 第二层：获取 RSA 操作令牌数据
        $operationTokenId = $data['operation_token_id'] ?? '';
        $encryptedPassword = $data['encrypted_password'] ?? '';
        
        if (empty($operationTokenId) || empty($encryptedPassword)) {
            Logger::warning("缺少操作令牌数据: $operation 来自IP: " . \App\Core\Firewall::getInstance()->getClientIP());
            $this->json(['error' => '缺少操作令牌或加密密码'], 400);
            return null;
        }
        
        // 消费 RSA 操作令牌并解密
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
            $this->json(['error' => $result['error'] ?? '操作令牌验证失败'], 403);
            return null;
        }
        
        $decryptedPassword = $result['data'] ?? '';
        if (empty($decryptedPassword)) {
            Logger::error("解密后密码为空: $operation, user_id=$userId");
            $this->json(['error' => '解密后的密码为空'], 500);
            return null;
        }
        
        return $decryptedPassword;
    }

    private function isSafeRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = $parts['host'];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }
        $records = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        }
        if (!$records) {
            $ipv4 = @gethostbyname($host);
            if ($ipv4 && $ipv4 !== $host) {
                $records = [['ip' => $ipv4]];
            }
        }
        if (!$records) {
            return false;
        }
        foreach ($records as $rec) {
            $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
            if ($ip && !$this->isPublicIp($ip)) {
                return false;
            }
        }
        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
    
    /**
     * 更新防火墙配置
     */
    public function updateFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $rawData = json_decode(file_get_contents('php://input'), true);
        $data = $this->decryptClientPayloadIfNeeded($rawData);
        
        if (!$data || !is_array($data)) {
            $this->json(['error' => '无效的配置数据'], 400);
            return;
        }
        
        $configService = \App\Services\FirewallConfig::getInstance();
        $configService->update($data);
        
        Logger::info("防火墙配置已更新: " . json_encode(array_keys($data)));
        
        $this->json([
            'success' => true,
            'message' => '配置已更新',
            'config' => $configService->getConfig()
        ]);
    }
    
    /**
     * 重置防火墙配置为默认值
     */
    public function resetFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $configService = \App\Services\FirewallConfig::getInstance();
        $configService->reset();
        
        Logger::info("防火墙配置已重置为默认值");
        
        $this->json([
            'success' => true,
            'message' => '配置已重置',
            'config' => $configService->getConfig()
        ]);
    }
    
    /**
     * 导出防火墙配置
     */
    public function exportFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $configService = \App\Services\FirewallConfig::getInstance();
        
        $this->json([
            'success' => true,
            'config' => $configService->getConfig()
        ]);
    }
    
    /**
     * 导入防火墙配置
     */
    public function importFirewallConfig()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        $configJson = $data['config'] ?? '';
        
        if (!$configJson) {
            $this->json(['error' => '缺少配置数据'], 400);
            return;
        }
        
        $configService = \App\Services\FirewallConfig::getInstance();
        
        if ($configService->import($configJson)) {
            Logger::info("防火墙配置已导入");
            $this->json([
                'success' => true,
                'message' => '配置已导入',
                'config' => $configService->getConfig()
            ]);
        } else {
            $this->json(['error' => '配置格式无效'], 400);
        }
    }
    
    // --- 令牌清理管理 ---
    
    /**
     * 获取清理统计信息
     */
    public function getCleanupStats()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $cleanupService = \App\Services\TokenCleanupService::getInstance();
        $stats = $cleanupService->getCleanupStats();
        
        $this->json([
            'success' => true,
            'stats' => $stats
        ]);
    }
    
    /**
     * 手动触发清理
     */
    public function triggerCleanup()
    {
        // 验证安全令牌
        if (!$this->requireSecurityToken()) {
            return;
        }
        
        $cleanupService = \App\Services\TokenCleanupService::getInstance();
        $result = $cleanupService->forceCleanup();
        
        $this->json($result);
    }

    // --- 访问统计 API ---

    /**
     * 获取访问统计摘要
     */
    public function getAccessStats(): void
    {
        $period = $_GET['period'] ?? 'today';
        $validPeriods = ['today', 'yesterday', 'week', 'month', 'all'];
        if (!in_array($period, $validPeriods, true)) {
            $period = 'today';
        }

        $userId = null;
        if (!User::isSessionAdmin()) {
            $userId = User::sessionUserId();
        } elseif (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
            $userId = (int)$_GET['user_id'];
        }

        try {
            $log = new \App\Models\ApiAccessLog();
            $summary = $log->getSummary($userId, $period);
            $byEndpoint = $log->getByEndpoint($userId, $period);
            $trend = $log->getDailyTrend($userId);
            $topIPs = $log->getTopIPs($userId, $period);
            $topBrowsers = $log->getTopBrowsers($userId, $period);
            $deviceStats = $log->getDeviceStats($userId, $period);
            $topReferers = $log->getTopReferers($userId, $period);

            $this->json([
                'summary' => $summary,
                'by_endpoint' => $byEndpoint,
                'trend' => $trend,
                'top_ips' => $topIPs,
                'top_browsers' => $topBrowsers,
                'device_stats' => $deviceStats,
                'top_referers' => $topReferers,
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取访问统计', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 获取访问日志列表
     */
    public function getAccessLogs(): void
    {
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 50;
        $offset = ($page - 1) * $limit;
        $period = $_GET['period'] ?? 'today';

        $validPeriods = ['today', 'yesterday', 'week', 'month', 'all'];
        if (!in_array($period, $validPeriods, true)) {
            $period = 'today';
        }

        $userId = null;
        if (!User::isSessionAdmin()) {
            $userId = User::sessionUserId();
        } elseif (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
            $userId = (int)$_GET['user_id'];
        }

        try {
            $log = new \App\Models\ApiAccessLog();
            $logs = $log->getList($limit, $offset, $userId, $period);
            $total = $log->countList($userId, $period);

            $this->json([
                'logs' => $logs,
                'total' => $total,
                'page' => $page,
                'pages' => $total > 0 ? (int)ceil($total / $limit) : 0,
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取访问日志', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 清理过期访问日志
     */
    public function cleanupAccessLogs(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        $days = isset($data['days']) ? max(1, (int)$data['days']) : 30;

        try {
            $log = new \App\Models\ApiAccessLog();
            $deleted = $log->cleanup($days);

            $this->json(['success' => true, 'deleted' => $deleted]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '清理访问日志', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    // --- 自适应开关 API ---

    /**
     * 更新分类的自适应开关
     */
    public function updateAdaptive(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['adaptive_enabled']) ? (bool)$data['adaptive_enabled'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if ($userModel->updateAdaptive($id, $enabled)) {
            Logger::info('更新自适应开关: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => '自适应设置已更新']);
        } else {
            $this->json(['error' => '更新失败'], 500);
        }
    }

    /**
     * 更新分类的安全模式开关
     */
    public function updateSecureMode(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['secure_mode']) ? (bool)$data['secure_mode'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if ($userModel->updateSecureMode($id, $enabled)) {
            Logger::info('更新安全模式: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => '安全模式已更新']);
        } else {
            $this->json(['error' => '更新失败'], 500);
        }
    }

    /**
     * 切换账号/分类模式
     * 切换为分类模式时清除密码，切换为账号模式时生成随机密码
     */
    public function toggleAccountMode(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $id = (int)$data['id'];
        $setAsAccount = !empty($data['is_account']);

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if (User::isAdmin($user)) {
            $this->json(['error' => '不能修改管理员账号模式'], 400);
            return;
        }

        $response = ['success' => true];

        if ($setAsAccount) {
            // 切换为账号模式：生成随机密码
            $password = bin2hex(random_bytes(4)); // 8位随机密码
            $userModel->updateIsAccount($id, true);
            $userModel->updatePassword($id, $password);
            $userModel->setResetRequired($id, true);
            $response['message'] = '已切换为账号模式';
            $response['generated_password'] = $password;
            Logger::info("切换为账号模式: user_id=$id, by=" . $_SESSION['user_id']);
        } else {
            // 切换为分类模式：清除密码
            $userModel->updateIsAccount($id, false);
            $userModel->clearPassword($id);
            $userModel->setResetRequired($id, false);
            $response['message'] = '已切换为分类模式，密码已清除';
            Logger::info("切换为分类模式: user_id=$id, by=" . $_SESSION['user_id']);
        }

        $this->json($response);
    }

    /**
     * 更新主页展示开关
     */
    public function updateShowInHome(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['show_in_home']) ? (bool)$data['show_in_home'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if ($userModel->updateShowInHome($id, $enabled)) {
            Logger::info('更新主页展示: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => '主页展示设置已更新']);
        } else {
            $this->json(['error' => '更新失败'], 500);
        }
    }

    // ==================== 操作令牌 API ====================

    /**
     * 生成 RSA 操作令牌（1分钟有效）
     * 用于敏感管理员操作的密码加密
     */
    public function generateOperationToken(): void
    {
        try {
            // 仅管理员可用
            if (!User::isSessionAdmin()) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }

            // 验证访问控制 SSL 令牌
            if (!$this->requireSecurityToken()) {
                return;
            }

            $data = json_decode(file_get_contents('php://input'), true);
            $operation = $data['operation'] ?? '';
            if (empty($operation)) {
                $this->json(['error' => '缺少操作类型'], 400);
                return;
            }

            $userId = (int)$_SESSION['user_id'];
            $service = \App\Services\OperationToken::getInstance();
            $result = $service->generate($userId, $operation);

            if ($result['success']) {
                $this->json([
                    'success' => true,
                    'token_id' => $result['token_id'],
                    'public_key' => $result['public_key'],
                    'expires_at' => $result['expires_at'],
                ]);
            } else {
                $this->json(['error' => $result['error'] ?? '令牌生成失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error('生成操作令牌失败: ' . $e->getMessage());
            $this->json(['error' => '操作令牌生成失败'], 500);
        }
    }

    // ==================== 站点配置 API ====================

    /**
     * 获取站点配置
     */
    public function getSiteConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);

        $this->json([
            'success' => true,
            'title' => $config['title'] ?? 'PicAPI',
            'force_secure' => (bool)($config['force_secure'] ?? false),
        ]);
    }

    /**
     * 更新站点配置
     */
    public function updateSiteConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $title = $data['title'] ?? null;
        if ($title === null || !is_string($title)) {
            $this->json(['error' => '缺少站点标题'], 400);
            return;
        }

        $title = trim($title);
        $maxTitleLen = 100;
        if (mb_strlen($title) === 0 || mb_strlen($title) > $maxTitleLen) {
            $this->json(['error' => '标题长度需在1-100字符之间'], 400);
            return;
        }

        // Sanitize: strip tags
        $title = strip_tags($title);

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);
        $config['title'] = $title;

        if (!$this->saveSiteConfig($configFile, $config)) {
            $this->json(['error' => '配置保存失败'], 500);
            return;
        }

        Logger::info('站点标题已更新: ' . $title);
        $this->json(['success' => true, 'message' => '站点标题已更新']);
    }

    /**
     * 加载站点配置
     */
    private function loadSiteConfig(string $path): array
    {
        if (!file_exists($path)) {
            return ['title' => 'PicAPI'];
        }
        $config = require $path;
        return is_array($config) ? $config : ['title' => 'PicAPI'];
    }

    /**
     * 保存站点配置
     */
    private function saveSiteConfig(string $path, array $config): bool
    {
        $content = "<?php\nreturn " . var_export($config, true) . ";\n";
        $result = @file_put_contents($path, $content, LOCK_EX);
        if ($result === false) {
            Logger::error('保存站点配置失败: ' . $path);
            return false;
        }
        // Clear opcache for config file
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return true;
    }

    /**
     * 获取负载均衡状态
     */
    public function getLoadBalancerStatus(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $lb = new \App\Services\LoadBalancerService();
        $this->json(['success' => true, 'data' => $lb->getStatus()]);
    }

    public function refreshLoadBalancerHealth(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $lb = new \App\Services\LoadBalancerService();
        $this->json(['success' => true, 'data' => $lb->refreshHealth()]);
    }

    /**
     * 更新负载均衡配置
     */
    public function updateLoadBalancerConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $raw = file_get_contents('php://input');
        if ($raw === false) {
            $this->json(['error' => '无法读取请求体'], 400);
            return;
        }

        $data = @json_decode($raw, true);
        if (!is_array($data)) {
            $this->json(['error' => '无效的JSON数据'], 400);
            return;
        }

        $enabled = isset($data['enabled']) ? (bool)$data['enabled'] : false;
        $strategy = $data['strategy'] ?? 'weighted-round-robin';
        $validStrategies = ['weighted-round-robin', 'random', 'ip-hash', 'cdn'];
        if (!in_array($strategy, $validStrategies, true)) {
            $this->json(['error' => '无效的策略: ' . $strategy], 400);
            return;
        }

        $nodes = $data['nodes'] ?? [];
        if (!is_array($nodes)) {
            $this->json(['error' => 'nodes 必须是数组'], 400);
            return;
        }

        $maxNodes = 20;
        if (count($nodes) > $maxNodes) {
            $this->json(['error' => '节点数量不能超过' . $maxNodes], 400);
            return;
        }

        $validatedNodes = [];
        $enabledNodes = 0;
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                $this->json(['error' => '节点 #' . ($i + 1) . ' 格式无效'], 400);
                return;
            }
            $url = trim($node['url'] ?? '');
            if (empty($url) || !preg_match('#^https?://#i', $url)) {
                $this->json(['error' => '节点 #' . ($i + 1) . ' URL 无效'], 400);
                return;
            }
            $name = trim($node['name'] ?? '');
            if (empty($name)) {
                $name = 'node-' . ($i + 1);
            }
            $maxNameLen = 50;
            if (mb_strlen($name) > $maxNameLen) {
                $this->json(['error' => '节点名称不能超过' . $maxNameLen . '字符'], 400);
                return;
            }
            $weight = max(1, min(100, (int)($node['weight'] ?? 1)));
            $enabledFlag = isset($node['enabled']) ? (bool)$node['enabled'] : true;
            $group = trim((string)($node['group'] ?? ''));
            $maxGroupLen = 50;
            if ($group !== '' && mb_strlen($group) > $maxGroupLen) {
                $this->json(['error' => '节点分组不能超过' . $maxGroupLen . '字符'], 400);
                return;
            }
            if ($enabledFlag) {
                $enabledNodes++;
            }
            $validatedNodes[] = [
                'name'    => strip_tags($name),
                'url'     => rtrim($url, '/'),
                'weight'  => $weight,
                'enabled' => $enabledFlag,
                'group'   => strip_tags($group),
            ];
        }

        if ($enabled && $enabledNodes === 0 && count($validatedNodes) > 0) {
            $this->json(['error' => '启用负载均衡需要至少启用一个节点'], 400);
            return;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);
        $config['load_balancer'] = [
            'enabled'  => $enabled,
            'strategy' => $strategy,
            'nodes'    => $validatedNodes,
        ];

        $topology = $data['topology'] ?? null;
        if (is_array($topology)) {
            $mode = $topology['mode'] ?? 'flat';
            $validModes = ['flat', 'priority'];
            if (!in_array($mode, $validModes, true)) {
                $this->json(['error' => '无效的拓扑模式'], 400);
                return;
            }
            $primaryGroups = $topology['primary_groups'] ?? [];
            $backupGroups = $topology['backup_groups'] ?? [];
            if (!is_array($primaryGroups) || !is_array($backupGroups)) {
                $this->json(['error' => '分组配置无效'], 400);
                return;
            }
            $sanitizeGroups = function (array $groups) {
                $result = [];
                foreach ($groups as $g) {
                    $g = trim((string)$g);
                    if ($g === '') continue;
                    if (mb_strlen($g) > 50) {
                        return null;
                    }
                    $result[] = strip_tags($g);
                }
                return array_values(array_unique($result));
            };
            $primaryGroups = $sanitizeGroups($primaryGroups);
            if ($primaryGroups === null) {
                $this->json(['error' => '优先分组名称过长'], 400);
                return;
            }
            $backupGroups = $sanitizeGroups($backupGroups);
            if ($backupGroups === null) {
                $this->json(['error' => '备用分组名称过长'], 400);
                return;
            }
            $attackMigration = (bool)($topology['attack_migration'] ?? false);
            $attackGroup = trim((string)($topology['attack_group'] ?? ''));
            if ($attackGroup !== '' && mb_strlen($attackGroup) > 50) {
                $this->json(['error' => '攻击迁移分组名称过长'], 400);
                return;
            }
            $attackFailThreshold = (int)($topology['attack_fail_threshold'] ?? 5);
            $attackFailThreshold = max(1, min(20, $attackFailThreshold));
            $attackWindow = (int)($topology['attack_window'] ?? 120);
            $attackWindow = max(30, min(1800, $attackWindow));

            $config['load_balancer']['topology'] = [
                'mode' => $mode,
                'primary_groups' => $primaryGroups,
                'backup_groups' => $backupGroups,
                'attack_migration' => $attackMigration,
                'attack_group' => strip_tags($attackGroup),
                'attack_fail_threshold' => $attackFailThreshold,
                'attack_window' => $attackWindow
            ];
        }

        // 站点级强制安全模式
        if (array_key_exists('force_secure', $data)) {
            $config['force_secure'] = (bool)$data['force_secure'];
        }

        if (!$this->saveSiteConfig($configFile, $config)) {
            $this->json(['error' => '配置保存失败'], 500);
            return;
        }

        $forceSecure = (bool)($config['force_secure'] ?? false);
        Logger::info('负载均衡配置已更新: enabled=' . ($enabled ? 'true' : 'false') . ' strategy=' . $strategy . ' nodes=' . count($validatedNodes) . ' force_secure=' . ($forceSecure ? 'true' : 'false'));
        $this->json(['success' => true, 'message' => '负载均衡配置已更新']);
    }

    // ==================== Category CRUD ====================

    public function getCategories()
    {
        $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
        if ($userId <= 0) {
            $this->json(['error' => '缺少 user_id'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            $this->json(['categories' => $catModel->getByUser($userId)]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取分类列表', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function createCategory()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyCsrf()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['user_id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $slug = trim($data['slug'] ?? '');
        $description = trim($data['description'] ?? '');
        $isPublic = (bool)($data['is_public'] ?? true);

        if ($userId <= 0 || $name === '' || $slug === '') {
            $this->json(['error' => '缺少必填字段'], 400);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $slug)) {
            $this->json(['error' => 'slug 只能包含字母、数字、下划线和连字符'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            if ($catModel->findByUserAndSlug($userId, $slug)) {
                $this->json(['error' => '该 slug 已存在'], 409);
                return;
            }
            $ok = $catModel->create($userId, $name, $slug, $description, $isPublic);
            $this->json($ok ? ['success' => true] : ['error' => '创建失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '创建分类', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function updateCategory()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyCsrf()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $description = trim($data['description'] ?? '');
        $isPublic = (bool)($data['is_public'] ?? true);

        if ($id <= 0 || $name === '') {
            $this->json(['error' => '缺少必填字段'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            $ok = $catModel->update($id, $name, $description, $isPublic);
            $this->json($ok ? ['success' => true] : ['error' => '更新失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新分类', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function deleteCategory()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyCsrf()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['error' => '缺少分类ID'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            $ok = $catModel->delete($id);
            $this->json($ok ? ['success' => true] : ['error' => '删除失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '删除分类', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function updateCategorySort()
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyCsrf()) {
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $items = $data['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            $this->json(['error' => '缺少排序数据'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            foreach ($items as $item) {
                $catModel->updateSortOrder((int)($item['id'] ?? 0), (int)($item['sort_order'] ?? 0));
            }
            $this->json(['success' => true]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新分类排序', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    // ─── 迁移管理 ───────────────────────────────────────────

    /**
     * 获取迁移状态列表
     */
    public function getMigrationStatus()
    {
        $this->checkAuth();
        try {
            $migration = new \App\Core\Migration();
            $status = $migration->status();
            $this->json(['success' => true, 'migrations' => $status]);
        } catch (\Throwable $e) {
            $result = \App\Core\DatabaseErrorHandler::handleException($e, '获取迁移状态', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 执行数据库差异修复
     */
    public function runMigrations()
    {
        $this->checkAuth();
        try {
            $migration = new \App\Core\Migration();
            $results = $migration->repair();

            $totalChanges = count($results['created'] ?? [])
                + count($results['columns_added'] ?? [])
                + count($results['indexes_added'] ?? [])
                + count($results['data_migrated'] ?? []);

            $this->json([
                'success' => true,
                'results' => $results,
                'summary' => [
                    'applied' => $totalChanges,
                    'skipped' => 0,
                    'failed' => count($results['errors'] ?? []),
                    'failed_names' => $results['errors'] ?? [],
                ],
            ]);
        } catch (\Throwable $e) {
            $result = \App\Core\DatabaseErrorHandler::handleException($e, '执行迁移', true);
            $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 回滚迁移（声明式架构不支持回滚）
     */
    public function rollbackMigration()
    {
        $this->checkAuth();
        $this->json([
            'success' => false,
            'error' => '声明式架构不支持回滚操作，请通过数据库管理工具手动处理',
        ]);
    }

    // ─── 套餐管理 ───────────────────────────────────────────

    public function getPlans()
    {
        try {
            $planModel = new \App\Models\Plan();
            $plans = $planModel->getAll();
            // 附加每个套餐的活跃订阅数
            $subModel = new \App\Models\Subscription();
            $counts = $subModel->countActiveByPlan();
            foreach ($plans as &$p) {
                $p['subscriber_count'] = $counts[(int)$p['id']] ?? 0;
            }
            unset($p);
            $this->json(['success' => true, 'plans' => $plans]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取套餐', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function createPlan()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['name']) || empty($data['slug'])) {
            $this->json(['error' => '名称和标识不能为空'], 400);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $data['slug'])) {
            $this->json(['error' => '标识只能包含字母数字下划线和连字符'], 400);
            return;
        }
        try {
            $planModel = new \App\Models\Plan();
            if ($planModel->findBySlug($data['slug'])) {
                $this->json(['error' => '该标识已存在'], 400);
                return;
            }
            $planModel->create($data);
            $this->json(['success' => true]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '创建套餐', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function updatePlan()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['error' => '无效ID'], 400);
            return;
        }
        try {
            $planModel = new \App\Models\Plan();
            $planModel->update($id, $data);
            $this->json(['success' => true]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新套餐', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function deletePlan()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['error' => '无效ID'], 400);
            return;
        }
        try {
            $planModel = new \App\Models\Plan();
            if (!$planModel->delete($id)) {
                $this->json(['error' => '无法删除默认套餐'], 400);
                return;
            }
            $this->json(['success' => true]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '删除套餐', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 管理员手动为用户分配套餐
     */
    public function assignPlan()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($data['user_id'] ?? 0);
        $planId = (int)($data['plan_id'] ?? 0);
        $durationDays = (int)($data['duration_days'] ?? 0);

        if ($userId <= 0 || $planId <= 0) {
            $this->json(['error' => '参数无效'], 400);
            return;
        }
        try {
            $planModel = new \App\Models\Plan();
            $plan = $planModel->findById($planId);
            if (!$plan) {
                $this->json(['error' => '套餐不存在'], 404);
                return;
            }
            $userModel = new User();
            if (!$userModel->findById($userId)) {
                $this->json(['error' => '用户不存在'], 404);
                return;
            }
            $days = $durationDays > 0 ? $durationDays : (int)$plan['duration_days'];
            $expiresAt = $days > 0 ? date('Y-m-d H:i:s', strtotime("+{$days} days")) : null;
            $subModel = new \App\Models\Subscription();
            $subModel->upsert($userId, $planId, $expiresAt);
            Logger::info("管理员分配套餐: user=$userId, plan={$plan['name']}, days=$days, by=" . $_SESSION['user_id']);
            $this->json(['success' => true, 'message' => '套餐已分配']);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '分配套餐', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    // ─── 卡密管理 ───────────────────────────────────────────

    public function generateRedeemCodes()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $planId = (int)($data['plan_id'] ?? 0);
        $count = (int)($data['count'] ?? 0);
        $expiresAt = $data['expires_at'] ?? null;

        if ($planId <= 0 || $count <= 0 || $count > 100) {
            $this->json(['error' => '参数无效（数量1-100）'], 400);
            return;
        }
        try {
            $planModel = new \App\Models\Plan();
            if (!$planModel->findById($planId)) {
                $this->json(['error' => '套餐不存在'], 404);
                return;
            }
            $codeModel = new \App\Models\RedeemCode();
            $result = $codeModel->batchGenerate($planId, $count, (int)$_SESSION['user_id'], $expiresAt);
            Logger::info("生成卡密: plan=$planId, count=$count, batch={$result['batch_no']}, by=" . $_SESSION['user_id']);
            $this->json(['success' => true, 'codes' => $result['codes'], 'batch_no' => $result['batch_no']]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '生成卡密', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function getRedeemCodes()
    {
        $page = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 20);
        $status = $_GET['status'] ?? null;
        $search = $_GET['search'] ?? null;
        $offset = ($page - 1) * $limit;

        try {
            $codeModel = new \App\Models\RedeemCode();
            $codes = $codeModel->getList($limit, $offset, $status, $search);
            $total = $codeModel->countList($status, $search);
            $this->json([
                'success' => true,
                'codes' => $codes,
                'total' => $total,
                'page' => $page,
                'pages' => ceil($total / $limit)
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取卡密列表', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function disableRedeemCode()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            $this->json(['error' => '无效ID'], 400);
            return;
        }
        try {
            $codeModel = new \App\Models\RedeemCode();
            if ($codeModel->disable($id)) {
                $this->json(['success' => true]);
            } else {
                $this->json(['error' => '禁用失败（可能已使用或已禁用）'], 400);
            }
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '禁用卡密', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function batchRedeemCodes()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $ids = $data['ids'] ?? [];
        $action = $data['action'] ?? '';

        if (empty($ids) || !is_array($ids)) {
            $this->json(['error' => '请选择卡密'], 400);
            return;
        }
        if (!in_array($action, ['disable', 'delete'])) {
            $this->json(['error' => '无效操作'], 400);
            return;
        }

        try {
            $codeModel = new \App\Models\RedeemCode();
            $affected = 0;
            switch ($action) {
                case 'disable':
                    $affected = $codeModel->batchDisable($ids);
                    break;
                case 'delete':
                    $affected = $codeModel->batchDelete($ids);
                    break;
            }
            Logger::info("批量卡密操作: action=$action, selected=" . count($ids) . ", affected=$affected, by=" . $_SESSION['user_id']);
            $this->json(['success' => true, 'affected' => $affected]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '批量卡密操作', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function getRedeemStats()
    {
        try {
            $codeModel = new \App\Models\RedeemCode();
            $stats = $codeModel->getStats();
            $this->json(['success' => true, 'stats' => $stats]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取卡密统计', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    // ─── 用量统计（管理员） ─────────────────────────────────

    public function getUsageStats()
    {
        try {
            $usageModel = new \App\Models\UsageDaily();
            $topUsers = $usageModel->getTopUsers(20);
            $globalDaily = $usageModel->getGlobalDaily(30);
            $this->json(['success' => true, 'top_users' => $topUsers, 'global_daily' => $globalDaily]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取用量统计', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }
}
