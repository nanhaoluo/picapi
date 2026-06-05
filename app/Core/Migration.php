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
				Logger::info("琛ㄥ垱寤烘垚鍔? $table");
			} catch (PDOException $e) {
				$result['errors'][] = "鍒涘缓琛?$table 澶辫触: " . $e->getMessage();
				Logger::error("鍒涘缓琛?$table 澶辫触: " . $e->getMessage());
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
				Logger::info("瀛楁娣诲姞鎴愬姛: $table.$col");
			} catch (PDOException $e) {
				$result['errors'][] = "娣诲姞瀛楁 $table.$col 澶辫触: " . $e->getMessage();
				Logger::error("娣诲姞瀛楁 $table.$col 澶辫触: " . $e->getMessage());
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
				Logger::info("绱㈠紩鍒涘缓鎴愬姛: $table.$indexName");
			} catch (PDOException $e) {
				$result['errors'][] = "鍒涘缓绱㈠紩 $table.$indexName 澶辫触: " . $e->getMessage();
				Logger::error("鍒涘缓绱㈠紩 $table.$indexName 澶辫触: " . $e->getMessage());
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
				$result['errors'][] = "绉嶅瓙鏁版嵁 $table 澶辫触: " . $e->getMessage();
				Logger::error("绉嶅瓙鏁版嵁 $table 澶辫触: " . $e->getMessage());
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
			Logger::info('鏁版嵁杩佺Щ瀹屾垚: images.type -> categories');
		} catch (PDOException $e) {
			$result['errors'][] = '鍒嗙被鏁版嵁杩佺Щ澶辫触: ' . $e->getMessage();
			Logger::error('鍒嗙被鏁版嵁杩佺Щ澶辫触: ' . $e->getMessage());
		}
	}

	/**
	 * Map legacy type slug to display name.
	 */
	private function mapCategoryName(string $slug): string
	{
		$map = [
			'pc' => 'PC澹佺焊',
			'mobile' => '鎵嬫満澹佺焊',
		];
		return $map[$slug] ?? $slug;
	}

	// 鈹€鈹€鈹€ Database Introspection 鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€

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
			Logger::error("妫€鏌ヨ〃鏄惁瀛樺湪澶辫触 ($table): " . $e->getMessage());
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
			Logger::error("鑾峰彇琛ㄥ瓧娈靛け璐?($table): " . $e->getMessage());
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
			Logger::error("妫€鏌ョ储寮曟槸鍚﹀瓨鍦ㄥけ璐?($table.$indexName): " . $e->getMessage());
			return false;
		}
	}

	// 鈹€鈹€鈹€ Schema Definition (Single Source of Truth) 鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€鈹€

	private function defineSchema(): void
	{
		$this->schema = [
			'users' => [
				'create' => "CREATE TABLE IF NOT EXISTS users (
					id INT AUTO_INCREMENT PRIMARY KEY,
					username VARCHAR(64) NOT NULL UNIQUE,
					password VARCHAR(255) NOT NULL,
					role ENUM('admin','user') DEFAULT 'user',
					is_account TINYINT(1) DEFAULT 1 COMMENT 'Account flag: 1=login account, 0=category only',
					status ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' COMMENT 'User status',
					first_login_reset_required TINYINT(1) DEFAULT 0 COMMENT 'Require password reset on first login',
					temp_password VARCHAR(255) DEFAULT NULL COMMENT 'Temporary password display value',
					adaptive_enabled TINYINT(1) DEFAULT 1 COMMENT 'Adaptive mode enabled',
					secure_mode TINYINT(1) DEFAULT 1 COMMENT 'Secure redirect mode enabled',
					storage_quota BIGINT UNSIGNED DEFAULT 1073741824 COMMENT 'Storage quota in bytes',
					storage_used BIGINT UNSIGNED DEFAULT 0 COMMENT 'Storage used in bytes',
					keep_original TINYINT(1) DEFAULT 0 COMMENT 'Keep original file flag',
					api_token VARCHAR(64) DEFAULT NULL COMMENT 'API access token',
					deleted_at TIMESTAMP NULL DEFAULT NULL COMMENT 'Soft delete time',
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'is_account' => "TINYINT(1) DEFAULT 1 COMMENT 'Account flag: 1=login account, 0=category only'",
					'status' => "ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' COMMENT 'User status'",
					'first_login_reset_required' => "TINYINT(1) DEFAULT 0 COMMENT 'Require password reset on first login'",
					'temp_password' => "VARCHAR(255) DEFAULT NULL COMMENT 'Temporary password display value'",
					'adaptive_enabled' => "TINYINT(1) DEFAULT 1 COMMENT 'Adaptive mode enabled'",
					'secure_mode' => "TINYINT(1) DEFAULT 1 COMMENT 'Secure redirect mode enabled'",
					'show_in_home' => "TINYINT(1) DEFAULT 1 COMMENT 'Show in home page flag'",
					'storage_quota' => "BIGINT UNSIGNED DEFAULT 1073741824 COMMENT 'Storage quota in bytes'",
					'storage_used' => "BIGINT UNSIGNED DEFAULT 0 COMMENT 'Storage used in bytes'",
					'keep_original' => "TINYINT(1) DEFAULT 0 COMMENT 'Keep original file flag'",
					'api_token' => "VARCHAR(64) DEFAULT NULL COMMENT 'API access token'",
					'deleted_at' => "TIMESTAMP NULL DEFAULT NULL COMMENT 'Soft delete time'",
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
					title VARCHAR(255) DEFAULT NULL COMMENT 'Image title',
					description TEXT DEFAULT NULL COMMENT 'Image description',
					is_public TINYINT(1) DEFAULT 0 COMMENT 'Public image flag',
					has_original TINYINT(1) DEFAULT 0 COMMENT 'Original file exists flag',
					original_path VARCHAR(255) DEFAULT NULL COMMENT 'Original file storage path',
					version INT DEFAULT 1 COMMENT 'Image version number',
					category_id INT DEFAULT NULL COMMENT 'Category ID',
					width INT UNSIGNED DEFAULT NULL COMMENT 'Image width',
					height INT UNSIGNED DEFAULT NULL COMMENT 'Image height',
					deleted_at DATETIME DEFAULT NULL COMMENT 'Soft delete time',
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					INDEX idx_user_type (user_id, type),
					INDEX idx_deleted (deleted_at),
					INDEX idx_images_user_type_active (user_id, type, deleted_at, id),
					INDEX idx_images_category_active (category_id, deleted_at, id),
					INDEX idx_images_deleted_at (deleted_at),
					INDEX idx_public (is_public),
					CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'title' => "VARCHAR(255) DEFAULT NULL COMMENT 'Image title'",
					'description' => "TEXT DEFAULT NULL COMMENT 'Image description'",
					'is_public' => "TINYINT(1) DEFAULT 0 COMMENT 'Public image flag'",
					'has_original' => "TINYINT(1) DEFAULT 0 COMMENT 'Original file exists flag'",
					'original_path' => "VARCHAR(255) DEFAULT NULL COMMENT 'Original file storage path'",
					'version' => "INT DEFAULT 1 COMMENT 'Image version number'",
					'category_id' => "INT DEFAULT NULL COMMENT 'Category ID'",
					'width' => "INT UNSIGNED DEFAULT NULL COMMENT 'Image width'",
					'height' => "INT UNSIGNED DEFAULT NULL COMMENT 'Image height'",
					'deleted_at' => "DATETIME DEFAULT NULL COMMENT 'Soft delete time'",
				],
				'indexes' => [
					'idx_images_user_type_active' => 'CREATE INDEX idx_images_user_type_active ON images (user_id, type, deleted_at, id)',
					'idx_images_deleted_at' => 'CREATE INDEX idx_images_deleted_at ON images (deleted_at)',
					'idx_images_category_active' => 'CREATE INDEX idx_images_category_active ON images (category_id, deleted_at, id)',
				],
			],

			'api_keys' => [
				'create' => "CREATE TABLE IF NOT EXISTS api_keys (
					id INT AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL,
					name VARCHAR(64) NOT NULL COMMENT 'API key name',
					api_key CHAR(64) NOT NULL UNIQUE COMMENT 'API key value',
					permissions TEXT DEFAULT NULL COMMENT 'Permission list JSON',
					last_used_at DATETIME DEFAULT NULL,
					created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
					revoked_at DATETIME DEFAULT NULL,
					key_hash CHAR(64) DEFAULT NULL COMMENT 'API Key Hash',
					scopes TEXT DEFAULT NULL COMMENT 'Permission scope JSON',
					expires_at DATETIME DEFAULT NULL COMMENT 'Expiration time',
					daily_limit INT DEFAULT 1000 COMMENT 'Daily call limit',
					daily_usage INT DEFAULT 0 COMMENT 'Daily usage count',
					usage_date DATE DEFAULT NULL COMMENT 'Usage statistics date',
					qps_limit INT DEFAULT 5 COMMENT 'QPS limit',
					INDEX idx_user_key (user_id),
					INDEX idx_api_key (api_key),
					CONSTRAINT fk_api_keys_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'permissions' => "TEXT DEFAULT NULL COMMENT 'Permission list JSON'",
					'revoked_at' => "DATETIME DEFAULT NULL",
					'key_hash' => "CHAR(64) DEFAULT NULL COMMENT 'API Key Hash'",
					'scopes' => "TEXT DEFAULT NULL COMMENT 'Permission scope JSON'",
					'expires_at' => "DATETIME DEFAULT NULL COMMENT 'Expiration time'",
					'daily_limit' => "INT DEFAULT 1000 COMMENT 'Daily call limit'",
					'daily_usage' => "INT DEFAULT 0 COMMENT 'Daily usage count'",
					'usage_date' => "DATE DEFAULT NULL COMMENT 'Usage statistics date'",
					'qps_limit' => "INT DEFAULT 5 COMMENT 'QPS limit'",
				],
			],

			'api_access_logs' => [
				'create' => "CREATE TABLE IF NOT EXISTS api_access_logs (
					id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
					user_id INT NOT NULL COMMENT 'Category user ID',
					endpoint VARCHAR(32) NOT NULL COMMENT 'Endpoint name',
					ip VARCHAR(45) NOT NULL,
					ua VARCHAR(512) NOT NULL DEFAULT '',
					referer VARCHAR(1024) NOT NULL DEFAULT '',
					browser VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Browser or client name',
					device_type VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'Device type',
					referer_domain VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Referer domain',
					image_type VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'pc/mobile',
					image_hash CHAR(64) DEFAULT NULL COMMENT 'Matched image hash',
					created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
					INDEX idx_access_user_date (user_id, created_at),
					INDEX idx_access_date (created_at),
					INDEX idx_access_ip (ip, created_at),
					INDEX idx_access_browser (browser, created_at),
					INDEX idx_access_referer_domain (referer_domain, created_at)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				'columns' => [
					'browser' => "VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Browser or client name'",
					'device_type' => "VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'Device type'",
					'referer_domain' => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Referer domain'",
					'image_hash' => "CHAR(64) DEFAULT NULL COMMENT 'Matched image hash'",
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

		];

	}
}
