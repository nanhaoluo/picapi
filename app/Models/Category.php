<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class Category extends Model
{
    public function create(int $userId, string $name, string $slug, string $description = '', bool $isPublic = true): bool
    {
        $stmt = $this->db->prepare('INSERT INTO categories (user_id, name, slug, description, is_public) VALUES (?, ?, ?, ?, ?)');
        return $stmt->execute([$userId, $name, $slug, $description, $isPublic ? 1 : 0]);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM categories WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findByUserAndSlug(int $userId, string $slug): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM categories WHERE user_id = ? AND slug = ?');
        $stmt->execute([$userId, $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getByUser(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM categories WHERE user_id = ? ORDER BY sort_order ASC, id ASC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getPublicByUser(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM categories WHERE user_id = ? AND is_public = 1 ORDER BY sort_order ASC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function update(int $id, string $name, string $description, bool $isPublic): bool
    {
        $stmt = $this->db->prepare('UPDATE categories SET name = ?, description = ?, is_public = ? WHERE id = ?');
        return $stmt->execute([$name, $description, $isPublic ? 1 : 0, $id]);
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM categories WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function incrementImageCount(int $id, int $delta = 1): bool
    {
        $stmt = $this->db->prepare('UPDATE categories SET image_count = image_count + ? WHERE id = ?');
        return $stmt->execute([$delta, $id]);
    }

    public function updateSortOrder(int $id, int $sortOrder): bool
    {
        $stmt = $this->db->prepare('UPDATE categories SET sort_order = ? WHERE id = ?');
        return $stmt->execute([$sortOrder, $id]);
    }
}
