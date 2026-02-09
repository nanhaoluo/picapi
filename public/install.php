<?php
/**
 * PicAPI 安装向导
 * 独立运行，不依赖框架文件
 */

// Error display for installation
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
	$GLOBALS['_install_errors'][] = htmlspecialchars($errstr, ENT_QUOTES, 'UTF-8');
	return true;
});

set_exception_handler(function ($e) {
	$GLOBALS['_install_errors'][] = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
});

if (session_status() === PHP_SESSION_NONE) {
	@session_start();
}

$basePath = dirname(__DIR__);
$lockFile = $basePath . '/storage/.installed';

// Already installed guard
if (file_exists($lockFile)) {
	renderPage('已安装', '<div class="result-icon">🔒</div>
		<h2>系统已安装</h2>
		<p class="hint">如需重新安装，请删除 <code>storage/.installed</code> 文件后刷新页面。</p>
		<div class="actions" style="justify-content:center">
			<a href="/imgadmin" class="btn btn-filled">进入管理后台</a>
		</div>');
	exit;
}

// Step & CSRF
$step = max(1, min(5, (int)($_GET['step'] ?? 1)));
$error = '';

// Generate CSRF token
if (!isset($_SESSION['_install_csrf'])) {
	$_SESSION['_install_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['_install_csrf'] ?? '';

/**
 * Validate CSRF token from POST
 */
function validateCsrf(): bool
{
	$token = $_POST['_csrf'] ?? '';
	$sessionToken = $_SESSION['_install_csrf'] ?? '';
	if (empty($token) || empty($sessionToken)) {
		return false;
	}
	return hash_equals($sessionToken, $token);
}

/**
 * Sanitize string input
 */
function sanitizeInput(string $value, int $maxLen = 255): string
{
	$value = trim($value);
	if (mb_strlen($value, 'UTF-8') > $maxLen) {
		$value = mb_substr($value, 0, $maxLen, 'UTF-8');
	}
	return $value;
}

// ============================================================
// POST handlers
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!validateCsrf()) {
		$error = '安全验证失败，请刷新页面重试';
	} elseif ($step === 2) {
		// Database config
		$_SESSION['db_config'] = [
			'host' => sanitizeInput($_POST['db_host'] ?? '127.0.0.1', 255),
			'port' => sanitizeInput($_POST['db_port'] ?? '3306', 5),
			'name' => sanitizeInput($_POST['db_name'] ?? 'imgapi', 64),
			'user' => sanitizeInput($_POST['db_user'] ?? 'root', 64),
			'pass' => $_POST['db_pass'] ?? '',
		];

		try {
			$cfg = $_SESSION['db_config'];
			$dsn = sprintf(
				'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
				$cfg['host'],
				$cfg['port'],
				$cfg['name']
			);
			$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_TIMEOUT => 5,
			]);
			$pdo = null;
			header('Location: ?step=3');
			exit;
		} catch (PDOException $e) {
			$error = '数据库连接失败: ' . $e->getMessage();
		}
	} elseif ($step === 3) {
		// Create tables
		if (!isset($_SESSION['db_config'])) {
			header('Location: ?step=2');
			exit;
		}

		try {
			$cfg = $_SESSION['db_config'];
			$dsn = sprintf(
				'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
				$cfg['host'],
				$cfg['port'],
				$cfg['name']
			);
			$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			]);

			createTables($pdo);

			$pdo = null;
			header('Location: ?step=4');
			exit;
		} catch (PDOException $e) {
			$error = '数据库初始化失败: ' . $e->getMessage();
		}
	} elseif ($step === 4) {
		// Admin + site title
		if (!isset($_SESSION['db_config'])) {
			header('Location: ?step=2');
			exit;
		}

		$adminUser = sanitizeInput($_POST['admin_user'] ?? '', 64);
		$adminPass = $_POST['admin_pass'] ?? '';
		$adminPass2 = $_POST['admin_pass2'] ?? '';
		$siteTitle = sanitizeInput($_POST['site_title'] ?? 'PicAPI', 100);

		$minUserLen = 3;
		$minPassLen = 8;

		if (mb_strlen($adminUser, 'UTF-8') < $minUserLen) {
			$error = '用户名至少' . $minUserLen . '个字符';
		} elseif (!preg_match('/^[a-zA-Z0-9_\-]+$/', $adminUser)) {
			$error = '用户名只能包含字母、数字、下划线和连字符';
		} elseif (strlen($adminPass) < $minPassLen) {
			$error = '密码至少' . $minPassLen . '个字符';
		} elseif (!preg_match('/\d/', $adminPass)) {
			$error = '密码必须包含数字';
		} elseif (!preg_match('/[!@#$%^&*(),.?":{}|<>\-_=+\[\]\\\\\/~`]/', $adminPass)) {
			$error = '密码必须包含特殊字符';
		} elseif ($adminPass !== $adminPass2) {
			$error = '两次密码不一致';
		} elseif (empty($siteTitle)) {
			$error = '站点标题不能为空';
		} else {
			try {
				$cfg = $_SESSION['db_config'];
				$dsn = sprintf(
					'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
					$cfg['host'],
					$cfg['port'],
					$cfg['name']
				);
				$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
					PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				]);

				$stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
				$stmt->execute([$adminUser]);
				if ((int)$stmt->fetchColumn() > 0) {
					$error = '用户名已存在';
				} else {
					$hash = password_hash($adminPass, PASSWORD_DEFAULT);
					$stmt = $pdo->prepare(
						'INSERT INTO users (username, password, role, is_account) VALUES (?, ?, ?, 1)'
					);
					$stmt->execute([$adminUser, $hash, 'admin']);

					// Write config
					$writeOk = writeConfig($basePath, $cfg, $siteTitle);
					if (!$writeOk) {
						$error = '配置文件写入失败，请检查 storage 目录权限';
					} else {
						// Create lock file
						$lockResult = @file_put_contents($lockFile, date('Y-m-d H:i:s'));
						if ($lockResult === false) {
							$error = '无法创建安装锁定文件';
						} else {
							// Generate 512-bit secret key (64 bytes = 128 hex chars)
							$secretFile = $basePath . '/storage/.secret_key';
							if (!file_exists($secretFile)) {
								@file_put_contents($secretFile, bin2hex(random_bytes(64)));
								@chmod($secretFile, 0600);
							}

							$pdo = null;
							header('Location: ?step=5');
							exit;
						}
					}
				}
			} catch (PDOException $e) {
				$error = '创建管理员失败: ' . $e->getMessage();
			}
		}
	}
}

/**
 * Create all required database tables
 */
function createTables(PDO $pdo): void
{
	$pdo->exec("CREATE TABLE IF NOT EXISTS users (
		id INT AUTO_INCREMENT PRIMARY KEY,
		username VARCHAR(64) NOT NULL UNIQUE,
		password VARCHAR(255) NOT NULL,
		role ENUM('admin','user') DEFAULT 'user',
		is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)',
		first_login_reset_required TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码',
		temp_password VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示',
		adaptive_enabled TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)',
		secure_mode TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)',
		created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS images (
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
		INDEX idx_images_user_type_active (user_id, type, deleted_at, id),
		INDEX idx_images_deleted_at (deleted_at),
		CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
		ip VARCHAR(45) PRIMARY KEY,
		count INT NOT NULL,
		start_time INT NOT NULL
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS api_access_logs (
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

/**
 * Write storage/config.php
 */
function writeConfig(string $basePath, array $cfg, string $title): bool
{
	$storageDir = $basePath . '/storage';
	if (!is_dir($storageDir)) {
		@mkdir($storageDir, 0755, true);
	}

	$content = "<?php\nreturn [\n"
		. "\t'db' => [\n"
		. "\t\t'host' => " . var_export($cfg['host'] ?? '127.0.0.1', true) . ",\n"
		. "\t\t'port' => " . var_export($cfg['port'] ?? '3306', true) . ",\n"
		. "\t\t'name' => " . var_export($cfg['name'] ?? 'imgapi', true) . ",\n"
		. "\t\t'user' => " . var_export($cfg['user'] ?? 'root', true) . ",\n"
		. "\t\t'pass' => " . var_export($cfg['pass'] ?? '', true) . ",\n"
		. "\t],\n"
		. "\t'title' => " . var_export($title, true) . ",\n"
		. "];\n";

	$result = @file_put_contents($storageDir . '/config.php', $content);
	return $result !== false;
}

// ============================================================
// Environment checks
// ============================================================
function checkEnvironment(string $basePath): array
{
	$checks = [];

	// PHP version
	$checks['PHP >= 7.4'] = [
		'pass' => version_compare(PHP_VERSION, '7.4.0', '>='),
		'val' => PHP_VERSION,
		'req' => true,
	];

	// Required extensions
	$requiredExts = ['pdo', 'pdo_mysql', 'gd', 'fileinfo', 'mbstring', 'json'];
	foreach ($requiredExts as $ext) {
		$loaded = extension_loaded($ext);
		$checks[$ext] = [
			'pass' => $loaded,
			'val' => $loaded ? '✓' : '✗',
			'req' => true,
		];
	}

	// Optional extensions
	$optionalExts = ['imagick', 'curl'];
	foreach ($optionalExts as $ext) {
		$loaded = extension_loaded($ext);
		$checks[$ext] = [
			'pass' => $loaded,
			'val' => $loaded ? '✓' : '可选',
			'req' => false,
		];
	}

	// Writable directories
	$dirs = [
		'uploads' => __DIR__ . '/uploads',
		'temp' => __DIR__ . '/temp',
		'storage' => $basePath . '/storage',
		'log' => $basePath . '/log',
	];
	foreach ($dirs as $name => $path) {
		if (!is_dir($path)) {
			@mkdir($path, 0755, true);
		}
		$testFile = $path . '/.write_test_' . bin2hex(random_bytes(4));
		$writable = @file_put_contents($testFile, 'test') !== false;
		if ($writable) {
			@unlink($testFile);
		}
		$checks[$name . ' 可写'] = [
			'pass' => $writable,
			'val' => $writable ? '✓' : '✗',
			'req' => true,
		];
	}

	return $checks;
}

$checks = checkEnvironment($basePath);
$allOk = true;
foreach ($checks as $c) {
	if (($c['req'] ?? false) && !($c['pass'] ?? false)) {
		$allOk = false;
		break;
	}
}

// ============================================================
// Render
// ============================================================

// Step content
$stepContent = '';

if ($step === 1) {
	$tableRows = '';
	foreach ($checks as $name => $c) {
		$cls = ($c['pass'] ?? false) ? 'pass' : (($c['req'] ?? false) ? 'fail' : 'warn');
		$val = htmlspecialchars($c['val'] ?? '', ENT_QUOTES, 'UTF-8');
		$tableRows .= '<tr><td>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</td>'
			. '<td class="' . $cls . '">' . $val . '</td></tr>';
	}
	$nextBtn = $allOk
		? '<a href="?step=2" class="btn btn-filled">下一步</a>'
		: '<button class="btn btn-filled" disabled>请先解决问题</button>';

	$stepContent = '<h2>环境检查</h2>'
		. '<div class="table-wrap"><table>' . $tableRows . '</table></div>'
		. '<div class="actions"><span></span>' . $nextBtn . '</div>';

} elseif ($step === 2) {
	$dbHost = htmlspecialchars($_SESSION['db_config']['host'] ?? '127.0.0.1', ENT_QUOTES, 'UTF-8');
	$dbPort = htmlspecialchars($_SESSION['db_config']['port'] ?? '3306', ENT_QUOTES, 'UTF-8');
	$dbName = htmlspecialchars($_SESSION['db_config']['name'] ?? 'imgapi', ENT_QUOTES, 'UTF-8');
	$dbUser = htmlspecialchars($_SESSION['db_config']['user'] ?? 'root', ENT_QUOTES, 'UTF-8');
	$dbPass = htmlspecialchars($_SESSION['db_config']['pass'] ?? '', ENT_QUOTES, 'UTF-8');

	$stepContent = '<h2>数据库配置</h2>'
		. '<form method="POST" autocomplete="off">'
		. '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
		. '<div class="row">'
		. '<div class="field"><label>主机</label><input name="db_host" value="' . $dbHost . '" required></div>'
		. '<div class="field" style="max-width:100px"><label>端口</label><input name="db_port" value="' . $dbPort . '" required></div>'
		. '</div>'
		. '<div class="field"><label>数据库名</label><input name="db_name" value="' . $dbName . '" required>'
		. '<p class="hint">请确保数据库已创建</p></div>'
		. '<div class="row">'
		. '<div class="field"><label>用户名</label><input name="db_user" value="' . $dbUser . '" required></div>'
		. '<div class="field"><label>密码</label><input type="password" name="db_pass" value="' . $dbPass . '"></div>'
		. '</div>'
		. '<div class="actions">'
		. '<a href="?step=1" class="btn btn-tonal">返回</a>'
		. '<button type="submit" class="btn btn-filled">测试连接</button>'
		. '</div></form>';

} elseif ($step === 3) {
	$stepContent = '<h2>初始化数据库</h2>'
		. '<p>数据库连接成功，点击按钮创建数据表。</p>'
		. '<div class="info-box">将创建：users、images、rate_limits、api_access_logs 表</div>'
		. '<form method="POST">'
		. '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
		. '<div class="actions">'
		. '<a href="?step=2" class="btn btn-tonal">返回</a>'
		. '<button type="submit" class="btn btn-filled">创建表</button>'
		. '</div></form>';

} elseif ($step === 4) {
	$prevTitle = htmlspecialchars($_POST['site_title'] ?? 'PicAPI', ENT_QUOTES, 'UTF-8');

	$stepContent = '<h2>站点设置</h2>'
		. '<form method="POST" autocomplete="off">'
		. '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
		. '<div class="field"><label>站点标题</label>'
		. '<input name="site_title" value="' . $prevTitle . '" required maxlength="100" placeholder="显示在首页的标题">'
		. '<p class="hint">将显示在首页和浏览器标签页</p></div>'
		. '<div class="divider"></div>'
		. '<h3>管理员账号</h3>'
		. '<div class="field"><label>用户名</label><input name="admin_user" value="admin" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_\-]+"></div>'
		. '<div class="field"><label>密码</label><input type="password" name="admin_pass" required minlength="8">'
		. '<p class="hint">至少8位，需包含数字和特殊字符</p></div>'
		. '<div class="field"><label>确认密码</label><input type="password" name="admin_pass2" required></div>'
		. '<div class="actions">'
		. '<a href="?step=3" class="btn btn-tonal">返回</a>'
		. '<button type="submit" class="btn btn-filled">完成安装</button>'
		. '</div></form>';

} elseif ($step === 5) {
	$stepContent = '<div class="result-icon">🎉</div>'
		. '<h2 style="text-align:center">安装完成</h2>'
		. '<div class="info-box"><strong>管理后台：</strong><a href="/imgadmin">/imgadmin</a></div>'
		. '<div class="warn-box">建议删除 install.php 文件以提高安全性</div>'
		. '<div class="actions" style="justify-content:center">'
		. '<a href="/imgadmin" class="btn btn-filled">进入后台</a>'
		. '</div>';
}

// Error display
$errorHtml = '';
if (!empty($error)) {
	$errorHtml = '<div class="error-box">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>';
}

// Dots
$dots = '';
for ($i = 1; $i <= 5; $i++) {
	$cls = $i < $step ? 'done' : ($i === $step ? 'active' : '');
	$dots .= '<div class="dot ' . $cls . '"></div>';
}

$body = '<div class="install-card">'
	. '<div class="card-header">'
	. '<h1>PicAPI 安装向导</h1>'
	. '<p class="subtitle">随机图片 API 系统</p>'
	. '<div class="steps">' . $dots . '</div>'
	. '</div>'
	. '<div class="card-body">'
	. $errorHtml
	. $stepContent
	. '</div></div>'
	. '<div class="footer">PHP ' . PHP_VERSION . ' · ' . htmlspecialchars(php_uname('s'), ENT_QUOTES, 'UTF-8') . '</div>';

renderPage('PicAPI 安装', $body);

// ============================================================
// Page renderer
// ============================================================
function renderPage(string $title, string $body): void
{
	$safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?= $safeTitle ?></title>
	<style>
		:root {
			--primary: #6750A4;
			--on-primary: #FFFFFF;
			--primary-container: #EADDFF;
			--on-primary-container: #21005D;
			--secondary: #625B71;
			--surface: #FFFBFE;
			--surface-variant: #E7E0EC;
			--on-surface: #1C1B1F;
			--on-surface-variant: #49454F;
			--outline: #79747E;
			--outline-variant: #CAC4D0;
			--error: #B3261E;
			--error-container: #F9DEDC;
			--success: #386A20;
			--warning: #7D5700;
			--warning-container: #FFDEA6;
			--shadow-1: 0 1px 2px rgba(0,0,0,0.3), 0 1px 3px 1px rgba(0,0,0,0.15);
			--shadow-2: 0 1px 2px rgba(0,0,0,0.3), 0 2px 6px 2px rgba(0,0,0,0.15);
			--radius: 12px;
			--radius-lg: 16px;
			--radius-xl: 28px;
		}
		* { box-sizing: border-box; margin: 0; padding: 0; }
		body {
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
			background: linear-gradient(135deg, hsl(270, 60%, 92%), hsl(210, 60%, 92%));
			min-height: 100vh;
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;
			padding: 24px 16px;
			color: var(--on-surface);
		}
		.install-card {
			width: 100%;
			max-width: 520px;
			background: rgba(255, 255, 255, 0.85);
			backdrop-filter: blur(20px);
			-webkit-backdrop-filter: blur(20px);
			border-radius: var(--radius-xl);
			box-shadow: var(--shadow-2);
			border: 1px solid rgba(255, 255, 255, 0.5);
			overflow: hidden;
		}
		.card-header {
			background: var(--primary);
			color: var(--on-primary);
			padding: 28px 24px 20px;
			text-align: center;
		}
		.card-header h1 {
			font-size: 22px;
			font-weight: 600;
			margin-bottom: 4px;
		}
		.subtitle {
			font-size: 13px;
			opacity: 0.85;
			margin-bottom: 16px;
		}
		.steps {
			display: flex;
			justify-content: center;
			gap: 8px;
		}
		.dot {
			width: 10px;
			height: 10px;
			border-radius: 50%;
			background: rgba(255, 255, 255, 0.3);
			transition: background 0.3s, transform 0.3s;
		}
		.dot.active {
			background: var(--on-primary);
			transform: scale(1.2);
		}
		.dot.done {
			background: #a8e6a1;
		}
		.card-body {
			padding: 24px;
		}
		h2 {
			font-size: 18px;
			font-weight: 600;
			color: var(--on-surface);
			margin-bottom: 16px;
		}
		h3 {
			font-size: 15px;
			font-weight: 600;
			color: var(--on-surface);
			margin-bottom: 12px;
		}
		.divider {
			height: 1px;
			background: var(--outline-variant);
			margin: 20px 0;
		}
		.field {
			margin-bottom: 16px;
		}
		.field label {
			display: block;
			font-size: 13px;
			font-weight: 500;
			color: var(--on-surface-variant);
			margin-bottom: 6px;
		}
		.field input {
			width: 100%;
			padding: 12px 16px;
			border: 1px solid var(--outline-variant);
			border-radius: var(--radius);
			font-size: 15px;
			background: var(--surface);
			color: var(--on-surface);
			transition: border-color 0.2s, box-shadow 0.2s;
		}
		.field input:focus {
			outline: none;
			border-color: var(--primary);
			box-shadow: 0 0 0 2px rgba(103, 80, 164, 0.12);
		}
		.hint {
			font-size: 12px;
			color: var(--on-surface-variant);
			margin-top: 4px;
		}
		.row {
			display: flex;
			gap: 12px;
		}
		.row .field { flex: 1; }
		.actions {
			display: flex;
			justify-content: space-between;
			align-items: center;
			margin-top: 24px;
			gap: 12px;
		}
		.btn {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			padding: 10px 24px;
			border: none;
			border-radius: var(--radius-xl);
			font-size: 14px;
			font-weight: 500;
			cursor: pointer;
			text-decoration: none;
			transition: background 0.2s, box-shadow 0.2s, transform 0.1s;
			position: relative;
			overflow: hidden;
		}
		.btn:active { transform: scale(0.97); }
		.btn-filled {
			background: var(--primary);
			color: var(--on-primary);
			box-shadow: var(--shadow-1);
		}
		.btn-filled:hover {
			box-shadow: var(--shadow-2);
		}
		.btn-filled:disabled {
			opacity: 0.5;
			cursor: not-allowed;
		}
		.btn-tonal {
			background: var(--surface-variant);
			color: var(--on-surface-variant);
		}
		.btn-tonal:hover {
			background: var(--outline-variant);
		}
		.error-box {
			background: var(--error-container);
			color: var(--error);
			padding: 12px 16px;
			border-radius: var(--radius);
			margin-bottom: 16px;
			font-size: 14px;
			line-height: 1.5;
		}
		.info-box {
			background: var(--surface-variant);
			padding: 14px 16px;
			border-radius: var(--radius);
			margin: 12px 0;
			font-size: 14px;
			color: var(--on-surface-variant);
		}
		.info-box a {
			color: var(--primary);
			text-decoration: none;
			font-weight: 500;
		}
		.info-box a:hover { text-decoration: underline; }
		.warn-box {
			background: var(--warning-container);
			color: var(--warning);
			padding: 12px 16px;
			border-radius: var(--radius);
			margin: 12px 0;
			font-size: 13px;
		}
		.table-wrap {
			border-radius: var(--radius);
			overflow: hidden;
			border: 1px solid var(--outline-variant);
		}
		table {
			width: 100%;
			border-collapse: collapse;
		}
		td {
			padding: 10px 14px;
			border-bottom: 1px solid var(--outline-variant);
			font-size: 14px;
		}
		tr:last-child td { border-bottom: none; }
		td:last-child {
			text-align: right;
			font-weight: 500;
		}
		.pass { color: var(--success); }
		.fail { color: var(--error); }
		.warn { color: var(--warning); }
		.result-icon {
			font-size: 48px;
			text-align: center;
			margin-bottom: 12px;
		}
		.footer {
			text-align: center;
			color: var(--on-surface-variant);
			opacity: 0.6;
			margin-top: 16px;
			font-size: 12px;
		}
		code {
			background: var(--surface-variant);
			padding: 2px 6px;
			border-radius: 4px;
			font-size: 13px;
		}
		@media (max-width: 480px) {
			body { padding: 16px 12px; }
			.card-header { padding: 20px 16px 16px; }
			.card-header h1 { font-size: 19px; }
			.card-body { padding: 20px 16px; }
			.row { flex-direction: column; gap: 0; }
			.row .field { max-width: none !important; }
		}
	</style>
</head>
<body>
<?= $body ?>
</body>
</html>
<?php
}
