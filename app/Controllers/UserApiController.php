<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\ApiKey;
use App\Models\Image;
use App\Models\Category;
use App\Core\Logger;
use App\Services\ImageUploader;

class UserApiController extends Controller
{
    /**
     * Upload Image
     */
    public function uploadImage()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['status' => 'error', 'message' => 'Method Not Allowed'], 405);
            exit;
        }

        if (!isset($_FILES['image'])) {
            $this->json(['status' => 'error', 'message' => 'No image file provided'], 400);
            exit;
        }

        try {
            $uploader = new ImageUploader();
            $categoryId = isset($_POST['category_id']) ? (int)$_POST['category_id'] : null;
            if ($categoryId) {
                $cat = (new Category())->findById($categoryId);
                if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                    $categoryId = null;
                }
            }
            $result = $uploader->uploadSingleFile($_FILES['image'], $userId, null, false, $categoryId);
            
            if ($result['success']) {
                $this->json(['status' => 'success', 'data' => $result]);
            } else {
                $this->json(['status' => 'error', 'message' => $result['error'] ?? 'Upload failed', 'details' => $result['details'] ?? ''], 400);
            }
        } catch (\Throwable $e) {
            Logger::error("Upload error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Internal Server Error'], 500);
        }
    }

    private function checkAuth()
    {
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['user_id'])) {
            $this->json(['error' => 'Unauthorized'], 401);
            exit;
        }
    }

    /**
     * Get API Keys for current user
     */
    public function getKeys()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        
        try {
            $apiKeyModel = new ApiKey();
            $keys = $apiKeyModel->listByUser($userId);
            
            // Mask the keys for display
            foreach ($keys as &$key) {
                // If api_key looks like a hash (64 chars), mask it entirely or show generic "Hidden"
                // If it's legacy raw key (sk_...), show partial
                if (strlen($key['api_key']) === 64 && !str_starts_with($key['api_key'], 'sk_')) {
                    $key['api_key'] = '****************';
                } else {
                    $key['api_key'] = substr($key['api_key'], 0, 8) . '***' . substr($key['api_key'], -4);
                }
            }
            
            $this->json(['status' => 'success', 'data' => $keys]);
        } catch (\Throwable $e) {
            Logger::error("Get keys error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to fetch keys'], 500);
        }
    }

    /**
     * Create new API Key
     */
    public function createKey()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        
        $name = $_POST['name'] ?? 'Default Key';
        
        try {
            $apiKeyModel = new ApiKey();
            // Create returns the raw key string
            $rawKey = $apiKeyModel->create($userId, $name);
            
            // Return the raw key to the user
            $this->json(['status' => 'success', 'data' => ['key' => $rawKey, 'name' => $name]]);
        } catch (\Throwable $e) {
            Logger::error("Create key error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to create key'], 500);
        }
    }

    /**
     * Revoke API Key
     */
    public function revokeKey($id)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        
        try {
            $apiKeyModel = new ApiKey();
            // Verify ownership implicitly via revoke method if it checks user_id
            // ApiKey::revoke($id, $userId)
            
            $success = $apiKeyModel->revoke($id, $userId);
            
            if ($success) {
                $this->json(['status' => 'success']);
            } else {
                $this->json(['status' => 'error', 'message' => 'Failed to revoke key'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error("Revoke key error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to revoke key'], 500);
        }
    }

    /**
     * Get User Images
     */
    public function getImages()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $page = (int)($_GET['page'] ?? 1);
        $limit = (int)($_GET['limit'] ?? 20);
        $categoryId = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? (int)$_GET['category_id'] : null;

        try {
            /** @var \App\Models\Image $imageModel */
            $imageModel = new Image();
            $offset = ($page - 1) * $limit;

            $images = $imageModel->getList($limit, $offset, 'all', '', $_SESSION['username'], $categoryId);
            $total = $imageModel->countList('all', '', $_SESSION['username'], $categoryId);
            
            $this->json([
                'status' => 'success', 
                'data' => $images,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);
        } catch (\Throwable $e) {
            Logger::error("Get images error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to fetch images'], 500);
        }
    }

    /**
     * Delete Image
     */
    public function deleteImage($hash)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        
        try {
            $imageModel = new Image();
            $image = $imageModel->findByHash($hash);
            
            if (!$image || (int)$image['user_id'] !== (int)$userId) {
                $this->json(['status' => 'error', 'message' => 'Image not found or access denied'], 404);
                return;
            }
            
            // Soft delete
            $imageModel->delete($image['id']);
            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("Delete image error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to delete image'], 500);
        }
    }

    /**
     * Get categories for current user
     */
    public function getCategories()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];

        try {
            $categories = (new Category())->getByUser($userId);
            $this->json(['status' => 'success', 'data' => $categories]);
        } catch (\Throwable $e) {
            Logger::error("Get categories error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => 'Failed to fetch categories'], 500);
        }
    }

    /**
     * Create category
     */
    public function createCategory()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

        $name = trim($input['name'] ?? '');
        $slug = trim($input['slug'] ?? '');
        $description = trim($input['description'] ?? '');
        $isPublic = (bool)($input['is_public'] ?? true);

        if ($name === '' || $slug === '') {
            $this->json(['status' => 'error', 'message' => '名称和标识不能为空'], 400);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $slug)) {
            $this->json(['status' => 'error', 'message' => '标识只能包含字母数字下划线和连字符'], 400);
            return;
        }

        try {
            $catModel = new Category();
            if ($catModel->findByUserAndSlug($userId, $slug)) {
                $this->json(['status' => 'error', 'message' => '该标识已存在'], 400);
                return;
            }
            $catModel->create($userId, $name, $slug, $description, $isPublic);
            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("Create category error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '创建失败'], 500);
        }
    }

    /**
     * Update category
     */
    public function updateCategory($id)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

        try {
            $catModel = new Category();
            $cat = $catModel->findById((int)$id);
            if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            $name = trim($input['name'] ?? $cat['name']);
            $description = trim($input['description'] ?? $cat['description']);
            $isPublic = (bool)($input['is_public'] ?? $cat['is_public']);

            $catModel->update((int)$id, $name, $description, $isPublic);
            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("Update category error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '更新失败'], 500);
        }
    }

    /**
     * Delete category (images move to default)
     */
    public function deleteCategory($id)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];

        try {
            $catModel = new Category();
            $cat = $catModel->findById((int)$id);
            if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            // Move images to default category (null)
            $imageModel = new Image();
            $imageModel->moveCategoryImages((int)$id, null);
            $catModel->delete((int)$id);
            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("Delete category error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '删除失败'], 500);
        }
    }

    /**
     * Toggle category public/private
     */
    public function toggleCategory($id)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];

        try {
            $catModel = new Category();
            $cat = $catModel->findById((int)$id);
            if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            $newPublic = !(bool)$cat['is_public'];
            $catModel->update((int)$id, $cat['name'], $cat['description'] ?? '', $newPublic);
            $this->json(['status' => 'success', 'data' => ['is_public' => $newPublic]]);
        } catch (\Throwable $e) {
            Logger::error("Toggle category error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '操作失败'], 500);
        }
    }

    /**
     * Move image to another category
     */
    public function moveImage($imageId)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $targetCategoryId = isset($input['category_id']) ? (int)$input['category_id'] : null;

        try {
            $imageModel = new Image();
            $image = $imageModel->findById((int)$imageId);
            if (!$image || (int)$image['user_id'] !== (int)$userId) {
                $this->json(['status' => 'error', 'message' => '图片不存在'], 404);
                return;
            }

            if ($targetCategoryId) {
                $cat = (new Category())->findById($targetCategoryId);
                if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                    $this->json(['status' => 'error', 'message' => '目标分类不存在'], 404);
                    return;
                }
            }

            $oldCatId = $image['category_id'] ?? null;
            $imageModel->updateCategory((int)$imageId, $targetCategoryId);

            // Update counts
            $catModel = new Category();
            if ($oldCatId) $catModel->incrementImageCount((int)$oldCatId, -1);
            if ($targetCategoryId) $catModel->incrementImageCount($targetCategoryId, 1);

            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("Move image error: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '移动失败'], 500);
        }
    }
}
