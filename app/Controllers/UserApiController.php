<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\ApiKey;
use App\Models\Image;
use App\Models\Category;
use App\Models\Subscription;
use App\Models\UsageDaily;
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
            $this->json(['status' => 'error', 'message' => '方法不允许'], 405);
            exit;
        }

        if (!isset($_FILES['image'])) {
            $this->json(['status' => 'error', 'message' => '未提供图片文件'], 400);
            exit;
        }

        // 配额检查
        $quotaCheck = $this->checkUploadQuota($userId);
        if ($quotaCheck !== true) {
            http_response_code(429);
            $this->json($quotaCheck);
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
            Logger::error("上传失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '服务器内部错误'], 500);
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
     * 检查上传配额（存储+每日上传次数）
     * @return true|array true=通过, array=错误信息
     */
    private function checkUploadQuota(int $userId)
    {
        try {
            $sub = new Subscription();
            $limits = $sub->getUserLimits($userId);
            $usage = new UsageDaily();

            // 检查存储空间
            $userModel = new User();
            $stats = $userModel->getStorageStats($userId);
            $storageUsed = (int)($stats['size'] ?? 0);
            if ($limits['storage_limit'] > 0 && $storageUsed >= $limits['storage_limit']) {
                return [
                    'status' => 'error',
                    'code' => 'STORAGE_EXCEEDED',
                    'message' => '存储空间已满，请升级套餐',
                    'limit' => $limits['storage_limit'],
                    'used' => $storageUsed,
                    'plan' => $limits['plan_name'],
                ];
            }

            // 检查每日上传次数
            $today = $usage->getToday($userId);
            $uploadsToday = (int)($today['upload_count'] ?? 0);
            if ($limits['upload_limit'] > 0 && $uploadsToday >= $limits['upload_limit']) {
                return [
                    'status' => 'error',
                    'code' => 'UPLOAD_LIMIT_EXCEEDED',
                    'message' => '今日上传次数已达上限，请明天再试或升级套餐',
                    'limit' => $limits['upload_limit'],
                    'used' => $uploadsToday,
                    'plan' => $limits['plan_name'],
                ];
            }

            return true;
        } catch (\Throwable $e) {
            if (DatabaseErrorHandler::isTableNotFound($e)) {
                Logger::warning('配额系统表未创建，配额检查已跳过: ' . $e->getMessage());
            } elseif (DatabaseErrorHandler::isConnectionError($e)) {
                Logger::error('数据库连接失败，配额检查已跳过: ' . $e->getMessage());
            } else {
                Logger::error('配额检查异常: ' . $e->getMessage());
            }
            return true; // 降级放行，保持核心上传功能不中断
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
            Logger::error("获取密钥失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '获取密钥失败'], 500);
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
            Logger::error("创建密钥失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '创建密钥失败'], 500);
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
                $this->json(['status' => 'error', 'message' => '吊销密钥失败'], 500);
            }
        } catch (\Throwable $e) {
            Logger::error("吊销密钥失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '吊销密钥失败'], 500);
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
            Logger::error("获取图片列表失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '获取图片列表失败'], 500);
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
                $this->json(['status' => 'error', 'message' => '图片不存在或无权访问'], 404);
                return;
            }
            
            // Soft delete
            $imageModel->delete($image['id']);
            $this->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Logger::error("删除图片失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '删除图片失败'], 500);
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
                $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            // Move images to default category (null)
            $imageModel = new Image();
            $imageModel->moveCategoryImages((int)$id, null);
            $catModel->delete((int)$id);
            $this->json(['status' => 'success']);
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
                $this->json(['status' => 'error', 'message' => '分类不存在'], 404);
                return;
            }

            $newPublic = !(bool)$cat['is_public'];
            $catModel->update((int)$id, $cat['name'], $cat['description'] ?? '', $newPublic);
            $this->json(['status' => 'success', 'data' => ['is_public' => $newPublic]]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '切换分类状态', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function sortCategories()
    {
        $this->checkAuth();
        $userId = $_SESSION['user_id'];
        $input = json_decode(file_get_contents('php://input'), true);
        $items = $input['items'] ?? [];
        if (empty($items)) {
            $this->json(['status' => 'error', 'message' => '缺少排序数据'], 400);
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
            $this->json(['status' => 'success']);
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
            Logger::error("移动图片失败: " . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '移动失败'], 500);
        }
    }

    /**
     * Change password for current user
     */
    public function changePassword()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];

        $data = json_decode(file_get_contents('php://input'), true);
        $oldPassword = $data['old_password'] ?? '';
        $newPassword = $data['new_password'] ?? '';

        if (empty($oldPassword) || empty($newPassword)) {
            $this->json(['status' => 'error', 'message' => '请填写所有密码字段'], 400);
            return;
        }

        $minPassLen = 8;
        if (strlen($newPassword) < $minPassLen) {
            $this->json(['status' => 'error', 'message' => '新密码至少' . $minPassLen . '个字符'], 400);
            return;
        }

        if (!preg_match('/\d/', $newPassword)) {
            $this->json(['status' => 'error', 'message' => '密码必须包含数字'], 400);
            return;
        }

        if (!preg_match('/[!@#$%^&*(),.?":{}|<>\-_=+\[\]\\\\\/~`]/', $newPassword)) {
            $this->json(['status' => 'error', 'message' => '密码必须包含特殊字符'], 400);
            return;
        }

        try {
            $userModel = new User();
            $user = $userModel->findById($userId);
            if (!$user) {
                $this->json(['status' => 'error', 'message' => '用户不存在'], 404);
                return;
            }

            if (!password_verify($oldPassword, $user['password'])) {
                Logger::warning('密码修改失败(旧密码错误): user=' . ($user['username'] ?? $userId));
                $this->json(['status' => 'error', 'message' => '当前密码错误'], 403);
                return;
            }

            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $userModel->updatePassword($userId, $hash);
            Logger::info('密码修改成功: user=' . ($user['username'] ?? $userId));
            $this->json(['status' => 'success', 'message' => '密码修改成功']);
        } catch (\Throwable $e) {
            Logger::error('密码修改失败: ' . $e->getMessage());
            $this->json(['status' => 'error', 'message' => '修改失败'], 500);
        }
    }

    public function deleteAccount()
    {
        $this->checkAuth();
        if (!empty($_SESSION['impersonating'])) {
            $this->json(['status' => 'error', 'message' => '模拟状态下禁止注销'], 403);
            return;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        $password = $data['password'] ?? '';
        if (empty($password)) {
            $this->json(['status' => 'error', 'message' => '请输入密码确认'], 400);
            return;
        }
        $userModel = new User();
        $user = $userModel->findById($_SESSION['user_id']);
        if (!$user || !password_verify($password, $user['password'])) {
            $this->json(['status' => 'error', 'message' => '密码错误'], 403);
            return;
        }
        $apiKeyModel = new ApiKey();
        $apiKeyModel->revokeAllByUser((int)$user['id']);
        $userModel->softDelete((int)$user['id']);
        session_destroy();
        $this->json(['status' => 'success', 'message' => '账号已注销']);
    }

    /**
     * 兑换卡密
     */
    public function redeemCode()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];

        // 限流：每分钟最多3次
        $firewall = \App\Core\Firewall::getInstance();
        $ip = \App\Core\SecurityMiddleware::getClientIp();
        $rateCheck = $firewall->checkRateLimit($ip, 'redeem_' . $userId, 3, 60);
        if (!$rateCheck['allowed']) {
            $this->json(['status' => 'error', 'message' => '兑换过于频繁，请稍后再试'], 429);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        $code = strtoupper(trim($data['code'] ?? ''));
        if (empty($code)) {
            $this->json(['status' => 'error', 'message' => '请输入卡密'], 400);
            return;
        }

        try {
            $codeModel = new \App\Models\RedeemCode();
            $record = $codeModel->findByCode($code);

            if (!$record) {
                $this->json(['status' => 'error', 'message' => '卡密不存在'], 404);
                return;
            }
            if ($record['status'] !== 'unused') {
                $statusMap = ['used' => '已使用', 'expired' => '已过期', 'disabled' => '已禁用'];
                $this->json(['status' => 'error', 'message' => '卡密' . ($statusMap[$record['status']] ?? '不可用')], 400);
                return;
            }
            if ($record['expires_at'] && strtotime($record['expires_at']) < time()) {
                $this->json(['status' => 'error', 'message' => '卡密已过期'], 400);
                return;
            }

            $planModel = new \App\Models\Plan();
            $plan = $planModel->findById((int)$record['plan_id']);
            if (!$plan || !$plan['is_active']) {
                $this->json(['status' => 'error', 'message' => '关联套餐不可用'], 400);
                return;
            }

            // 兑换
            if (!$codeModel->redeem($code, $userId)) {
                $this->json(['status' => 'error', 'message' => '兑换失败'], 500);
                return;
            }

            // 创建/更新订阅
            $subModel = new \App\Models\Subscription();
            $currentSub = $subModel->getActive($userId);
            $durationDays = (int)$plan['duration_days'];

            if ($durationDays > 0) {
                if ($currentSub && !$currentSub['is_default'] && $currentSub['expires_at']) {
                    // 已有付费订阅：延长时间
                    if ((int)$currentSub['plan_id'] === (int)$plan['id']) {
                        $subModel->extend($userId, $durationDays);
                    } else {
                        // 不同套餐：取较高套餐
                        $expiresAt = date('Y-m-d H:i:s', strtotime("+{$durationDays} days"));
                        $subModel->upsert($userId, (int)$plan['id'], $expiresAt);
                    }
                } else {
                    $expiresAt = date('Y-m-d H:i:s', strtotime("+{$durationDays} days"));
                    $subModel->upsert($userId, (int)$plan['id'], $expiresAt);
                }
            } else {
                // 永久套餐
                $subModel->upsert($userId, (int)$plan['id'], null);
            }

            // 获取最新订阅信息
            $newSub = $subModel->getActive($userId);
            $finalExpires = $newSub ? $newSub['expires_at'] : null;

            Logger::info("卡密兑换成功: user=$userId, code=$code, plan={$plan['name']}");
            $this->json([
                'status' => 'success',
                'message' => '兑换成功！已激活「' . $plan['name'] . '」套餐',
                'data' => [
                    'plan_name' => $plan['name'],
                    'duration_days' => $durationDays,
                    'expires_at' => $finalExpires,
                ]
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '兑换卡密', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 获取用户当前套餐和用量
     */
    public function getQuotaInfo()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];

        try {
            $subModel = new \App\Models\Subscription();
            $limits = $subModel->getUserLimits($userId);

            $usageModel = new \App\Models\UsageDaily();
            $today = $usageModel->getToday($userId);
            $monthly = $usageModel->getMonthly($userId);

            $userModel = new User();
            $storageStats = $userModel->getStorageStats($userId);

            // 返回扁平结构，与前端 loadQuotaInfo() 期望一致
            $this->json([
                'status' => 'success',
                'data' => [
                    'plan_name' => $limits['plan_name'],
                    'plan_slug' => $limits['plan_slug'],
                    'is_default' => $limits['is_default'],
                    'expires_at' => $limits['expires_at'],
                    'storage_limit' => $limits['storage_limit'],
                    'bandwidth_limit' => $limits['bandwidth_limit'],
                    'upload_limit' => $limits['upload_limit'],
                    'api_limit' => $limits['api_limit'],
                    'storage_used' => (int)($storageStats['size'] ?? 0),
                    'bandwidth_used' => (int)($monthly['bandwidth_bytes'] ?? 0),
                    'uploads_today' => (int)($today['upload_count'] ?? 0),
                    'api_calls_today' => (int)($today['api_calls'] ?? 0),
                ]
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取配额信息', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 获取用量历史（图表数据）
     */
    public function getUsageHistory()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];
        $days = (int)($_GET['days'] ?? 30);
        $days = min(max($days, 7), 90);

        try {
            $usageModel = new \App\Models\UsageDaily();
            $history = $usageModel->getRecentDays($userId, $days);
            $this->json(['status' => 'success', 'data' => $history]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取用量历史', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    /**
     * 获取兑换记录
     */
    public function getRedeemHistory()
    {
        $this->checkAuth();
        $userId = (int)$_SESSION['user_id'];

        try {
            $subModel = new \App\Models\Subscription();
            $history = $subModel->getHistory($userId, 20);
            $this->json(['status' => 'success', 'data' => $history]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取兑换历史', false);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }
}
