<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class User extends Model
{
    // 列结构检查标志（每次请求只检查一次）
    private static bool $columnsChecked = false;

    public function __construct()
    {
        parent::__construct();
        if (!self::$columnsChecked) {
            self::$columnsChecked = true;
            \App\Core\Database::getInstance()->ensureAdaptiveColumn();
        }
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
        $sql = "SELECT id, username, role, is_account, first_login_reset_required, temp_password, adaptive_enabled, secure_mode, created_at FROM users";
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
        $sql = "SELECT id, username, role, is_account, first_login_reset_required, temp_password, adaptive_enabled, secure_mode, created_at FROM users WHERE username LIKE ?";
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
}
