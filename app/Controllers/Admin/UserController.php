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
            return $this->json([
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
        
        return $this->json([
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
    }

    public function createUser()
    {
        // 简洁模式下禁用多用户系统
        $configFile = __DIR__ . '/../../../storage/config.php';
        if (file_exists($configFile)) {
            $config = include $configFile;
            if (!empty($config['simple_mode'])) {
                return $this->json(['error' => '简洁模式下已禁用分类与用户管理功能'], 403);
                return;
            }
        }

        // 仅管理员可以创建用户
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => 'Forbidden'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyAdminCsrfToken()) {
            Logger::warning('创建用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            return $this->json(['error' => 'CSRF validation failed'], 403);
            return;
        }

        $rawData = json_decode(\App\Core\Request::getRawBody(), true);
        $data = $this->decryptClientPayloadIfNeeded(is_array($rawData) ? $rawData : null);
        if (!$data || !isset($data['username'])) {
            return $this->json(['error' => 'Invalid request data'], 400);
            return;
        }
        
        $username = trim($data['username']);
        if ($username === '') {
            return $this->json(['error' => 'Username is required'], 400);
            return;
        }
        
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
            return $this->json(['error' => 'Username may only contain letters, numbers, underscores and hyphens'], 400);
            return;
        }

        $password = $data['password'] ?? '';
        $isAccount = isset($data['is_account']) ? (bool)$data['is_account'] : true;
        
        if ($isAccount && empty($password)) {
            return $this->json(['error' => 'Password is required for account users'], 400);
            return;
        }
        
        if (!empty($password)) {
            $validation = Security::validatePassword($password, false);
            if (!$validation['valid']) {
                return $this->json(['error' => 'Password does not meet requirements', 'details' => $validation['errors']], 400);
                return;
            }
        }

        $quota = isset($data['storage_quota']) ? (int)$data['storage_quota'] : 0;
        $userModel = new User();
        $existingUser = $userModel->findByUsername($username);
        if ($existingUser) {
            if (($existingUser['status'] ?? 'active') === 'deleted' && !User::isAdmin($existingUser)) {
                if ($userModel->restoreDeleted((int)$existingUser['id'], $password, 'user', $isAccount)) {
                    if ($quota > 0) {
                        $userModel->setQuota((int)$existingUser['id'], $quota);
                    }
                    $restoredUser = $userModel->findById((int)$existingUser['id']);
                    $this->ensureUploadDirectories($username);
                    Logger::info('已恢复已删除分类/用户: username=' . $username . ', id=' . (int)$existingUser['id'] . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));
                    return $this->json(['success' => true, 'user' => $this->sanitizeUserForResponse($restoredUser), 'restored' => true]);
                }

                Logger::error('恢复已删除分类/用户失败: username=' . $username . ', id=' . (int)$existingUser['id']);
                return $this->json(['error' => 'Restore failed'], 500);
            }

            if (!User::isAdmin($existingUser)) {
                $this->ensureUploadDirectories($username);
                return $this->json(['success' => true, 'user' => $this->sanitizeUserForResponse($existingUser), 'existing' => true]);
            }

            return $this->json(['error' => '分类/用户名已存在'], 409);
            return;
        }
        
        if ($userModel->create($username, $password, 'user', $isAccount)) {
            $newUser = $userModel->findByUsername($username);
            if ($newUser && $quota > 0) {
                $userModel->setQuota((int)$newUser['id'], $quota);
                $newUser['storage_quota'] = $quota;
            }

            $this->ensureUploadDirectories($username);
            
            return $this->json(['success' => true, 'user' => $this->sanitizeUserForResponse($newUser)]);
        } else {
            return $this->json(['error' => 'Create failed'], 500);
        }
    }

    public function updateUser()
    {
        // 简洁模式下禁用多用户系统
        $configFile = __DIR__ . '/../../../storage/config.php';
        if (file_exists($configFile)) {
            $config = include $configFile;
            if (!empty($config['simple_mode'])) {
                return $this->json(['error' => '简洁模式下已禁用分类与用户管理功能'], 403);
                return;
            }
        }

        // 仅管理员可以修改用户
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyAdminCsrfToken()) {
            Logger::warning('修改用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            return $this->json(['error' => 'CSRF validation failed'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            return $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $userModel = new User();
        $currentUser = $userModel->findById($data['id']);
        if (!$currentUser) {
            return $this->json(['error' => 'User not found'], 404);
            return;
        }
        
        $updated = false;
        
        // 更新用户名（分类名）
        if (isset($data['username']) && $data['username'] !== $currentUser['username']) {
            $newUsername = trim($data['username']);
            if ($newUsername !== '') {
                if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $newUsername)) {
                    return $this->json(['error' => 'Username may only contain letters, numbers, underscores and hyphens'], 400);
                    return;
                }
                
                if ($userModel->findByUsername($newUsername)) {
                    return $this->json(['error' => 'Username already exists'], 409);
                    return;
                }
                
                if ($userModel->updateUsername($data['id'], $newUsername)) {
                    $updated = true;
                    
                    $oldPath = __DIR__ . '/../../../public/uploads/' . $currentUser['username'];
                    $newPath = __DIR__ . '/../../../public/uploads/' . $newUsername;
                    if (is_dir($oldPath) && !is_dir($newPath)) {
                        @rename($oldPath, $newPath);
                    }
                } else {
                    return $this->json(['error' => 'Username update failed'], 500);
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
                return $this->json(['error' => 'Password does not meet requirements', 'details' => $validation['errors']], 400);
                return;
            }
            if ($userModel->updatePassword($data['id'], $data['password'])) {
                $updated = true;
            } else {
                return $this->json(['error' => 'Password update failed'], 500);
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
            return $this->json(['success' => true]);
        } else {
            return $this->json(['success' => true, 'message' => 'No changes']);
        }
    }

    public function deleteUser()
    {
        $configFile = __DIR__ . '/../../../storage/config.php';
        if (file_exists($configFile)) {
            $config = include $configFile;
            if (!empty($config['simple_mode'])) {
                return $this->json(['error' => '简洁模式下已禁用分类与用户管理功能'], 403);
                return;
            }
        }

        if (!empty($_SESSION['impersonating'])) {
            return $this->json(['error' => 'Deleting accounts is forbidden while impersonating'], 403);
            return;
        }
        // 仅管理员可以删除用户
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return $this->json(['error' => 'Forbidden'], 403);
        }

        // CSRF 验证
        if (!$this->verifyAdminCsrfToken()) {
            Logger::warning('删除用户 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            return $this->json(['error' => 'CSRF验证失败'], 403);
            return $this->json(['error' => 'CSRF validation failed'], 403);
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            return $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $targetId = (int)$data['id'];
        if ($targetId === (int)$_SESSION['user_id']) {
            return $this->json(['error' => 'Cannot delete yourself'], 403);
            return;
        }

        $userModel = new User();
        $u = $userModel->findById($targetId);
        if ($u === null) {
            return $this->json(['error' => 'User not found'], 404);
            return;
        }
        
        $username = $u['username'] ?? '';
        
        if (User::isAdmin($u)) {
            $confirmPassword = $data['confirm_password'] ?? '';
            if (empty($confirmPassword)) {
                return $this->json(['error' => 'Current password is required to delete an admin'], 400);
                return;
            }
            
            $currentAdmin = $userModel->findById((int)$_SESSION['user_id']);
            if ($currentAdmin === null || !password_verify($confirmPassword, $currentAdmin['password'])) {
                Logger::warning('删除管理员密码验证失败: operator=' . ($_SESSION['user_id'] ?? 'unknown') . ', target=' . $targetId . ', ip=' . SecurityMiddleware::getClientIp());
                return $this->json(['error' => 'Password verification failed'], 403);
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
            Logger::info("用户已删除: $username (id=$targetId) 操作管理员=" . $_SESSION['user_id']);
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => '删除失败'], 500);
        }
    }

    public function impersonateUser()
    {
        // 仅管理员可以模拟
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        
        // 禁止多重模拟
        if (!empty($_SESSION['impersonating'])) {
            return $this->json(['error' => '已在模拟状态中'], 400);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $targetId = (int)($data['user_id'] ?? $data['id'] ?? 0);
        
        $userModel = new User();
        $targetUser = $userModel->findById($targetId);
        
        if (!$targetUser) {
            return $this->json(['error' => 'Target user not found'], 404);
            return;
        }
        
        if (User::isAdmin($targetUser)) {
            return $this->json(['error' => 'Cannot impersonate an admin'], 403);
            return;
        }
        
        $_SESSION['admin_id'] = $_SESSION['user_id'];
        $_SESSION['admin_username'] = $_SESSION['username'];
        $_SESSION['admin_role'] = $_SESSION['role'];
        
        $_SESSION['user_id'] = $targetUser['id'];
        $_SESSION['username'] = $targetUser['username'];
        $_SESSION['role'] = $targetUser['role'];
        $_SESSION['impersonating'] = true;
        $_SESSION['impersonate_hmac'] = $this->signImpersonateState((int)$_SESSION['admin_id'], (int)$targetUser['id']);
        
        Logger::info("管理员 {$_SESSION['admin_username']} 开始模拟用户 {$targetUser['username']}");
        
        return $this->json(['success' => true]);
    }

    public function stopImpersonate()
    {
        if (empty($_SESSION['impersonating']) || empty($_SESSION['admin_id'])) {
            return $this->json(['error' => 'Not impersonating'], 400);
            return;
        }

        $expectedHmac = $_SESSION['impersonate_hmac'] ?? '';
        $currentUserId = $_SESSION['user_id'] ?? 0;
        if (!$this->verifyImpersonateState((int)$_SESSION['admin_id'], (int)$currentUserId, $expectedHmac)) {
            Logger::security('impersonate_hmac_mismatch', [
                'admin_id' => $_SESSION['admin_id'] ?? null,
                'user_id' => $currentUserId,
                'ip' => SecurityMiddleware::getClientIp()
            ]);
            unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_role'], $_SESSION['impersonating'], $_SESSION['impersonate_hmac']);
            return $this->json(['error' => 'Impersonation state verification failed'], 403);
            return;
        }

        // 验证 admin_id 确实是管理员
        $userModel = new User();
        $adminUser = $userModel->findById((int)$_SESSION['admin_id']);
        if (!$adminUser || !User::isAdmin($adminUser)) {
            Logger::security('impersonate_invalid_admin', [
                'claimed_admin_id' => $_SESSION['admin_id'],
                'ip' => SecurityMiddleware::getClientIp()
            ]);
            unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_role'], $_SESSION['impersonating'], $_SESSION['impersonate_hmac']);
            return $this->json(['error' => 'Admin identity verification failed'], 403);
            return;
        }

        $_SESSION['user_id'] = $_SESSION['admin_id'];
        $_SESSION['username'] = $_SESSION['admin_username'];
        $_SESSION['role'] = $_SESSION['admin_role'];
        
        unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_role'], $_SESSION['impersonating'], $_SESSION['impersonate_hmac']);
        
        // 恢复管理员身份后重新生成 CSRF token
        $_SESSION['csrf_token'] = \App\Config\Security::generateToken();
        $_SESSION['csrf_token_time'] = time();
        
        Logger::info("管理员 {$_SESSION['username']} 停止模拟用户");
        
        return $this->json(['success' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    public function bulkUpdateUsers()
    {
        // 简洁模式下禁用多用户系统
        $configFile = __DIR__ . '/../../../storage/config.php';
        if (file_exists($configFile)) {
            $config = include $configFile;
            if (!empty($config['simple_mode'])) {
                return $this->json(['error' => '简洁模式下已禁用分类与用户管理功能'], 403);
                return;
            }
        }

        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        if (!$this->verifyAdminCsrfToken()) {
            return $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $ids = $data['ids'] ?? [];
        $action = $data['action'] ?? '';
        
        if (empty($ids) || !is_array($ids)) {
            return $this->json(['error' => '未选择用户'], 400);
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
        return $this->json(['success' => true, 'affected' => $count]);
    }

    public function updateUserStatus()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $status = $data['status'] ?? '';
        if ($id <= 0 || !in_array($status, ['active', 'suspended'])) {
            return $this->json(['error' => '无效参数'], 400);
            return;
        }
        $userModel = new User();
        if ($userModel->updateStatus($id, $status)) {
            if ($status === 'suspended') {
                (new \App\Models\ApiKey())->revokeAllByUser($id);
            }
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => '更新失败'], 500);
        }
    }

    private function sanitizeUserForResponse($user): ?array
    {
        if (!$user) {
            return null;
        }

        return [
            'id' => $user['id'] ?? null,
            'username' => $user['username'] ?? null,
            'role' => $user['role'] ?? null,
            'is_account' => isset($user['is_account']) ? (int)$user['is_account'] : null,
            'first_login_reset_required' => isset($user['first_login_reset_required']) ? (int)$user['first_login_reset_required'] : 0,
            'adaptive_enabled' => isset($user['adaptive_enabled']) ? (int)$user['adaptive_enabled'] : 1,
            'secure_mode' => isset($user['secure_mode']) ? (int)$user['secure_mode'] : 0,
            'show_in_home' => isset($user['show_in_home']) ? (int)$user['show_in_home'] : 1,
            'status' => $user['status'] ?? 'active',
            'created_at' => $user['created_at'] ?? null,
        ];
    }

    private function ensureUploadDirectories(string $username): void
    {
        $dirs = [
            __DIR__ . '/../../../public/uploads/' . $username . '/pc',
            __DIR__ . '/../../../public/uploads/' . $username . '/mobile'
        ];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }
    }

    /**
     * 对 impersonate 状态进行 HMAC 签名
     */
    private function signImpersonateState(int $adminId, int $targetUserId): string
    {
        $secretFile = __DIR__ . '/../../../storage/.secret_key';
        $secret = file_exists($secretFile) ? trim(file_get_contents($secretFile)) : '';
        if (empty($secret)) {
            Logger::error('signImpersonateState: secret_key 文件不存在或为空');
            return '';
        }
        return hash_hmac('sha256', "impersonate:{$adminId}:{$targetUserId}", $secret);
    }

    /**
     * 验证 impersonate 状态的 HMAC 签名
     */
    private function verifyImpersonateState(int $adminId, int $targetUserId, string $hmac): bool
    {
        if (empty($hmac)) {
            return false;
        }
        $expected = $this->signImpersonateState($adminId, $targetUserId);
        if (empty($expected)) {
            return false;
        }
        return hash_equals($expected, $hmac);
    }

    public function resetPassword()
    {
        if (!empty($_SESSION['impersonating'])) {
            return $this->json(['error' => 'Password changes are forbidden while impersonating'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        if (isset($data['id']) && !isset($data['password'])) {
            return $this->resetTargetUserPassword((int)$data['id']);
        }

        if (!isset($data['password'])) {
            return $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $userId = $_SESSION['user_id'];
        $password = $data['password'];
        $userModel = new User();

        $currentUser = $userModel->findById($userId);
        if ($currentUser === null) {
            Logger::error('重置密码失败: 用户不存在 id=' . $userId);
            return $this->json(['error' => 'User not found'], 404);
            return;
        }

        $isFirstLoginReset = !empty($currentUser['first_login_reset_required']);

        if (!$isFirstLoginReset) {
            $oldPassword = $data['old_password'] ?? '';
            if (empty($oldPassword)) {
                return $this->json(['error' => 'Current password is required'], 400);
                return;
            }
            if (!password_verify($oldPassword, $currentUser['password'])) {
                Logger::warning('重置密码失败: 旧密码不匹配, user_id=' . $userId . ', ip=' . SecurityMiddleware::getClientIp());
                return $this->json(['error' => '当前密码错误'], 403);
                return;
            }
        }

        $validation = Security::validatePassword($password, false);
        if (!$validation['valid']) {
            return $this->json(['error' => 'Password does not meet requirements', 'details' => $validation['errors']], 400);
            return;
        }

        if ($userModel->updatePassword($userId, $password)) {
            $userModel->setResetRequired($userId, false);
            $userModel->clearTempPassword($userId);
            Logger::info('密码重置成功: user_id=' . $userId);
            return $this->json(['success' => true, 'message' => '密码重置成功']);
        } else {
            return $this->json(['error' => '密码重置失败'], 500);
        }
    }

    private function resetTargetUserPassword(int $targetId)
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        if ($targetId <= 0) {
            return $this->json(['error' => 'Invalid user id'], 400);
        }

        $userModel = new User();
        $targetUser = $userModel->findById($targetId);
        if ($targetUser === null) {
            return $this->json(['error' => 'User not found'], 404);
        }

        if (!empty($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $targetId) {
            return $this->json(['error' => 'Use password-change flow for current admin'], 400);
        }

        $newPassword = Security::generateRandomPassword(14);
        if (!$userModel->updatePassword($targetId, $newPassword)) {
            Logger::error('Reset target password failed: target=' . $targetId);
            return $this->json(['error' => 'Password reset failed'], 500);
        }

        $userModel->updateIsAccount($targetId, true);
        $userModel->setResetRequired($targetId, true);

        Logger::info('Target password reset: target=' . $targetId . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));

        return $this->json([
            'success' => true,
            'message' => 'Password reset successfully',
            'password' => $newPassword,
            'reset_required' => true,
        ]);
    }

    public function updateAdaptive(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['adaptive_enabled']) ? (bool)$data['adaptive_enabled'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => 'User not found'], 404);
            return;
        }

        if ($userModel->updateAdaptive($id, $enabled)) {
            Logger::info('更新自适应开关: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => 'Adaptive setting updated']);
        } else {
            $this->json(['error' => 'Update failed'], 500);
        }
    }

    public function updateSecureMode(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['secure_mode']) ? (bool)$data['secure_mode'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => 'User not found'], 404);
            return;
        }

        if ($userModel->updateSecureMode($id, $enabled)) {
            Logger::info('更新安全模式: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => 'Secure mode updated']);
        } else {
            $this->json(['error' => 'Update failed'], 500);
        }
    }

    public function toggleAccountMode(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => 'Forbidden'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $id = (int)$data['id'];
        $setAsAccount = !empty($data['is_account']);

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => 'User not found'], 404);
            return;
        }

        if (User::isAdmin($user)) {
            $this->json(['error' => 'Cannot change account mode for admins'], 400);
            return;
        }

        $response = ['success' => true];

        if ($setAsAccount) {
            $password = (string)($data['password'] ?? '');
            $validation = Security::validatePassword($password, false);
            if (!$validation['valid']) {
                $this->json(['error' => 'Password does not meet requirements', 'details' => $validation['errors']], 400);
                return;
            }
            $userModel->updateIsAccount($id, true);
            $userModel->updatePassword($id, $password);
            $userModel->setResetRequired($id, true);
            $response['message'] = '已切换为账号模式';
            Logger::info("切换为账号模式: user_id=$id, by=" . $_SESSION['user_id']);
        } else {
            $userModel->updateIsAccount($id, false);
            $userModel->clearPassword($id);
            $userModel->setResetRequired($id, false);
            $response['message'] = '已切换为分类模式，密码已清除';
            Logger::info("切换为分类模式: user_id=$id, by=" . $_SESSION['user_id']);
        }

        $this->json($response);
    }

    public function updateShowInHome(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => 'Invalid request data'], 400);
            return;
        }

        $id = (int)$data['id'];
        $enabled = isset($data['show_in_home']) ? (bool)$data['show_in_home'] : true;

        $userModel = new User();
        $user = $userModel->findById($id);
        if (!$user) {
            $this->json(['error' => 'User not found'], 404);
            return;
        }

        if ($userModel->updateShowInHome($id, $enabled)) {
            Logger::info('更新主页展示: user_id=' . $id . ' enabled=' . ($enabled ? '1' : '0'));
            $this->json(['success' => true, 'message' => 'Home visibility updated']);
        } else {
            $this->json(['error' => 'Update failed'], 500);
        }
    }

    public function previewCleanupDeletedUsers()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $service = new \App\Services\UserCleanupService();
        $result = $service->preview();
        return $this->json(['success' => true] + $result);
    }

    public function cleanupDeletedUsers()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $service = new \App\Services\UserCleanupService();
        $result = $service->cleanup();
        return $this->json(['success' => true] + $result);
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
