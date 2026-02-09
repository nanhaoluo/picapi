<?php

namespace App\Core;

class RateLimiter
{
    private static $tableChecked = false;
    
    public static function check($limit = 100, $period = 60)
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        
        // 简单的反爬虫：检查 User-Agent
        $bots = ['python', 'curl', 'wget', 'httpclient', 'scrapy', 'bot', 'spider', 'crawler'];
        foreach ($bots as $bot) {
            if (stripos($ua, $bot) !== false && stripos($ua, 'googlebot') === false && stripos($ua, 'bingbot') === false) {
                // 对疑似爬虫实行更严格的限制 (10 requests / 60s)
                $limit = min($limit, 10); 
            }
        }
        
        try {
            $db = Database::getInstance()->getConnection();
            
            // 只在第一次检查时尝试创建表（如果不存在）
            /* Performance optimization: Assume table exists
            if (!self::$tableChecked) {
                self::$tableChecked = true;
                try {
                    // 先检查表是否存在
                    $result = $db->query("SHOW TABLES LIKE 'rate_limits'");
                    if ($result->rowCount() === 0) {
                        // 表不存在，尝试创建
                        $db->exec("CREATE TABLE IF NOT EXISTS rate_limits (
                            ip VARCHAR(45) PRIMARY KEY,
                            count INT NOT NULL,
                            start_time INT NOT NULL
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                } catch (\PDOException $e) {
                    // 如果没有权限创建表，记录日志但继续运行
                    // 假设表已经存在
                    Logger::error('RateLimiter 表检查失败: ' . $e->getMessage());
                }
            }
            */
            
            $stmt = $db->prepare("SELECT * FROM rate_limits WHERE ip = ?");
            $stmt->execute([$ip]);
            $row = $stmt->fetch();
            
            $now = time();
            
            if ($row) {
                if ($now - $row['start_time'] > $period) {
                    // 重置计数
                    $stmt = $db->prepare("UPDATE rate_limits SET count = 1, start_time = ? WHERE ip = ?");
                    $stmt->execute([$now, $ip]);
                } else {
                    if ($row['count'] >= $limit) {
                        Logger::info("Rate limit exceeded for IP: $ip (UA: $ua)");
                        http_response_code(429);
                        header('Content-Type: application/json');
                        echo json_encode(['status' => 'error', 'message' => '请求频率超限']);
                        exit;
                    }
                    $stmt = $db->prepare("UPDATE rate_limits SET count = count + 1 WHERE ip = ?");
                    $stmt->execute([$ip]);
                }
            } else {
                $stmt = $db->prepare("INSERT INTO rate_limits (ip, count, start_time) VALUES (?, 1, ?)");
                $stmt->execute([$ip, $now]);
            }
        } catch (\PDOException $e) {
            // 如果数据库操作失败，记录日志但不阻止请求
            // 这样即使数据库有问题，网站仍然可以访问
            Logger::error('RateLimiter 错误: ' . $e->getMessage());
        }
    }
}
