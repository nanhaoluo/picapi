<?php
/**
 * 数据库迁移脚本
 * 用于更新数据库结构
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Migration;
use App\Core\Logger;

// 初始化日志
Logger::init();

// 检查是否通过命令行运行
$isCli = php_sapi_name() === 'cli';

if (!$isCli) {
    // Web访问需要简单的认证
    session_start();
    
    // 检查是否已登录为管理员
    if (!isset($_SESSION['user_id'])) {
        die('请先登录管理后台');
    }
}

try {
    $migration = new Migration();
    
    if ($isCli) {
        echo "开始运行数据库迁移...\n";
    } else {
        echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>数据库迁移</title>";
        echo "<style>body{font-family:sans-serif;padding:20px;max-width:800px;margin:0 auto;}";
        echo ".success{color:green;}.error{color:red;}.info{color:blue;}</style></head><body>";
        echo "<h1>数据库迁移</h1>";
    }
    
    $results = $migration->runAll();
    
    foreach ($results as $name => $success) {
        $status = $success ? '成功' : '失败';
        $class = $success ? 'success' : 'error';
        
        if ($isCli) {
            echo "迁移 {$name}: {$status}\n";
        } else {
            echo "<p class='{$class}'>迁移 {$name}: {$status}</p>";
        }
    }
    
    if ($isCli) {
        echo "迁移完成！\n";
    } else {
        echo "<p class='info'>迁移完成！</p>";
        echo "<p><a href='/imgadmin'>返回管理后台</a></p>";
        echo "</body></html>";
    }
    
} catch (\Throwable $e) {
    $error = '迁移失败: ' . $e->getMessage();
    Logger::error($error);
    
    if ($isCli) {
        echo $error . "\n";
        exit(1);
    } else {
        echo "<p class='error'>{$error}</p>";
        echo "</body></html>";
    }
}
