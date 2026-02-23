<?php

namespace App\Core;

use PDO;

/**
 * 数据库迁移类
 * 用于管理数据库结构变更
 */
class Migration
{
    private $db;
    
    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }
    
    /**
     * 添加is_account字段到users表
     */
    public function addIsAccountField()
    {
        try {
            // 检查字段是否已存在
            $stmt = $this->db->query("SHOW COLUMNS FROM users LIKE 'is_account'");
            if ($stmt->rowCount() > 0) {
                Logger::info('is_account字段已存在，跳过迁移');
                return true;
            }
            
            // 添加字段
            $sql = "ALTER TABLE users ADD COLUMN is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)' AFTER role";
            $this->db->exec($sql);
            
            Logger::info('成功添加is_account字段到users表');
            return true;
        } catch (\PDOException $e) {
            Logger::error('添加is_account字段失败: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Update API Keys table
     */
    public function updateApiKeysTable()
    {
        try {
            $this->checkAndAddColumn('api_keys', 'key_hash', "CHAR(64) DEFAULT NULL COMMENT 'API Key Hash'");
            $this->checkAndAddColumn('api_keys', 'scopes', "TEXT DEFAULT NULL COMMENT '权限范围(JSON)'");
            $this->checkAndAddColumn('api_keys', 'expires_at', "DATETIME DEFAULT NULL COMMENT '过期时间'");
            
            // Migrate existing api_key to key_hash if needed (this is destructive if not careful, assume empty or handle logic)
            // For now just add columns. Logic in model will handle new keys.
            
            Logger::info('Updated api_keys table');
            return true;
        } catch (\PDOException $e) {
            Logger::error('Failed to update api_keys table: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Create User Quotas table
     */
    public function createUserQuotasTable()
    {
        try {
            $sql = "CREATE TABLE IF NOT EXISTS user_quotas (
                user_id INT PRIMARY KEY,
                max_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824,
                used_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_user_quotas_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            $this->db->exec($sql);
            Logger::info('Created user_quotas table');
            return true;
        } catch (\PDOException $e) {
            Logger::error('Failed to create user_quotas table: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Update Images table for versioning
     */
    public function updateImagesTable()
    {
        try {
            $this->checkAndAddColumn('images', 'original_path', "VARCHAR(255) DEFAULT NULL COMMENT '原图存储路径'");
            $this->checkAndAddColumn('images', 'version', "INT DEFAULT 1 COMMENT '版本号'");
            Logger::info('Updated images table');
            return true;
        } catch (\PDOException $e) {
            Logger::error('Failed to update images table: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Create Galleries and Albums tables
     */
    public function createGalleryTables()
    {
        try {
            // Galleries
            $sql = "CREATE TABLE IF NOT EXISTS galleries (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(64) NOT NULL,
                is_public TINYINT(1) DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            $this->db->exec($sql);

            // Albums
            $sql = "CREATE TABLE IF NOT EXISTS albums (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                name VARCHAR(64) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_albums_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            $this->db->exec($sql);

            // Album Images
            $sql = "CREATE TABLE IF NOT EXISTS album_images (
                album_id INT NOT NULL,
                image_id INT NOT NULL,
                sort_order INT DEFAULT 0,
                PRIMARY KEY (album_id, image_id),
                CONSTRAINT fk_album_images_album FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE,
                CONSTRAINT fk_album_images_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            $this->db->exec($sql);

            Logger::info('Created gallery tables');
            return true;
        } catch (\PDOException $e) {
            Logger::error('Failed to create gallery tables: ' . $e->getMessage());
            return false;
        }
    }

    private static array $allowedTables = ['users', 'images', 'api_keys', 'api_access_logs', 'user_quotas', 'galleries', 'albums', 'album_images', 'tags', 'image_tags', 'rate_limits', 'categories'];

    private function checkAndAddColumn($table, $column, $definition)
    {
        if (!in_array($table, self::$allowedTables, true)) {
            throw new \InvalidArgumentException("Invalid table name: $table");
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
            throw new \InvalidArgumentException("Invalid column name: $column");
        }
        // Security check for definition to prevent SQL injection
        if (strpos($definition, ';') !== false || preg_match('/(--|\/\*)/', $definition)) {
            throw new \InvalidArgumentException("Invalid column definition: potential SQL injection detected");
        }

        $stmt = $this->db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        if ($stmt->rowCount() == 0) {
            $this->db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }

    /**
     * 创建 categories 表并迁移 images.type 数据
     */
    public function createCategoriesTable()
    {
        try {
            $this->db->exec("CREATE TABLE IF NOT EXISTS categories (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                name VARCHAR(50) NOT NULL,
                slug VARCHAR(50) NOT NULL,
                description VARCHAR(255) DEFAULT '',
                is_public TINYINT DEFAULT 1,
                sort_order INT DEFAULT 0,
                image_count INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_user_slug (user_id, slug),
                KEY idx_public (is_public, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $this->checkAndAddColumn('images', 'category_id', "INT DEFAULT NULL COMMENT '分类ID' AFTER type");

            // 数据迁移：从 images.type 提取去重值插入 categories，回填 category_id
            $rows = $this->db->query(
                "SELECT DISTINCT i.user_id, i.type FROM images i WHERE i.type IS NOT NULL AND i.type != ''"
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $slug = $row['type'];
                $name = $slug === 'pc' ? 'PC壁纸' : ($slug === 'mobile' ? '手机壁纸' : $slug);
                $stmt = $this->db->prepare(
                    "INSERT IGNORE INTO categories (user_id, name, slug) VALUES (?, ?, ?)"
                );
                $stmt->execute([$row['user_id'], $name, $slug]);
            }

            // 回填 category_id
            $this->db->exec(
                "UPDATE images i JOIN categories c ON i.user_id = c.user_id AND i.type = c.slug SET i.category_id = c.id WHERE i.category_id IS NULL"
            );

            // 更新 image_count
            $this->db->exec(
                "UPDATE categories c SET image_count = (SELECT COUNT(*) FROM images i WHERE i.category_id = c.id AND i.deleted_at IS NULL)"
            );

            Logger::info('Created categories table and migrated data');
            return true;
        } catch (\PDOException $e) {
            Logger::error('Failed to create categories table: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 运行所有迁移
     */
    public function runAll()
    {
        $results = [];

        $results['is_account'] = $this->addIsAccountField();
        $results['api_keys'] = $this->updateApiKeysTable();
        $results['user_quotas'] = $this->createUserQuotasTable();
        $results['images'] = $this->updateImagesTable();
        $results['galleries'] = $this->createGalleryTables();
        $results['categories'] = $this->createCategoriesTable();

        return $results;
    }
}
