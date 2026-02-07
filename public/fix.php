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
			default:
				echo '<p>请选择一个操作</p>';
		}
		?>
	</div>
</body>
</html>

<?php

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
