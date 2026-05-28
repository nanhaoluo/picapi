<?php

namespace App\Controllers\Admin;

use App\Core\DatabaseErrorHandler;
use App\Models\User;

class CategoryController extends BaseController
{
    public function getCategories()
    {
        $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
        if ($userId <= 0) {
            return $this->json(['error' => '缺少 user_id'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            return $this->json(['categories' => $catModel->getByUser($userId)]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取分类列表', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function createCategory()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $userId = (int)($data['user_id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $slug = trim($data['slug'] ?? '');
        $description = trim($data['description'] ?? '');
        $isPublic = (bool)($data['is_public'] ?? true);

        if ($userId <= 0 || $name === '' || $slug === '') {
            return $this->json(['error' => '缺少必填字段'], 400);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $slug)) {
            return $this->json(['error' => 'slug 只能包含字母、数字、下划线和连字符'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            if ($catModel->findByUserAndSlug($userId, $slug)) {
                return $this->json(['error' => '该 slug 已存在'], 409);
                return;
            }
            $ok = $catModel->create($userId, $name, $slug, $description, $isPublic);
            return $this->json($ok ? ['success' => true] : ['error' => '创建失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '创建分类', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function updateCategory()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $description = trim($data['description'] ?? '');
        $isPublic = (bool)($data['is_public'] ?? true);

        if ($id <= 0 || $name === '') {
            return $this->json(['error' => '缺少必填字段'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            $ok = $catModel->update($id, $name, $description, $isPublic);
            return $this->json($ok ? ['success' => true] : ['error' => '更新失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新分类', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function deleteCategory()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return $this->json(['error' => '缺少分类ID'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            $ok = $catModel->delete($id);
            return $this->json($ok ? ['success' => true] : ['error' => '删除失败'], $ok ? 200 : 500);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '删除分类', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function updateCategorySort()
    {
        if (!User::isSessionAdmin()) {
            return $this->json(['error' => '无权操作'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $items = $data['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            return $this->json(['error' => '缺少排序数据'], 400);
            return;
        }
        try {
            $catModel = new \App\Models\Category();
            foreach ($items as $item) {
                $catModel->updateSortOrder((int)($item['id'] ?? 0), (int)($item['sort_order'] ?? 0));
            }
            return $this->json(['success' => true]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新分类排序', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }
}
