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
$configFile = $basePath . '/storage/config.php';

if (isset($_GET['reset_install']) && $_GET['reset_install'] === '1') {
	unset($_SESSION['db_config'], $_SESSION['_install_admin_recovered']);
	$_SESSION['_install_csrf'] = bin2hex(random_bytes(32));
	header('Location: ?step=2');
	exit;
}

// Check if upgrade or update is requested
$isUpgrade = (isset($_GET['mode']) && $_GET['mode'] === 'upgrade') || (isset($_POST['mode']) && $_POST['mode'] === 'upgrade');
$isUpdate = isset($_GET['mode']) && $_GET['mode'] === 'update';
$isInstalled = file_exists($lockFile);

// Already installed guard (unless upgrading/updating)
if ($isInstalled && !$isUpgrade && !$isUpdate) {
    // Show a nice page with upgrade entry instead of plain text denial
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    if (!isset($_SESSION['_install_csrf'])) {
        $_SESSION['_install_csrf'] = bin2hex(random_bytes(32));
    }

    // Detect installed version info
    $installedAt = @file_get_contents($lockFile);
    $versionInfo = $installedAt ? trim($installedAt) : '未知';

    $body = '<div class="install-card">'
        . '<div class="card-header">'
        . '<h1>PicAPI 系统管理</h1>'
        . '<p class="subtitle">随机图片 API 系统</p>'
        . '</div>'
        . '<div class="card-body">'
        . '<div class="result-icon"><span class="icon icon-shield"></span></div>'
        . '<h2 style="text-align:center">系统已安装</h2>'
        . '<div class="status-grid">'
        . '<div class="status-item"><span class="status-label">安装时间</span><span class="status-value">' . htmlspecialchars($versionInfo, ENT_QUOTES, 'UTF-8') . '</span></div>'
        . '<div class="status-item"><span class="status-label">PHP 版本</span><span class="status-value">' . PHP_VERSION . '</span></div>'
        . '</div>'
        . '<div class="upgrade-section">'
        . '<h3 style="text-align:center">维护操作</h3>'
        . '<p class="hint" style="text-align:center;margin-bottom:16px">升级数据库结构、修复缺失字段，或检查系统更新</p>'
        . '<div class="actions" style="justify-content:center;flex-wrap:wrap">'
        . '<a href="?mode=upgrade" class="btn btn-filled">数据库升级</a>'
        . '<a href="?mode=update" class="btn btn-tonal">检查更新</a>'
        . '<a href="/imgadmin" class="btn btn-tonal">管理后台</a>'
        . '</div>'
        . '</div>'
        . '</div></div>'
        . '<div class="footer">PHP ' . PHP_VERSION . ' · ' . htmlspecialchars(php_uname('s'), ENT_QUOTES, 'UTF-8') . '</div>';

    renderPage('PicAPI 系统管理', $body);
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

function formatDbTarget(array $cfg): string
{
	$host = (string)($cfg['host'] ?? '127.0.0.1');
	$port = (string)($cfg['port'] ?? '3306');
	$name = (string)($cfg['name'] ?? 'imgapi');
	$user = (string)($cfg['user'] ?? 'root');

	return sprintf('%s:%s/%s（用户：%s）', $host, $port, $name, $user);
}

// ============================================================
// POST handlers
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!validateCsrf()) {
		$error = '安全验证失败，请刷新页面重试';
    } elseif ($isUpgrade) {
        // Handle Upgrade
        if (file_exists($configFile)) {
            $config = require $configFile;
            try {
                $dbConfig = $config['db'];
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    $dbConfig['host'],
                    $dbConfig['port'],
                    $dbConfig['name']
                );
                $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                
                // Verify admin credentials if users table exists and has admins
                try {
                    $stmt = $pdo->query("SELECT count(*) FROM users WHERE role = 'admin'");
                    if ($stmt && $stmt->fetchColumn() > 0) {
                        $authUser = trim($_POST['auth_user'] ?? '');
                        $authPass = $_POST['auth_pass'] ?? '';
                        
                        $stmt = $pdo->prepare("SELECT password FROM users WHERE username = ? AND role = 'admin'");
                        $stmt->execute([$authUser]);
                        $hash = $stmt->fetchColumn();
                        
                        if (!$hash || !password_verify($authPass, $hash)) {
                            throw new Exception("管理员认证失败：用户名或密码错误");
                        }
                    }
                } catch (PDOException $e) {
                    // Table might not exist, proceed with upgrade/repair
                }
                
                // Execute declarative diff-based repair via Migration
                $repairResult = [];
                try {
                    require_once $basePath . '/vendor/autoload.php';
                    $migration = new \App\Core\Migration($pdo);
                    $repairResult = $migration->repair();
                } catch (\Throwable $e) {
                    throw new Exception('数据库修复失败: ' . $e->getMessage());
                }
                
                // Build repair summary
                $migrationSummary = buildRepairSummary($repairResult);
                
                $pdo = null;
                $successBody = '<div class="install-card">'
                    . '<div class="card-header">'
                    . '<h1>PicAPI 系统升级</h1>'
                    . '<p class="subtitle">随机图片 API 系统</p>'
                    . '</div>'
                    . '<div class="card-body">'
                    . '<div class="result-icon"><span class="icon icon-check"></span></div>'
                    . '<h2 style="text-align:center">升级完成</h2>'
                    . '<p class="hint" style="text-align:center;margin-bottom:16px">数据库结构已成功更新至最新版本</p>'
                    . '<div class="info-box" style="text-align:center">升级时间：' . date('Y-m-d H:i:s') . '</div>'
                    . $migrationSummary
                    . '<div class="actions" style="justify-content:center">'
                    . '<a href="/imgadmin" class="btn btn-filled">进入管理后台</a>'
                    . '</div>'
                    . '</div></div>'
                    . '<div class="footer">PHP ' . PHP_VERSION . ' · ' . php_uname('s') . '</div>';
                renderPage('升级完成', $successBody);
                exit;
            } catch (Exception $e) {
                $error = '升级失败: ' . $e->getMessage();
            }
        } else {
            $error = '配置文件不存在，无法升级';
        }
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

				require_once $basePath . '/vendor/autoload.php';
				$adminProvisionStatus = \App\Core\InstallAdminProvisioner::ensure($pdo, $adminUser, $adminPass);
				if ($adminProvisionStatus === \App\Core\InstallAdminProvisioner::RECOVERED) {
					$_SESSION['_install_admin_recovered'] = true;
				}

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
			} catch (RuntimeException $e) {
				$error = $e->getMessage();
			} catch (PDOException $e) {
				$error = '创建管理员失败: ' . $e->getMessage();
			}
		}
	}
}

/**
 * Create all database tables for fresh installation.
 * Delegates to Migration schema (single source of truth).
 */
function createTables(PDO $pdo): void
{
	require_once dirname(__DIR__) . '/vendor/autoload.php';
	$migration = new \App\Core\Migration($pdo);

	foreach ($migration->getCreateStatements() as $sql) {
		$pdo->exec($sql);
	}

	foreach ($migration->getSeedStatements() as $sql) {
		$pdo->exec($sql);
	}
}

/**
 * Build HTML summary from Migration::repair() result.
 */
function buildRepairSummary(array $result): string
{
	$parts = [];

	$created = $result['created'] ?? [];
	$columnsAdded = $result['columns_added'] ?? [];
	$indexesAdded = $result['indexes_added'] ?? [];
	$seeds = $result['seeds'] ?? [];
	$dataMigrated = $result['data_migrated'] ?? [];
	$errors = $result['errors'] ?? [];

	$totalChanges = count($created) + count($columnsAdded) + count($indexesAdded)
		+ count($seeds) + count($dataMigrated);

	if ($totalChanges === 0 && empty($errors)) {
		$parts[] = '<div class="info-box" style="text-align:center">数据库结构已是最新，无需修改</div>';
		return implode('', $parts);
	}

	if (!empty($created)) {
		$parts[] = '<div class="info-box">新建表：' . htmlspecialchars(implode(', ', $created), ENT_QUOTES, 'UTF-8') . '</div>';
	}
	if (!empty($columnsAdded)) {
		$parts[] = '<div class="info-box">新增字段：' . htmlspecialchars(implode(', ', $columnsAdded), ENT_QUOTES, 'UTF-8') . '</div>';
	}
	if (!empty($indexesAdded)) {
		$parts[] = '<div class="info-box">新增索引：' . htmlspecialchars(implode(', ', $indexesAdded), ENT_QUOTES, 'UTF-8') . '</div>';
	}
	if (!empty($dataMigrated)) {
		$parts[] = '<div class="info-box">数据迁移：' . htmlspecialchars(implode(', ', $dataMigrated), ENT_QUOTES, 'UTF-8') . '</div>';
	}
	if (!empty($errors)) {
		foreach ($errors as $err) {
			$parts[] = '<div class="warn-box">' . htmlspecialchars($err, ENT_QUOTES, 'UTF-8') . '</div>';
		}
	}

	return implode('', $parts);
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
		. "\t'memory_limit' => '256M',\n"
		. "\t'admin_memory_limit' => '512M',\n"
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
	$requiredExts = ['pdo', 'pdo_mysql', 'gd', 'mbstring', 'json'];
	foreach ($requiredExts as $ext) {
		$loaded = extension_loaded($ext);
		$checks[$ext] = [
			'pass' => $loaded,
			'val' => $loaded ? 'OK' : 'NO',
			'req' => true,
		];
	}

	// Optional extensions
	$optionalExts = ['imagick', 'curl', 'fileinfo'];
	foreach ($optionalExts as $ext) {
		$loaded = extension_loaded($ext);
		$checks[$ext] = [
			'pass' => $loaded,
			'val' => $loaded ? 'OK' : '--',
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
			'val' => $writable ? 'OK' : 'NO',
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

if ($isUpdate) {
    // Online update check placeholder
    $stepContent = '<div class="result-icon"><span class="icon icon-refresh"></span></div>'
        . '<h2 style="text-align:center">检查更新</h2>'
        . '<p class="hint" style="text-align:center;margin-bottom:16px">检查是否有新版本可用</p>'
        . '<div class="info-box" style="text-align:center">当前版本：<strong>1.0.0</strong></div>'
        . '<div id="update-result" class="info-box" style="text-align:center;margin-top:12px">'
        . '<span id="update-status">在线更新功能即将上线，敬请期待。</span>'
        . '</div>'
        . '<div class="warn-box">提示：在线更新将自动备份当前文件并下载最新版本，请确保 storage 目录可写。</div>'
        . '<div class="actions" style="justify-content:center">'
        . '<a href="?" class="btn btn-tonal">返回</a>'
        . '<button class="btn btn-filled" disabled>检查更新</button>'
        . '</div>';

} elseif ($isUpgrade) {
    // Show Upgrade Confirmation
    $upgradeFeatures = '<div class="upgrade-features">'
        . '<div class="feature-item"><span class="feature-dot pass"></span><span>检查并创建缺失的数据表</span></div>'
        . '<div class="feature-item"><span class="feature-dot pass"></span><span>补全缺失的字段和索引</span></div>'
        . '<div class="feature-item"><span class="feature-dot pass"></span><span>执行框架迁移模块</span></div>'
        . '<div class="feature-item"><span class="feature-dot pass"></span><span>迁移历史数据到新结构</span></div>'
        . '<div class="feature-item"><span class="feature-dot pass"></span><span>不会删除或覆盖现有数据</span></div>'
        . '</div>';

    $stepContent = '<div class="result-icon"><span class="icon icon-upgrade"></span></div>'
        . '<h2 style="text-align:center">系统升级</h2>'
        . '<p class="hint" style="text-align:center;margin-bottom:16px">将数据库结构更新至最新版本</p>'
        . $upgradeFeatures
        . '<form method="POST" action="?mode=upgrade" autocomplete="off">'
        . '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="mode" value="upgrade">'
        . '<div class="divider"></div>'
        . '<h3 style="text-align:center">身份验证</h3>'
        . '<p class="hint" style="text-align:center;margin-bottom:12px">请输入管理员凭据以确认操作</p>'
        . '<div class="field" style="max-width:320px; margin:0 auto 12px;">'
        . '<label>管理员账号</label>'
        . '<input name="auth_user" required placeholder="请输入管理员用户名" autocomplete="username">'
        . '</div>'
        . '<div class="field" style="max-width:320px; margin:0 auto 12px;">'
        . '<label>管理员密码</label>'
        . '<input type="password" name="auth_pass" required placeholder="请输入管理员密码" autocomplete="current-password">'
        . '</div>'
        . '<div class="actions" style="justify-content:center">'
        . '<a href="' . ($isInstalled ? '?' : '/imgadmin') . '" class="btn btn-tonal">取消</a>'
        . '<button type="submit" class="btn btn-filled">开始升级</button>'
        . '</div></form>';

} elseif ($step === 1) {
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
	$dbTarget = htmlspecialchars(formatDbTarget($_SESSION['db_config'] ?? []), ENT_QUOTES, 'UTF-8');
	$stepContent = '<h2>初始化数据库</h2>'
		. '<p>数据库连接成功，点击按钮创建数据表。</p>'
		. '<div class="info-box">当前将初始化数据库：' . $dbTarget . '<br><a href="?reset_install=1">重新选择数据库</a></div>'
		. '<div class="info-box">将创建：users、images、rate_limits、api_access_logs 表</div>'
		. '<form method="POST">'
		. '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
		. '<div class="actions">'
		. '<a href="?step=2" class="btn btn-tonal">返回</a>'
		. '<button type="submit" class="btn btn-filled">创建表</button>'
		. '</div></form>';

} elseif ($step === 4) {
	$prevTitle = htmlspecialchars($_POST['site_title'] ?? 'PicAPI', ENT_QUOTES, 'UTF-8');
	$dbTarget = htmlspecialchars(formatDbTarget($_SESSION['db_config'] ?? []), ENT_QUOTES, 'UTF-8');

	$stepContent = '<h2>站点设置</h2>'
		. '<div class="info-box">当前将写入数据库：' . $dbTarget . '<br><a href="?reset_install=1">重新选择数据库</a></div>'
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
	$recoveredAdminNotice = '';
	if (!empty($_SESSION['_install_admin_recovered'])) {
		$recoveredAdminNotice = '<div class="info-box">检测到同名管理员已存在，已使用该管理员账号继续完成安装。</div>';
		unset($_SESSION['_install_admin_recovered']);
	}

	$stepContent = '<div class="result-icon"><span class="icon icon-check"></span></div>'
		. '<h2 style="text-align:center">安装完成</h2>'
		. $recoveredAdminNotice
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

// Step indicator with labels
$stepLabels = ['环境', '数据库', '建表', '设置', '完成'];
$stepsHtml = '';
if (!$isUpgrade && !$isUpdate) {
	for ($i = 1; $i <= 5; $i++) {
		$cls = $i < $step ? 'done' : ($i === $step ? 'active' : '');
		$stepsHtml .= '<div class="step-item ' . $cls . '">'
			. '<div class="dot"></div>'
			. '<span class="step-label">' . $stepLabels[$i - 1] . '</span>'
			. '</div>';
	}
	$stepsHtml = '<div class="steps">' . $stepsHtml . '</div>';
}

$headerTitle = $isUpdate ? 'PicAPI 在线更新' : ($isUpgrade ? 'PicAPI 系统升级' : 'PicAPI 安装向导');

$body = '<div class="install-card">'
	. '<div class="card-header">'
	. '<h1>' . $headerTitle . '</h1>'
	. '<p class="subtitle">随机图片 API 系统</p>'
	. $stepsHtml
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
			gap: 6px;
			margin-top: 4px;
		}
		.step-item {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 4px;
			min-width: 48px;
		}
		.step-item .dot {
			width: 10px;
			height: 10px;
			border-radius: 50%;
			background: rgba(255, 255, 255, 0.3);
			transition: background 0.3s, transform 0.3s;
		}
		.step-item.active .dot {
			background: var(--on-primary);
			transform: scale(1.3);
			box-shadow: 0 0 0 3px rgba(255,255,255,0.2);
		}
		.step-item.done .dot {
			background: #a8e6a1;
		}
		.step-label {
			font-size: 10px;
			opacity: 0.5;
			transition: opacity 0.3s;
		}
		.step-item.active .step-label,
		.step-item.done .step-label {
			opacity: 0.9;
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
			text-align: center;
			margin-bottom: 12px;
		}
		/* SVG Icons */
		.icon {
			display: inline-block;
			width: 48px;
			height: 48px;
		}
		.icon-shield {
			background: var(--primary);
			-webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z'/%3E%3Cpath d='M9 12l2 2 4-4'/%3E%3C/svg%3E") center/contain no-repeat;
			mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z'/%3E%3Cpath d='M9 12l2 2 4-4'/%3E%3C/svg%3E") center/contain no-repeat;
		}
		.icon-check {
			background: var(--success);
			-webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Ccircle cx='12' cy='12' r='10'/%3E%3Cpath d='M9 12l2 2 4-4'/%3E%3C/svg%3E") center/contain no-repeat;
			mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Ccircle cx='12' cy='12' r='10'/%3E%3Cpath d='M9 12l2 2 4-4'/%3E%3C/svg%3E") center/contain no-repeat;
		}
		.icon-upgrade {
			background: var(--primary);
			-webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M12 19V5M5 12l7-7 7 7'/%3E%3C/svg%3E") center/contain no-repeat;
			mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M12 19V5M5 12l7-7 7 7'/%3E%3C/svg%3E") center/contain no-repeat;
		}
		.icon-refresh {
			background: var(--primary);
			-webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M23 4v6h-6M1 20v-6h6'/%3E%3Cpath d='M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15'/%3E%3C/svg%3E") center/contain no-repeat;
			mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='2'%3E%3Cpath d='M23 4v6h-6M1 20v-6h6'/%3E%3Cpath d='M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15'/%3E%3C/svg%3E") center/contain no-repeat;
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
		/* Upgrade features list */
		.upgrade-features {
			display: grid;
			gap: 8px;
			margin: 16px 0;
			padding: 16px;
			background: var(--surface-variant);
			border-radius: var(--radius);
		}
		.feature-item {
			display: flex;
			align-items: center;
			gap: 10px;
			font-size: 14px;
			color: var(--on-surface-variant);
		}
		.feature-dot {
			width: 8px;
			height: 8px;
			border-radius: 50%;
			flex-shrink: 0;
		}
		.feature-dot.pass {
			background: var(--success);
		}
		/* Status grid (installed page) */
		.status-grid {
			display: grid;
			grid-template-columns: 1fr 1fr;
			gap: 12px;
			margin: 16px 0;
			padding: 16px;
			background: var(--surface-variant);
			border-radius: var(--radius);
		}
		.status-item {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 4px;
		}
		.status-label {
			font-size: 11px;
			color: var(--on-surface-variant);
			opacity: 0.7;
		}
		.status-value {
			font-size: 14px;
			font-weight: 500;
			color: var(--on-surface);
		}
		/* Upgrade section */
		.upgrade-section {
			margin-top: 20px;
			padding-top: 20px;
			border-top: 1px solid var(--outline-variant);
		}
		/* Button icon */
		.btn-icon {
			margin-right: 6px;
			font-size: 14px;
		}
		@media (max-width: 480px) {
			body { padding: 16px 12px; }
			.card-header { padding: 20px 16px 16px; }
			.card-header h1 { font-size: 19px; }
			.card-body { padding: 20px 16px; }
			.row { flex-direction: column; gap: 0; }
			.row .field { max-width: none !important; }
			.status-grid { grid-template-columns: 1fr; }
			.step-item { min-width: 40px; }
		}
	</style>
</head>
<body>
<?= $body ?>
</body>
</html>
<?php
}
