<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class Plan extends Model
{
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM plans WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findBySlug(string $slug): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM plans WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getDefault(): ?array
    {
        $stmt = $this->db->query('SELECT * FROM plans WHERE is_default = 1 LIMIT 1');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getAll(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM plans';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(array $data): bool
    {
        $stmt = $this->db->prepare('INSERT INTO plans (name, slug, storage_limit, bandwidth_limit, upload_limit, api_limit, duration_days, is_default, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        return $stmt->execute([
            $data['name'],
            $data['slug'],
            (int)($data['storage_limit'] ?? 1073741824),
            (int)($data['bandwidth_limit'] ?? 10737418240),
            (int)($data['upload_limit'] ?? 100),
            (int)($data['api_limit'] ?? 1000),
            (int)($data['duration_days'] ?? 30),
            (int)($data['is_default'] ?? 0),
            (int)($data['is_active'] ?? 1),
            (int)($data['sort_order'] ?? 0),
        ]);
    }

    public function update(int $id, array $data): bool
    {
        $fields = [];
        $values = [];
        $allowed = ['name', 'slug', 'storage_limit', 'bandwidth_limit', 'upload_limit', 'api_limit', 'duration_days', 'is_active', 'sort_order'];
        // INT NOT NULL columns: convert null to sensible defaults
        $intDefaults = [
            'storage_limit' => 1073741824,
            'bandwidth_limit' => 10737418240,
            'upload_limit' => 100,
            'api_limit' => 1000,
            'duration_days' => 0,
            'sort_order' => 0,
        ];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $data)) {
                $val = $data[$key];
                if ($val === null && isset($intDefaults[$key])) {
                    $val = $intDefaults[$key];
                }
                $fields[] = "`$key` = ?";
                $values[] = $val;
            }
        }
        if (empty($fields)) return false;
        $values[] = $id;
        $stmt = $this->db->prepare('UPDATE plans SET ' . implode(', ', $fields) . ' WHERE id = ?');
        return $stmt->execute($values);
    }

    public function delete(int $id): bool
    {
        // 不允许删除默认套餐
        $plan = $this->findById($id);
        if ($plan && $plan['is_default']) return false;
        $stmt = $this->db->prepare('DELETE FROM plans WHERE id = ? AND is_default = 0');
        return $stmt->execute([$id]);
    }
}
