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
    /**
     * 获取加密的访问控制页面内容
     */
    public function getEncryptedContent()
    {
        try {
            // 验证会话
            if (!SecurityMiddleware::validateSession()) {
                $this->json(['error' => '会话已过期'], 401);
                return;
            }

            // 权限验证：仅管理员可访问
            if (!User::isSessionAdmin()) {
                $this->json(['error' => '无权访问'], 403);
                return;
            }
            
            // 获取令牌ID
            $tokenId = $_POST['token_id'] ?? '';
            if (empty($tokenId)) {
                $this->json(['error' => '缺少令牌ID'], 400);
                return;
            }
            
            // 验证令牌
            $tokenFile = __DIR__ . '/../../storage/tokens/' . $tokenId . '.json';
            if (!file_exists($tokenFile)) {
                $this->json(['error' => '令牌无效或已过期'], 403);
                return;
            }
            
            $tokenData = json_decode(file_get_contents($tokenFile), true);
            
            // 检查令牌是否已验证
            if (!isset($tokenData['verified']) || !$tokenData['verified']) {
                $this->json(['error' => '令牌未验证'], 403);
                return;
            }
            
            // 生成访问控制页面HTML
            $html = $this->generateAccessControlHTML($tokenData);
            
            // 使用令牌ID作为密钥加密HTML
            $encrypted = $this->encryptContent($html, $tokenId);
            
            Logger::info("访问控制内容已加密下发: token=$tokenId");
            
            $this->json([
                'success' => true,
                'encrypted_content' => $encrypted,
                'token_id' => $tokenId
            ]);
            
        } catch (\Throwable $e) {
            Logger::error('获取访问控制内容失败: ' . $e->getMessage());
            $this->json(['error' => '获取内容失败'], 500);
        }
    }
    
    /**
     * 验证 CSRF 令牌
     */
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
            $this->json(['error' => '会话已过期'], 401);
            return;
        }

        // 权限验证：仅管理员可访问
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权访问'], 403);
            return;
        }

        // CSRF 验证
        if (!$this->verifyCsrf()) {
            Logger::warning('删除管理员 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
            $this->json(['error' => 'CSRF验证失败'], 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!$data || !isset($data['id'])) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        // 双层解密获取密码
        $confirmPassword = $this->decryptDoubleLayer($data, 'delete_admin');
        if ($confirmPassword === null) {
            return; // Error already sent
        }

        if (empty($confirmPassword)) {
            $this->json(['error' => '请输入当前密码确认身份'], 400);
            return;
        }

        // 验证当前管理员密码
        $userModel = new \App\Models\User();
        $currentAdmin = $userModel->findById((int)$_SESSION['user_id']);
        if ($currentAdmin === null || !password_verify($confirmPassword, $currentAdmin['password'])) {
            Logger::warning('删除管理员密码验证失败: operator=' . ($_SESSION['user_id'] ?? 'unknown') . ', ip=' . SecurityMiddleware::getClientIp());
            $this->json(['error' => '密码验证失败'], 403);
            return;
        }

        $targetId = (int)$data['id'];
        if ($targetId === (int)$_SESSION['user_id']) {
            $this->json(['error' => '不能删除自己'], 403);
            return;
        }

        $user = $userModel->findById($targetId);
        if ($user === null) {
            $this->json(['error' => '用户不存在'], 404);
            return;
        }

        if (!User::isAdmin($user)) {
            $this->json(['error' => '该用户不是管理员'], 400);
            return;
        }

        if ($userModel->delete($targetId)) {
            Logger::info('管理员已删除: target_id=' . $targetId . ', target=' . ($user['username'] ?? 'unknown') . ', by=' . ($_SESSION['user_id'] ?? 'unknown') . ', ip=' . SecurityMiddleware::getClientIp());
            $this->json(['success' => true, 'message' => '管理员已删除']);
        } else {
            Logger::error('删除管理员失败: target_id=' . $targetId);
            $this->json(['error' => '删除失败'], 500);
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
                $this->json(['error' => '会话已过期'], 401);
                return;
            }

            // 权限验证：仅管理员可访问
            if (!User::isSessionAdmin()) {
                $this->json(['error' => '无权访问'], 403);
                return;
            }

            // CSRF 验证
            if (!$this->verifyCsrf()) {
                Logger::warning('重置管理员密码 CSRF 验证失败: ' . SecurityMiddleware::getClientIp());
                $this->json(['error' => 'CSRF验证失败'], 403);
                return;
            }

            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data || !isset($data['id'])) {
                $this->json(['error' => '缺少必要参数'], 400);
                return;
            }

            $targetId = (int)$data['id'];
            if ($targetId <= 0) {
                $this->json(['error' => '无效的用户ID'], 400);
                return;
            }

            // 双层解密获取密码
            $newPassword = $this->decryptDoubleLayer($data, 'reset_admin_password');
            if ($newPassword === null) {
                return; // Error already sent
            }

            if (empty($newPassword)) {
                $this->json(['error' => '密码不能为空'], 400);
                return;
            }

            // 密码验证
            $validation = \App\Config\Security::validatePassword($newPassword, false);
            if (!$validation['valid']) {
                $this->json(['error' => '密码不符合要求', 'details' => $validation['errors'] ?? []], 400);
                return;
            }

            $userModel = new \App\Models\User();
            $user = $userModel->findById($targetId);

            if ($user === null) {
                $this->json(['error' => '用户不存在'], 404);
                return;
            }

            if (!User::isAdmin($user)) {
                $this->json(['error' => '该用户不是管理员'], 400);
                return;
            }

            if ($userModel->updatePassword($targetId, $newPassword)) {
                Logger::info('管理员密码已重置: id=' . $targetId . ', by=' . ($_SESSION['user_id'] ?? 'unknown'));
                $this->json(['success' => true, 'message' => '密码重置成功']);
            } else {
                Logger::error('管理员密码重置失败: id=' . $targetId);
                $this->json(['error' => '密码重置失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error('重置管理员密码异常: ' . $e->getMessage());
            $this->json(['error' => '操作失败'], 500);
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
            $this->json(['error' => '缺少安全令牌'], 401);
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
            $this->json(['error' => '安全令牌验证失败: ' . ($verification['reason'] ?? 'unknown')], 401);
            return null;
        }

        // 获取操作令牌ID和RSA加密的密码
        $operationTokenId = $data['operation_token_id'] ?? '';
        $encryptedPassword = $data['encrypted_password'] ?? '';

        if (empty($operationTokenId) || empty($encryptedPassword)) {
            $this->json(['error' => '缺少操作令牌或加密密码'], 400);
            return null;
        }

        // 消费操作令牌并RSA解密
        $userId = (int)$_SESSION['user_id'];
        $opService = \App\Services\OperationToken::getInstance();
        $result = $opService->consume($operationTokenId, $encryptedPassword, $userId, $operation);

        if (!$result['success']) {
            Logger::warning('操作令牌消费失败: ' . $operation . ' 原因: ' . ($result['error'] ?? 'unknown'));
            $this->json(['error' => $result['error'] ?? '操作令牌验证失败'], 403);
            return null;
        }

        return $result['data'] ?? '';
    }

    /**
     * 生成访问控制页面HTML内容
     */
    private function generateAccessControlHTML($tokenData)
    {
        $tokenId = htmlspecialchars($tokenData['token_id'] ?? '', ENT_QUOTES, 'UTF-8');
        $username = htmlspecialchars($tokenData['username'] ?? '', ENT_QUOTES, 'UTF-8');
        $ip = htmlspecialchars($tokenData['ip'] ?? '', ENT_QUOTES, 'UTF-8');
        $userAgent = htmlspecialchars($tokenData['user_agent'] ?? '', ENT_QUOTES, 'UTF-8');
        $fingerprint = htmlspecialchars($tokenData['fingerprint'] ?? '', ENT_QUOTES, 'UTF-8');
        $issuedAt = htmlspecialchars($tokenData['issued_at'] ?? '', ENT_QUOTES, 'UTF-8');
        $expiresAt = htmlspecialchars($tokenData['expires_at'] ?? '', ENT_QUOTES, 'UTF-8');
        
        // JS中使用的tokenId需要额外转义
        $tokenIdJs = htmlspecialchars($tokenData['token_id'] ?? '', ENT_QUOTES, 'UTF-8');
        
        // 生成HTML（这部分内容会被加密传输）
        $html = <<<HTML
<div class="access-control-panel">
    <div class="panel-header">
        <h2>访问控制详情</h2>
        <p class="panel-subtitle">敏感信息已加密传输</p>
    </div>
    
    <div class="detail-section">
        <h3>令牌信息</h3>
        <div class="detail-grid">
            <div class="detail-item">
                <span class="detail-label">令牌ID:</span>
                <span class="detail-value" id="detail-token-id">{$tokenId}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">用户名:</span>
                <span class="detail-value" id="detail-username">{$username}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">签发时间:</span>
                <span class="detail-value" id="detail-issued-at">{$issuedAt}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">过期时间:</span>
                <span class="detail-value" id="detail-expires-at">{$expiresAt}</span>
            </div>
        </div>
    </div>
    
    <div class="detail-section">
        <h3>客户端信息</h3>
        <div class="detail-grid">
            <div class="detail-item">
                <span class="detail-label">IP地址:</span>
                <span class="detail-value" id="detail-ip">{$ip}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">浏览器指纹:</span>
                <span class="detail-value" id="detail-fingerprint">{$fingerprint}</span>
            </div>
            <div class="detail-item full-width">
                <span class="detail-label">User Agent:</span>
                <span class="detail-value" id="detail-user-agent">{$userAgent}</span>
            </div>
        </div>
    </div>
    
    <div class="detail-section">
        <h3>防火墙规则</h3>
        <div id="firewall-rules-container">
            <p class="loading">加载中...</p>
        </div>
        <button class="btn btn-primary" id="add-firewall-rule-btn">
            添加规则
        </button>
    </div>
    
    <div class="panel-footer">
        <button class="btn btn-secondary" id="revoke-token-btn" data-token-id="{$tokenIdJs}">
            注销令牌
        </button>
    </div>
</div>

<style>
.access-control-panel {
    max-width: 900px;
    margin: 0 auto;
    padding: 24px;
}

.panel-header {
    text-align: center;
    margin-bottom: 32px;
}

.panel-header h2 {
    font-size: 24px;
    margin-bottom: 8px;
}

.panel-subtitle {
    color: var(--on-surface-variant);
    font-size: 14px;
}

.detail-section {
    background: var(--surface);
    border-radius: var(--radius);
    padding: 20px;
    margin-bottom: 20px;
    box-shadow: var(--shadow-1);
}

.detail-section h3 {
    font-size: 18px;
    margin-bottom: 16px;
    color: var(--primary-color);
}

.detail-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 16px;
}

.detail-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.detail-item.full-width {
    grid-column: 1 / -1;
}

.detail-label {
    font-size: 12px;
    color: var(--on-surface-variant);
    font-weight: 500;
}

.detail-value {
    font-size: 14px;
    color: var(--on-surface);
    word-break: break-all;
    padding: 8px 12px;
    background: var(--surface-variant);
    border-radius: var(--radius-sm);
}

.panel-footer {
    text-align: center;
    margin-top: 24px;
}

@media (max-width: 768px) {
    .detail-grid {
        grid-template-columns: 1fr;
    }
}
</style>
<script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
document.addEventListener('DOMContentLoaded', function() {
	const addRuleBtn = document.getElementById('add-firewall-rule-btn');
	if (addRuleBtn) {
		addRuleBtn.addEventListener('click', function() {
			if (PicAPI && PicAPI.Security) PicAPI.Security.showAddRuleDialog();
		});
	}
	const revokeBtn = document.getElementById('revoke-token-btn');
	if (revokeBtn) {
		revokeBtn.addEventListener('click', function() {
			const tokenId = this.dataset.tokenId;
			if (tokenId && PicAPI && PicAPI.Security) PicAPI.Security.revokeToken(tokenId);
		});
	}
});
</script>
HTML;
        
        return $html;
    }
    
    /**
     * 加密内容
     * 使用AES-256-CBC加密
     */
    private function encryptContent($content, $key)
    {
        // 生成密钥（使用令牌ID的SHA256哈希）
        $encryptionKey = hash('sha256', $key, true);
        
        // 生成随机IV
        $iv = openssl_random_pseudo_bytes(16);
        
        // 加密
        $encrypted = openssl_encrypt(
            $content,
            'AES-256-CBC',
            $encryptionKey,
            OPENSSL_RAW_DATA,
            $iv
        );
        
        // 返回Base64编码的 IV + 加密内容
        return base64_encode($iv . $encrypted);
    }
}
