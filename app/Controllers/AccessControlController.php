<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\SecurityMiddleware;
use App\Core\Logger;
use App\Models\User;

/**
 * 访问控制控制器
 * 使用SSL令牌加密传输敏感HTML内容
 */
class AccessControlController extends Controller
{
    private function verifyCsrf(): bool
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (!$token || !$sessionToken) {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }

    /**
     * 删除管理员账号（双层加密验证）
     * 外层：访问控制SSL令牌加密
     * 内层：RSA操作令牌加密
     */
    public function deleteAdmin()
    {
        // 验证会话
        if (!SecurityMiddleware::validateSession()) {
            return $this->json(['error' => '会话已过期'], 401);
            return;
        }

        // 权限验证：仅管理员可访问
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权访问'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyCsrf()) {
            Logger::warning('删除管理员 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            return $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!$data || !isset($data['id'])) {
            return $this->json(['error' => '无效的数据'], 400);
            return;
        }

        // 双层解密获取密码
        $confirmPassword = $this->decryptDoubleLayer($data, 'delete_admin');
        if ($confirmPassword === null) {
            return; // Error already sent
        }

        if (empty($confirmPassword)) {
            return $this->json(['error' => '请输入当前密码确认身份'], 400);
            return;
        }

        // 验证当前管理员密码
        $userModel = new \App\Models\User();
        $currentAdmin = $userModel->findById((int)$_SESSION['user_id']);
        if ($currentAdmin === null || !password_verify($confirmPassword, $currentAdmin['password'])) {
            Logger::warning('删除管理员密码验证失败: operator=' . ($_SESSION['user_id'] ?? 'unknown') . ', ip=' . SecurityMiddleware::getClientIp());
            return $this->json(['error' => '密码验证失败'], 403);
            return;
        }

        $targetId = (int)$data['id'];
        if ($targetId === (int)$_SESSION['user_id']) {
            return $this->json(['error' => '不能删除自己'], 403);
            return;
        }

        $user = $userModel->findById($targetId);
        if ($user === null) {
            return $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if (!User::isAdmin($user)) {
            return $this->json(['error' => '该用户不是管理员'], 400);
            return;
        }

        if ($userModel->delete($targetId)) {
            Logger::info('管理员已删除: target_id=' . $targetId . ', target=' . ($user['username'] ?? 'unknown') . ', by=' . ($_SESSION['user_id'] ?? 'unknown') . ', ip=' . SecurityMiddleware::getClientIp());
            return $this->json(['success' => true, 'message' => '管理员已删除']);
        } else {
            Logger::error('删除管理员失败: target_id=' . $targetId);
            return $this->json(['error' => '删除失败'], 500);
        }
    }

    /**
     * 重置管理员密码（双层加密验证）
     */
    public function resetAdminPassword()
    {
        try {
            // 验证会话
            if (!SecurityMiddleware::validateSession()) {
                return $this->json(['error' => '会话已过期'], 401);
                return;
            }

            // 权限验证：仅管理员可访问
            if (!User::isSessionAdmin()) {
                return $this->json(['error' => '无权访问'], 403);
                return;
            }

            // CSRF 验证
            if (!$this->verifyCsrf()) {
                Logger::warning('重置管理员密码 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
                return $this->json(['error' => 'CSRF验证失败'], 403);
                return;
            }

            $data = json_decode(\App\Core\Request::getRawBody(), true);
            if (!$data || !isset($data['id'])) {
                return $this->json(['error' => '缺少必要参数'], 400);
                return;
            }

            $targetId = (int)$data['id'];
            if ($targetId <= 0) {
                return $this->json(['error' => '无效的用户ID'], 400);
                return;
            }

            // 双层解密获取密码
            $newPassword = $this->decryptDoubleLayer($data, 'reset_admin_password');
            if ($newPassword === null) {
                return; // Error already sent
            }

            if (empty($newPassword)) {
                return $this->json(['error' => '密码不能为空'], 400);
                return;
            }

            // 密码验证
            $validation = \App\Config\Security::validatePassword($newPassword, false);
            if (!$validation['valid']) {
                return $this->json(['error' => '密码不符合要求', 'details' => $validation['errors'] ?? []], 400);
                return;
            }

            $userModel = new \App\Models\User();
            $user = $userModel->findById($targetId);

            if ($user === null) {
                return $this->json(['error' => '用户不存在'], 404);
                return;
            }

            if (!User::isAdmin($user)) {
                return $this->json(['error' => '该用户不是管理员'], 400);
                return;
            }

            if ($userModel->updatePassword($targetId, $newPassword)) {
                Logger::info('管理员密码已重置: id=' . $targetId . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));
                return $this->json(['success' => true, 'message' => '密码重置成功']);
            } else {
                Logger::error('管理员密码重置失败: id=' . $targetId);
                return $this->json(['error' => '密码重置失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error('重置管理员密码异常: ' . $e->getMessage());
            return $this->json(['error' => '操作失败'], 500);
        }
    }

    /**
     * 双层解密：先验证SSL令牌 + 解密外层，再用RSA操作令牌解密内层
     * @param array $data 请求数据，需包含 operation_token_id 和 encrypted_password
     * @param string $operation 操作类型
     * @return string|null 解密后的明文密码，失败返回null（已发送错误响应）
     */
    private function decryptDoubleLayer(array $data, string $operation): ?string
    {
        // 验证访问控制 SSL 令牌
        $sslToken = $_SERVER['HTTP_X_SECURITY_TOKEN'] ?? '';
        if (empty($sslToken)) {
            return $this->json(['error' => '缺少安全令牌'], 401);
            return null;
        }

        $clientInfo = [
            'ip' => \App\Core\Firewall::getInstance()->getClientIP(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'fingerprint' => '',
        ];

        $tokenService = \App\Services\SecurityToken::getInstance();
        $verification = $tokenService->verifyToken($sslToken, $clientInfo);
        if (!($verification['valid'] ?? false)) {
            Logger::warning('SSL令牌验证失败: ' . $operation . ' 原因: ' . ($verification['reason'] ?? 'unknown'));
            return $this->json(['error' => '安全令牌验证失败: ' . ($verification['reason'] ?? 'unknown')], 401);
            return null;
        }

        // 获取操作令牌ID和RSA加密的密码
        $operationTokenId = $data['operation_token_id'] ?? '';
        $encryptedPassword = $data['encrypted_password'] ?? '';

        if (empty($operationTokenId) || empty($encryptedPassword)) {
            return $this->json(['error' => '缺少操作令牌或加密密码'], 400);
            return null;
        }

        // 消费操作令牌并RSA解密
        $userId = (int)$_SESSION['user_id'];
        $opService = \App\Services\OperationToken::getInstance();
        $result = $opService->consume($operationTokenId, $encryptedPassword, $userId, $operation);

        if (!$result['success']) {
            Logger::warning('操作令牌消费失败: ' . $operation . ' 原因: ' . ($result['error'] ?? 'unknown'));
            return $this->json(['error' => $result['error'] ?? '操作令牌验证失败'], 403);
            return null;
        }

        return $result['data'] ?? '';
    }

}
