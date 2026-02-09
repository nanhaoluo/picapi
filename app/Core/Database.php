<?php

namespace App\Core;

use PDO;
use PDOException;

class Database
{
    private static $instance = null;
    private $pdo;

    private function __construct()
    {
        try {
            // 尝试从配置文件读取
            $config = $this->loadConfig();
            
            $host = $config['host'] ?? '127.0.0.1';
            $port = $config['port'] ?? '3306';
            $name = $config['name'] ?? 'imgapi';
            $user = $config['user'] ?? 'imgapi';
            $pass = $config['pass'] ?? 'imgapi';
            
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
            $this->pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Use native prepared statements for better query plan caching
                PDO::ATTR_EMULATE_PREPARES => false,
                // Stringify fetches disabled for correct int/float types
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            // $this->ensureTables(); // Performance optimization: Don't check tables on every request
        } catch (PDOException $e) {
            Logger::error("数据库连接失败: " . $e->getMessage());
            die("系统错误：无法连接到数据库。请运行 install.php 进行安装。");
        }
    }
    
    private function loadConfig()
    {
        $configFile = __DIR__ . '/../../storage/config.php';
        if (file_exists($configFile)) {
            $config = require $configFile;
            return $config['db'] ?? [];
        }
        return [];
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection()
    {
        return $this->pdo;
    }

    private function ensureTables()
    {
        // 先检查表是否存在，避免在没有 CREATE 权限时报错
        try {
            $tables = [];
            $result = $this->pdo->query("SHOW TABLES");
            while ($row = $result->fetch(PDO::FETCH_NUM)) {
                $tables[] = $row[0];
            }
            
            // 如果所有必需的表都存在，直接返回
            $requiredTables = ['users', 'images', 'rate_limits'];
            $missingTables = array_diff($requiredTables, $tables);
            
            if (empty($missingTables)) {
                // Check for missing columns in users table even if table exists
                $this->ensureColumns();
                return; // All tables exist
            }
            
            // 只有在表不存在时才尝试创建
            if (in_array('users', $missingTables)) {
                $sqlUsers = "CREATE TABLE IF NOT EXISTS users (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    username VARCHAR(64) NOT NULL UNIQUE,
                    password VARCHAR(255) NOT NULL,
                    role ENUM('admin','user') DEFAULT 'user',
                    is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)',
                    first_login_reset_required TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码',
                    temp_password VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
                $this->pdo->exec($sqlUsers);
            }
            
            if (in_array('images', $missingTables)) {
                $sqlImages = "CREATE TABLE IF NOT EXISTS images (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    type ENUM('pc','mobile') NOT NULL,
                    hash CHAR(64) NOT NULL UNIQUE,
                    original_name VARCHAR(255) NOT NULL,
                    mime_type VARCHAR(64) NOT NULL,
                    size INT NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    deleted_at DATETIME DEFAULT NULL,
                    CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
                $this->pdo->exec($sqlImages);
            }
            
            if (in_array('rate_limits', $missingTables)) {
                $sqlRate = "CREATE TABLE IF NOT EXISTS rate_limits (
                    ip VARCHAR(45) PRIMARY KEY,
                    count INT NOT NULL,
                    start_time INT NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
                $this->pdo->exec($sqlRate);
            }
        } catch (PDOException $e) {
            // 如果是权限错误，只记录日志但不阻止程序运行
            // 因为表可能已经存在，只是用户没有 SHOW TABLES 或 CREATE 权限
            Logger::error('表结构检查失败: ' . $e->getMessage());
        }
    }

    private function ensureColumns()
    {
        try {
            $columns = [];
            $stmt = $this->pdo->query("SHOW COLUMNS FROM users");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $columns[] = $row['Field'];
            }

            if (!in_array('is_account', $columns)) {
                $this->pdo->exec("ALTER TABLE users ADD COLUMN is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)'");
            }
            if (!in_array('first_login_reset_required', $columns)) {
                $this->pdo->exec("ALTER TABLE users ADD COLUMN first_login_reset_required TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码'");
            }
            if (!in_array('temp_password', $columns)) {
                $this->pdo->exec("ALTER TABLE users ADD COLUMN temp_password VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示'");
            }
            if (!in_array('adaptive_enabled', $columns)) {
                $this->pdo->exec("ALTER TABLE users ADD COLUMN adaptive_enabled TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)'");
            }
        } catch (PDOException $e) {
            Logger::error('列结构检查失败: ' . $e->getMessage());
        }
    }

    /**
     * 确保 api_access_logs 表存在
     * 在首次访问统计时自动调用
     */
    public function ensureAccessLogsTable(): void
    {
        try {
            $result = $this->pdo->query("SHOW TABLES LIKE 'api_access_logs'");
            if ($result->rowCount() > 0) {
                // 表已存在，检查是否需要升级字段
                $this->upgradeAccessLogsTable();
                return;
            }

            $this->pdo->exec("CREATE TABLE IF NOT EXISTS api_access_logs (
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

            Logger::info('Created api_access_logs table');
        } catch (PDOException $e) {
            Logger::error('创建 api_access_logs 表失败: ' . $e->getMessage());
        }
    }

    /**
     * 升级 api_access_logs 表结构
     * 增加 browser、device_type、referer_domain 字段
     */
    private function upgradeAccessLogsTable(): void
    {
        try {
            $columns = [];
            $result = $this->pdo->query("SHOW COLUMNS FROM api_access_logs");
            while ($row = $result->fetch(\PDO::FETCH_ASSOC)) {
                $columns[] = $row['Field'] ?? '';
            }

            if (!in_array('browser', $columns, true)) {
                $this->pdo->exec("ALTER TABLE api_access_logs
                    ADD COLUMN browser VARCHAR(64) NOT NULL DEFAULT '' COMMENT '浏览器/客户端名称' AFTER referer,
                    ADD COLUMN device_type VARCHAR(16) NOT NULL DEFAULT '' COMMENT '设备类型' AFTER browser,
                    ADD COLUMN referer_domain VARCHAR(255) NOT NULL DEFAULT '' COMMENT '来源域名' AFTER device_type,
                    ADD INDEX idx_access_browser (browser, created_at),
                    ADD INDEX idx_access_referer_domain (referer_domain, created_at)");
                Logger::info('Upgraded api_access_logs table: added browser, device_type, referer_domain');
            }
        } catch (\PDOException $e) {
            Logger::error('升级 api_access_logs 表失败: ' . $e->getMessage());
        }
    }

    /**
     * 确保 users.adaptive_enabled 列存在
     */
    public function ensureAdaptiveColumn(): void
    {
        try {
            $columns = [];
            $stmt = $this->pdo->query("SHOW COLUMNS FROM users LIKE 'adaptive_enabled'");
            if ($stmt->rowCount() > 0) {
                $this->ensureSecureModeColumn();
                return;
            }
            $this->pdo->exec("ALTER TABLE users ADD COLUMN adaptive_enabled TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)'");
            Logger::info('Added adaptive_enabled column to users table');
            $this->ensureSecureModeColumn();
        } catch (PDOException $e) {
            Logger::error('添加 adaptive_enabled 列失败: ' . $e->getMessage());
        }
    }

    /**
     * 确保 users.secure_mode 列存在
     * 安全模式：开启后图片通过一次性 token 跳转访问
     */
    public function ensureSecureModeColumn(): void
    {
        try {
            $stmt = $this->pdo->query("SHOW COLUMNS FROM users LIKE 'secure_mode'");
            if ($stmt->rowCount() > 0) {
                return;
            }
            $this->pdo->exec("ALTER TABLE users ADD COLUMN secure_mode TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)'");
            Logger::info('Added secure_mode column to users table');
        } catch (PDOException $e) {
            Logger::error('添加 secure_mode 列失败: ' . $e->getMessage());
        }
    }

    /**
     * 确保关键索引存在（性能优化）
     * 
     * 需要手动调用一次（如安装/升级脚本中）：
     *   Database::getInstance()->ensureIndexes();
     * 
     * 索引说明：
     * - idx_images_user_type_active: 覆盖 getRandom / getList 等高频查询
     * - idx_images_deleted_at: 覆盖回收站查询
     */
    public function ensureIndexes(): void
    {
        $indexes = [
            // Composite index for getRandom, getList, countList
            'idx_images_user_type_active' => 'CREATE INDEX idx_images_user_type_active ON images (user_id, type, deleted_at, id)',
            // Index for trash queries
            'idx_images_deleted_at' => 'CREATE INDEX idx_images_deleted_at ON images (deleted_at)',
        ];

        foreach ($indexes as $name => $sql) {
            try {
                $check = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
                );
                $table = (strpos($name, 'images') !== false) ? 'images' : 'rate_limits';
                $check->execute([$table, $name]);
                $exists = (int)$check->fetchColumn() > 0;

                if (!$exists) {
                    $this->pdo->exec($sql);
                    Logger::info('Created index: ' . $name);
                }
            } catch (PDOException $e) {
                Logger::error('Index creation failed (' . $name . '): ' . $e->getMessage());
            }
        }
    }
}