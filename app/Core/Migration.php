<?php

namespace App\Core;

use PDO;
use PDOException;

/**
 * Declarative diff-based database schema migration.
 *
 * Single source of truth: $schema defines every table, column, and index.
 * repair() compares the live database against $schema and applies only
 * the missing pieces (tables, columns, indexes, seed data).
 */
class Migration
{
	private PDO $db;

	/** @var array<string, array> Declarative schema definition */
	private array $schema = [];

	public function __construct(?PDO $pdo = null)
	{
		$this->db = $pdo ?? Database::getInstance()->getConnection();
		$this->defineSchema();
	}

	/**
	 * Get the full CREATE TABLE SQL for fresh installation.
	 * Used by install.php step 3 (createTables).
	 *
	 * @return array<string> List of CREATE TABLE statements in order
	 */
	public function getCreateStatements(): array
	{
		$statements = [];
		foreach ($this->schema as $def) {
			$create = $def['create'] ?? null;
			if ($create === null) {
				continue;
			}
			$statements[] = $create;
		}
		return $statements;
	}

	/**
	 * Get seed SQL statements for fresh installation.
	 *
	 * @return array<string> List of INSERT statements
	 */
	public function getSeedStatements(): array
	{
		$statements = [];
		foreach ($this->schema as $def) {
			$seeds = $def['seeds'] ?? [];
			foreach ($seeds as $sql) {
				$statements[] = $sql;
			}
		}
		return $statements;
	}

	/**
	 * Repair database: detect diff between live DB and schema, fix missing parts.
	 *
	 * @return array{created: string[], columns_added: string[], indexes_added: string[], seeds: string[], errors: string[]}
	 */
	public function repair(): array
	{
		$result = [
			'created' => [],
			'columns_added' => [],
			'indexes_added' => [],
			'seeds' => [],
			'data_migrated' => [],
			'errors' => [],
		];

		foreach ($this->schema as $table => $def) {
			$this->repairTable($table, $def, $result);
		}

		$this->runDataMigrations($result);

		return $result;
	}

	/**
	 * Get schema status: for each table, report whether it exists and any missing columns/indexes.
	 *
	 * @return array<int, array{name: string, exists: bool, missing_columns: string[], missing_indexes: string[]}>
	 */
	public function status(): array
	{
		$status = [];
		foreach ($this->schema as $table => $def) {
			$entry = [
				'name' => $table,
				'exists' => $this->tableExists($table),
				'missing_columns' => [],
				'missing_indexes' => [],
			];

			if ($entry['exists']) {
				$entry['missing_columns'] = $this->getMissingColumns($table, $def);
				$entry['missing_indexes'] = $this->getMissingIndexes($table, $def);
			}

			$status[] = $entry;
		}
		return $status;
	}

	/**
	 * Get list of missing columns for a table.
	 */
	private function getMissingColumns(string $table, array $def): array
	{
		$columns = $def['columns'] ?? [];
		if (empty($columns)) {
			return [];
		}

		$existing = $this->getExistingColumns($table);
		$missing = [];
		foreach ($columns as $col => $definition) {
			if (!in_array($col, $existing, true)) {
				$missing[] = $col;
			}
		}
		return $missing;
	}

	/**
	 * Get list of missing indexes for a table.
	 */
	private function getMissingIndexes(string $table, array $def): array
	{
		$indexes = $def['indexes'] ?? [];
		if (empty($indexes)) {
			return [];
		}

		$missing = [];
		foreach ($indexes as $indexName => $sql) {
			if (!$this->indexExists($table, $indexName)) {
				$missing[] = $indexName;
			}
		}
		return $missing;
	}

	/**
	 * Repair a single table: create if missing, add missing columns and indexes.
	 * Seeds are only run for newly created tables to avoid injecting garbage data during upgrades.
	 */
	private function repairTable(string $table, array $def, array &$result): void
	{
		// 1. Create table if not exists
		if (!$this->tableExists($table)) {
			$create = $def['create'] ?? null;
			if ($create === null) {
				return;
			}
			try {
				$this->db->exec($create);
				$result['created'][] = $table;
				Logger::info("表创建成功: $table");
			} catch (PDOException $e) {
				$result['errors'][] = "创建表 $table 失败: " . $e->getMessage();
				Logger::error("创建表 $table 失败: " . $e->getMessage());
				return;
			}

			// Run seeds only for newly created tables
			$this->runTableSeeds($table, $def, $result);
			return;
		}

		// 2. Add missing columns
		$this->repairColumns($table, $def, $result);

		// 3. Add missing indexes
		$this->repairIndexes($table, $def, $result);

		// Existing tables: skip seeds to avoid injecting unwanted data during upgrades
	}

	/**
	 * Add missing columns to an existing table.
	 */
	private function repairColumns(string $table, array $def, array &$result): void
	{
		$columns = $def['columns'] ?? [];
		if (empty($columns)) {
			return;
		}

		$existing = $this->getExistingColumns($table);

		foreach ($columns as $col => $definition) {
			if (in_array($col, $existing, true)) {
				continue;
			}
			try {
				$this->db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $definition");
				$result['columns_added'][] = "$table.$col";
				Logger::info("字段添加成功: $table.$col");
			} catch (PDOException $e) {
				$result['errors'][] = "添加字段 $table.$col 失败: " . $e->getMessage();
				Logger::error("添加字段 $table.$col 失败: " . $e->getMessage());
			}
		}
	}

	/**
	 * Add missing indexes to an existing table.
	 */
	private function repairIndexes(string $table, array $def, array &$result): void
	{
		$indexes = $def['indexes'] ?? [];
		if (empty($indexes)) {
			return;
		}

		foreach ($indexes as $indexName => $sql) {
			if ($this->indexExists($table, $indexName)) {
				continue;
			}
			try {
				$this->db->exec($sql);
				$result['indexes_added'][] = "$table.$indexName";
				Logger::info("索引创建成功: $table.$indexName");
			} catch (PDOException $e) {
				$result['errors'][] = "创建索引 $table.$indexName 失败: " . $e->getMessage();
				Logger::error("创建索引 $table.$indexName 失败: " . $e->getMessage());
			}
		}
	}

	/**
	 * Run seed statements for a table (idempotent).
	 */
	private function runTableSeeds(string $table, array $def, array &$result): void
	{
		$seeds = $def['seeds'] ?? [];
		foreach ($seeds as $sql) {
			try {
				$this->db->exec($sql);
				$result['seeds'][] = $table;
			} catch (PDOException $e) {
				$result['errors'][] = "种子数据 $table 失败: " . $e->getMessage();
				Logger::error("种子数据 $table 失败: " . $e->getMessage());
			}
		}
	}

	/**
	 * Run idempotent data migrations (e.g. type -> category_id backfill).
	 */
	private function runDataMigrations(array &$result): void
	{
		// Migrate images.type to categories table
		if ($this->tableExists('categories') && $this->tableExists('images')) {
			$this->migrateImageCategories($result);
		}
	}

	/**
	 * Migrate legacy images.type values into categories table and backfill category_id.
	 */
	private function migrateImageCategories(array &$result): void
	{
		try {
			$stmt = $this->db->query(
				"SELECT DISTINCT i.user_id, i.type FROM images i "
				. "WHERE i.type IS NOT NULL AND i.type != '' AND i.category_id IS NULL"
			);
			if ($stmt === false) {
				return;
			}
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			if (empty($rows)) {
				return;
			}

			$insert = $this->db->prepare(
				'INSERT IGNORE INTO categories (user_id, name, slug) VALUES (?, ?, ?)'
			);
			foreach ($rows as $row) {
				$slug = $row['type'] ?? '';
				$name = $this->mapCategoryName($slug);
				$insert->execute([$row['user_id'], $name, $slug]);
			}

			$this->db->exec(
				"UPDATE images i JOIN categories c ON i.user_id = c.user_id AND i.type = c.slug "
				. "SET i.category_id = c.id WHERE i.category_id IS NULL"
			);
			$this->db->exec(
				"UPDATE categories c SET image_count = "
				. "(SELECT COUNT(*) FROM images i WHERE i.category_id = c.id AND i.deleted_at IS NULL)"
			);

			$result['data_migrated'][] = 'images.type -> categories';
			Logger::info('数据迁移完成: images.type -> categories');
		} catch (PDOException $e) {
			$result['errors'][] = '分类数据迁移失败: ' . $e->getMessage();
			Logger::error('分类数据迁移失败: ' . $e->getMessage());
		}
	}

	/**
	 * Map legacy type slug to display name.
	 */
	private function mapCategoryName(string $slug): string
	{
		$map = [
			'pc' => 'PC壁纸',
			'mobile' => '手机壁纸',
		];
		return $map[$slug] ?? $slug;
	}

	// ─── Database Introspection ─────────────────────────────

	private function tableExists(string $table): bool
	{
		try {
			$stmt = $this->db->prepare(
				'SELECT COUNT(*) FROM information_schema.TABLES '
				. 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
			);
			$stmt->execute([$table]);
			return (int)$stmt->fetchColumn() > 0;
		} catch (PDOException $e) {
			Logger::error("检查表是否存在失败 ($table): " . $e->getMessage());
			return false;
		}
	}

	private function getExistingColumns(string $table): array
	{
		try {
			$stmt = $this->db->prepare("DESCRIBE `$table`");
			$stmt->execute();
			return $stmt->fetchAll(PDO::FETCH_COLUMN);
		} catch (PDOException $e) {
			Logger::error("获取表字段失败 ($table): " . $e->getMessage());
			return [];
		}
	}

	private function indexExists(string $table, string $indexName): bool
	{
		try {
			$stmt = $this->db->prepare(
				'SELECT COUNT(*) FROM information_schema.STATISTICS '
				. 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
			);
			$stmt->execute([$table, $indexName]);
			return (int)$stmt->fetchColumn() > 0;
		} catch (PDOException $e) {
			Logger::error("检查索引是否存在失败 ($table.$indexName): " . $e->getMessage());
			return false;
		}
	}

	// ─── Schema Definition (Single Source of Truth) ─────────

	private function defineSchema(): void
	{
		$this->schema = [
			'users' => [
				'create' => "CREATE TABLE IF NOT EXISTS users (
					id INT AUTO_INCREMENT PRIMARY KEY,
					username VARCHAR(64) NOT NULL UNIQUE,
					password VARCHAR(255) NOT NULL,
					role ENUM('admin','user') DEFAULT 'user',
					is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)',
					status ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' COMMENT '用户状态',
					first_login_reset_required TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码',
					temp_password VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示',
					adaptive_enabled TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)',
					secure_mode TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)',
					storage_quota BIGINT UNSIGNED DEFAULT 1073741824 COMMENT '存储配额(字节)，默认1GB',
					storage_used BIGINT UNSIGNED DEFAULT 0 COMMENT '已用存储(字节)',
					keep_original TINYINT(1) DEFAULT 0 COMMENT '是否保留原图(1=是,0=否)',
					api_token VARCHAR(64) DEFAULT NULL COMMENT 'API访问令牌',
					deleted_at TIMESTAMP NULL DEFAULT NULL COMMENT '软删除时间',
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'is_account' => "TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)'",
					'status' => "ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' COMMENT '用户状态'",
					'first_login_reset_required' => "TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码'",
					'temp_password' => "VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示'",
					'adaptive_enabled' => "TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)'",
					'secure_mode' => "TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)'",
					'show_in_home' => "TINYINT(1) DEFAULT 1 COMMENT '是否在主页展示(1=展示,0=隐藏)'",
					'storage_quota' => "BIGINT UNSIGNED DEFAULT 1073741824 COMMENT '存储配额(字节)，默认1GB'",
					'storage_used' => "BIGINT UNSIGNED DEFAULT 0 COMMENT '已用存储(字节)'",
					'keep_original' => "TINYINT(1) DEFAULT 0 COMMENT '是否保留原图(1=是,0=否)'",
					'api_token' => "VARCHAR(64) DEFAULT NULL COMMENT 'API访问令牌'",
					'deleted_at' => "TIMESTAMP NULL DEFAULT NULL COMMENT '软删除时间'",
				],
				'indexes' => [
					'idx_users_api_token' => 'CREATE UNIQUE INDEX idx_users_api_token ON users(api_token)',
				],
			],

			'images' => [
				'create' => "CREATE TABLE IF NOT EXISTS images (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					type ENUM('pc','mobile') NOT NULL,
					hash CHAR(64) NOT NULL UNIQUE,
					original_name VARCHAR(255) NOT NULL,
					mime_type VARCHAR(64) NOT NULL,
					size INT NOT NULL,
					title VARCHAR(255) DEFAULT NULL COMMENT '图片标题',
					description TEXT DEFAULT NULL COMMENT '图片描述',
					is_public TINYINT(1) DEFAULT 0 COMMENT '是否公开(1=是,0=否)',
					has_original TINYINT(1) DEFAULT 0 COMMENT '是否存在原图(1=是,0=否)',
					original_path VARCHAR(255) DEFAULT NULL COMMENT '原图存储路径',
					version INT DEFAULT 1 COMMENT '版本号',
					category_id INT DEFAULT NULL COMMENT '分类ID',
					width INT UNSIGNED DEFAULT NULL COMMENT '图片宽度',
					height INT UNSIGNED DEFAULT NULL COMMENT '图片高度',
					deleted_at DATETIME DEFAULT NULL COMMENT '软删除时间',
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					INDEX idx_user_type (user_id, type),
					INDEX idx_deleted (deleted_at),
					INDEX idx_images_user_type_active (user_id, type, deleted_at, id),
					INDEX idx_images_deleted_at (deleted_at),
					INDEX idx_public (is_public),
					CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'title' => "VARCHAR(255) DEFAULT NULL COMMENT '图片标题'",
					'description' => "TEXT DEFAULT NULL COMMENT '图片描述'",
					'is_public' => "TINYINT(1) DEFAULT 0 COMMENT '是否公开(1=是,0=否)'",
					'has_original' => "TINYINT(1) DEFAULT 0 COMMENT '是否存在原图(1=是,0=否)'",
					'original_path' => "VARCHAR(255) DEFAULT NULL COMMENT '原图存储路径'",
					'version' => "INT DEFAULT 1 COMMENT '版本号'",
					'category_id' => "INT DEFAULT NULL COMMENT '分类ID'",
					'width' => "INT UNSIGNED DEFAULT NULL COMMENT '图片宽度'",
					'height' => "INT UNSIGNED DEFAULT NULL COMMENT '图片高度'",
					'deleted_at' => "DATETIME DEFAULT NULL COMMENT '软删除时间'",
				],
				'indexes' => [
					'idx_images_user_type_active' => 'CREATE INDEX idx_images_user_type_active ON images (user_id, type, deleted_at, id)',
					'idx_images_deleted_at' => 'CREATE INDEX idx_images_deleted_at ON images (deleted_at)',
				],
			],

			'api_keys' => [
				'create' => "CREATE TABLE IF NOT EXISTS api_keys (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					name VARCHAR(64) NOT NULL COMMENT '密钥名称',
					api_key CHAR(64) NOT NULL UNIQUE COMMENT 'API密钥',
					permissions TEXT DEFAULT NULL COMMENT '权限列表(JSON)',
					last_used_at DATETIME DEFAULT NULL,
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					revoked_at DATETIME DEFAULT NULL,
					key_hash CHAR(64) DEFAULT NULL COMMENT 'API Key Hash',
					scopes TEXT DEFAULT NULL COMMENT '权限范围(JSON)',
					expires_at DATETIME DEFAULT NULL COMMENT '过期时间',
					daily_limit INT DEFAULT 1000 COMMENT '每日调用上限',
					daily_usage INT DEFAULT 0 COMMENT '今日已用',
					usage_date DATE DEFAULT NULL COMMENT '统计日期',
					qps_limit INT DEFAULT 5 COMMENT 'QPS限制',
					INDEX idx_user_key (user_id),
					INDEX idx_api_key (api_key),
					CONSTRAINT fk_api_keys_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'permissions' => "TEXT DEFAULT NULL COMMENT '权限列表(JSON)'",
					'revoked_at' => "DATETIME DEFAULT NULL",
					'key_hash' => "CHAR(64) DEFAULT NULL COMMENT 'API Key Hash'",
					'scopes' => "TEXT DEFAULT NULL COMMENT '权限范围(JSON)'",
					'expires_at' => "DATETIME DEFAULT NULL COMMENT '过期时间'",
					'daily_limit' => "INT DEFAULT 1000 COMMENT '每日调用上限'",
					'daily_usage' => "INT DEFAULT 0 COMMENT '今日已用'",
					'usage_date' => "DATE DEFAULT NULL COMMENT '统计日期'",
					'qps_limit' => "INT DEFAULT 5 COMMENT 'QPS限制'",
				],
			],

			'api_access_logs' => [
				'create' => "CREATE TABLE IF NOT EXISTS api_access_logs (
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
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'browser' => "VARCHAR(64) NOT NULL DEFAULT '' COMMENT '浏览器/客户端名称'",
					'device_type' => "VARCHAR(16) NOT NULL DEFAULT '' COMMENT '设备类型(mobile/tablet/desktop/bot)'",
					'referer_domain' => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT '来源域名'",
					'image_hash' => "CHAR(64) DEFAULT NULL COMMENT '命中的图片哈希'",
				],
			],

			'tags' => [
				'create' => "CREATE TABLE IF NOT EXISTS tags (
					id INT AUTO_INCREMENT PRIMARY KEY,
					name VARCHAR(64) NOT NULL UNIQUE,
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'image_tags' => [
				'create' => "CREATE TABLE IF NOT EXISTS image_tags (
					image_id INT NOT NULL,
					tag_id INT NOT NULL,
					PRIMARY KEY (image_id, tag_id),
					CONSTRAINT fk_image_tags_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE,
					CONSTRAINT fk_image_tags_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'rate_limits' => [
				'create' => "CREATE TABLE IF NOT EXISTS rate_limits (
					ip VARCHAR(45) PRIMARY KEY,
					count INT NOT NULL,
					start_time INT NOT NULL
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'categories' => [
				'create' => "CREATE TABLE IF NOT EXISTS categories (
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
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'user_quotas' => [
				'create' => "CREATE TABLE IF NOT EXISTS user_quotas (
					user_id INT PRIMARY KEY,
					max_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824,
					used_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
					updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
					CONSTRAINT fk_user_quotas_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'galleries' => [
				'create' => "CREATE TABLE IF NOT EXISTS galleries (
					id INT AUTO_INCREMENT PRIMARY KEY,
					name VARCHAR(64) NOT NULL,
					is_public TINYINT(1) DEFAULT 1,
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'albums' => [
				'create' => "CREATE TABLE IF NOT EXISTS albums (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					name VARCHAR(64) NOT NULL,
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					CONSTRAINT fk_albums_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'album_images' => [
				'create' => "CREATE TABLE IF NOT EXISTS album_images (
					album_id INT NOT NULL,
					image_id INT NOT NULL,
					sort_order INT DEFAULT 0,
					PRIMARY KEY (album_id, image_id),
					CONSTRAINT fk_album_images_album FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE,
					CONSTRAINT fk_album_images_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'plans' => [
				'create' => "CREATE TABLE IF NOT EXISTS plans (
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
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'seeds' => [
					"INSERT IGNORE INTO plans (name, slug, storage_limit, bandwidth_limit, upload_limit, api_limit, duration_days, is_default, sort_order) VALUES
						('免费版', 'free', 104857600, 1073741824, 20, 200, 0, 1, 0),
						('基础版', 'basic', 1073741824, 10737418240, 100, 1000, 30, 0, 1),
						('专业版', 'pro', 10737418240, 107374182400, 500, 5000, 30, 0, 2)",
				],
			],

			'redeem_codes' => [
				'create' => "CREATE TABLE IF NOT EXISTS redeem_codes (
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
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'subscriptions' => [
				'create' => "CREATE TABLE IF NOT EXISTS subscriptions (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					plan_id INT NOT NULL,
					status VARCHAR(20) NOT NULL DEFAULT 'active' COMMENT 'active/expired',
					started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					expires_at TIMESTAMP NULL COMMENT 'NULL表示永不过期(免费版)',
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					KEY idx_user (user_id),
					KEY idx_status (status)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],

			'usage_daily' => [
				'create' => "CREATE TABLE IF NOT EXISTS usage_daily (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					date DATE NOT NULL,
					upload_count INT NOT NULL DEFAULT 0,
					upload_bytes BIGINT NOT NULL DEFAULT 0,
					bandwidth_bytes BIGINT NOT NULL DEFAULT 0,
					api_calls INT NOT NULL DEFAULT 0,
					UNIQUE KEY uk_user_date (user_id, date),
					KEY idx_date (date)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			],
		];
	}
}
