<?php

namespace App\Services;

use App\Models\User;
use App\Models\Image;
use App\Models\Category;
use App\Models\ApiKey;
use App\Core\Logger;

class UserCleanupService
{
    private const RETENTION_DAYS = 30;

    /**
     * 清理已注销超过30天的用户及其所有数据
     */
    /**
     * 预览待清理的用户（不执行删除）
     */
    public function preview(): array
    {
        $userModel = new User();
        $imageModel = new Image();
        $expiredUsers = $userModel->getExpiredDeletedUsers(self::RETENTION_DAYS);

        $users = [];
        $totalImages = 0;

        foreach ($expiredUsers as $user) {
            $images = $imageModel->getAllByUserId($user['id']);
            $imageCount = count($images);
            $totalImages += $imageCount;
            $users[] = [
                'id' => $user['id'],
                'username' => $user['username'],
                'deleted_at' => $user['deleted_at'] ?? null,
                'image_count' => $imageCount,
            ];
        }

        return [
            'pending_count' => count($expiredUsers),
            'total_images' => $totalImages,
            'users' => $users,
        ];
    }

    /**
     * 清理已注销超过30天的用户及其所有数据
     */
    public function cleanup(): array
    {
        $userModel = new User();
        $imageModel = new Image();
        $catModel = new Category();
        $apiKeyModel = new ApiKey();

        $expiredUsers = $userModel->getExpiredDeletedUsers(self::RETENTION_DAYS);

        $result = ['users_cleaned' => 0, 'images_deleted' => 0, 'errors' => []];

        foreach ($expiredUsers as $user) {
            try {
                $images = $imageModel->getAllByUserId($user['id']);
                $uploadBase = __DIR__ . '/../../public/uploads/' . $user['username'];

                // 删除物理文件
                foreach ($images as $img) {
                    $dir = $uploadBase . '/' . $img['type'];
                    $files = glob($dir . '/' . $img['hash'] . '.*');
                    foreach ($files ?: [] as $file) {
                        @unlink($file);
                    }
                    // 删除缩略图
                    $thumb = __DIR__ . '/../../public/temp/' . $img['hash'] . '.webp';
                    if (file_exists($thumb)) @unlink($thumb);
                }

                $deletedCount = $imageModel->deleteAllByUserId($user['id']);
                $result['images_deleted'] += $deletedCount;

                // 删除分类
                $cats = $catModel->getByUser($user['id']);
                foreach ($cats as $cat) {
                    $catModel->delete($cat['id']);
                }

                // 删除API密钥
                $apiKeyModel->revokeAllByUser($user['id']);

                // 清理空目录
                if (is_dir($uploadBase)) {
                    $this->removeEmptyDirs($uploadBase);
                }

                // 物理删除用户记录
                $userModel->permanentDelete($user['id']);
                $result['users_cleaned']++;

                Logger::info("已清理注销用户: {$user['username']} (ID:{$user['id']}), 删除图片: {$deletedCount}");
            } catch (\Throwable $e) {
                $result['errors'][] = "用户 {$user['username']}: " . $e->getMessage();
                Logger::error("清理用户 {$user['username']} 失败: " . $e->getMessage());
            }
        }

        return $result;
    }

    private function removeEmptyDirs(string $dir): void
    {
        if (!is_dir($dir)) return;
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) $this->removeEmptyDirs($path);
        }
        // 重新检查是否为空
        $remaining = array_diff(@scandir($dir) ?: [], ['.', '..']);
        if (empty($remaining)) @rmdir($dir);
    }
}
