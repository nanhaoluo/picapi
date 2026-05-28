<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\ApiKey;
use App\Models\Image;
use App\Models\Category;
use App\Core\Logger;
use App\Core\DatabaseErrorHandler;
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
            return $this->json(['status' => 'error', 'message' => '方法不允许'], 405);
            exit;
        }

        if (!isset($_FILES['image'])) {
            return $this->json(['status' => 'error', 'message' => '未提供图片文件'], 400);
            exit;
        }

        // 配额检查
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
                return $this->json(['status' => 'success', 'data' => $result]);
            } else {
                return $this->json(['status' => 'error', 'message' => $result['error'] ?? 'Upload failed', 'details' => $result['details'] ?? ''], 400);
            }
        } catch (\Throwable $e) {
            Logger::error("上传失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '服务器内部错误'], 500);
        }
    }

    private function checkAuth()
    {
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['user_id'])) {
            $this->json(['error' => '未授权'], 401);
            exit;
        }

        // CSRF Check for state-changing methods
        if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE', 'PATCH'])) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
            $sessionToken = $_SESSION['csrf_token'] ?? '';

            if (!$token || !$sessionToken || !hash_equals($sessionToken, $token)) {
                Logger::warning('用户API CSRF校验失败: ' . ($_SESSION['username'] ?? 'unknown') . ' IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
                $this->json(['status' => 'error', 'message' => 'CSRF校验失败'], 403);
                exit;
            }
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
            
            return $this->json(['status' => 'success', 'data' => $keys]);
        } catch (\Throwable $e) {
            Logger::error("获取密钥失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '获取密钥失败'], 500);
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
            return $this->json(['status' => 'success', 'data' => ['key' => $rawKey, 'name' => $name]]);
        } catch (\Throwable $e) {
            Logger::error("创建密钥失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '创建密钥失败'], 500);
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
                return $this->json(['status' => 'success']);
            } else {
                return $this->json(['status' => 'error', 'message' => '吊销密钥失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error("吊销密钥失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '吊销密钥失败'], 500);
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
            
            return $this->json([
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
            Logger::error("获取图片列表失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '获取图片列表失败'], 500);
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
                return $this->json(['status' => 'error', 'message' => '图片不存在或无权访问'], 404);
                return;
            }
            
            // Soft delete
            $imageModel->delete($image['id']);
            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("删除图片失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '删除图片失败'], 500);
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
            return $this->json(['status' => 'success', 'data' => $categories]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取分类列表', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * Create category
     */
    public function createCategory()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(\App\Core\Request::getRawBody(), true) ?: $_POST;

        $name = trim($input['name'] ?? '');
        $slug = trim($input['slug'] ?? '');
        $description = trim($input['description'] ?? '');
        $isPublic = (bool)($input['is_public'] ?? true);

        if ($name === '' || $slug === '') {
            return $this->json(['status' => 'error', 'message' => '名称和标识不能为空'], 400);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $slug)) {
            return $this->json(['status' => 'error', 'message' => '标识只能包含字母数字下划线和连字符'], 400);
            return;
        }

        try {
            $catModel = new Category();
            if ($catModel->findByUserAndSlug($userId, $slug)) {
                return $this->json(['status' => 'error', 'message' => '该标识已存在'], 400);
                return;
            }
            $catModel->create($userId, $name, $slug, $description, $isPublic);
            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '创建分类', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * Update category
     */
    public function updateCategory($id)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(\App\Core\Request::getRawBody(), true) ?: $_POST;

        try {
            $catModel = new Category();
            $cat = $catModel->findById((int)$id);
            if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                return $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            $name = trim($input['name'] ?? $cat['name']);
            $description = trim($input['description'] ?? $cat['description']);
            $isPublic = (bool)($input['is_public'] ?? $cat['is_public']);

            $catModel->update((int)$id, $name, $description, $isPublic);
            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '更新分类', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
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
                return $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            // Move images to default category (null)
            $imageModel = new Image();
            $imageModel->moveCategoryImages((int)$id, null);
            $catModel->delete((int)$id);
            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '删除分类', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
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
                return $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            $newPublic = !(bool)$cat['is_public'];
            $catModel->update((int)$id, $cat['name'], $cat['description'] ?? '', $newPublic);
            return $this->json(['status' => 'success', 'data' => ['is_public' => $newPublic]]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '切换分类状态', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function sortCategories()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(\App\Core\Request::getRawBody(), true);
        $items = $input['items'] ?? [];
        if (empty($items)) {
            return $this->json(['status' => 'error', 'message' => '缺少排序数据'], 400);
            return;
        }
        try {
            $catModel = new Category();
            foreach ($items as $item) {
                $cat = $catModel->findById((int)$item['id']);
                if ($cat && (int)$cat['user_id'] === (int)$userId) {
                    $catModel->updateSortOrder((int)$item['id'], (int)$item['sort_order']);
                }
            }
            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '排序分类', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * Move image to another category
     */
    public function moveImage($imageId)
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(\App\Core\Request::getRawBody(), true) ?: $_POST;
        $targetCategoryId = isset($input['category_id']) ? (int)$input['category_id'] : null;

        try {
            $imageModel = new Image();
            $image = $imageModel->findById((int)$imageId);
            if (!$image || (int)$image['user_id'] !== (int)$userId) {
                return $this->json(['status' => 'error', 'message' => '图片不存在'], 404);
                return;
            }

            if ($targetCategoryId) {
                $cat = (new Category())->findById($targetCategoryId);
                if (!$cat || (int)$cat['user_id'] !== (int)$userId) {
                    return $this->json(['status' => 'error', 'message' => '目标分类不存在'], 404);
                    return;
                }
            }

            $oldCatId = $image['category_id'] ?? null;
            $imageModel->updateCategory((int)$imageId, $targetCategoryId);

            // Update counts
            $catModel = new Category();
            if ($oldCatId) $catModel->incrementImageCount((int)$oldCatId, -1);
            if ($targetCategoryId) $catModel->incrementImageCount($targetCategoryId, 1);

            return $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("移动图片失败: " . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '移动失败'], 500);
        }
    }

    /**
     * Change password for current user
     */
    public function changePassword()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $oldPassword = $data['old_password'] ?? '';
        $newPassword = $data['new_password'] ?? '';

        if (empty($oldPassword) || empty($newPassword)) {
            return $this->json(['status' => 'error', 'message' => '请填写所有密码字段'], 400);
            return;
        }

        $minPassLen = 8;
        if (strlen($newPassword) < $minPassLen) {
            return $this->json(['status' => 'error', 'message' => '新密码至少' . $minPassLen . '个字符'], 400);
            return;
        }

        if (!preg_match('/\d/', $newPassword)) {
            return $this->json(['status' => 'error', 'message' => '密码必须包含数字'], 400);
            return;
        }

        if (!preg_match('/[!@#$%^&*(),.?":{}|<>\-_=+\[\]\\\\\/~`]/', $newPassword)) {
            return $this->json(['status' => 'error', 'message' => '密码必须包含特殊字符'], 400);
            return;
        }

        try {
            $userModel = new User();
            $user = $userModel->findById($userId);
            if (!$user) {
                return $this->json(['status' => 'error', 'message' => '用户不存在'], 404);
                return;
            }

            if (!password_verify($oldPassword, $user['password'])) {
                Logger::warning('密码修改失败(旧密码错误): user=' . ($user['username'] ?? $userId));
                return $this->json(['status' => 'error', 'message' => '当前密码错误'], 403);
                return;
            }

            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $userModel->updatePassword($userId, $hash);
            Logger::info('密码修改成功: user=' . ($user['username'] ?? $userId));
            return $this->json(['status' => 'success', 'message' => '密码修改成功']);
        } catch (\Throwable $e) {
            Logger::error('密码修改失败: ' . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => '修改失败'], 500);
        }
    }

    public function deleteAccount()
    {
        $this->checkAuth();
        if (!empty($_SESSION['impersonating'])) {
            return $this->json(['status' => 'error', 'message' => '模拟状态下禁止注销'], 403);
            return;
        }
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $password = $data['password'] ?? '';
        if (empty($password)) {
            return $this->json(['status' => 'error', 'message' => '请输入密码确认'], 400);
            return;
        }
        $userModel = new User();
        $user = $userModel->findById($_SESSION['user_id']);
        if (!$user || !password_verify($password, $user['password'])) {
            return $this->json(['status' => 'error', 'message' => '密码错误'], 403);
            return;
        }
        $apiKeyModel = new ApiKey();
        $apiKeyModel->revokeAllByUser((int)$user['id']);
        $userModel->softDelete((int)$user['id']);
        session_destroy();
        return $this->json(['status' => 'success', 'message' => '账号已注销']);
    }




}
