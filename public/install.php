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
                
                // 1. 执行 install.php 内置的数据库升级（表结构 + 字段补全）
                upgradeDatabase($pdo);
                
                // 2. 执行框架迁移模块（Migration::runAll）
                $migrationResults = [];
                try {
                    require_once $basePath . '/vendor/autoload.php';
                    // 初始化 Database 单例（Migration 依赖它）
                    \App\Core\Database::getInstance();
                    $migration = new \App\Core\Migration();
                    $migrationResults = $migration->runAll();
                } catch (\Throwable $e) {
                    // 迁移模块不可用时不阻断升级流程
                    $migrationResults['_warning'] = $e->getMessage();
                }
                
                // 构建迁移结果摘要
                $migrationSummary = '';
                if (!empty($migrationResults)) {
                    $applied = 0;
                    $skipped = 0;
                    foreach ($migrationResults as $k => $v) {
                        if ($k === '_warning') continue;
                        if ($v === true) $applied++;
                        elseif ($v === 'skipped') $skipped++;
                    }
                    if ($applied > 0) {
                        $migrationSummary .= '<div class="info-box">迁移模块：执行了 ' . $applied . ' 个新迁移';
                        if ($skipped > 0) $migrationSummary .= '，跳过 ' . $skipped . ' 个已执行的迁移';
                        $migrationSummary .= '</div>';
                    }
                    if (isset($migrationResults['_warning'])) {
                        $migrationSummary .= '<div class="warn-box">迁移模块提示：' . htmlspecialchars($migrationResults['_warning'], ENT_QUOTES, 'UTF-8') . '</div>';
                    }
                }
                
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
function upgradeDatabase(PDO $pdo): void
{
    // 1. Ensure all tables exist (create missing ones)
    createTables($pdo);

    // 2. Add missing columns to 'users' table
    $userCols = [
        'is_account' => "TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)'",
        'first_login_reset_required' => "TINYINT(1) DEFAULT 0 COMMENT '是否需要首次登录重置密码'",
        'temp_password' => "VARCHAR(255) DEFAULT NULL COMMENT '临时密码显示'",
        'adaptive_enabled' => "TINYINT(1) DEFAULT 1 COMMENT '是否启用自适应(1=区分横竖屏,0=不区分)'",
        'secure_mode' => "TINYINT(1) DEFAULT 1 COMMENT '安全模式(1=开启一次性链接,0=直接跳转)'",
        'storage_quota' => "BIGINT UNSIGNED DEFAULT 1073741824 COMMENT '存储配额(字节)，默认1GB'",
        'storage_used' => "BIGINT UNSIGNED DEFAULT 0 COMMENT '已用存储(字节)'",
        'keep_original' => "TINYINT(1) DEFAULT 0 COMMENT '是否保留原图(1=是,0=否)'",
        'status' => "ENUM('active','suspended','deleted') NOT NULL DEFAULT 'active' COMMENT '用户状态'",
        'api_token' => "VARCHAR(64) DEFAULT NULL COMMENT 'API访问令牌'",
        'deleted_at' => "TIMESTAMP NULL DEFAULT NULL COMMENT '软删除时间'"
    ];
    checkAndAddColumns($pdo, 'users', $userCols);

    // 3. Add missing columns to 'images' table
    $imageCols = [
        'title' => "VARCHAR(255) DEFAULT NULL COMMENT '图片标题'",
        'description' => "TEXT DEFAULT NULL COMMENT '图片描述'",
        'is_public' => "TINYINT(1) DEFAULT 0 COMMENT '是否公开(1=是,0=否)'",
        'has_original' => "TINYINT(1) DEFAULT 0 COMMENT '是否存在原图(1=是,0=否)'",
        'deleted_at' => "DATETIME DEFAULT NULL COMMENT '软删除时间'",
        'width' => "INT UNSIGNED DEFAULT NULL COMMENT '图片宽度'",
        'height' => "INT UNSIGNED DEFAULT NULL COMMENT '图片高度'"
    ];
    checkAndAddColumns($pdo, 'images', $imageCols);

    // 4. Add missing columns to 'api_keys' table
    $apiKeyCols = [
        'permissions' => "TEXT DEFAULT NULL COMMENT '权限列表(JSON)'",
        'revoked_at' => "DATETIME DEFAULT NULL"
    ];
    checkAndAddColumns($pdo, 'api_keys', $apiKeyCols);

    // 5. Create api_access_logs table and add missing columns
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

    $logCols = [
        'browser' => "VARCHAR(64) NOT NULL DEFAULT '' COMMENT '浏览器/客户端名称'",
        'device_type' => "VARCHAR(16) NOT NULL DEFAULT '' COMMENT '设备类型(mobile/tablet/desktop/bot)'",
        'referer_domain' => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT '来源域名'",
        'image_hash' => "CHAR(64) DEFAULT NULL COMMENT '命中的图片哈希'"
    ];
    checkAndAddColumns($pdo, 'api_access_logs', $logCols);

    // 6. Add missing columns to 'api_keys' (New Requirements)
    $apiKeyCols2 = [
        'key_hash' => "CHAR(64) DEFAULT NULL COMMENT 'API Key Hash'",
        'scopes' => "TEXT DEFAULT NULL COMMENT '权限范围(JSON)'",
        'expires_at' => "DATETIME DEFAULT NULL COMMENT '过期时间'",
        'daily_limit' => "INT DEFAULT 1000 COMMENT '每日调用上限'",
        'daily_usage' => "INT DEFAULT 0 COMMENT '今日已用'",
        'usage_date' => "DATE DEFAULT NULL COMMENT '统计日期'",
        'qps_limit' => "INT DEFAULT 5 COMMENT 'QPS限制'"
    ];
    checkAndAddColumns($pdo, 'api_keys', $apiKeyCols2);

    // 7. Create User Quotas table
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_quotas (
        user_id INT PRIMARY KEY,
        max_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824,
        used_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_user_quotas_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 8. Update Images table for versioning
    $imageCols2 = [
        'original_path' => "VARCHAR(255) DEFAULT NULL COMMENT '原图存储路径'",
        'version' => "INT DEFAULT 1 COMMENT '版本号'",
        'category_id' => "INT DEFAULT NULL COMMENT '分类ID'"
    ];
    checkAndAddColumns($pdo, 'images', $imageCols2);

    // 8.5 Create categories table and migrate data
    $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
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

    // Migrate existing type data to categories (idempotent)
    try {
        $rows = $pdo->query(
            "SELECT DISTINCT i.user_id, i.type FROM images i WHERE i.type IS NOT NULL AND i.type != '' AND i.category_id IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $slug = $row['type'];
            $name = $slug === 'pc' ? 'PC壁纸' : ($slug === 'mobile' ? '手机壁纸' : $slug);
            $stmt = $pdo->prepare("INSERT IGNORE INTO categories (user_id, name, slug) VALUES (?, ?, ?)");
            $stmt->execute([$row['user_id'], $name, $slug]);
        }
        $pdo->exec("UPDATE images i JOIN categories c ON i.user_id = c.user_id AND i.type = c.slug SET i.category_id = c.id WHERE i.category_id IS NULL");
        $pdo->exec("UPDATE categories c SET image_count = (SELECT COUNT(*) FROM images i WHERE i.category_id = c.id)");
    } catch (PDOException $e) {
        // Non-fatal: migration may have already run
    }

    // 9. Create Galleries and Albums tables
    $pdo->exec("CREATE TABLE IF NOT EXISTS galleries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(64) NOT NULL,
        is_public TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS albums (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        name VARCHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_albums_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS album_images (
        album_id INT NOT NULL,
        image_id INT NOT NULL,
        sort_order INT DEFAULT 0,
        PRIMARY KEY (album_id, image_id),
        CONSTRAINT fk_album_images_album FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE,
        CONSTRAINT fk_album_images_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 10. Create quota system tables (plans, redeem_codes, subscriptions, usage_daily)
    $pdo->exec("CREATE TABLE IF NOT EXISTS plans (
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

    // Insert default plans (idempotent)
    $pdo->exec("INSERT IGNORE INTO plans (name, slug, storage_limit, bandwidth_limit, upload_limit, api_limit, duration_days, is_default, sort_order) VALUES
        ('免费版', 'free', 104857600, 1073741824, 20, 200, 0, 1, 0),
        ('基础版', 'basic', 1073741824, 10737418240, 100, 1000, 30, 0, 1),
        ('专业版', 'pro', 10737418240, 107374182400, 500, 5000, 30, 0, 2)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS redeem_codes (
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

    $pdo->exec("CREATE TABLE IF NOT EXISTS subscriptions (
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

    $pdo->exec("CREATE TABLE IF NOT EXISTS usage_daily (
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

function checkAndAddColumns(PDO $pdo, string $table, array $columns): void
{
    try {
        // Get existing columns
        $stmt = $pdo->prepare("DESCRIBE `$table`");
        $stmt->execute();
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($columns as $col => $def) {
            if (!in_array($col, $existing)) {
                try {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                } catch (PDOException $e) {
                    // Ignore if error (logging could be added here)
                }
            }
        }
    } catch (PDOException $e) {
        // Table might not exist, but createTables should have handled it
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
		storage_quota BIGINT UNSIGNED DEFAULT 1073741824 COMMENT '存储配额(字节)，默认1GB',
		storage_used BIGINT UNSIGNED DEFAULT 0 COMMENT '已用存储(字节)',
		keep_original TINYINT(1) DEFAULT 0 COMMENT '是否保留原图(1=是,0=否)',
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
		title VARCHAR(255) DEFAULT NULL COMMENT '图片标题',
		description TEXT DEFAULT NULL COMMENT '图片描述',
		is_public TINYINT(1) DEFAULT 0 COMMENT '是否公开(1=是,0=否)',
		has_original TINYINT(1) DEFAULT 0 COMMENT '是否存在原图(1=是,0=否)',
		created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
		deleted_at DATETIME DEFAULT NULL,
		INDEX idx_user_type (user_id, type),
		INDEX idx_deleted (deleted_at),
		INDEX idx_images_user_type_active (user_id, type, deleted_at, id),
		INDEX idx_images_deleted_at (deleted_at),
		INDEX idx_public (is_public),
		CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS api_keys (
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
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS tags (
		id INT AUTO_INCREMENT PRIMARY KEY,
		name VARCHAR(64) NOT NULL UNIQUE,
		created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	$pdo->exec("CREATE TABLE IF NOT EXISTS image_tags (
		image_id INT NOT NULL,
		tag_id INT NOT NULL,
		PRIMARY KEY (image_id, tag_id),
		CONSTRAINT fk_image_tags_image FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE,
		CONSTRAINT fk_image_tags_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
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
	$stepContent = '<div class="result-icon"><span class="icon icon-check"></span></div>'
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
