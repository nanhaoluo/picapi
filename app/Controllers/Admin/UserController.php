<?php

namespace App\Controllers\Admin;

use App\Models\User;
use App\Models\ApiKey;
use App\Config\Security;
use App\Core\Logger;
use App\Core\SecurityMiddleware;

class UserController extends BaseController
{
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
            $currentUser = $userModel->findById(User::sessionUserId());
            $this->json([
                'users' => [$currentUser],
                'total' => 1,
                'page' => 1,
                'pages' => 1
            ]);
            return;
        }

        $userModel = new User();
        $users = $userModel->getAll($limit, $offset, $search);
        $total = $userModel->countAll($search);
        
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
        if (!$this->verifyAdminCsrfToken()) {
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
        
        // 如果是账号，必须有密码
        if ($isAccount && empty($password)) {
            $this->json(['error' => '账号必须设置密码'], 400);
            return;
        }
        
        if (!empty($password)) {
            $validation = Security::validatePassword($password, false);
            if (!$validation['valid']) {
                $this->json(['error' => '密码不符合要求', 'details' => $validation['errors']], 400);
                return;
            }
        }

        $quota = isset($data['storage_quota']) ? (int)$data['storage_quota'] : 0;
        
        if ($userModel->create($username, $password, $quota, $isAccount)) {
            $newUser = $userModel->findByUsername($username);
            
            // Create upload directories
            $dirs = [
                __DIR__ . '/../../../public/uploads/' . $username . '/pc',
                __DIR__ . '/../../../public/uploads/' . $username . '/mobile'
            ];
            
            foreach ($dirs as $dir) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
            }
            
            $this->json(['success' => true, 'user' => $newUser]);
        } else {
            $this->json(['error' => '创建失败'], 500);
        }
    }

    public function updateUser()
    {
        // 仅管理员可以修改用户
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyAdminCsrfToken()) {
            Logger::warning('修改用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $userModel = new User();
        $currentUser = $userModel->findById($data['id']);
        if (!$currentUser) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }
        
        $updated = false;
        
        // 更新用户名（分类名）
        if (isset($data['username']) && $data['username'] !== $currentUser['username']) {
            $newUsername = trim($data['username']);
            if ($newUsername !== '') {
                if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $newUsername)) {
                    $this->json(['error' => '分类名称包含非法字符'], 400);
                    return;
                }
                
                if ($userModel->findByUsername($newUsername)) {
                    $this->json(['error' => '分类名称已存在'], 409);
                    return;
                }
                
                if ($userModel->updateUsername($data['id'], $newUsername)) {
                    $updated = true;
                    
                    // 尝试重命名上传目录（如果存在）
                    $oldPath = __DIR__ . '/../../../public/uploads/' . $currentUser['username'];
                    $newPath = __DIR__ . '/../../../public/uploads/' . $newUsername;
                    if (is_dir($oldPath) && !is_dir($newPath)) {
                        @rename($oldPath, $newPath);
                    }
                } else {
                    $this->json(['error' => '分类名称更新失败'], 500);
                    return;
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
            // 只有当有密码或者正在设置密码时才能设为账号
            // (这里简化处理，假设前端校验，后端只负责更新字段)
            if ($userModel->updateIsAccount($data['id'], $isAccount)) {
                $updated = true;
            }
        }

        if ($updated) {
            $this->json(['success' => true]);
        } else {
            $this->json(['success' => true, 'message' => '无变更']);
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
        if (!$this->verifyAdminCsrfToken()) {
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
        $targetRole = $u['role'] ?? 'user';
        
        // 删除管理员需要密码确认
        if ($targetRole === 'admin') {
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
        $base = __DIR__ . '/../../../public/uploads/' . $username;
        $okFs = true;
        if (is_dir($base)) {
            $okFs = $this->rrmdir($base) && $okFs;
        }
        
        // 清理缩略图
        $imageModel = new \App\Models\Image();
        $total = $imageModel->countList('all', '', $username);
        for ($offset = 0; $offset < $total; $offset += 200) {
            $imgs = $imageModel->getList(200, $offset, 'all', '', $username);
            foreach ($imgs as $im) {
                $tp = __DIR__ . '/../../../public/temp/' . ($im['hash'] ?? '') . '.webp';
                if (file_exists($tp)) {
                    @unlink($tp);
                }
            }
        }

        if ($okDb) {
            Logger::info("用户已删除: $username (id=$targetId) 操作管理员 " . $_SESSION['user_id']);
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '删除失败'], 500);
        }
    }

    public function impersonateUser()
    {
        // 仅管理员可以模拟
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }
        
        // 禁止多重模拟
        if (!empty($_SESSION['impersonating'])) {
            $this->json(['error' => '已在模拟状态中'], 400);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        $targetId = (int)($data['id'] ?? 0);
        
        $userModel = new User();
        $targetUser = $userModel->findById($targetId);
        
        if (!$targetUser) {
            $this->json(['error' => '目标用户不存在'], 404);
            return;
        }
        
        if (User::isAdmin($targetUser)) {
            $this->json(['error' => '不能模拟管理员'], 403);
            return;
        }
        
        // 记录原始管理员信息
        $_SESSION['impersonating'] = true;
        $_SESSION['admin_id'] = $_SESSION['user_id'];
        $_SESSION['admin_username'] = $_SESSION['username'];
        $_SESSION['admin_role'] = $_SESSION['role'];
        
        // 切换到目标用户
        $_SESSION['user_id'] = $targetUser['id'];
        $_SESSION['username'] = $targetUser['username'];
        $_SESSION['role'] = $targetUser['role'];
        
        Logger::info("管理员 {$_SESSION['admin_username']} 开始模拟用户 {$targetUser['username']}");
        
        $this->json(['success' => true]);
    }

    public function stopImpersonate()
    {
        // 验证是否处于模拟状态
        if (empty($_SESSION['impersonating']) || empty($_SESSION['admin_id'])) {
            $this->json(['error' => '非模拟状态'], 400);
            return;
        }
        
        // 恢复管理员身份
        $_SESSION['user_id'] = $_SESSION['admin_id'];
        $_SESSION['username'] = $_SESSION['admin_username'];
        $_SESSION['role'] = $_SESSION['admin_role'];
        
        unset($_SESSION['impersonating']);
        unset($_SESSION['admin_id']);
        unset($_SESSION['admin_username']);
        unset($_SESSION['admin_role']);
        
        // Rotate CSRF token for security
        if (method_exists($this, 'generateCsrfToken')) {
            $this->generateCsrfToken();
        } else {
            \App\Core\SecurityMiddleware::generateCsrfToken();
        }
        
        Logger::info("管理员 {$_SESSION['username']} 停止模拟用户");
        
        $this->json(['success' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    public function bulkUpdateUsers()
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
        $ids = $data['ids'] ?? [];
        $action = $data['action'] ?? '';
        
        if (empty($ids) || !is_array($ids)) {
            $this->json(['error' => '未选择用户'], 400);
            return;
        }
        
        $userModel = new User();
        $count = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id === (int)$_SESSION['user_id']) continue; // Skip self
            
            switch ($action) {
                case 'delete':
                    // Check if admin
                    $u = $userModel->findById($id);
                    if ($u && !User::isAdmin($u)) {
                        if ($userModel->delete($id)) {
                            // Cleanup files... (simplified for bulk)
                            $base = __DIR__ . '/../../../public/uploads/' . $u['username'];
                            if (is_dir($base)) { $this->rrmdir($base); }
                            $count++;
                        }
                    }
                    break;
                case 'suspend':
                    if ($userModel->updateStatus($id, 'suspended')) {
                        (new \App\Models\ApiKey())->revokeAllByUser($id);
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
}
