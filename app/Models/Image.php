<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class Image extends Model
{
    /**
     * 创建图片记录
     * @param int $userId 用户ID
     * @param string $type 图片分类
     * @param string $hash 图片哈希
     * @param string $originalName 原始文件名
     * @param string $mimeType MIME类型
     * @param int $size 文件大小
     * @return bool
     */
    public function create($userId, $type, $hash, $originalName, $mimeType, $size)
    {
        $stmt = $this->db->prepare("INSERT INTO images (user_id, type, hash, original_name, mime_type, size) VALUES (?, ?, ?, ?, ?, ?)");
        return $stmt->execute([$userId, $type, $hash, $originalName, $mimeType, $size]);
    }

    /**
     * 根据哈希查找图片（包括已软删除的）
     * @param string $hash
     * @return array|false
     */
    public function findByHash($hash)
    {
        $stmt = $this->db->prepare("SELECT * FROM images WHERE hash = ?");
        $stmt->execute([$hash]);
        return $stmt->fetch();
    }

    /**
     * 获取随机图片 (忽略已删除的)
     * @param string $username 用户名
     * @param string $type 分类
     * @return array|false
     */
    public function getRandom($username, $type)
    {
        // Performance optimization: Avoid ORDER BY RAND()
        // 1. Get count of matching images
        $countSql = "SELECT COUNT(*) FROM images i 
                JOIN users u ON i.user_id = u.id 
                WHERE u.username = ? AND i.type = ? AND i.deleted_at IS NULL";
        $stmt = $this->db->prepare($countSql);
        $stmt->execute([$username, $type]);
        $count = $stmt->fetchColumn();

        if ($count == 0) {
            return false;
        }

        // 2. Pick a random offset
        $offset = rand(0, $count - 1);

        // 3. Fetch the image
        $sql = "SELECT i.* FROM images i 
                JOIN users u ON i.user_id = u.id 
                WHERE u.username = ? AND i.type = ? AND i.deleted_at IS NULL
                LIMIT 1 OFFSET ?";
        
        // PDO limit/offset parameters need to be integers or bound strictly
        $stmt = $this->db->prepare($sql);
        $stmt->bindParam(1, $username);
        $stmt->bindParam(2, $type);
        $stmt->bindParam(3, $offset, PDO::PARAM_INT);
        $stmt->execute();
        
        return $stmt->fetch();
    }

    /**
     * 软删除图片
     * @param string $hash
     * @return bool
     */
    public function softDelete($hash)
    {
        $stmt = $this->db->prepare("UPDATE images SET deleted_at = CURRENT_TIMESTAMP WHERE hash = ?");
        return $stmt->execute([$hash]);
    }

    /**
     * 恢复图片
     * @param string $hash
     * @return bool
     */
    public function restore($hash)
    {
        $stmt = $this->db->prepare("UPDATE images SET deleted_at = NULL WHERE hash = ?");
        return $stmt->execute([$hash]);
    }

    /**
     * 物理删除图片
     * @param string $hash
     * @return bool
     */
    public function delete($hash)
    {
        $stmt = $this->db->prepare("DELETE FROM images WHERE hash = ?");
        return $stmt->execute([$hash]);
    }

    /**
     * 获取所有图片（分页，包括软删除状态过滤）
     * @param int $limit
     * @param int $offset
     * @param bool $includeDeleted 是否包含已删除
     * @return array
     */
    public function getAll($limit = 50, $offset = 0, $includeDeleted = false)
    {
        $sql = "SELECT i.*, u.username FROM images i JOIN users u ON i.user_id = u.id";
        if (!$includeDeleted) {
            $sql .= " WHERE i.deleted_at IS NULL";
        }
        $sql .= " ORDER BY i.created_at DESC LIMIT ? OFFSET ?";
        
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * 获取回收站图片
     */
    public function getTrash($limit = 50, $offset = 0, $userId = null)
    {
        $sql = "SELECT i.*, u.username FROM images i JOIN users u ON i.user_id = u.id WHERE i.deleted_at IS NOT NULL";
        $params = [];
        if ($userId) {
            $sql .= " AND i.user_id = ?";
            $params[] = $userId;
        }
        $sql .= " ORDER BY i.deleted_at DESC LIMIT ? OFFSET ?";
        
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
     * 统计回收站图片数量
     */
    public function countTrash($userId = null)
    {
        $sql = "SELECT COUNT(*) FROM images WHERE deleted_at IS NOT NULL";
        $params = [];
        if ($userId) {
            $sql .= " AND user_id = ?";
            $params[] = $userId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * 获取图片列表（支持筛选）
     * @param int $limit
     * @param int $offset
     * @param string $type all|pc|mobile
     * @param string $search 搜索文件名
     */
    public function getList($limit = 10, $offset = 0, $type = 'all', $search = '', $username = null)
    {
        $sql = "SELECT i.*, u.username FROM images i JOIN users u ON i.user_id = u.id WHERE i.deleted_at IS NULL";
        $params = [];

        if ($type !== 'all') {
            $sql .= " AND i.type = ?";
            $params[] = $type;
        }

        if ($username) {
            $sql .= " AND u.username = ?";
            $params[] = $username;
        }

        if ($search) {
            $sql .= " AND i.original_name LIKE ?";
            $params[] = "%$search%";
        }

        $sql .= " ORDER BY i.created_at DESC LIMIT ? OFFSET ?";
        
        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k + 1, $v);
        }
        $stmt->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * 统计列表数量
     */
    public function countList($type = 'all', $search = '', $username = null)
    {
        $sql = "SELECT COUNT(*) FROM images i JOIN users u ON i.user_id = u.id WHERE i.deleted_at IS NULL";
        $params = [];

        if ($type !== 'all') {
            $sql .= " AND i.type = ?";
            $params[] = $type;
        }

        if ($username) {
            $sql .= " AND u.username = ?";
            $params[] = $username;
        }

        if ($search) {
            $sql .= " AND i.original_name LIKE ?";
            $params[] = "%$search%";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * 更新图片分类
     */
    public function updateType($hash, $newType)
    {
        $stmt = $this->db->prepare("UPDATE images SET type = ? WHERE hash = ?");
        return $stmt->execute([$newType, $hash]);
    }

    /**
     * 获取过期回收站图片 (超过7天)
     * @return array
     */
    public function getExpiredTrash()
    {
        $stmt = $this->db->query("SELECT i.*, u.username FROM images i JOIN users u ON i.user_id = u.id WHERE i.deleted_at IS NOT NULL AND i.deleted_at < (NOW() - INTERVAL 7 DAY)");
        return $stmt->fetchAll();
    }

    /**
     * 更新图片大小
     * @param string $hash
     * @param int $size
     * @return bool
     */
    public function updateSize($hash, $size)
    {
        $stmt = $this->db->prepare("UPDATE images SET size = ? WHERE hash = ?");
        return $stmt->execute([$size, $hash]);
    }

    /**
     * 更新图片哈希（压缩后哈希变化时使用）
     * @param string $oldHash
     * @param string $newHash
     * @param int $newSize
     * @return bool
     */
    public function updateHash($oldHash, $newHash, $newSize)
    {
        $stmt = $this->db->prepare("UPDATE images SET hash = ?, original_name = ?, size = ? WHERE hash = ?");
        return $stmt->execute([$newHash, $newHash . '.webp', $newSize, $oldHash]);
    }

    /**
     * 根据哈希删除图片记录
     * @param string $hash
     * @return bool
     */
    public function deleteByHash($hash)
    {
        $stmt = $this->db->prepare("DELETE FROM images WHERE hash = ?");
        return $stmt->execute([$hash]);
    }
}
