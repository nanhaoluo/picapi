<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class Image extends Model
{
    /** @var array<string, int|false> */
    private static array $randomUserIdCache = [];

    /** @var array<string, array{min_id:int,max_id:int}|false> */
    private static array $randomRangeCache = [];

    /**
     * 创建图片记录
     * @param int $userId 用户ID
     * @param string $type 图片分类
     * @param string $hash 图片哈希
     * @param string $originalName 原始文件名
     * @param string $mimeType MIME类型
     * @param int $size 文件大小
     * @param int|null $width 图片宽度
     * @param int|null $height 图片高度
     * @param int|null $categoryId 分类ID
     * @return bool
     */
    public function create($userId, $type, $hash, $originalName, $mimeType, $size, $width = null, $height = null, $categoryId = null)
    {
        // 兼容旧调用：如果第7个参数是categoryId
        if ($categoryId === null && (is_numeric($width) || $width === null) && $height === null) {
             // 检查是否是旧签名 create($userId, $type, $hash, $originalName, $mimeType, $size, $categoryId)
             // 但这里 $width 可能是 categoryId
             // 实际上如果传入 7 个参数，最后一个是 categoryId，中间没有宽高
             // 为了安全起见，我们假设新调用必须显式传递宽高，或者在 Service 层处理
             // 这里简单处理：如果参数数量少于 9，我们可能需要调整
             // 但为了严格类型，最好修改调用处
        }
        
        $stmt = $this->db->prepare("INSERT INTO images (user_id, type, hash, original_name, mime_type, size, width, height, category_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        return $stmt->execute([$userId, $type, $hash, $originalName, $mimeType, $size, $width, $height, $categoryId]);
    }

    public function createRedirect(int $userId, string $type, string $hash, string $url): bool
    {
        $stmt = $this->db->prepare("INSERT INTO images (user_id, type, hash, original_name, mime_type, size, description) VALUES (?, ?, ?, ?, ?, ?, ?)");
        return $stmt->execute([$userId, $type, $hash, $hash . '.url', 'application/x-url-redirect', strlen($url), $url]);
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
     * 
     * 性能优化：
     * - 使用子查询先获取 user_id，避免每次 JOIN users 表
     * - 使用 id 范围随机替代 COUNT + OFFSET 扫描
     * - 大 OFFSET 在 InnoDB 中需要扫描跳过的行，此方案避免该问题
     * 
     * @param string $username 用户名
     * @param string $type 分类
     * @return array|false
     */
    public function getRandom(string $username, string $type)
    {
        $userId = $this->resolveUserIdForRandom($username);
        if ($userId === false) {
            return false;
        }

        return $this->getRandomByUserId((int)$userId, $type);
    }

    public function getRandomByUserId(int $userId, string $type)
    {
        return $this->randomRowFromRange(
            'user_type:' . $userId . ':' . $type,
            'SELECT MIN(id) AS min_id, MAX(id) AS max_id
                FROM images
                WHERE user_id = ? AND type = ? AND deleted_at IS NULL',
            [$userId, $type],
            'SELECT * FROM images
                WHERE user_id = ? AND type = ? AND deleted_at IS NULL AND id >= ?
                ORDER BY id ASC LIMIT 1',
            [$userId, $type],
            'SELECT * FROM images
                WHERE user_id = ? AND type = ? AND deleted_at IS NULL
                LIMIT 1',
            [$userId, $type]
        );
    }

    /**
     * 根据 category_id 获取随机图片
     */
    public function getRandomByCategoryId(int $categoryId)
    {
        return $this->randomRowFromRange(
            'category:' . $categoryId,
            'SELECT MIN(id) AS min_id, MAX(id) AS max_id FROM images WHERE category_id = ? AND deleted_at IS NULL',
            [$categoryId],
            'SELECT * FROM images WHERE category_id = ? AND deleted_at IS NULL AND id >= ? ORDER BY id ASC LIMIT 1',
            [$categoryId],
            'SELECT * FROM images WHERE category_id = ? AND deleted_at IS NULL LIMIT 1',
            [$categoryId]
        );
    }

    public function getByCategoryIdPaginated(int $categoryId, int $page = 1, int $perPage = 24): array
    {
        $offset = ($page - 1) * $perPage;
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM images WHERE category_id = ? AND deleted_at IS NULL');
        $stmt->execute([$categoryId]);
        $total = (int)$stmt->fetchColumn();
        $stmt = $this->db->prepare('SELECT * FROM images WHERE category_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT ? OFFSET ?');
        $stmt->execute([$categoryId, $perPage, $offset]);
        return ['images' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total, 'pages' => (int)ceil($total / $perPage)];
    }

    /**
     * 获取随机图片（不区分type，用于关闭自适应时）
     *
     * @param string $username 用户名
     * @return array|false
     */
    public function getRandomAny(string $username)
    {
        $userId = $this->resolveUserIdForRandom($username);
        if ($userId === false) {
            return false;
        }

        return $this->getRandomAnyByUserId((int)$userId);
    }

    public function getRandomAnyByUserId(int $userId)
    {
        return $this->randomRowFromRange(
            'user_any:' . $userId,
            'SELECT MIN(id) AS min_id, MAX(id) AS max_id
                FROM images
                WHERE user_id = ? AND deleted_at IS NULL',
            [$userId],
            'SELECT * FROM images
                WHERE user_id = ? AND deleted_at IS NULL AND id >= ?
                ORDER BY id ASC LIMIT 1',
            [$userId],
            'SELECT * FROM images
                WHERE user_id = ? AND deleted_at IS NULL
                LIMIT 1',
            [$userId]
        );
    }

    /**
     * @return array<int, array{count:int,size:int}>
     */
    public function getStorageStatsGroupedByUser(): array
    {
        $stmt = $this->db->query(
            'SELECT user_id, COUNT(*) AS count, COALESCE(SUM(size), 0) AS size
             FROM images
             WHERE deleted_at IS NULL
             GROUP BY user_id'
        );

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stats = [];
        foreach ($rows as $row) {
            $stats[(int)$row['user_id']] = [
                'count' => (int)($row['count'] ?? 0),
                'size' => (int)($row['size'] ?? 0),
            ];
        }

        return $stats;
    }

    private function resolveUserIdForRandom(string $username)
    {
        $cacheKey = strtolower($username);
        if (array_key_exists($cacheKey, self::$randomUserIdCache)) {
            return self::$randomUserIdCache[$cacheKey];
        }

        $stmt = $this->db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $userId = $stmt->fetchColumn();

        self::$randomUserIdCache[$cacheKey] = ($userId === false) ? false : (int)$userId;
        return self::$randomUserIdCache[$cacheKey];
    }

    private function randomRowFromRange(
        string $rangeKey,
        string $rangeSql,
        array $rangeParams,
        string $rowSql,
        array $rowBaseParams,
        string $fallbackSql,
        array $fallbackParams
    ) {
        $range = $this->getCachedIdRange($rangeKey, $rangeSql, $rangeParams);
        if ($range === false) {
            return false;
        }

        $maxAttempts = 5;
        for ($i = 0; $i < $maxAttempts; $i++) {
            $randId = mt_rand($range['min_id'], $range['max_id']);
            $stmt = $this->db->prepare($rowSql);
            $stmt->execute([...$rowBaseParams, $randId]);
            $row = $stmt->fetch();

            if ($row !== false) {
                return $row;
            }
        }

        $stmt = $this->db->prepare($fallbackSql);
        $stmt->execute($fallbackParams);
        return $stmt->fetch();
    }

    private function getCachedIdRange(string $rangeKey, string $rangeSql, array $params)
    {
        if (array_key_exists($rangeKey, self::$randomRangeCache)) {
            return self::$randomRangeCache[$rangeKey];
        }

        $stmt = $this->db->prepare($rangeSql);
        $stmt->execute($params);
        $range = $stmt->fetch();

        if (!$range || $range['min_id'] === null) {
            self::$randomRangeCache[$rangeKey] = false;
            return false;
        }

        self::$randomRangeCache[$rangeKey] = [
            'min_id' => (int)$range['min_id'],
            'max_id' => (int)$range['max_id'],
        ];

        return self::$randomRangeCache[$rangeKey];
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
    public function getList($limit = 10, $offset = 0, $type = 'all', $search = '', $username = null, ?int $categoryId = null)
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

        if ($categoryId !== null) {
            $sql .= " AND i.category_id = ?";
            $params[] = $categoryId;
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
    public function countList($type = 'all', $search = '', $username = null, ?int $categoryId = null)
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

        if ($categoryId !== null) {
            $sql .= " AND i.category_id = ?";
            $params[] = $categoryId;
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

    public function updateTypeAndDimensions(string $hash, string $newType, int $width, int $height): bool
    {
        $stmt = $this->db->prepare("UPDATE images SET type = ?, width = ?, height = ? WHERE hash = ?");
        return $stmt->execute([$newType, $width, $height, $hash]);
    }

    public function updateDimensions(string $hash, int $width, int $height): bool
    {
        $stmt = $this->db->prepare("UPDATE images SET width = ?, height = ? WHERE hash = ?");
        return $stmt->execute([$width, $height, $hash]);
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

    public function findById(int $id)
    {
        $stmt = $this->db->prepare("SELECT * FROM images WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function updateCategory(int $id, ?int $categoryId): bool
    {
        $stmt = $this->db->prepare("UPDATE images SET category_id = ? WHERE id = ?");
        return $stmt->execute([$categoryId, $id]);
    }

    public function moveCategoryImages(int $fromCategoryId, ?int $toCategoryId): bool
    {
        $stmt = $this->db->prepare("UPDATE images SET category_id = ? WHERE category_id = ?");
        return $stmt->execute([$toCategoryId, $fromCategoryId]);
    }

    /**
     * 获取用户的所有图片
     */
    public function getAllByUserId(int $userId): array
    {
        $stmt = $this->db->prepare("SELECT i.*, u.username FROM images i JOIN users u ON i.user_id = u.id WHERE i.user_id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * 批量物理删除用户的所有图片记录
     */
    public function deleteAllByUserId(int $userId): int
    {
        $stmt = $this->db->prepare("DELETE FROM images WHERE user_id = ?");
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }
}
