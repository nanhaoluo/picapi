<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class UsageDaily extends Model
{
    /**
     * 增加上传计数
     */
    public function incrementUpload(int $userId, int $bytes = 0): void
    {
        $date = date('Y-m-d');
        $stmt = $this->db->prepare("INSERT INTO usage_daily (user_id, date, upload_count, upload_bytes) VALUES (?, ?, 1, ?) ON DUPLICATE KEY UPDATE upload_count = upload_count + 1, upload_bytes = upload_bytes + ?");
        $stmt->execute([$userId, $date, $bytes, $bytes]);
    }

    /**
     * 增加带宽计数
     */
    public function incrementBandwidth(int $userId, int $bytes): void
    {
        $date = date('Y-m-d');
        $stmt = $this->db->prepare("INSERT INTO usage_daily (user_id, date, bandwidth_bytes) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE bandwidth_bytes = bandwidth_bytes + ?");
        $stmt->execute([$userId, $date, $bytes, $bytes]);
    }

    /**
     * 增加API调用计数
     */
    public function incrementApiCalls(int $userId): void
    {
        $date = date('Y-m-d');
        $stmt = $this->db->prepare("INSERT INTO usage_daily (user_id, date, api_calls) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE api_calls = api_calls + 1");
        $stmt->execute([$userId, $date]);
    }

    /**
     * 一次性增加带宽 + API调用计数（合并写入，减少数据库往返）
     */
    public function incrementBandwidthAndApiCalls(int $userId, int $bandwidthBytes): void
    {
        $date = date('Y-m-d');
        $stmt = $this->db->prepare(
            "INSERT INTO usage_daily (user_id, date, bandwidth_bytes, api_calls) VALUES (?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE bandwidth_bytes = bandwidth_bytes + ?, api_calls = api_calls + 1"
        );
        $stmt->execute([$userId, $date, $bandwidthBytes, $bandwidthBytes]);
    }

    /**
     * 获取今日用量
     */
    public function getToday(int $userId): array
    {
        $date = date('Y-m-d');
        $stmt = $this->db->prepare('SELECT * FROM usage_daily WHERE user_id = ? AND date = ?');
        $stmt->execute([$userId, $date]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['upload_count' => 0, 'upload_bytes' => 0, 'bandwidth_bytes' => 0, 'api_calls' => 0];
    }

    /**
     * 获取本月用量汇总
     */
    public function getMonthly(int $userId, ?string $month = null): array
    {
        $month = $month ?: date('Y-m');
        $stmt = $this->db->prepare("SELECT COALESCE(SUM(upload_count),0) as upload_count, COALESCE(SUM(upload_bytes),0) as upload_bytes, COALESCE(SUM(bandwidth_bytes),0) as bandwidth_bytes, COALESCE(SUM(api_calls),0) as api_calls FROM usage_daily WHERE user_id = ? AND date LIKE ?");
        $stmt->execute([$userId, $month . '%']);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * 获取最近N天的每日用量（用于图表）
     */
    public function getRecentDays(int $userId, int $days = 30): array
    {
        $stmt = $this->db->prepare('SELECT date, upload_count, upload_bytes, bandwidth_bytes, api_calls FROM usage_daily WHERE user_id = ? AND date >= DATE_SUB(CURDATE(), INTERVAL ? DAY) ORDER BY date ASC');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $days, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 全站用量排行
     */
    public function getTopUsers(int $limit = 10, ?string $month = null): array
    {
        $month = $month ?: date('Y-m');
        $stmt = $this->db->prepare("SELECT u.username, ud.user_id, SUM(ud.upload_count) as total_uploads, SUM(ud.upload_bytes) as total_upload_bytes, SUM(ud.bandwidth_bytes) as total_bandwidth, SUM(ud.api_calls) as total_api_calls FROM usage_daily ud JOIN users u ON ud.user_id = u.id WHERE ud.date LIKE ? GROUP BY ud.user_id ORDER BY total_bandwidth DESC LIMIT ?");
        $stmt->bindValue(1, $month . '%');
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 全站每日汇总（管理员图表）
     */
    public function getGlobalDaily(int $days = 30): array
    {
        $stmt = $this->db->prepare("SELECT date, SUM(upload_count) as upload_count, SUM(upload_bytes) as upload_bytes, SUM(bandwidth_bytes) as bandwidth_bytes, SUM(api_calls) as api_calls FROM usage_daily WHERE date >= DATE_SUB(CURDATE(), INTERVAL ? DAY) GROUP BY date ORDER BY date ASC");
        $stmt->bindValue(1, $days, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
