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

}