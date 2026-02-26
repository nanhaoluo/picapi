<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class Subscription extends Model
{
    /**
     * 获取用户当前有效订阅
     */
    public function getActive(int $userId): ?array
    {
        $stmt = $this->db->prepare("SELECT s.*, p.name as plan_name, p.slug as plan_slug, p.storage_limit, p.bandwidth_limit, p.upload_limit, p.api_limit, p.is_default FROM subscriptions s JOIN plans p ON s.plan_id = p.id WHERE s.user_id = ? AND s.status = 'active' AND (s.expires_at IS NULL OR s.expires_at > NOW()) ORDER BY s.id DESC LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 获取用户有效套餐限制（含免费版兜底）
     */
    public function getUserLimits(int $userId): array
    {
        $sub = $this->getActive($userId);
        if ($sub) {
            return [
                'plan_name' => $sub['plan_name'],
                'plan_slug' => $sub['plan_slug'],
                'storage_limit' => (int)$sub['storage_limit'],
                'bandwidth_limit' => (int)$sub['bandwidth_limit'],
                'upload_limit' => (int)$sub['upload_limit'],
                'api_limit' => (int)$sub['api_limit'],
                'expires_at' => $sub['expires_at'],
                'is_default' => (int)$sub['is_default'],
            ];
        }
        // 兜底：免费版
        $plan = (new Plan())->getDefault();
        if ($plan) {
            return [
                'plan_name' => $plan['name'],
                'plan_slug' => $plan['slug'],
                'storage_limit' => (int)$plan['storage_limit'],
                'bandwidth_limit' => (int)$plan['bandwidth_limit'],
                'upload_limit' => (int)$plan['upload_limit'],
                'api_limit' => (int)$plan['api_limit'],
                'expires_at' => null,
                'is_default' => 1,
            ];
        }
        // 无套餐数据时的硬编码兜底
        return [
            'plan_name' => '免费版',
            'plan_slug' => 'free',
            'storage_limit' => 104857600,
            'bandwidth_limit' => 1073741824,
            'upload_limit' => 20,
            'api_limit' => 200,
            'expires_at' => null,
            'is_default' => 1,
        ];
    }

    /**
     * 创建或更新订阅
     */
    public function upsert(int $userId, int $planId, ?string $expiresAt): bool
    {
        // 先将旧订阅标记过期
        $this->db->prepare("UPDATE subscriptions SET status = 'expired' WHERE user_id = ? AND status = 'active'")->execute([$userId]);
        
        $stmt = $this->db->prepare('INSERT INTO subscriptions (user_id, plan_id, status, started_at, expires_at) VALUES (?, ?, ?, NOW(), ?)');
        return $stmt->execute([$userId, $planId, 'active', $expiresAt]);
    }

    /**
     * 延长订阅
     */
    public function extend(int $userId, int $days): bool
    {
        $sub = $this->getActive($userId);
        if (!$sub) return false;
        
        $base = $sub['expires_at'] ? $sub['expires_at'] : date('Y-m-d H:i:s');
        $newExpiry = date('Y-m-d H:i:s', strtotime($base . " +$days days"));
        
        $stmt = $this->db->prepare('UPDATE subscriptions SET expires_at = ? WHERE id = ?');
        return $stmt->execute([$newExpiry, $sub['id']]);
    }

    /**
     * 过期检查：将过期订阅标记
     */
    public function expireOld(): int
    {
        $stmt = $this->db->prepare("UPDATE subscriptions SET status = 'expired' WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= NOW()");
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * 获取用户订阅历史
     */
    public function getHistory(int $userId, int $limit = 10): array
    {
        $stmt = $this->db->prepare('SELECT s.*, p.name as plan_name FROM subscriptions s JOIN plans p ON s.plan_id = p.id WHERE s.user_id = ? ORDER BY s.id DESC LIMIT ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 统计每个套餐的活跃订阅数
     */
    public function countActiveByPlan(): array
    {
        $stmt = $this->db->query("SELECT plan_id, COUNT(*) as cnt FROM subscriptions WHERE status = 'active' AND (expires_at IS NULL OR expires_at > NOW()) GROUP BY plan_id");
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int)$row['plan_id']] = (int)$row['cnt'];
        }
        return $result;
    }
}
