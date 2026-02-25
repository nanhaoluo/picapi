<?php

namespace App\Models;

use App\Core\Model;

class ApiKey extends Model
{
    public function create(int $userId, string $name, array $scopes = [], ?string $expiresAt = null): string
    {
        $rawKey = 'sk_' . bin2hex(random_bytes(24)); // sk_ + 48 hex chars = 51 chars
        $keyHash = hash('sha256', $rawKey);
        $legacyPlaceholder = bin2hex(random_bytes(32));
        
        $stmt = $this->db->prepare("INSERT INTO api_keys (user_id, name, api_key, key_hash, permissions, scopes, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $userId, 
            $name, 
            $legacyPlaceholder,
            $keyHash,
            json_encode($scopes), // legacy permissions
            json_encode($scopes),
            $expiresAt
        ]);
        
        return $rawKey;
    }

    public function findByKey(string $key)
    {
        $hash = hash('sha256', $key);
        $stmt = $this->db->prepare("SELECT * FROM api_keys WHERE key_hash = ? LIMIT 1");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        
        if ($row) {
            // Check revocation
            if (!empty($row['revoked_at'])) {
                return null;
            }
            // Check expiration
            if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
                return null;
            }
        }
        
        return $row;
    }

    public function listByUser(int $userId)
    {
        $stmt = $this->db->prepare("SELECT * FROM api_keys WHERE user_id = ? AND revoked_at IS NULL ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    public function revoke(int $id, int $userId): bool
    {
        $stmt = $this->db->prepare("UPDATE api_keys SET revoked_at = NOW() WHERE id = ? AND user_id = ?");
        return $stmt->execute([$id, $userId]);
    }

    public function checkAndIncrementUsage(int $id, int $limit): bool
    {
        $today = date('Y-m-d');
        
        // Atomic update: Reset if date changed, or increment if under limit
        $sql = "UPDATE api_keys 
                SET 
                    daily_usage = IF(usage_date = ?, daily_usage + 1, 1),
                    usage_date = ?,
                    last_used_at = NOW()
                WHERE id = ? AND (usage_date != ? OR daily_usage < ?)";
                
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$today, $today, $id, $today, $limit]);
        
        return $stmt->rowCount() > 0;
    }

    public function updateLastUsed(int $id): void
    {
        $stmt = $this->db->prepare("UPDATE api_keys SET last_used_at = NOW() WHERE id = ?");
        $stmt->execute([$id]);
    }

    public function revokeAllByUser(int $userId): int
    {
        $stmt = $this->db->prepare("UPDATE api_keys SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL");
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }
}
