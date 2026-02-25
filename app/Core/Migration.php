<?php

namespace App\Core;

use PDO;

/**
 * 数据库迁移类（支持回滚）
 * 
 * 每个迁移定义 up/down 对，通过 migration_history 表跟踪执行状态。
 * - runAll()：执行所有未运行的迁移，记录到同一批次
 * - rollback()：回滚最近一批迁移
 * - rollbackOne($name)：回滚指定迁移
 * - status()：查看所有迁移状态
 */
class Migration
{
    private $db;

    /** @var array<string, array{up: callable, down: callable}> 迁移注册表 */
    private array $migrations = [];

    private static array $allowedTables = [
        'users', 'images', 'api_keys', 'api_access_logs', 'user_quotas',
        'galleries', 'albums', 'album_images', 'tags', 'image_tags',
        'rate_limits', 'categories', 'migration_history',
        'plans', 'redeem_codes', 'subscriptions', 'usage_daily'
    ];

    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
        $this->ensureHistoryTable();
        $this->registerMigrations();
    }

    /**
     * 确保 migration_history 表存在
     */
    private function ensureHistoryTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS migration_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(100) NOT NULL UNIQUE,
            batch INT NOT NULL DEFAULT 1,
            executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /**
     * 注册所有迁移（按顺序）
     */
    private function registerMigrations(): void
    {
        $this->migrations = [
            'add_is_account_field' => [
                'up' => [$this, 'upAddIsAccountField'],
                'down' => [$this, 'downAddIsAccountField'],
            ],
            'update_api_keys_table' => [
                'up' => [$this, 'upUpdateApiKeysTable'],
                'down' => [$this, 'downUpdateApiKeysTable'],
            ],
            'create_user_quotas_table' => [
                'up' => [$this, 'upCreateUserQuotasTable'],
                'down' => [$this, 'downCreateUserQuotasTable'],
            ],
            'update_images_table' => [
                'up' => [$this, 'upUpdateImagesTable'],
                'down' => [$this, 'downUpdateImagesTable'],
            ],
            'create_gallery_tables' => [
                'up' => [$this, 'upCreateGalleryTables'],
                'down' => [$this, 'downCreateGalleryTables'],
            ],
            'add_image_soft_delete' => [
                'up' => [$this, 'upAddImageSoftDelete'],
                'down' => [$this, 'downAddImageSoftDelete'],
            ],
            'create_categories_table' => [
                'up' => [$this, 'upCreateCategoriesTable'],
                'down' => [$this, 'downCreateCategoriesTable'],
            ],
            'add_user_status_field' => [
                'up' => [$this, 'upAddUserStatusField'],
                'down' => [$this, 'downAddUserStatusField'],
            ],
            'create_quota_system_tables' => [
                'up' => [$this, 'upCreateQuotaSystemTables'],
                'down' => [$this, 'downCreateQuotaSystemTables'],
            ],
            'add_image_dimensions' => [
                'up' => [$this, 'upAddImageDimensions'],
                'down' => [$this, 'downAddImageDimensions'],
            ],
            'add_user_adaptive_and_secure' => [
                'up' => [$this, 'upAddUserAdaptiveAndSecure'],
                'down' => [$this, 'downAddUserAdaptiveAndSecure'],
            ],
            'add_user_quota_and_token' => [
                'up' => [$this, 'upAddUserQuotaAndToken'],
                'down' => [$this, 'downAddUserQuotaAndToken'],
            ],
            'create_access_logs_table' => [
                'up' => [$this, 'upCreateAccessLogsTable'],
                'down' => [$this, 'downCreateAccessLogsTable'],
            ],
            'create_performance_indexes' => [
                'up' => [$this, 'upCreatePerformanceIndexes'],
                'down' => [$this, 'downCreatePerformanceIndexes'],
            ],
        ];
    }

    // ─── 历史记录操作 ───────────────────────────────────────

    private function getExecuted(): array
    {
        $stmt = $this->db->query("SELECT migration FROM migration_history ORDER BY id");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function getNextBatch(): int
    {
        $stmt = $this->db->query("SELECT COALESCE(MAX(batch), 0) + 1 FROM migration_history");
        return (int) $stmt->fetchColumn();
    }

    private function getLastBatch(): int
    {
        $stmt = $this->db->query("SELECT COALESCE(MAX(batch), 0) FROM migration_history");
        return (int) $stmt->fetchColumn();
    }

    private function recordMigration(string $name, int $batch): void
    {
        $stmt = $this->db->prepare("INSERT INTO migration_history (migration, batch) VALUES (?, ?)");
        $stmt->execute([$name, $batch]);
    }

    private function removeMigration(string $name): void
    {
        $stmt = $this->db->prepare("DELETE FROM migration_history WHERE migration = ?");
        $stmt->execute([$name]);
    }

    // ─── 公共 API ───────────────────────────────────────────

    /**
     * 执行所有未运行的迁移
     * @return array<string, bool> 每个迁移的执行结果
     */
    public function runAll(): array
    {
        $executed = $this->getExecuted();
        $batch = $this->getNextBatch();
        $results = [];

        foreach ($this->migrations as $name => $handlers) {
            if (in_array($name, $executed, true)) {
                $results[$name] = 'skipped';
                continue;
            }
            try {
                // DDL (CREATE/DROP TABLE) causes implicit commit in MySQL,
                // so wrapping in transaction is unreliable. Execute directly.
                call_user_func($handlers['up']);
                $this->recordMigration($name, $batch);
                $results[$name] = true;
                Logger::info("迁移执行成功: $name (batch $batch)");
            } catch (\Exception $e) {
                // Safely end any dangling transaction from implicit DDL commit
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $results[$name] = false;
                Logger::error("迁移执行失败: $name - " . $e->getMessage());
                // 继续执行后续迁移，不因单个失败阻断全部
            }
        }

        return $results;
    }

    /**
     * 回滚最近一批迁移
     * @return array<string, bool> 每个回滚的结果
     */
    public function rollback(): array
    {
        $lastBatch = $this->getLastBatch();
        if ($lastBatch === 0) {
            return ['_message' => '没有可回滚的迁移'];
        }

        $stmt = $this->db->prepare(
            "SELECT migration FROM migration_history WHERE batch = ? ORDER BY id DESC"
        );
        $stmt->execute([$lastBatch]);
        $toRollback = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return $this->rollbackMigrations($toRollback);
    }

    /**
     * 回滚指定迁移
     */
    public function rollbackOne(string $name): array
    {
        $executed = $this->getExecuted();
        if (!in_array($name, $executed, true)) {
            return [$name => 'not_executed'];
        }
        return $this->rollbackMigrations([$name]);
    }

    /**
     * 回滚一组迁移
     */
    private function rollbackMigrations(array $names): array
    {
        $results = [];
        foreach ($names as $name) {
            if (!isset($this->migrations[$name])) {
                $results[$name] = 'unknown';
                continue;
            }
            try {
                // DDL causes implicit commit, no transaction wrapping
                call_user_func($this->migrations[$name]['down']);
                $this->removeMigration($name);
                $results[$name] = true;
                Logger::info("迁移回滚成功: $name");
            } catch (\Exception $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $results[$name] = false;
                Logger::error("迁移回滚失败: $name - " . $e->getMessage());
            }
        }
        return $results;
    }

    /**
     * 查看所有迁移状态
     */
    public function status(): array
    {
        $executed = $this->getExecuted();
        $history = [];
        $stmt = $this->db->query("SELECT migration, batch, executed_at FROM migration_history ORDER BY id");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $history[$row['migration']] = $row;
        }

        $status = [];
        foreach ($this->migrations as $name => $_) {
            $ran = in_array($name, $executed, true);
            $status[] = [
                'name' => $name,
                'ran' => $ran,
                'batch' => $ran ? ($history[$name]['batch'] ?? null) : null,
                'executed_at' => $ran ? ($history[$name]['executed_at'] ?? null) : null,
            ];
        }
        return $status;
    }

    // ─── UP 方法 ────────────────────────────────────────────

    public function upAddIsAccountField(): void
    {
        $this->safeAddColumn('users', 'is_account',
            "TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)' AFTER role");
    }

    public function upUpdateApiKeysTable(): void
    {
        $this->safeAddColumn('api_keys', 'key_hash', "CHAR(64) DEFAULT NULL COMMENT 'API Key Hash'");
        $this->safeAddColumn('api_keys', 'scopes', "TEXT DEFAULT NULL COMMENT '权限范围(JSON)'");
        $this->safeAddColumn('api_keys', 'expires_at', "DATETIME DEFAULT NULL COMMENT '过期时间'");
    }

    public function upCreateUserQuotasTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS user_quotas (
            user_id INT PRIMARY KEY,
            max_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824,
            used_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_user_quotas_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function upUpdateImagesTable(): void
    {
        $this->safeAddColumn('images', 'original_path', "VARCHAR(255) DEFAULT NULL COMMENT '原图存储路径'");
        $this->safeAddColumn('images', 'version', "INT DEFAULT 1 COMMENT '版本号'");
    }

    public function upCreateGalleryTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS galleries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(64) NOT NULL,
            is_public TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->exec("CREATE TABLE IF NOT EXISTS albums (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            name VARCHAR(64) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_albums_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->exec("CREATE TABLE IF NOT EXISTS album_images (
            album_id INT NOT NULL,
            image_id INT NOT NULL,
            sort_order INT DEFAULT 0,
            PRIMARY KEY (album_id, image_id),
            CONSTRAINT fk_album_images_album FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE,
            CONSTRAINT fk_album_images_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function upCreateCategoriesTable(): void
    {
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

        $this->safeAddColumn('images', 'category_id', "INT DEFAULT NULL COMMENT '分类ID' AFTER type");

        // 数据迁移：从 images.type 提取去重值插入 categories，回填 category_id
        $rows = $this->db->query(
            "SELECT DISTINCT i.user_id, i.type FROM images i WHERE i.type IS NOT NULL AND i.type != ''"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $slug = $row['type'];
            $name = $slug === 'pc' ? 'PC壁纸' : ($slug === 'mobile' ? '手机壁纸' : $slug);
            $stmt = $this->db->prepare("INSERT IGNORE INTO categories (user_id, name, slug) VALUES (?, ?, ?)");
            $stmt->execute([$row['user_id'], $name, $slug]);
        }

        $this->db->exec(
            "UPDATE images i JOIN categories c ON i.user_id = c.user_id AND i.type = c.slug SET i.category_id = c.id WHERE i.category_id IS NULL"
        );
        $this->db->exec(
            "UPDATE categories c SET image_count = (SELECT COUNT(*) FROM images i WHERE i.category_id = c.id AND i.deleted_at IS NULL)"
        );
    }

    public function upAddUserStatusField(): void
    {
        $this->safeAddColumn('users', 'status',
            "ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' AFTER role");
    }

    public function upCreateQuotaSystemTables(): void
    {
        // 套餐表
        $this->db->exec("CREATE TABLE IF NOT EXISTS plans (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(50) NOT NULL,
            slug VARCHAR(50) NOT NULL UNIQUE,
            storage_limit BIGINT NOT NULL DEFAULT 1073741824 COMMENT '存储限制(字节)',
            bandwidth_limit BIGINT NOT NULL DEFAULT 10737418240 COMMENT '月流量限制(字节)',
            upload_limit INT NOT NULL DEFAULT 100 COMMENT '每日上传次数',
            api_limit INT NOT NULL DEFAULT 1000 COMMENT '每日API调用次数',
            duration_days INT NOT NULL DEFAULT 30 COMMENT '有效天数',
            is_default TINYINT(1) DEFAULT 0 COMMENT '是否为默认免费套餐',
            is_active TINYINT(1) DEFAULT 1,
            sort_order INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 插入默认免费套餐
        $this->db->exec("INSERT IGNORE INTO plans (name, slug, storage_limit, bandwidth_limit, upload_limit, api_limit, duration_days, is_default, sort_order) VALUES
            ('免费版', 'free', 104857600, 1073741824, 20, 200, 0, 1, 0),
            ('基础版', 'basic', 1073741824, 10737418240, 100, 1000, 30, 0, 1),
            ('专业版', 'pro', 10737418240, 107374182400, 500, 5000, 30, 0, 2)");

        // 卡密表
        $this->db->exec("CREATE TABLE IF NOT EXISTS redeem_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(32) NOT NULL UNIQUE,
            plan_id INT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unused' COMMENT 'unused/used/expired/disabled',
            generated_by INT NOT NULL,
            redeemed_by INT NULL,
            redeemed_at TIMESTAMP NULL,
            expires_at TIMESTAMP NULL COMMENT '卡密过期时间',
            batch_no VARCHAR(32) DEFAULT NULL COMMENT '批次号',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_code (code),
            KEY idx_status (status),
            KEY idx_batch (batch_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 订阅表
        $this->db->exec("CREATE TABLE IF NOT EXISTS subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            plan_id INT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active' COMMENT 'active/expired',
            started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP NULL COMMENT 'NULL表示永不过期(免费版)',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_user (user_id),
            KEY idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 每日用量表
        $this->db->exec("CREATE TABLE IF NOT EXISTS usage_daily (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            date DATE NOT NULL,
            upload_count INT NOT NULL DEFAULT 0,
            upload_bytes BIGINT NOT NULL DEFAULT 0,
            bandwidth_bytes BIGINT NOT NULL DEFAULT 0,
            api_calls INT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_user_date (user_id, date),
            KEY idx_date (date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // ─── DOWN 方法 ──────────────────────────────────────────

    public function downAddIsAccountField(): void
    {
        $this->safeDropColumn('users', 'is_account');
    }

    public function downUpdateApiKeysTable(): void
    {
        $this->safeDropColumn('api_keys', 'expires_at');
        $this->safeDropColumn('api_keys', 'scopes');
        $this->safeDropColumn('api_keys', 'key_hash');
    }

    public function downCreateUserQuotasTable(): void
    {
        $this->db->exec("DROP TABLE IF EXISTS user_quotas");
    }

    public function downUpdateImagesTable(): void
    {
        $this->safeDropColumn('images', 'version');
        $this->safeDropColumn('images', 'original_path');
    }

    public function downCreateGalleryTables(): void
    {
        $this->db->exec("DROP TABLE IF EXISTS album_images");
        $this->db->exec("DROP TABLE IF EXISTS albums");
        $this->db->exec("DROP TABLE IF EXISTS galleries");
    }

    // ── images.deleted_at (soft delete support, must run before create_categories_table)
    private function upAddImageSoftDelete(): void
    {
        $this->safeAddColumn('images', 'deleted_at', "DATETIME DEFAULT NULL COMMENT '软删除时间'");
    }

    private function downAddImageSoftDelete(): void
    {
        $this->safeDropColumn('images', 'deleted_at');
    }

    public function downCreateCategoriesTable(): void
    {
        $this->safeDropColumn('images', 'category_id');
        $this->db->exec("DROP TABLE IF EXISTS categories");
    }

    public function downAddUserStatusField(): void
    {
        $this->safeDropColumn('users', 'status');
    }

    public function downCreateQuotaSystemTables(): void
    {
        $this->db->exec("DROP TABLE IF EXISTS usage_daily");
        $this->db->exec("DROP TABLE IF EXISTS subscriptions");
        $this->db->exec("DROP TABLE IF EXISTS redeem_codes");
        $this->db->exec("DROP TABLE IF EXISTS plans");
    }

    // ─── 兼容旧接口（供 install.php 等外部调用） ────────────

    /** @deprecated 使用 runAll() 代替 */
    public function addIsAccountField() { return $this->runSingle('add_is_account_field'); }
    /** @deprecated */
    public function updateApiKeysTable() { return $this->runSingle('update_api_keys_table'); }
    /** @deprecated */
    public function createUserQuotasTable() { return $this->runSingle('create_user_quotas_table'); }
    /** @deprecated */
    public function updateImagesTable() { return $this->runSingle('update_images_table'); }
    /** @deprecated */
    public function createGalleryTables() { return $this->runSingle('create_gallery_tables'); }
    /** @deprecated */
    public function createCategoriesTable() { return $this->runSingle('create_categories_table'); }
    /** @deprecated */
    public function addUserStatusField() { return $this->runSingle('add_user_status_field'); }

    private function runSingle(string $name): bool
    {
        $executed = $this->getExecuted();
        if (in_array($name, $executed, true)) return true;
        try {
            call_user_func($this->migrations[$name]['up']);
            $this->recordMigration($name, $this->getNextBatch());
            return true;
        } catch (\Exception $e) {
            Logger::error("迁移失败: $name - " . $e->getMessage());
            return false;
        }
    }

    // add_image_dimensions
    private function upAddImageDimensions(): void
    {
        $this->safeAddColumn('images', 'width', 'INT UNSIGNED DEFAULT NULL COMMENT \'图片宽度\'');
        $this->safeAddColumn('images', 'height', 'INT UNSIGNED DEFAULT NULL COMMENT \'图片高度\'');
    }

    private function downAddImageDimensions(): void
    {
        $this->safeDropColumn('images', 'width');
        $this->safeDropColumn('images', 'height');
    }

    // ── adaptive_enabled / secure_mode（原 Database::ensureAdaptiveColumn + ensureSecureModeColumn）
    private function upAddUserAdaptiveAndSecure(): void
    {
        $this->safeAddColumn('users', 'adaptive_enabled',
            "TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)'");
        $this->safeAddColumn('users', 'secure_mode',
            "TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)'");
    }

    private function downAddUserAdaptiveAndSecure(): void
    {
        $this->safeDropColumn('users', 'secure_mode');
        $this->safeDropColumn('users', 'adaptive_enabled');
    }

    // ── storage_quota / api_token / status / deleted_at（原 User::ensureQuotaColumn + ensureApiTokenColumn + ensureStatusColumn）
    private function upAddUserQuotaAndToken(): void
    {
        $this->safeAddColumn('users', 'storage_quota',
            "BIGINT DEFAULT 0 COMMENT '存储配额(字节), 0=无限制'");
        $this->safeAddColumn('users', 'api_token',
            "VARCHAR(64) DEFAULT NULL COMMENT 'API访问令牌'");
        // api_token 索引
        try {
            $check = $this->db->prepare(
                "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = 'users' AND index_name = 'idx_users_api_token'"
            );
            $check->execute();
            if ((int)$check->fetchColumn() === 0) {
                $this->db->exec("CREATE UNIQUE INDEX idx_users_api_token ON users(api_token)");
            }
        } catch (\PDOException $e) {
            Logger::error('创建 api_token 索引失败: ' . $e->getMessage());
        }
        $this->safeAddColumn('users', 'deleted_at', "TIMESTAMP NULL DEFAULT NULL");
    }

    private function downAddUserQuotaAndToken(): void
    {
        $this->safeDropColumn('users', 'deleted_at');
        try { $this->db->exec("DROP INDEX idx_users_api_token ON users"); } catch (\PDOException $e) {}
        $this->safeDropColumn('users', 'api_token');
        $this->safeDropColumn('users', 'storage_quota');
    }

    // ── api_access_logs 表（原 Database::ensureAccessLogsTable + upgradeAccessLogsTable）
    private function upCreateAccessLogsTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS api_access_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL COMMENT '分类用户ID',
            endpoint VARCHAR(32) NOT NULL COMMENT '端点(random/adaptive)',
            ip VARCHAR(45) NOT NULL,
            ua VARCHAR(512) NOT NULL DEFAULT '',
            referer VARCHAR(1024) NOT NULL DEFAULT '',
            browser VARCHAR(64) NOT NULL DEFAULT '' COMMENT '浏览器/客户端名称',
            device_type VARCHAR(16) NOT NULL DEFAULT '' COMMENT '设备类型(mobile/tablet/desktop/bot)',
            referer_domain VARCHAR(255) NOT NULL DEFAULT '' COMMENT '来源域名',
            image_type VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'pc/mobile',
            image_hash CHAR(64) DEFAULT NULL COMMENT '命中的图片哈希',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_access_user_date (user_id, created_at),
            INDEX idx_access_date (created_at),
            INDEX idx_access_ip (ip, created_at),
            INDEX idx_access_browser (browser, created_at),
            INDEX idx_access_referer_domain (referer_domain, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function downCreateAccessLogsTable(): void
    {
        $this->db->exec("DROP TABLE IF EXISTS api_access_logs");
    }

    // ── 性能索引（原 Database::ensureIndexes）
    private function upCreatePerformanceIndexes(): void
    {
        $indexes = [
            'idx_images_user_type_active' => ['images', 'CREATE INDEX idx_images_user_type_active ON images (user_id, type, deleted_at, id)'],
            'idx_images_deleted_at' => ['images', 'CREATE INDEX idx_images_deleted_at ON images (deleted_at)'],
        ];
        foreach ($indexes as $name => [$table, $sql]) {
            try {
                $check = $this->db->prepare(
                    'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
                );
                $check->execute([$table, $name]);
                if ((int)$check->fetchColumn() === 0) {
                    $this->db->exec($sql);
                }
            } catch (\PDOException $e) {
                Logger::error("创建索引失败 ($name): " . $e->getMessage());
            }
        }
    }

    private function downCreatePerformanceIndexes(): void
    {
        try { $this->db->exec("DROP INDEX idx_images_deleted_at ON images"); } catch (\PDOException $e) {}
        try { $this->db->exec("DROP INDEX idx_images_user_type_active ON images"); } catch (\PDOException $e) {}
    }

    // ─── 工具方法 ───────────────────────────────────────────

    private function safeAddColumn(string $table, string $column, string $definition): void
    {
        if (!in_array($table, self::$allowedTables, true)) {
            throw new \InvalidArgumentException("Invalid table: $table");
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
            throw new \InvalidArgumentException("Invalid column: $column");
        }
        if (strpos($definition, ';') !== false || preg_match('/(--|\/\*)/', $definition)) {
            throw new \InvalidArgumentException("Invalid definition: potential SQL injection");
        }

        $stmt = $this->db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        if ($stmt->rowCount() == 0) {
            $this->db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }

    private function safeDropColumn(string $table, string $column): void
    {
        if (!in_array($table, self::$allowedTables, true)) {
            throw new \InvalidArgumentException("Invalid table: $table");
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
            throw new \InvalidArgumentException("Invalid column: $column");
        }

        $stmt = $this->db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        if ($stmt->rowCount() > 0) {
            $this->db->exec("ALTER TABLE `$table` DROP COLUMN `$column`");
        }
    }
}
