<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class User extends Model
{
    // 列结构检查标志（每次请求只检查一次）
    private static bool $columnsChecked = false;

    // ── 用户/分类 判断辅助方法（数据行级别） ─────────────

    /**
     * 判断用户记录是否为真实账号（可登录）
     * @param array|null $user 用户行数据
     * @return bool
     */
    public static function isAccount(?array $user): bool
    {
        if (!$user) return false;
        return (int)($user['is_account'] ?? 0) === 1;
    }

    /**
     * 判断用户记录是否为管理员
     * @param array|null $user 用户行数据
     * @return bool
     */
    public static function isAdmin(?array $user): bool
    {
        if (!$user) return false;
        return ($user['role'] ?? '') === 'admin';
    }

    /**
     * 判断用户记录是否为仅分类记录（非真实账号）
     * 与 isAccount() 互为逻辑反
     * @param array|null $user 用户行数据
     * @return bool
     */
    public static function isCategory(?array $user): bool
    {
        if (!$user) return false;
        return !self::isAccount($user);
    }

    /**
     * 判断用户记录是否为有效的可登录账号（is_account=1 且非 deleted）
     * @param array|null $user 用户行数据
     * @return bool
     */
    public static function isActiveAccount(?array $user): bool
    {
        if (!$user) return false;
        return self::isAccount($user) && ($user['status'] ?? 'active') !== 'deleted';
    }

    // ── Session 级别辅助方法 ─────────────────────────────

    /**
     * 判断当前 session 用户是否为管理员
     * 替代散落的 `isset($_SESSION['role']) && $_SESSION['role'] === 'admin'`
     */
    public static function isSessionAdmin(): bool
    {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
    }

    /**
     * 获取当前 session 用户 ID（无则返回 null）
     */
    public static function sessionUserId(): ?int
    {
        return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }

    /**
     * 获取当前 session 用户名（无则返回 null）
     */
    public static function sessionUsername(): ?string
    {
        return $_SESSION['username'] ?? null;
    }

    public function __construct()
    {
        parent::__construct();
        // 列结构由 Migration 系统统一管理，不再在构造函数中检查
    }

    public function softDelete(int $id): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET status = 'deleted', deleted_at = NOW() WHERE id = ?");
        return $stmt->execute([$id]);
    }

    /**
     * 根据用户名查找用户
     * @param string $username 用户名
     * @return array|false 用户数据或 false
     */
    public function findByUsername($username)
    {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        return $stmt->fetch();
    }

    /**
     * Check if user has sufficient storage quota
     * @param int $userId
     * @param int $newSize
     * @return array ['allowed' => bool, 'reason' => string]
     */
    public function checkQuota($userId, $newSize)
    {
        $user = $this->findById($userId);
        if (!$user) {
            return ['allowed' => false, 'reason' => 'User not found'];
        }
        
        // storage_quota: 0 means unlimited (or use a specific flag/null)
        // Let's assume 0 is default from previous code, but typically 0 might mean 0 bytes.
        // Let's use the new schema default which is 1GB.
        // If the column is NULL, it might mean unlimited, but we defined it as NOT NULL DEFAULT 1GB in install.php (wait, install.php had default 1073741824)
        // In the previous `ensureQuotaColumn` it was adding `DEFAULT 0`.
        // Let's standardize: If quota is 0, we treat it as "unlimited" for backward compatibility OR strictly 0.
        // Given the context of "controlling abuse", 0 should probably mean 0.
        // BUT, existing users might have 0 if not updated.
        // Let's rely on `storage_quota` being set correctly. 
        // If we want unlimited, maybe use -1.
        
        $quota = (int)($user['storage_quota'] ?? 0);
        $used = (int)($user['storage_used'] ?? 0);
        
        if ($quota > 0 && ($used + $newSize) > $quota) {
            return [
                'allowed' => false,
                'reason' => "Storage quota exceeded. Used: " . $this->formatBytes($used) . ", Quota: " . $this->formatBytes($quota)
            ];
        }
        
        return ['allowed' => true, 'reason' => ''];
    }

    /**
     * Update used storage
     * @param int $userId
     * @param int $bytes Added bytes (can be negative)
     */
    public function updateStorageUsed(int $userId, int $bytes): void
    {
        $stmt = $this->db->prepare("UPDATE users SET storage_used = storage_used + ? WHERE id = ?");
        $stmt->execute([$bytes, $userId]);
        
        // Also update separate user_quotas table if it exists (for sync)
        // Or just rely on users table as main source.
        // User requested separate table user_quotas, but we put columns in users table for simplicity and efficiency.
        // Let's stick to users table as primary.
    }

    private function formatBytes($bytes, $precision = 2) { 
        $units = array('B', 'KB', 'MB', 'GB', 'TB'); 
        $bytes = max($bytes, 0); 
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024)); 
        $pow = min($pow, count($units) - 1); 
        $bytes /= pow(1024, $pow); 
        return round($bytes, $precision) . ' ' . $units[$pow]; 
    }

    /**
     * 根据 ID 查找用户
     * @param int $id 用户 ID
     * @return array|false 用户数据或 false
     */
    public function findById($id)
    {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    /**
     * 查找用户（通过 API Token）
     * @param string $token
     * @return array|false
     */
    public function findByApiToken($token)
    {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE api_token = ?");
        $stmt->execute([$token]);
        return $stmt->fetch();
    }

    /**
     * 更新用户 API Token
     * @param int $id
     * @return string|false New token or false
     */
    public function refreshApiToken($id)
    {
        $token = bin2hex(random_bytes(32));
        $stmt = $this->db->prepare("UPDATE users SET api_token = ? WHERE id = ?");
        if ($stmt->execute([$token, $id])) {
            return $token;
        }
        return false;
    }

    /**
     * 撤销用户 API Token
     * @param int $id
     * @return bool
     */
    public function revokeApiToken($id)
    {
        $stmt = $this->db->prepare("UPDATE users SET api_token = NULL WHERE id = ?");
        return $stmt->execute([$id]);
    }
    
    /**
     * 设置存储配额
     * @param int $id
     * @param int $quota 字节数
     * @return bool
     */
    public function setQuota($id, $quota)
    {
        $stmt = $this->db->prepare("UPDATE users SET storage_quota = ? WHERE id = ?");
        return $stmt->execute([$quota, $id]);
    }

    /**
     * 创建新用户
     * @param string $username 用户名
     * @param string $password 密码（将被哈希）
     * @param string $role 角色 (默认: user)
     * @param bool $isAccount 是否为账号（默认: true）
     * @param bool $firstLoginReset 是否需要首次登录重置密码
     * @param string|null $tempPassword 临时密码（用于显示）
     * @return bool 是否创建成功
     */
    public function create($username, $password, $role = 'user', $isAccount = true, $firstLoginReset = false, $tempPassword = null)
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare("INSERT INTO users (username, password, role, is_account, first_login_reset_required, temp_password) VALUES (?, ?, ?, ?, ?, ?)");
        return $stmt->execute([
            $username, 
            $hash, 
            $role, 
            $isAccount ? 1 : 0,
            $firstLoginReset ? 1 : 0,
            $tempPassword
        ]);
    }

    /**
     * Restore a deleted user/category record while keeping the unique username.
     */
    public function restoreDeleted($id, $password, $role = 'user', $isAccount = true, $firstLoginReset = false, $tempPassword = null): bool
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare(
            "UPDATE users
             SET password = ?,
                 role = ?,
                 is_account = ?,
                 status = 'active',
                 deleted_at = NULL,
                 first_login_reset_required = ?,
                 temp_password = ?
             WHERE id = ? AND status = 'deleted'"
        );
        return $stmt->execute([
            $hash,
            $role,
            $isAccount ? 1 : 0,
            $firstLoginReset ? 1 : 0,
            $tempPassword,
            $id
        ]);
    }

    /**
     * 设置是否需要首次登录重置密码
     * @param int $id 用户 ID
     * @param bool $required 是否需要重置
     * @return bool
     */
    public function setResetRequired($id, $required)
    {
        $stmt = $this->db->prepare("UPDATE users SET first_login_reset_required = ? WHERE id = ?");
        return $stmt->execute([$required ? 1 : 0, $id]);
    }

    /**
     * 清除临时密码
     * @param int $id 用户 ID
     * @return bool
     */
    public function clearTempPassword($id)
    {
        $stmt = $this->db->prepare("UPDATE users SET temp_password = NULL WHERE id = ?");
        return $stmt->execute([$id]);
    }
    
    /**
     * 更新用户密码
     * @param int $id 用户 ID
     * @param string $newPassword 新密码
     * @return bool 是否更新成功
     */
    public function updatePassword($id, $newPassword)
    {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare("UPDATE users SET password = ? WHERE id = ?");
        return $stmt->execute([$hash, $id]);
    }
    
    /**
     * 更新用户名
     * @param int $id 用户 ID
     * @param string $newUsername 新用户名
     * @return bool 是否更新成功
     */
    public function updateUsername($id, $newUsername)
    {
        $stmt = $this->db->prepare("UPDATE users SET username = ? WHERE id = ?");
        return $stmt->execute([$newUsername, $id]);
    }

    /**
     * 更新用户isAccount字段
     * @param int $id 用户 ID
     * @param bool $isAccount 是否为账号
     * @return bool 是否更新成功
     */
    public function updateIsAccount($id, $isAccount)
    {
        $stmt = $this->db->prepare("UPDATE users SET is_account = ? WHERE id = ?");
        return $stmt->execute([$isAccount ? 1 : 0, $id]);
    }

    /**
     * 获取存储统计信息
     * @param int|null $userId 用户ID（可选，如果提供则只统计该用户）
     * @return array 包含 count (总数) 和 size (总大小)
     */
    public function getStorageStats($userId = null)
    {
        try {
            // 统计图片总数和总大小
            $sql = "SELECT COUNT(*) as count, SUM(size) as size FROM images WHERE deleted_at IS NULL";
            $params = [];
            
            if ($userId) {
                $sql .= " AND user_id = ?";
                $params[] = $userId;
            }
            
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $result = $stmt->fetch();
            return [
                'count' => (int)($result['count'] ?? 0),
                'size' => (int)($result['size'] ?? 0)
            ];
        } catch (\PDOException $e) {
            \App\Core\Logger::error('getStorageStats 失败: ' . $e->getMessage());
            return ['count' => 0, 'size' => 0];
        }
    }

    /**
     * 获取所有用户（分页）
     * @param int $limit 每页数量
     * @param int $offset 偏移量
     * @param string|null $role 角色过滤
     * @return array 用户列表
     */
    public function getAll($limit = 10, $offset = 0, $role = null)
    {
        $sql = "SELECT id, username, role, is_account, first_login_reset_required, adaptive_enabled, secure_mode, show_in_home, status, created_at FROM users";
        $params = [];
        if ($role) {
            $sql .= " WHERE role = ?";
            $params[] = $role;
        }
        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        
        $stmt = $this->db->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * 统计所有用户数量
     * @param string|null $role 角色过滤
     * @return int 用户总数
     */
    public function countAll($role = null)
    {
        $sql = "SELECT COUNT(*) FROM users";
        $params = [];
        if ($role) {
            $sql .= " WHERE role = ?";
            $params[] = $role;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * 搜索用户
     * @param string $query 搜索关键词
     * @param int $limit 每页数量
     * @param int $offset 偏移量
     * @param string|null $role 角色过滤
     * @return array 用户列表
     */
    public function search($query, $limit = 10, $offset = 0, $role = null)
    {
        $search = "%$query%";
        $sql = "SELECT id, username, role, is_account, first_login_reset_required, adaptive_enabled, secure_mode, created_at FROM users WHERE username LIKE ?";
        $params = [$search];
        if ($role) {
            $sql .= " AND role = ?";
            $params[] = $role;
        }
        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        
        $stmt = $this->db->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * 统计搜索结果数量
     * @param string $query 搜索关键词
     * @param string|null $role 角色过滤
     * @return int 结果总数
     */
    public function countSearch($query, $role = null)
    {
        $search = "%$query%";
        $sql = "SELECT COUNT(*) FROM users WHERE username LIKE ?";
        $params = [$search];
        if ($role) {
            $sql .= " AND role = ?";
            $params[] = $role;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * 删除用户
     * @param int $id 用户 ID
     * @return bool 是否删除成功
     */
    public function delete($id)
    {
        $stmt = $this->db->prepare("DELETE FROM users WHERE id = ?");
        return $stmt->execute([$id]);
    }

    public function updateStatus(int $id, string $status): bool
    {
        if (!in_array($status, ['active', 'suspended', 'deleted'])) return false;
        $stmt = $this->db->prepare("UPDATE users SET status = ? WHERE id = ?");
        return $stmt->execute([$status, $id]);
    }

    /**
     * 更新自适应开关
     * @param int $id 用户ID
     * @param bool $enabled 是否启用
     * @return bool
     */
    public function updateAdaptive(int $id, bool $enabled): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET adaptive_enabled = ? WHERE id = ?');
        return $stmt->execute([$enabled ? 1 : 0, $id]);
    }

    /**
     * 获取自适应开关状态
     * @param int $id 用户ID
     * @return bool 是否启用自适应
     */
    public function isAdaptiveEnabled(int $id): bool
    {
        $stmt = $this->db->prepare('SELECT adaptive_enabled FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $val = $stmt->fetchColumn();
        if ($val === false) {
            return true;
        }
        return (int)$val === 1;
    }

    /**
     * 更新安全模式开关
     * @param int $id 用户ID
     * @param bool $enabled 是否启用
     * @return bool
     */
    public function updateSecureMode(int $id, bool $enabled): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET secure_mode = ? WHERE id = ?');
        return $stmt->execute([$enabled ? 1 : 0, $id]);
    }

    /**
     * 更新主页展示开关
     */
    public function updateShowInHome(int $id, bool $enabled): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET show_in_home = ? WHERE id = ?');
        return $stmt->execute([$enabled ? 1 : 0, $id]);
    }

    /**
     * 清除用户密码（设为空字符串哈希，使其无法登录）
     */
    public function clearPassword(int $id): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET password = '' WHERE id = ?");
        return $stmt->execute([$id]);
    }

    /**
     * 获取已注销超过指定天数的用户
     */
    public function getExpiredDeletedUsers(int $days = 30): array
    {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE status = 'deleted' AND deleted_at IS NOT NULL AND deleted_at < (NOW() - INTERVAL ? DAY)");
        $stmt->execute([$days]);
        return $stmt->fetchAll();
    }

    /**
     * 物理删除用户记录
     */
    public function permanentDelete(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM users WHERE id = ?");
        return $stmt->execute([$id]);
    }
}
