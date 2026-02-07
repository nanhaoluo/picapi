<?php
/**
 * PicAPI 图床系统安装向导
 * 完全独立运行，不依赖任何其他文件
 */

// 强制显示所有错误
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// 设置错误处理
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    echo "<div style='background:#fee;padding:20px;margin:20px;border:1px solid #f00;'>";
    echo "<h3>PHP Error</h3>";
    echo "<p><strong>Error:</strong> $errstr</p>";
    echo "<p><strong>File:</strong> $errfile:$errline</p>";
    echo "</div>";
    return true;
});

set_exception_handler(function($e) {
    echo "<div style='background:#fee;padding:20px;margin:20px;border:1px solid #f00;'>";
    echo "<h3>Exception</h3>";
    echo "<p><strong>Message:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
    echo "<p><strong>File:</strong> " . $e->getFile() . ":" . $e->getLine() . "</p>";
    echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
    echo "</div>";
});

// 开始会话
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

// 基础路径
$basePath = dirname(__DIR__);

// 安装锁定检查
$lockFile = $basePath . '/storage/.installed';
if (file_exists($lockFile) && !isset($_GET['force'])) {
    ?>
    <!DOCTYPE html>
    <html><head><meta charset="UTF-8"><title>已安装</title></head>
    <body style="font-family:sans-serif;text-align:center;padding:50px;">
    <h1>系统已安装</h1>
    <p>如需重新安装，请删除 <code>storage/.installed</code> 文件后刷新页面。</p>
    <p><a href="/imgadmin">进入管理后台</a></p>
    </body></html>
    <?php
    exit;
}

$step = isset($_GET['step']) ? (int)$_GET['step'] : 1;
$error = '';

// 处理表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($step === 2) {
        $_SESSION['db_config'] = [
            'host' => trim($_POST['db_host'] ?? '127.0.0.1'),
            'port' => trim($_POST['db_port'] ?? '3306'),
            'name' => trim($_POST['db_name'] ?? 'imgapi'),
            'user' => trim($_POST['db_user'] ?? 'root'),
            'pass' => $_POST['db_pass'] ?? '',
        ];
        
        try {
            $cfg = $_SESSION['db_config'];
            $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4";
            $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            header('Location: ?step=3');
            exit;
        } catch (PDOException $e) {
            $error = '数据库连接失败: ' . $e->getMessage();
        }
    } elseif ($step === 3) {
        if (!isset($_SESSION['db_config'])) {
            header('Location: ?step=2');
            exit;
        }
        
        try {
            $cfg = $_SESSION['db_config'];
            $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4";
            $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            
            $pdo->exec("CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(64) NOT NULL UNIQUE,
                password VARCHAR(255) NOT NULL,
                role ENUM('admin','user') DEFAULT 'user',
                is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)',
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
                CONSTRAINT fk_images_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            
            $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
                ip VARCHAR(45) PRIMARY KEY,
                count INT NOT NULL,
                start_time INT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            
            header('Location: ?step=4');
            exit;
        } catch (PDOException $e) {
            $error = '数据库初始化失败: ' . $e->getMessage();
        }
    } elseif ($step === 4) {
        $adminUser = trim($_POST['admin_user'] ?? '');
        $adminPass = $_POST['admin_pass'] ?? '';
        $adminPass2 = $_POST['admin_pass2'] ?? '';
        
        if (strlen($adminUser) < 3) {
            $error = '用户名至少3个字符';
        } elseif (strlen($adminPass) < 6) {
            $error = '密码至少6个字符';
        } elseif ($adminPass !== $adminPass2) {
            $error = '两次密码不一致';
        } else {
            try {
                $cfg = $_SESSION['db_config'];
                $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4";
                $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
                $stmt->execute([$adminUser]);
                if ($stmt->fetchColumn() > 0) {
                    $error = '用户名已存在';
                } else {
                    $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'admin')");
                    $stmt->execute([$adminUser, $hash]);
                    
                    // 写入配置
                    $storageDir = $basePath . '/storage';
                    if (!is_dir($storageDir)) {
                        @mkdir($storageDir, 0755, true);
                    }
                    
                    $configContent = "<?php\nreturn [\n    'db' => [\n        'host' => " . var_export($cfg['host'], true) . ",\n        'port' => " . var_export($cfg['port'], true) . ",\n        'name' => " . var_export($cfg['name'], true) . ",\n        'user' => " . var_export($cfg['user'], true) . ",\n        'pass' => " . var_export($cfg['pass'], true) . ",\n    ]\n];\n";
                    file_put_contents($storageDir . '/config.php', $configContent);
                    file_put_contents($lockFile, date('Y-m-d H:i:s'));
                    
                    header('Location: ?step=5');
                    exit;
                }
            } catch (PDOException $e) {
                $error = '创建管理员失败: ' . $e->getMessage();
            }
        }
    }
}

// 环境检查
function checkEnv($basePath) {
    $checks = [];
    
    $checks['PHP >= 7.4'] = ['pass' => version_compare(PHP_VERSION, '7.4.0', '>='), 'val' => PHP_VERSION, 'req' => true];
    
    foreach (['pdo', 'pdo_mysql', 'gd', 'fileinfo', 'mbstring', 'json'] as $ext) {
        $checks["$ext"] = ['pass' => extension_loaded($ext), 'val' => extension_loaded($ext) ? '✓' : '✗', 'req' => true];
    }
    
    $checks['imagick'] = ['pass' => extension_loaded('imagick'), 'val' => extension_loaded('imagick') ? '✓' : '可选', 'req' => false];
    $checks['curl'] = ['pass' => extension_loaded('curl'), 'val' => extension_loaded('curl') ? '✓' : '可选', 'req' => false];
    
    $dirs = ['uploads' => __DIR__ . '/uploads', 'temp' => __DIR__ . '/temp', 'storage' => $basePath . '/storage', 'log' => $basePath . '/log'];
    foreach ($dirs as $name => $path) {
        if (!is_dir($path)) @mkdir($path, 0755, true);
        // 实际测试写入而不是仅检查 is_writable
        $testFile = $path . '/.write_test_' . uniqid();
        $w = @file_put_contents($testFile, 'test') !== false;
        if ($w) @unlink($testFile);
        $checks["$name 可写"] = ['pass' => $w, 'val' => $w ? '✓' : '✗', 'req' => true];
    }
    
    return $checks;
}

$checks = checkEnv($basePath);
$allOk = true;
foreach ($checks as $c) { if ($c['req'] && !$c['pass']) { $allOk = false; break; } }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PicAPI 安装</title>
    <style>
        *{box-sizing:border-box;margin:0;padding:0}
        body{font-family:system-ui,sans-serif;background:#667eea;min-height:100vh;padding:40px 20px}
        .box{max-width:500px;margin:0 auto;background:#fff;border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,.3);overflow:hidden}
        .hd{background:#667eea;color:#fff;padding:25px;text-align:center}
        .hd h1{font-size:22px;margin-bottom:5px}
        .dots{display:flex;justify-content:center;gap:8px;margin-top:15px}
        .dot{width:10px;height:10px;border-radius:50%;background:rgba(255,255,255,.3)}
        .dot.on{background:#fff}.dot.ok{background:#4ade80}
        .bd{padding:25px}
        .err{background:#fee;color:#c00;padding:12px;border-radius:6px;margin-bottom:15px;border:1px solid #fcc}
        table{width:100%;border-collapse:collapse}
        td{padding:8px 0;border-bottom:1px solid #eee}
        td:last-child{text-align:right;color:#666}
        .pass{color:#16a34a}.fail{color:#dc2626}.warn{color:#d97706}
        .fg{margin-bottom:15px}
        .fg label{display:block;margin-bottom:5px;font-weight:500}
        .fg input{width:100%;padding:10px;border:1px solid #ddd;border-radius:6px;font-size:15px}
        .fg input:focus{outline:none;border-color:#667eea}
        .row{display:flex;gap:10px}
        .row .fg{flex:1}
        .btn{padding:12px 24px;border:none;border-radius:6px;font-size:15px;cursor:pointer;text-decoration:none;display:inline-block}
        .btn-p{background:#667eea;color:#fff}
        .btn-p:hover{background:#5a67d8}
        .btn-s{background:#eee;color:#333}
        .acts{display:flex;justify-content:space-between;margin-top:20px}
        .ok-icon{font-size:50px;text-align:center;margin-bottom:15px}
        .info{background:#f5f5f5;padding:15px;border-radius:6px;margin:15px 0}
        .hint{font-size:12px;color:#888;margin-top:4px}
    </style>
</head>
<body>
<div class="box">
    <div class="hd">
        <h1>🖼️ PicAPI 安装向导</h1>
        <p>随机图片API系统</p>
        <div class="dots">
            <?php for($i=1;$i<=5;$i++): ?><div class="dot <?=$i<$step?'ok':($i==$step?'on':'')?>"></div><?php endfor; ?>
        </div>
    </div>
    <div class="bd">
        <?php if($error): ?><div class="err"><?=htmlspecialchars($error)?></div><?php endif; ?>
        
        <?php if($step==1): ?>
        <h3 style="margin-bottom:15px">环境检查</h3>
        <table>
            <?php foreach($checks as $n=>$c): ?>
            <tr>
                <td><?=htmlspecialchars($n)?></td>
                <td class="<?=$c['pass']?'pass':($c['req']?'fail':'warn')?>"><?=htmlspecialchars($c['val'])?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div class="acts">
            <span></span>
            <?php if($allOk): ?><a href="?step=2" class="btn btn-p">下一步 →</a>
            <?php else: ?><button class="btn btn-p" disabled>请先解决问题</button><?php endif; ?>
        </div>
        
        <?php elseif($step==2): ?>
        <h3 style="margin-bottom:15px">数据库配置</h3>
        <form method="POST">
            <div class="row">
                <div class="fg"><label>主机</label><input name="db_host" value="<?=htmlspecialchars($_SESSION['db_config']['host']??'127.0.0.1')?>" required></div>
                <div class="fg" style="max-width:100px"><label>端口</label><input name="db_port" value="<?=htmlspecialchars($_SESSION['db_config']['port']??'3306')?>" required></div>
            </div>
            <div class="fg"><label>数据库名</label><input name="db_name" value="<?=htmlspecialchars($_SESSION['db_config']['name']??'imgapi')?>" required><p class="hint">请确保数据库已创建</p></div>
            <div class="row">
                <div class="fg"><label>用户名</label><input name="db_user" value="<?=htmlspecialchars($_SESSION['db_config']['user']??'root')?>" required></div>
                <div class="fg"><label>密码</label><input type="password" name="db_pass" value="<?=htmlspecialchars($_SESSION['db_config']['pass']??'')?>"></div>
            </div>
            <div class="acts">
                <a href="?step=1" class="btn btn-s">← 返回</a>
                <button type="submit" class="btn btn-p">测试连接 →</button>
            </div>
        </form>
        
        <?php elseif($step==3): ?>
        <h3 style="margin-bottom:15px">初始化数据库</h3>
        <p>数据库连接成功！点击按钮创建数据表。</p>
        <div class="info">将创建：users、images、rate_limits 表</div>
        <form method="POST">
            <div class="acts">
                <a href="?step=2" class="btn btn-s">← 返回</a>
                <button type="submit" class="btn btn-p">创建表 →</button>
            </div>
        </form>
        
        <?php elseif($step==4): ?>
        <h3 style="margin-bottom:15px">创建管理员</h3>
        <form method="POST">
            <div class="fg"><label>用户名</label><input name="admin_user" value="admin" required minlength="3"></div>
            <div class="fg"><label>密码</label><input type="password" name="admin_pass" required minlength="6"><p class="hint">至少6位</p></div>
            <div class="fg"><label>确认密码</label><input type="password" name="admin_pass2" required></div>
            <div class="acts">
                <a href="?step=3" class="btn btn-s">← 返回</a>
                <button type="submit" class="btn btn-p">完成安装 →</button>
            </div>
        </form>
        
        <?php elseif($step==5): ?>
        <div class="ok-icon">🎉</div>
        <h3 style="text-align:center;margin-bottom:15px">安装完成！</h3>
        <div class="info">
            <p><strong>管理后台：</strong> <a href="/imgadmin">/imgadmin</a></p>
        </div>
        <div style="background:#fef3c7;padding:12px;border-radius:6px;color:#92400e;margin-bottom:15px">
            ⚠️ 建议删除 install.php 文件
        </div>
        <div class="acts" style="justify-content:center">
            <a href="/imgadmin" class="btn btn-p">进入后台</a>
        </div>
        <?php endif; ?>
    </div>
</div>
<div style="text-align:center;color:rgba(255,255,255,.6);margin-top:20px;font-size:13px">
    PHP <?=PHP_VERSION?> | <?=php_uname('s')?>
</div>
</body>
</html>
