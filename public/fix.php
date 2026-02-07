<?php
/**
 * 图片数据库修复工具
 * 检查并修复数据库记录与实际文件的一致性
 */

error_reporting(E_ALL);
ini_set('display_errors', 1);

// 加载配置
$configFile = __DIR__ . '/../storage/config.php';
if (!file_exists($configFile)) {
	die('配置文件不存在');
}
$config = require $configFile;

// 连接数据库
try {
	$dsn = "mysql:host={$config['db']['host']};port={$config['db']['port']};dbname={$config['db']['name']};charset=utf8mb4";
	$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
	]);
} catch (PDOException $e) {
	die('数据库连接失败: ' . $e->getMessage());
}

// 获取操作类型
$action = $_GET['action'] ?? 'check';

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>图片数据库修复工具</title>
	<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f5f5f5; padding: 20px; }
		.container { max-width: 1200px; margin: 0 auto; background: white; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); padding: 30px; }
		h1 { color: #333; margin-bottom: 10px; }
		.subtitle { color: #666; margin-bottom: 30px; }
		.actions { display: flex; gap: 10px; margin-bottom: 30px; flex-wrap: wrap; }
		.btn { padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; display: inline-block; font-size: 14px; }
		.btn-primary { background: #007bff; color: white; }
		.btn-success { background: #28a745; color: white; }
		.btn-danger { background: #dc3545; color: white; }
		.btn-secondary { background: #6c757d; color: white; }
		.btn:hover { opacity: 0.9; }
		.stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 30px; }
		.stat-card { background: #f8f9fa; padding: 20px; border-radius: 6px; border-left: 4px solid #007bff; }
		.stat-card.warning { border-left-color: #ffc107; }
		.stat-card.danger { border-left-color: #dc3545; }
		.stat-card.success { border-left-color: #28a745; }
		.stat-label { color: #666; font-size: 14px; margin-bottom: 5px; }
		.stat-value { color: #333; font-size: 28px; font-weight: bold; }
		.results { margin-top: 20px; }
		.result-item { background: #f8f9fa; padding: 15px; margin-bottom: 10px; border-radius: 4px; border-left: 4px solid #6c757d; }
		.result-item.error { border-left-color: #dc3545; }
		.result-item.success { border-left-color: #28a745; }
		.result-item.warning { border-left-color: #ffc107; }
		.loading { text-align: center; padding: 40px; color: #666; }
		.progress { background: #e9ecef; border-radius: 4px; height: 30px; margin: 20px 0; overflow: hidden; }
		.progress-bar { background: #007bff; height: 100%; line-height: 30px; color: white; text-align: center; transition: width 0.3s; }
		table { width: 100%; border-collapse: collapse; margin-top: 20px; }
		th, td { padding: 12px; text-align: left; border-bottom: 1px solid #dee2e6; }
		th { background: #f8f9fa; font-weight: 600; color: #495057; }
		tr:hover { background: #f8f9fa; }
		.badge { display: inline-block; padding: 4px 8px; border-radius: 3px; font-size: 12px; font-weight: 500; }
		.badge-success { background: #d4edda; color: #155724; }
		.badge-danger { background: #f8d7da; color: #721c24; }
		.badge-warning { background: #fff3cd; color: #856404; }
	</style>
</head>
<body>
	<div class="container">
		<h1>🔧 图片数据库修复工具</h1>
		<p class="subtitle">检查并修复数据库记录与实际文件的一致性</p>

		<div class="actions">
			<a href="?action=check" class="btn btn-primary">🔍 检查问题</a>
			<a href="?action=fix_missing" class="btn btn-danger">🗑️ 删除缺失文件的记录</a>
			<a href="?action=fix_orphan" class="btn btn-warning">📁 删除孤立文件</a>
			<a href="?action=stats" class="btn btn-success">📊 查看统计</a>
			<a href="?action=fix_schema" class="btn btn-success" onclick="return confirm('此操作将修改数据库表结构，可能会删除不受支持的字段。确定要继续吗？')">🧱 修复表结构</a>
			<a href="?action=import_dump" class="btn btn-danger" onclick="return confirm('警告：此操作将覆盖当前数据库的所有数据！确定要继续吗？')">📥 导入数据库备份</a>
			<a href="/imgadmin" class="btn btn-secondary">← 返回管理后台</a>
		</div>

		<?php
		switch ($action) {
			case 'check':
				checkProblems($pdo);
				break;
			case 'fix_missing':
				fixMissingFiles($pdo);
				break;
			case 'fix_orphan':
				fixOrphanFiles($pdo);
				break;
			case 'stats':
				showStats($pdo);
				break;
			case 'fix_schema':
				fixSchema($pdo);
				break;
			case 'import_dump':
				importDatabaseDump($pdo);
				break;
			default:
				echo '<p>请选择一个操作</p>';
		}
		?>
	</div>
</body>
</html>

<?php

function fixSchema($pdo) {
	echo '<h2>🧱 修复数据库表结构</h2>';
	
	$schema = [
		'users' => [
			'create' => "CREATE TABLE IF NOT EXISTS users (
				id INT AUTO_INCREMENT PRIMARY KEY,
				username VARCHAR(64) NOT NULL UNIQUE,
				password VARCHAR(255) NOT NULL,
				role ENUM('admin','user') DEFAULT 'user',
				is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)',
				created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'columns' => [
				'id' => [
					'definition' => 'INT NOT NULL AUTO_INCREMENT',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => 'auto_increment',
					'comment' => ''
				],
				'username' => [
					'definition' => 'VARCHAR(64) NOT NULL',
					'type' => 'varchar(64)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'password' => [
					'definition' => 'VARCHAR(255) NOT NULL',
					'type' => 'varchar(255)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'role' => [
					'definition' => "ENUM('admin','user') DEFAULT 'user'",
					'type' => "enum('admin','user')",
					'nullable' => 'YES',
					'default' => 'user',
					'extra' => '',
					'comment' => ''
				],
				'is_account' => [
					'definition' => "TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)'",
					'type' => 'tinyint(1)',
					'nullable' => 'YES',
					'default' => '1',
					'extra' => '',
					'comment' => '是否为账号(1=账号,0=仅分类)'
				],
				'created_at' => [
					'definition' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
					'type' => 'timestamp',
					'nullable' => 'YES',
					'default' => 'CURRENT_TIMESTAMP',
					'extra' => '',
					'comment' => ''
				]
			],
			'primary' => ['id'],
			'unique' => [
				['username']
			],
			'indexes' => [],
			'foreign_keys' => []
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
				created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
				deleted_at DATETIME DEFAULT NULL,
				INDEX idx_user_type (user_id, type),
				INDEX idx_deleted (deleted_at),
				CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'columns' => [
				'id' => [
					'definition' => 'INT NOT NULL AUTO_INCREMENT',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => 'auto_increment',
					'comment' => ''
				],
				'user_id' => [
					'definition' => 'INT NOT NULL',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'type' => [
					'definition' => "ENUM('pc','mobile') NOT NULL",
					'type' => "enum('pc','mobile')",
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'hash' => [
					'definition' => 'CHAR(64) NOT NULL',
					'type' => 'char(64)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'original_name' => [
					'definition' => 'VARCHAR(255) NOT NULL',
					'type' => 'varchar(255)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'mime_type' => [
					'definition' => 'VARCHAR(64) NOT NULL',
					'type' => 'varchar(64)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'size' => [
					'definition' => 'INT NOT NULL',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'created_at' => [
					'definition' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
					'type' => 'timestamp',
					'nullable' => 'YES',
					'default' => 'CURRENT_TIMESTAMP',
					'extra' => '',
					'comment' => ''
				],
				'deleted_at' => [
					'definition' => 'DATETIME DEFAULT NULL',
					'type' => 'datetime',
					'nullable' => 'YES',
					'default' => null,
					'extra' => '',
					'comment' => ''
				]
			],
			'primary' => ['id'],
			'unique' => [
				['hash']
			],
			'indexes' => [
				['user_id', 'type'],
				['deleted_at']
			],
			'foreign_keys' => [
				[
					'name' => 'fk_images_user',
					'column' => 'user_id',
					'ref_table' => 'users',
					'ref_column' => 'id'
				]
			]
		],
		'rate_limits' => [
			'create' => "CREATE TABLE IF NOT EXISTS rate_limits (
				ip VARCHAR(45) PRIMARY KEY,
				count INT NOT NULL,
				start_time INT NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'columns' => [
				'ip' => [
					'definition' => 'VARCHAR(45) NOT NULL',
					'type' => 'varchar(45)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'count' => [
					'definition' => 'INT NOT NULL',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				],
				'start_time' => [
					'definition' => 'INT NOT NULL',
					'type' => 'int(11)',
					'nullable' => 'NO',
					'default' => null,
					'extra' => '',
					'comment' => ''
				]
			],
			'primary' => ['ip'],
			'unique' => [],
			'indexes' => [],
			'foreign_keys' => []
		]
	];
	
	$results = [];
	$errors = [];
	
	try {
		$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
		foreach ($schema as $table => $def) {
			if (!in_array($table, $tables, true)) {
				try {
					$pdo->exec($def['create']);
					$results[] = "✅ 已创建表: {$table}";
				} catch (Exception $e) {
					$errors[] = "❌ 创建表失败 {$table}: " . $e->getMessage();
				}
			}
		}
		
		foreach ($schema as $table => $def) {
			$columns = fetchColumns($pdo, $table);
			if (!$columns) {
				continue;
			}
			
			$indexes = fetchIndexes($pdo, $table);
			$foreignKeys = fetchForeignKeys($pdo, $table);
			
			$extraColumns = array_diff(array_keys($columns), array_keys($def['columns']));
			foreach ($extraColumns as $col) {
				foreach ($indexes as $indexName => $indexInfo) {
					if ($indexName === 'PRIMARY') {
						continue;
					}
					if (in_array($col, $indexInfo['columns'], true)) {
						try {
							$pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
							$results[] = "✅ 已移除索引 {$table}.{$indexName}";
						} catch (Exception $e) {
							$errors[] = "❌ 移除索引失败 {$table}.{$indexName}: " . $e->getMessage();
						}
					}
				}
				foreach ($foreignKeys as $fkName => $fk) {
					if ($fk['column'] === $col) {
						try {
							$pdo->exec("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$fkName}`");
							$results[] = "✅ 已移除外键 {$table}.{$fkName}";
						} catch (Exception $e) {
							$errors[] = "❌ 移除外键失败 {$table}.{$fkName}: " . $e->getMessage();
						}
					}
				}
				try {
					$pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$col}`");
					$results[] = "✅ 已删除字段 {$table}.{$col}";
				} catch (Exception $e) {
					$errors[] = "❌ 删除字段失败 {$table}.{$col}: " . $e->getMessage();
				}
			}
			
			$columns = fetchColumns($pdo, $table);
			foreach ($def['columns'] as $col => $cdef) {
				if (!isset($columns[$col])) {
					try {
						$pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$cdef['definition']}");
						$results[] = "✅ 已添加字段 {$table}.{$col}";
					} catch (Exception $e) {
						$errors[] = "❌ 添加字段失败 {$table}.{$col}: " . $e->getMessage();
					}
					continue;
				}
				
				if (shouldAlterColumn($columns[$col], $cdef)) {
					try {
						$pdo->exec("ALTER TABLE `{$table}` MODIFY COLUMN `{$col}` {$cdef['definition']}");
						$results[] = "✅ 已修正字段 {$table}.{$col}";
					} catch (Exception $e) {
						$errors[] = "❌ 修正字段失败 {$table}.{$col}: " . $e->getMessage();
					}
				}
			}
			
			$indexes = fetchIndexes($pdo, $table);
			$currentPrimary = isset($indexes['PRIMARY']) ? $indexes['PRIMARY']['columns'] : [];
			if ($def['primary'] && $currentPrimary !== $def['primary']) {
				try {
					if (!empty($currentPrimary)) {
						$pdo->exec("ALTER TABLE `{$table}` DROP PRIMARY KEY");
					}
					$pkCols = implode('`,`', $def['primary']);
					$pdo->exec("ALTER TABLE `{$table}` ADD PRIMARY KEY (`{$pkCols}`)");
					$results[] = "✅ 已修复主键 {$table}";
				} catch (Exception $e) {
					$errors[] = "❌ 修复主键失败 {$table}: " . $e->getMessage();
				}
			}
			
			foreach ($def['unique'] as $uniqueCols) {
				if (!hasIndexByColumns($indexes, $uniqueCols, true)) {
					try {
						$name = 'uniq_' . implode('_', $uniqueCols);
						$cols = implode('`,`', $uniqueCols);
						$pdo->exec("ALTER TABLE `{$table}` ADD UNIQUE INDEX `{$name}` (`{$cols}`)");
						$results[] = "✅ 已添加唯一索引 {$table}(" . implode(',', $uniqueCols) . ")";
					} catch (Exception $e) {
						$errors[] = "❌ 添加唯一索引失败 {$table}(" . implode(',', $uniqueCols) . "): " . $e->getMessage();
					}
				}
			}
			
			foreach ($def['indexes'] as $indexCols) {
				if (!hasIndexByColumns($indexes, $indexCols, false)) {
					try {
						$name = 'idx_' . implode('_', $indexCols);
						$cols = implode('`,`', $indexCols);
						$pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$name}` (`{$cols}`)");
						$results[] = "✅ 已添加索引 {$table}(" . implode(',', $indexCols) . ")";
					} catch (Exception $e) {
						$errors[] = "❌ 添加索引失败 {$table}(" . implode(',', $indexCols) . "): " . $e->getMessage();
					}
				}
			}
			
			foreach ($def['foreign_keys'] as $fk) {
				if (!hasForeignKey($foreignKeys, $fk['column'], $fk['ref_table'], $fk['ref_column'])) {
					try {
						$pdo->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `{$fk['name']}` FOREIGN KEY (`{$fk['column']}`) REFERENCES `{$fk['ref_table']}`(`{$fk['ref_column']}`) ON DELETE CASCADE");
						$results[] = "✅ 已添加外键 {$table}.{$fk['name']}";
					} catch (Exception $e) {
						$errors[] = "❌ 添加外键失败 {$table}.{$fk['name']}: " . $e->getMessage();
					}
				}
			}
		}
	} catch (Exception $e) {
		$errors[] = "❌ 修复过程中发生异常: " . $e->getMessage();
	}
	
	if (empty($results) && empty($errors)) {
		echo '<div class="result-item success">✅ 表结构已符合当前程序要求</div>';
		return;
	}
	
	foreach ($results as $line) {
		echo '<div class="result-item success">' . htmlspecialchars($line) . '</div>';
	}
	foreach ($errors as $line) {
		echo '<div class="result-item error">' . htmlspecialchars($line) . '</div>';
	}
}

function fetchColumns($pdo, $table) {
	$stmt = $pdo->prepare("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
	$stmt->execute([$table]);
	$rows = $stmt->fetchAll();
	$map = [];
	foreach ($rows as $row) {
		$map[$row['COLUMN_NAME']] = $row;
	}
	return $map;
}

function fetchIndexes($pdo, $table) {
	$stmt = $pdo->query("SHOW INDEX FROM `{$table}`");
	$indexes = [];
	foreach ($stmt->fetchAll() as $row) {
		$name = $row['Key_name'];
		if (!isset($indexes[$name])) {
			$indexes[$name] = [
				'non_unique' => (int)$row['Non_unique'],
				'columns' => []
			];
		}
		$indexes[$name]['columns'][(int)$row['Seq_in_index']] = $row['Column_name'];
	}
	foreach ($indexes as $name => $info) {
		ksort($indexes[$name]['columns']);
		$indexes[$name]['columns'] = array_values($indexes[$name]['columns']);
	}
	return $indexes;
}

function fetchForeignKeys($pdo, $table) {
	$stmt = $pdo->prepare("SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL");
	$stmt->execute([$table]);
	$rows = $stmt->fetchAll();
	$map = [];
	foreach ($rows as $row) {
		$map[$row['CONSTRAINT_NAME']] = [
			'column' => $row['COLUMN_NAME'],
			'ref_table' => $row['REFERENCED_TABLE_NAME'],
			'ref_column' => $row['REFERENCED_COLUMN_NAME']
		];
	}
	return $map;
}

function normalizeSchemaValue($value) {
	if ($value === null) {
		return null;
	}
	return strtolower(trim((string)$value));
}

function shouldAlterColumn($current, $expected) {
	$currentType = normalizeSchemaValue($current['COLUMN_TYPE']);
	$expectedType = normalizeSchemaValue($expected['type']);
	if ($currentType !== $expectedType) {
		return true;
	}
	
	$currentNullable = strtoupper($current['IS_NULLABLE'] ?? '');
	if ($currentNullable !== strtoupper($expected['nullable'])) {
		return true;
	}
	
	$currentDefault = normalizeSchemaValue($current['COLUMN_DEFAULT']);
	$expectedDefault = normalizeSchemaValue($expected['default']);
	if ($currentDefault !== $expectedDefault) {
		return true;
	}
	
	$currentExtra = normalizeSchemaValue($current['EXTRA']);
	$expectedExtra = normalizeSchemaValue($expected['extra']);
	if ($currentExtra !== $expectedExtra) {
		return true;
	}
	
	$currentComment = normalizeSchemaValue($current['COLUMN_COMMENT'] ?? '');
	$expectedComment = normalizeSchemaValue($expected['comment'] ?? '');
	if ($expectedComment !== '' && $currentComment !== $expectedComment) {
		return true;
	}
	
	return false;
}

function hasIndexByColumns($indexes, $columns, $unique) {
	foreach ($indexes as $name => $info) {
		if ($unique && (int)$info['non_unique'] !== 0) {
			continue;
		}
		if (!$unique && (int)$info['non_unique'] !== 1) {
			continue;
		}
		if ($info['columns'] === $columns) {
			return true;
		}
	}
	return false;
}

function hasForeignKey($foreignKeys, $column, $refTable, $refColumn) {
	foreach ($foreignKeys as $fk) {
		if ($fk['column'] === $column && $fk['ref_table'] === $refTable && $fk['ref_column'] === $refColumn) {
			return true;
		}
	}
	return false;
}

/**
 * 检查问题
 */
function checkProblems($pdo) {
	echo '<h2>🔍 检查结果</h2>';
	
	$uploadsDir = __DIR__ . '/uploads';
	$problems = [
		'missing_files' => [],
		'orphan_files' => [],
		'size_mismatch' => []
	];
	
	// 1. 检查数据库中的记录是否有对应文件
	$stmt = $pdo->query("SELECT id, user_id, type, hash, original_name, size, deleted_at FROM images WHERE deleted_at IS NULL");
	$images = $stmt->fetchAll();
	
	foreach ($images as $image) {
		$username = getUsernameById($pdo, $image['user_id']);
		$filePath = $uploadsDir . '/' . $username . '/' . $image['type'] . '/' . $image['hash'] . '.webp';
		
		if (!file_exists($filePath)) {
			$problems['missing_files'][] = [
				'id' => $image['id'],
				'hash' => $image['hash'],
				'type' => $image['type'],
				'username' => $username,
				'original_name' => $image['original_name']
			];
		} elseif (filesize($filePath) != $image['size']) {
			$problems['size_mismatch'][] = [
				'id' => $image['id'],
				'hash' => $image['hash'],
				'db_size' => $image['size'],
				'file_size' => filesize($filePath)
			];
		}
	}
	
	// 2. 检查文件系统中的孤立文件
	$dbHashes = array_column($images, 'hash');
	$users = scandir($uploadsDir);
	
	foreach ($users as $username) {
		if ($username == '.' || $username == '..') continue;
		$userDir = $uploadsDir . '/' . $username;
		if (!is_dir($userDir)) continue;
		
		foreach (['pc', 'mobile'] as $type) {
			$typeDir = $userDir . '/' . $type;
			if (!is_dir($typeDir)) continue;
			
			$files = scandir($typeDir);
			foreach ($files as $file) {
				if ($file == '.' || $file == '..') continue;
				$hash = pathinfo($file, PATHINFO_FILENAME);
				
				if (!in_array($hash, $dbHashes)) {
					$problems['orphan_files'][] = [
						'path' => $typeDir . '/' . $file,
						'username' => $username,
						'type' => $type,
						'hash' => $hash,
						'size' => filesize($typeDir . '/' . $file)
					];
				}
			}
		}
	}
	
	// 显示统计
	echo '<div class="stats">';
	echo '<div class="stat-card ' . (count($problems['missing_files']) > 0 ? 'danger' : 'success') . '">';
	echo '<div class="stat-label">缺失文件的记录</div>';
	echo '<div class="stat-value">' . count($problems['missing_files']) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card ' . (count($problems['orphan_files']) > 0 ? 'warning' : 'success') . '">';
	echo '<div class="stat-label">孤立文件</div>';
	echo '<div class="stat-value">' . count($problems['orphan_files']) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card ' . (count($problems['size_mismatch']) > 0 ? 'warning' : 'success') . '">';
	echo '<div class="stat-label">大小不匹配</div>';
	echo '<div class="stat-value">' . count($problems['size_mismatch']) . '</div>';
	echo '</div>';
	echo '</div>';
	
	// 显示详细问题
	if (count($problems['missing_files']) > 0) {
		echo '<h3>❌ 缺失文件的记录 (' . count($problems['missing_files']) . ')</h3>';
		echo '<table><thead><tr><th>ID</th><th>用户</th><th>类型</th><th>Hash</th><th>原始文件名</th></tr></thead><tbody>';
		foreach ($problems['missing_files'] as $item) {
			echo '<tr>';
			echo '<td>' . $item['id'] . '</td>';
			echo '<td>' . htmlspecialchars($item['username']) . '</td>';
			echo '<td><span class="badge badge-' . ($item['type'] == 'pc' ? 'success' : 'warning') . '">' . $item['type'] . '</span></td>';
			echo '<td><code>' . substr($item['hash'], 0, 16) . '...</code></td>';
			echo '<td>' . htmlspecialchars($item['original_name']) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
	
	if (count($problems['orphan_files']) > 0) {
		echo '<h3>📁 孤立文件 (' . count($problems['orphan_files']) . ')</h3>';
		echo '<table><thead><tr><th>用户</th><th>类型</th><th>Hash</th><th>大小</th><th>路径</th></tr></thead><tbody>';
		foreach (array_slice($problems['orphan_files'], 0, 50) as $item) {
			echo '<tr>';
			echo '<td>' . htmlspecialchars($item['username']) . '</td>';
			echo '<td><span class="badge badge-' . ($item['type'] == 'pc' ? 'success' : 'warning') . '">' . $item['type'] . '</span></td>';
			echo '<td><code>' . substr($item['hash'], 0, 16) . '...</code></td>';
			echo '<td>' . formatSize($item['size']) . '</td>';
			echo '<td><small>' . htmlspecialchars($item['path']) . '</small></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		if (count($problems['orphan_files']) > 50) {
			echo '<p style="margin-top: 10px; color: #666;">还有 ' . (count($problems['orphan_files']) - 50) . ' 个孤立文件未显示</p>';
		}
	}
	
	if (count($problems['missing_files']) == 0 && count($problems['orphan_files']) == 0 && count($problems['size_mismatch']) == 0) {
		echo '<div class="result-item success">✅ 未发现问题，数据库与文件系统一致！</div>';
	}
}

/**
 * 修复缺失文件的记录
 */
function fixMissingFiles($pdo) {
	echo '<h2>🗑️ 删除缺失文件的记录</h2>';
	
	$uploadsDir = __DIR__ . '/uploads';
	$deleted = 0;
	
	$stmt = $pdo->query("SELECT id, user_id, type, hash FROM images WHERE deleted_at IS NULL");
	$images = $stmt->fetchAll();
	
	$deleteStmt = $pdo->prepare("DELETE FROM images WHERE id = ?");
	
	foreach ($images as $image) {
		$username = getUsernameById($pdo, $image['user_id']);
		$filePath = $uploadsDir . '/' . $username . '/' . $image['type'] . '/' . $image['hash'] . '.webp';
		
		if (!file_exists($filePath)) {
			$deleteStmt->execute([$image['id']]);
			$deleted++;
			echo '<div class="result-item success">✅ 已删除记录 ID: ' . $image['id'] . ' (Hash: ' . substr($image['hash'], 0, 16) . '...)</div>';
		}
	}
	
	echo '<div class="result-item success"><strong>✅ 完成！共删除 ' . $deleted . ' 条记录</strong></div>';
}

/**
 * 修复孤立文件
 */
function fixOrphanFiles($pdo) {
	echo '<h2>📁 删除孤立文件</h2>';
	
	$uploadsDir = __DIR__ . '/uploads';
	$deleted = 0;
	$totalSize = 0;
	
	$stmt = $pdo->query("SELECT hash FROM images");
	$dbHashes = array_column($stmt->fetchAll(), 'hash');
	
	$users = scandir($uploadsDir);
	
	foreach ($users as $username) {
		if ($username == '.' || $username == '..') continue;
		$userDir = $uploadsDir . '/' . $username;
		if (!is_dir($userDir)) continue;
		
		foreach (['pc', 'mobile'] as $type) {
			$typeDir = $userDir . '/' . $type;
			if (!is_dir($typeDir)) continue;
			
			$files = scandir($typeDir);
			foreach ($files as $file) {
				if ($file == '.' || $file == '..') continue;
				$hash = pathinfo($file, PATHINFO_FILENAME);
				$filePath = $typeDir . '/' . $file;
				
				if (!in_array($hash, $dbHashes)) {
					$size = filesize($filePath);
					if (@unlink($filePath)) {
						$deleted++;
						$totalSize += $size;
						echo '<div class="result-item success">✅ 已删除: ' . htmlspecialchars($file) . ' (' . formatSize($size) . ')</div>';
					}
				}
			}
		}
	}
	
	echo '<div class="result-item success"><strong>✅ 完成！共删除 ' . $deleted . ' 个文件，释放 ' . formatSize($totalSize) . '</strong></div>';
}

/**
 * 显示统计信息
 */
function showStats($pdo) {
	echo '<h2>📊 数据库统计</h2>';
	
	$uploadsDir = __DIR__ . '/uploads';
	
	// 数据库统计
	$totalImages = $pdo->query("SELECT COUNT(*) FROM images WHERE deleted_at IS NULL")->fetchColumn();
	$deletedImages = $pdo->query("SELECT COUNT(*) FROM images WHERE deleted_at IS NOT NULL")->fetchColumn();
	$totalSize = $pdo->query("SELECT SUM(size) FROM images WHERE deleted_at IS NULL")->fetchColumn();
	$pcImages = $pdo->query("SELECT COUNT(*) FROM images WHERE type = 'pc' AND deleted_at IS NULL")->fetchColumn();
	$mobileImages = $pdo->query("SELECT COUNT(*) FROM images WHERE type = 'mobile' AND deleted_at IS NULL")->fetchColumn();
	
	// 文件系统统计
	$actualFiles = 0;
	$actualSize = 0;
	
	$users = @scandir($uploadsDir);
	if ($users) {
		foreach ($users as $username) {
			if ($username == '.' || $username == '..') continue;
			$userDir = $uploadsDir . '/' . $username;
			if (!is_dir($userDir)) continue;
			
			foreach (['pc', 'mobile'] as $type) {
				$typeDir = $userDir . '/' . $type;
				if (!is_dir($typeDir)) continue;
				
				$files = scandir($typeDir);
				foreach ($files as $file) {
					if ($file == '.' || $file == '..') continue;
					$actualFiles++;
					$actualSize += filesize($typeDir . '/' . $file);
				}
			}
		}
	}
	
	echo '<div class="stats">';
	echo '<div class="stat-card">';
	echo '<div class="stat-label">数据库记录总数</div>';
	echo '<div class="stat-value">' . number_format($totalImages) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card">';
	echo '<div class="stat-label">实际文件数</div>';
	echo '<div class="stat-value">' . number_format($actualFiles) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card">';
	echo '<div class="stat-label">PC 图片</div>';
	echo '<div class="stat-value">' . number_format($pcImages) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card">';
	echo '<div class="stat-label">Mobile 图片</div>';
	echo '<div class="stat-value">' . number_format($mobileImages) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card">';
	echo '<div class="stat-label">已删除记录</div>';
	echo '<div class="stat-value">' . number_format($deletedImages) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card success">';
	echo '<div class="stat-label">数据库总大小</div>';
	echo '<div class="stat-value">' . formatSize($totalSize) . '</div>';
	echo '</div>';
	
	echo '<div class="stat-card success">';
	echo '<div class="stat-label">实际文件大小</div>';
	echo '<div class="stat-value">' . formatSize($actualSize) . '</div>';
	echo '</div>';
	
	$diff = $totalImages - $actualFiles;
	echo '<div class="stat-card ' . ($diff == 0 ? 'success' : 'warning') . '">';
	echo '<div class="stat-label">记录与文件差异</div>';
	echo '<div class="stat-value">' . ($diff >= 0 ? '+' : '') . $diff . '</div>';
	echo '</div>';
	echo '</div>';
	
	// 用户统计
	$userStats = $pdo->query("
		SELECT u.username, COUNT(i.id) as count, SUM(i.size) as total_size
		FROM users u
		LEFT JOIN images i ON u.id = i.user_id AND i.deleted_at IS NULL
		GROUP BY u.id
		ORDER BY count DESC
	")->fetchAll();
	
	echo '<h3>👥 用户统计</h3>';
	echo '<table><thead><tr><th>用户名</th><th>图片数量</th><th>总大小</th></tr></thead><tbody>';
	foreach ($userStats as $stat) {
		echo '<tr>';
		echo '<td>' . htmlspecialchars($stat['username']) . '</td>';
		echo '<td>' . number_format($stat['count']) . '</td>';
		echo '<td>' . formatSize($stat['total_size']) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
}

/**
 * 根据用户ID获取用户名
 */
function getUsernameById($pdo, $userId) {
	static $cache = [];
	if (!isset($cache[$userId])) {
		$stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
		$stmt->execute([$userId]);
		$cache[$userId] = $stmt->fetchColumn();
	}
	return $cache[$userId];
}

/**
 * 格式化文件大小
 */
function formatSize($bytes) {
	if ($bytes == 0) return '0 B';
	$units = ['B', 'KB', 'MB', 'GB'];
	$i = floor(log($bytes, 1024));
	return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
}

/**
 * 导入数据库备份
 */
function importDatabaseDump($pdo) {
	echo '<h2>📥 导入数据库备份</h2>';
	$dumpFile = __DIR__ . '/../imgapi_2026-02-05_04-00-04_mysql_data.sql';
	
	if (!file_exists($dumpFile)) {
		echo '<div class="result-item error">❌ 备份文件不存在: ' . htmlspecialchars(basename($dumpFile)) . '</div>';
		return;
	}
	
	echo '<div class="result-item warning">⚠️ 正在从备份文件还原数据库: <strong>' . basename($dumpFile) . '</strong> (' . formatSize(filesize($dumpFile)) . ')</div>';
	
	// 增加执行时间限制
	set_time_limit(300);
	
	try {
		$sql = file_get_contents($dumpFile);
		
		if (empty(trim($sql))) {
			throw new Exception("备份文件为空");
		}
		
		echo '<p>正在执行 SQL 语句...</p>';
		
		// 临时禁用外键检查以避免导入顺序问题
		$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
		
		// 执行 SQL
		$pdo->exec($sql);
		
		$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
		
		echo '<div class="result-item success">✅ 数据库导入成功！</div>';
		echo '<p>已成功还原表结构和数据。</p>';
		echo '<a href="?action=stats" class="btn btn-primary">查看统计</a>';
		
	} catch (Exception $e) {
		echo '<div class="result-item error">❌ 导入失败: ' . htmlspecialchars($e->getMessage()) . '</div>';
		// 尝试重新启用外键检查
		try { $pdo->exec("SET FOREIGN_KEY_CHECKS = 1"); } catch (Exception $ex) {}
	}
}
