<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class RedeemCode extends Model
{
    /**
     * 批量生成卡密
     */
    public function batchGenerate(int $planId, int $count, int $generatedBy, ?string $expiresAt = null): array
    {
        $codes = [];
        $batchNo = date('Ymd') . '-' . bin2hex(random_bytes(4));
        
        $stmt = $this->db->prepare('INSERT INTO redeem_codes (code, plan_id, generated_by, expires_at, batch_no) VALUES (?, ?, ?, ?, ?)');
        
        for ($i = 0; $i < $count; $i++) {
            $code = $this->generateCode();
            $stmt->execute([$code, $planId, $generatedBy, $expiresAt, $batchNo]);
            $codes[] = $code;
        }
        
        return ['codes' => $codes, 'batch_no' => $batchNo];
    }

    /**
     * 生成卡密格式：PICAPI-XXXX-XXXX-XXXX
     */
    private function generateCode(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $segments = [];
        for ($s = 0; $s < 3; $s++) {
            $seg = '';
            for ($i = 0; $i < 4; $i++) {
                $seg .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $segments[] = $seg;
        }
        return 'PICAPI-' . implode('-', $segments);
    }

    public function findByCode(string $code): ?array
    {
        $stmt = $this->db->prepare('SELECT r.*, p.name as plan_name FROM redeem_codes r LEFT JOIN plans p ON r.plan_id = p.id WHERE r.code = ?');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM redeem_codes WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 兑换卡密
     */
    public function redeem(string $code, int $userId): bool
    {
        $stmt = $this->db->prepare("UPDATE redeem_codes SET status = 'used', redeemed_by = ?, redeemed_at = NOW() WHERE code = ? AND status = 'unused'");
        return $stmt->execute([$userId, $code]) && $stmt->rowCount() > 0;
    }

    /**
     * 禁用卡密
     */
    public function disable(int $id): bool
    {
        $stmt = $this->db->prepare("UPDATE redeem_codes SET status = 'disabled' WHERE id = ? AND status = 'unused'");
        return $stmt->execute([$id]) && $stmt->rowCount() > 0;
    }

    /**
     * 批量禁用卡密
     */
    public function batchDisable(array $ids): int
    {
        if (empty($ids)) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("UPDATE redeem_codes SET status = 'disabled' WHERE id IN ($placeholders) AND status = 'unused'");
        $stmt->execute(array_map('intval', $ids));
        return $stmt->rowCount();
    }

    /**
     * 批量删除卡密
     */
    public function batchDelete(array $ids): int
    {
        if (empty($ids)) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("DELETE FROM redeem_codes WHERE id IN ($placeholders) AND status IN ('unused', 'disabled')");
        $stmt->execute(array_map('intval', $ids));
        return $stmt->rowCount();
    }

    /**
     * 获取卡密列表（分页）
     */
    public function getList(int $limit = 20, int $offset = 0, ?string $status = null, ?string $search = null): array
    {
        $sql = 'SELECT r.*, p.name as plan_name, u1.username as generated_by_name, u2.username as redeemed_by_name FROM redeem_codes r LEFT JOIN plans p ON r.plan_id = p.id LEFT JOIN users u1 ON r.generated_by = u1.id LEFT JOIN users u2 ON r.redeemed_by = u2.id';
        $where = [];
        $params = [];

        if ($status) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($search) {
            $where[] = 'r.code LIKE ?';
            $params[] = "%$search%";
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY r.created_at DESC LIMIT ? OFFSET ?';

        $stmt = $this->db->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countList(?string $status = null, ?string $search = null): int
    {
        $sql = 'SELECT COUNT(*) FROM redeem_codes r';
        $where = [];
        $params = [];

        if ($status) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($search) {
            $where[] = 'r.code LIKE ?';
            $params[] = "%$search%";
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * 统计信息
     */
    public function getStats(): array
    {
        $stmt = $this->db->query("SELECT status, COUNT(*) as cnt FROM redeem_codes GROUP BY status");
        $stats = ['total' => 0, 'unused' => 0, 'used' => 0, 'expired' => 0, 'disabled' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stats[$row['status']] = (int)$row['cnt'];
            $stats['total'] += (int)$row['cnt'];
        }
        return $stats;
    }
}
